<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Enums\ValidacionUbicacion;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\PuntoRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Modelos\VisitaCampo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Visitas de campo. Contrato para Cobranza (gestiones/visitas de cobranza) y la app offline.
 *
 * registrar() es idempotente por el uuid generado en el dispositivo:
 *  - uuid nuevo ⇒ crea la visita realizada (no planeada);
 *  - uuid de una visita PLANEADA asignada al usuario ⇒ la marca realizada / no_realizada;
 *  - uuid de una visita ya registrada por el mismo usuario ⇒ devuelve la existente sin cambios;
 *  - uuid usado por otro usuario/empresa ⇒ 409.
 *
 * Validación de ubicación (evidencia, no prueba): distancia = ST_Distance(domicilio.ubicacion, visita)
 * en metros (geography). dentro_radio si distancia ≤ radio (ruta.radio_visita_metros o
 * rutas.visitas.radio_metros); fuera_radio en otro caso; sin_referencia si el domicilio no tiene
 * coordenada; sin_ubicacion si la visita no trae coordenada. La precisión y las banderas simulada/offline se
 * guardan aparte para que el supervisor las pondere.
 */
final class ServicioVisitas
{
    public const EVENTO_REGISTRADA = 'rutas.visita_registrada';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ConfiguracionRutas $config,
        private readonly ServicioRutas $rutas,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  validado; ids internos ya resueltos (jornada_id, ruta_id, punto_ruta_id, cliente_id, domicilio_id)
     * @return array{0: VisitaCampo, 1: bool} [visita, repetida]
     */
    public function registrar(User $usuario, array $datos): array
    {
        $empresaId = $this->contexto->idRequerido();
        $uuid = strtolower((string) $datos['uuid']);

        return DB::transaction(function () use ($usuario, $datos, $empresaId, $uuid): array {
            $existente = DB::table('visitas_campo')->where('uuid', $uuid)->lockForUpdate()->first(['id', 'empresa_id', 'usuario_id', 'estado']);

            if ($existente !== null && ((int) $existente->empresa_id !== $empresaId || (int) $existente->usuario_id !== $usuario->id)) {
                throw new ErrorRutas('uuid_en_uso', 'El identificador de la visita ya está en uso.', 409);
            }

            if ($existente !== null && $existente->estado !== EstadoVisita::Planeada->value) {
                return [VisitaCampo::query()->findOrFail((int) $existente->id), true];
            }

            $estado = EstadoVisita::from((string) ($datos['estado'] ?? EstadoVisita::Realizada->value));

            if (! in_array($estado, [EstadoVisita::Realizada, EstadoVisita::NoRealizada], true)) {
                throw new ErrorRutas('estado_invalido', 'Solo se registran visitas realizadas o no realizadas.');
            }

            $visita = $existente !== null ? VisitaCampo::query()->findOrFail((int) $existente->id) : new VisitaCampo(['uuid' => $uuid, 'usuario_id' => $usuario->id]);

            if ($visita->exists && ! $visita->estado->puedeTransitarA($estado)) {
                throw new ErrorRutas('transicion_invalida', 'La visita no admite esa transición.', 409);
            }

            $capturado = CarbonImmutable::parse((string) $datos['capturado_en'])->utc();
            $clienteId = $datos['cliente_id'] ?? $visita->cliente_id;
            $domicilioId = $datos['domicilio_id'] ?? $visita->domicilio_id;
            $this->rutas->validarReferencias($clienteId, $domicilioId);

            $rutaId = $datos['ruta_id'] ?? $visita->ruta_id;
            $puntoRutaId = $datos['punto_ruta_id'] ?? $visita->punto_ruta_id;
            $jornadaId = $datos['jornada_id'] ?? $this->jornadaQueCubre($usuario->id, $capturado);
            $jornada = is_int($jornadaId) ? JornadaCampo::query()->whereKey($jornadaId)->first() : null;

            if ($jornada !== null && $jornada->usuario_id !== $usuario->id) {
                throw new ErrorRutas('jornada_ajena', 'La jornada no pertenece al usuario.', 403);
            }

            $rutaId ??= $jornada?->ruta_id;
            $ruta = is_int($rutaId) ? Ruta::query()->whereKey($rutaId)->first() : null;

            if ($puntoRutaId !== null && ($ruta === null || ! PuntoRuta::query()->whereKey($puntoRutaId)->where('ruta_id', $ruta->id)->exists())) {
                throw new ErrorRutas('referencia_invalida', 'El punto de ruta no pertenece a la ruta.');
            }

            $sucursalId = match (true) {
                $visita->exists => $visita->sucursal_id,
                $ruta !== null => $ruta->sucursal_id,
                $jornada !== null => $jornada->sucursal_id,
                $clienteId !== null => Cliente::query()->whereKey($clienteId)->value('sucursal_id'),
                default => null,
            };

            if ($sucursalId === null) {
                throw new ErrorRutas('sin_sucursal', 'No se pudo determinar la sucursal de la visita (indique ruta, jornada o cliente con sucursal).');
            }

            $domicilioId ??= $this->domicilioDeCliente($clienteId);
            $radio = $ruta !== null ? (float) $ruta->radio_visita_metros : $this->config->decimal($empresaId, 'rutas.visitas.radio_metros');

            $visita->fill([
                'jornada_id' => $jornada?->id,
                'ruta_id' => $ruta?->id,
                'punto_ruta_id' => $puntoRutaId,
                'sucursal_id' => (int) $sucursalId,
                'cliente_id' => $clienteId,
                'domicilio_id' => $domicilioId,
                'tipo' => $datos['tipo'] ?? ($visita->exists ? $visita->tipo : 'cobranza'),
                'estado' => $estado,
                'referencia_tipo' => $datos['referencia_tipo'] ?? $visita->referencia_tipo,
                'referencia_id' => $datos['referencia_id'] ?? $visita->referencia_id,
                'resultado' => $datos['resultado'],
                'notas' => $datos['notas'] ?? null,
                'precision_metros' => $datos['precision_metros'] ?? null,
                'radio_validacion_metros' => $radio,
                'simulada' => (bool) ($datos['simulada'] ?? false),
                'offline' => (bool) ($datos['offline'] ?? false),
                'lote_sincronizacion' => $datos['lote_sincronizacion'] ?? null,
                'capturado_en' => $capturado,
                'recibido_en' => CarbonImmutable::now(),
            ]);
            $visita->save();

            $this->validarUbicacion($visita, $datos['latitud'] ?? null, $datos['longitud'] ?? null, $radio);
            $visita->refresh();

            $this->auditoria->registrar('rutas.visita.registrada', $visita, null, [
                'estado' => $visita->estado->value,
                'validacion_ubicacion' => $visita->validacion_ubicacion?->value,
                'offline' => $visita->offline,
            ]);
            $this->outbox->registrar(self::EVENTO_REGISTRADA, 'visita_campo', $visita->id, [
                'version' => 1,
                'visita_uuid' => $visita->uuid,
                'gestor_uuid' => $usuario->uuid,
                'estado' => $visita->estado->value,
                'resultado' => $visita->resultado?->value,
                'cliente_uuid' => $clienteId === null ? null : (string) Cliente::query()->whereKey($clienteId)->value('uuid'),
                'referencia' => $visita->referencia_tipo === null ? null : ['tipo' => $visita->referencia_tipo, 'id' => $visita->referencia_id],
                'validacion_ubicacion' => $visita->validacion_ubicacion?->value,
                'capturado_en' => $capturado->toIso8601String(),
                'offline' => $visita->offline,
            ]);

            return [$visita, false];
        });
    }

