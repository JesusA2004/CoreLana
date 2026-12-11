<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Servicios\CondicionesSolicitud;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Alta de una solicitud de reestructura en borrador. Reglas:
 *  - créditos de la empresa, activos (vigente/vencido), todos de la MISMA persona, sin otra solicitud
 *    abierta sobre ellos; 1 crédito (2..10 en unificación);
 *  - permiso reestructuras.<tipo>.solicitar en el ámbito de la sucursal del crédito principal;
 *  - folio RE-######## (Folios, dentro de la transacción).
 */
final class CrearSolicitudReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Folios $folios,
        private readonly MaquinaEstadosReestructura $maquina,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $d  tipo, creditos (uuids) + CondicionesSolicitud::CAMPOS
     */
    public function ejecutar(array $d, User $usuario): SolicitudReestructura
    {
        $tipo = TipoReestructura::tryFrom((string) ($d['tipo'] ?? '')) ?? throw new ErrorReestructura('tipo_invalido', 'Tipo de reestructura inválido.', ['tipo' => ['Use: '.implode(', ', TipoReestructura::valores())]]);
        $uuids = array_values(array_unique(array_map('strval', (array) ($d['creditos'] ?? []))));
        if (count($uuids) < $tipo->minimoCreditos() || count($uuids) > $tipo->maximoCreditos()) {
            throw new ErrorReestructura('creditos_invalidos', "La {$tipo->etiqueta()} requiere entre {$tipo->minimoCreditos()} y {$tipo->maximoCreditos()} crédito(s).", ['creditos' => ['Cantidad inválida.']]);
        }
        $condiciones = CondicionesSolicitud::normalizar($d, $tipo, true);

        return DB::transaction(function () use ($tipo, $uuids, $condiciones, $usuario): SolicitudReestructura {
            $creditos = Credito::query()->whereIn('uuid', $uuids)->orderBy('id')->lockForUpdate()->get();
            if ($creditos->count() !== count($uuids)) {
                throw new ErrorReestructura('credito_no_encontrado', 'Algún crédito no existe en la empresa.', ['creditos' => ['No encontrado.']], 404);
            }
            /** @var Credito $principal */
            $principal = $creditos->firstWhere('uuid', $uuids[0]);
            $this->autorizador->verificar($usuario, $tipo->permisoSolicitar(), $principal->ambito());
            foreach ($creditos as $c) {
                if (! $c->estado->esActivo()) {
                    throw new ErrorReestructura('credito_no_activo', "El crédito {$c->numero_contrato} no está activo ({$c->estado->value}).", null, 409);
                }
                if ($c->persona_id !== $principal->persona_id) {
                    throw new ErrorReestructura('personas_distintas', 'Todos los créditos deben pertenecer a la misma persona.', null, 422);
                }
            }
            $abierta = DB::table('solicitudes_reestructura_creditos as sc')->join('solicitudes_reestructura as s', 's.id', '=', 'sc.solicitud_reestructura_id')
                ->whereIn('sc.credito_id', $creditos->pluck('id')->all())->whereNotIn('s.estado', ['rechazada', 'aplicada', 'cancelada'])->value('s.folio');
            if ($abierta !== null) {
                throw new ErrorReestructura('solicitud_abierta', "Ya existe la solicitud abierta {$abierta} sobre alguno de los créditos.", ['folio' => $abierta], 409);
            }

            /** @var SolicitudReestructura $s */
            $s = SolicitudReestructura::query()->create($condiciones + [
                'folio' => $this->folios->siguiente('reestructura', '', 'RE-'),
                'tipo' => $tipo,
                'estado' => EstadoSolicitudReestructura::Borrador,
                'persona_id' => $principal->persona_id,
                'credito_principal_id' => $principal->id,
                'sucursal_id' => $principal->sucursal_id,
                'solicitado_por' => $usuario->id,
            ]);
            $orden = 0;
            foreach ($uuids as $u) {
                /** @var Credito $c */
                $c = $creditos->firstWhere('uuid', $u);
                DB::table('solicitudes_reestructura_creditos')->insert([
                    'empresa_id' => $s->empresa_id, 'solicitud_reestructura_id' => $s->id, 'credito_id' => $c->id, 'orden' => ++$orden, 'created_at' => now(),
                ]);
            }
            $this->maquina->historial($s, null, EstadoSolicitudReestructura::Borrador->value, $s->motivo, $usuario->id);
            $this->auditoria->registrar('reestructuras.solicitud.creada', $s, null, ['tipo' => $tipo->value, 'folio' => $s->folio, 'creditos' => $uuids]);
            $this->outbox->registrar('reestructuras.solicitud_creada', 'solicitud_reestructura', $s->id, [
                'solicitud_uuid' => $s->uuid, 'folio' => $s->folio, 'tipo' => $tipo->value, 'creditos' => $uuids, 'sucursal_id' => $s->sucursal_id,
            ]);

            return $s->refresh();
        });
    }
}
