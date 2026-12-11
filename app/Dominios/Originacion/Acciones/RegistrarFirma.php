<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\RolFirmante;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\FirmaContrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Personas\Enums\TipoRelacion;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Registra una firma del contrato vigente (solicitud en contrato_generado). Firmantes válidos:
 * titular (persona de la solicitud), aval (aval vigente de la solicitud), representante
 * (relación representante_legal/apoderado vigente del titular) y empresa (usuario). Con todas
 * las firmas requeridas (titular + cada aval + empresa) el contrato pasa a firmado y la
 * solicitud a contrato_firmado.
 *
 * @return array{firma_uuid: string, contrato_firmado: bool, faltantes: list<string>, estado: string}
 */
final class RegistrarFirma
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina, private readonly Auditoria $auditoria) {}

    /**
     * @param  array{rol: string, persona_id?: int|null, metodo: string, firmado_en?: string|null, evidencia?: array<string, mixed>|null}  $datos
     * @return array{firma_uuid: string, contrato_firmado: bool, faltantes: list<string>, estado: string}
     */
    public function ejecutar(SolicitudCredito $s, array $datos, User $usuario): array
    {
        return DB::transaction(function () use ($s, $datos, $usuario) {
            $fila = $this->maquina->bloquear($s);
            if ($fila->estado !== EstadoSolicitud::ContratoGenerado) {
                throw ErrorOriginacion::conflicto('Las firmas se registran con el contrato generado y pendiente de firma.', 'estado_no_permite');
            }
            /** @var Contrato $contrato */
            $contrato = Contrato::query()->where('solicitud_credito_id', $fila->id)->where('estado', EstadoContrato::Generado->value)->lockForUpdate()->firstOrFail();

            $rol = RolFirmante::from($datos['rol']);
            $personaId = $rol === RolFirmante::Empresa ? null : (int) ($datos['persona_id'] ?? 0);
            $avales = AvalSolicitud::query()->where('solicitud_credito_id', $fila->id)->where('vigente', true)->pluck('persona_id')->map(fn ($id) => (int) $id)->all();

            $valido = match ($rol) {
                RolFirmante::Titular => $personaId === $fila->persona_id,
                RolFirmante::Aval => in_array($personaId, $avales, true),
                RolFirmante::Representante => RelacionPersona::query()->where('persona_id', $fila->persona_id)->where('persona_relacionada_id', $personaId)
                    ->whereIn('tipo', [TipoRelacion::RepresentanteLegal->value, TipoRelacion::Apoderado->value])->where('vigente', true)->exists(),
                RolFirmante::Empresa => true,
            };
            if (! $valido) {
                throw ErrorOriginacion::validacion(['persona' => ['El firmante no corresponde al rol indicado en esta solicitud.']]);
            }
            $duplicada = FirmaContrato::query()->where('contrato_id', $contrato->id)->where('rol', $rol->value)
                ->when($personaId !== null, fn ($q) => $q->where('persona_id', $personaId))->exists();
            if ($duplicada) {
                throw ErrorOriginacion::conflicto('Esa firma ya fue registrada.', 'firma_duplicada');
            }

            $firma = FirmaContrato::create([
                'contrato_id' => $contrato->id,
                'persona_id' => $personaId,
                'usuario_id' => $rol === RolFirmante::Empresa ? $usuario->id : null,
                'rol' => $rol,
                'metodo' => $datos['metodo'],
                'firmado_en' => isset($datos['firmado_en']) ? Carbon::parse((string) $datos['firmado_en']) : Carbon::now(),
                'evidencia' => $datos['evidencia'] ?? null,
                'registrada_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.contrato.firma_registrada', $contrato, null, ['firma_uuid' => $firma->uuid, 'rol' => $rol->value, 'metodo' => $firma->metodo]);

            $firmas = FirmaContrato::query()->where('contrato_id', $contrato->id)->get();
            $faltantes = [];
            if (! $firmas->contains(fn (FirmaContrato $f) => $f->rol === RolFirmante::Titular)) {
                $faltantes[] = 'titular';
            }
            foreach ($avales as $avalId) {
                if (! $firmas->contains(fn (FirmaContrato $f) => $f->rol === RolFirmante::Aval && $f->persona_id === $avalId)) {
                    $faltantes[] = 'aval';
                }
            }
            if (! $firmas->contains(fn (FirmaContrato $f) => $f->rol === RolFirmante::Empresa)) {
                $faltantes[] = 'empresa';
            }

            if ($faltantes === []) {
                $contrato->forceFill(['estado' => EstadoContrato::Firmado, 'firmado_en' => $firmas->max('firmado_en')])->save();
                $this->maquina->aplicar($fila, EstadoSolicitud::ContratoFirmado, $usuario, 'Contrato firmado por todas las partes', ['contrato_uuid' => $contrato->uuid]);
            }

            return ['firma_uuid' => $firma->uuid, 'contrato_firmado' => $faltantes === [], 'faltantes' => $faltantes, 'estado' => $fila->estado->value];
        });
    }
}