    /**
     * Visita planeada para un gestor (por un supervisor).
     *
     * @param  array<string, mixed>  $datos  ids internos resueltos
     */
    public function planear(User $gestor, array $datos, User $actor): VisitaCampo
    {
        return DB::transaction(function () use ($gestor, $datos, $actor): VisitaCampo {
            $this->rutas->validarReferencias($datos['cliente_id'] ?? null, $datos['domicilio_id'] ?? null);

            $visita = VisitaCampo::query()->create([
                'usuario_id' => $gestor->id,
                'ruta_id' => $datos['ruta_id'] ?? null,
                'punto_ruta_id' => $datos['punto_ruta_id'] ?? null,
                'sucursal_id' => $datos['sucursal_id'],
                'cliente_id' => $datos['cliente_id'] ?? null,
                'domicilio_id' => $datos['domicilio_id'] ?? $this->domicilioDeCliente($datos['cliente_id'] ?? null),
                'tipo' => $datos['tipo'] ?? 'cobranza',
                'estado' => EstadoVisita::Planeada,
                'referencia_tipo' => $datos['referencia_tipo'] ?? null,
                'referencia_id' => $datos['referencia_id'] ?? null,
                'programada_para' => $datos['programada_para'],
                'ventana_inicio' => $datos['ventana_inicio'] ?? null,
                'ventana_fin' => $datos['ventana_fin'] ?? null,
                'notas' => $datos['notas'] ?? null,
                'planeada_por' => $actor->id,
            ]);
            $this->auditoria->registrar('rutas.visita.planeada', $visita, null, ['gestor_id' => $gestor->id]);

            return $visita;
        });
    }

    private function validarUbicacion(VisitaCampo $visita, mixed $latitud, mixed $longitud, float $radio): void
    {
        if (! is_numeric($latitud) || ! is_numeric($longitud)) {
            DB::update('UPDATE visitas_campo SET ubicacion = NULL, distancia_domicilio_metros = NULL, validacion_ubicacion = ? WHERE id = ?',
                [ValidacionUbicacion::SinUbicacion->value, $visita->id]);

            return;
        }

        DB::update(
            "WITH p AS (SELECT ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography AS g),
                  d AS (SELECT ubicacion FROM domicilios WHERE id = ? AND empresa_id = ?)
             UPDATE visitas_campo v
                SET ubicacion = p.g,
                    distancia_domicilio_metros = ROUND(ST_Distance((SELECT ubicacion FROM d), p.g)::numeric, 2),
                    validacion_ubicacion = CASE
                        WHEN (SELECT ubicacion FROM d) IS NULL THEN 'sin_referencia'
                        WHEN ST_Distance((SELECT ubicacion FROM d), p.g) <= ? THEN 'dentro_radio'
                        ELSE 'fuera_radio' END
               FROM p
              WHERE v.id = ?",
            [(float) $longitud, (float) $latitud, $visita->domicilio_id ?? 0, $visita->empresa_id, $radio, $visita->id]
        );
    }

    private function jornadaQueCubre(int $usuarioId, CarbonImmutable $instante): ?int
    {
        $id = JornadaCampo::query()->where('usuario_id', $usuarioId)->where('inicio_en', '<=', $instante)
            ->where(fn ($q) => $q->whereNull('fin_en')->orWhere('fin_en', '>=', $instante))
            ->orderByDesc('inicio_en')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Domicilio vigente con coordenada de la persona del cliente (prefiere el particular).
     */
    private function domicilioDeCliente(mixed $clienteId): ?int
    {
        if (! is_int($clienteId)) {
            return null;
        }

        $personaId = Cliente::query()->whereKey($clienteId)->value('persona_id');

        if ($personaId === null) {
            return null;
        }

        $id = DB::table('domicilios')->where('empresa_id', $this->contexto->idRequerido())->where('persona_id', $personaId)
            ->where('vigente', true)->whereNotNull('ubicacion')
            ->orderByRaw("CASE WHEN tipo = 'particular' THEN 0 ELSE 1 END")->orderByDesc('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
