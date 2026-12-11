<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoProspecto;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Prospecto;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Prospectos: alta, edición, asignación, descarte y conversión a persona/cliente.
 * La conversión reutiliza Personas (RegistrarPersona, GestionarRoles::altaCliente) y verifica
 * bloqueos de originación (por CURP antes de registrar; por persona después).
 * La auditoría nunca guarda teléfono/correo/CURP.
 */
final class GestionarProspectos
{
    private const CAMPOS = ['nombre_completo', 'telefono_cifrado', 'correo_cifrado', 'curp_cifrado', 'origen', 'sucursal_id', 'nodo_id', 'asignado_usuario_id', 'producto_crediticio_id', 'monto_interes', 'notas'];

    public function __construct(
        private readonly RegistrarPersona $registrarPersona,
        private readonly GestionarRoles $roles,
        private readonly VerificadorBloqueos $bloqueos,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function crear(array $datos, User $usuario): Prospecto
    {
        return DB::transaction(function () use ($datos, $usuario) {
            $p = new Prospecto(array_intersect_key($datos, array_flip(self::CAMPOS)) + ['estado' => EstadoProspecto::Nuevo, 'creado_por' => $usuario->id]);
            $p->asignado_usuario_id ??= $usuario->id;
            $p->save();
            $this->auditoria->registrar('originacion.prospecto.creado', $p, null, $this->resumen($p));
            $this->outbox->registrar('originacion.prospecto_creado', 'prospecto', $p->id, ['prospecto_uuid' => $p->uuid, 'origen' => $p->origen]);

            return $p;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  Campos editables y, opcionalmente, estado (contactado|calificado)
     */
    public function actualizar(Prospecto $prospecto, array $datos, User $usuario): Prospecto
    {
        return DB::transaction(function () use ($prospecto, $datos) {
            $p = $this->bloquear($prospecto);
            $this->exigirAbierto($p);
            $antes = $this->resumen($p);
            $p->fill(array_intersect_key($datos, array_flip(self::CAMPOS)));
            if (isset($datos['estado'])) {
                $destino = EstadoProspecto::from((string) $datos['estado']);
                if (! in_array($destino, [EstadoProspecto::Contactado, EstadoProspecto::Calificado], true)) {
                    throw ErrorOriginacion::validacion(['estado' => ['Use las acciones convertir o descartar para cerrar el prospecto.']]);
                }
                $p->estado = $destino;
            }
            $p->save();
            $this->auditoria->registrar('originacion.prospecto.actualizado', $p, $antes, $this->resumen($p));

            return $p;
        });
    }

    public function descartar(Prospecto $prospecto, string $motivo, User $usuario): Prospecto
    {
        return DB::transaction(function () use ($prospecto, $motivo) {
            $p = $this->bloquear($prospecto);
            $this->exigirAbierto($p);
            $p->forceFill(['estado' => EstadoProspecto::Descartado, 'motivo_descarte' => $motivo])->save();
            $this->auditoria->registrar('originacion.prospecto.descartado', $p, null, ['motivo' => $motivo]);

            return $p;
        });
    }

    /**
     * @param  array{persona_id?: int|null, persona?: array<string, mixed>|null, segmento?: string|null}  $datos
     */
    public function convertir(Prospecto $prospecto, array $datos, User $usuario): Prospecto
    {
        $curp = $prospecto->curp_cifrado ?? ($datos['persona']['curp'] ?? null);
        if (is_string($curp) && $curp !== '' && $this->bloqueos->verificarPorDocumento('curp', $curp, OperacionBloqueo::Originacion->value) !== []) {
            throw ErrorOriginacion::validacion(['persona' => ['La persona tiene un bloqueo vigente para originación.']], 'No es posible convertir el prospecto.', 'persona_bloqueada');
        }

        return DB::transaction(function () use ($prospecto, $datos, $usuario) {
            $p = $this->bloquear($prospecto);
            $this->exigirAbierto($p);

            if (! empty($datos['persona_id'])) {
                /** @var Persona $persona */
                $persona = Persona::query()->findOrFail((int) $datos['persona_id']);
            } elseif (! empty($datos['persona'])) {
                $persona = $this->registrarPersona->ejecutar($datos['persona'], $usuario->id);
            } else {
                throw ErrorOriginacion::validacion(['persona' => ['Indique una persona existente o los datos para registrarla.']]);
            }

            if ($this->bloqueos->verificar($persona->id, OperacionBloqueo::Originacion->value) !== []) {
                throw ErrorOriginacion::validacion(['persona' => ['La persona tiene un bloqueo vigente para originación.']], 'No es posible convertir el prospecto.', 'persona_bloqueada');
            }

            /** @var Cliente|null $cliente */
            $cliente = Cliente::query()->where('persona_id', $persona->id)->first();
            $cliente ??= $this->roles->altaCliente($persona, array_filter([
                'sucursal_id' => $p->sucursal_id,
                'nodo_id' => $p->nodo_id,
                'gestor_usuario_id' => $p->asignado_usuario_id,
                'segmento' => $datos['segmento'] ?? null,
            ], fn ($v) => $v !== null), $usuario->id);

            $p->forceFill(['estado' => EstadoProspecto::Convertido, 'persona_id' => $persona->id, 'cliente_id' => $cliente->id, 'convertido_en' => Carbon::now()])->save();
            $this->auditoria->registrar('originacion.prospecto.convertido', $p, null, ['persona_uuid' => $persona->uuid, 'cliente_uuid' => $cliente->uuid]);
            $this->outbox->registrar('originacion.prospecto_convertido', 'prospecto', $p->id, ['prospecto_uuid' => $p->uuid, 'cliente_uuid' => $cliente->uuid]);

            return $p;
        });
    }

    private function bloquear(Prospecto $p): Prospecto
    {
        /** @var Prospecto */
        return Prospecto::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
    }

    private function exigirAbierto(Prospecto $p): void
    {
        if (in_array($p->estado, [EstadoProspecto::Convertido, EstadoProspecto::Descartado], true)) {
            throw ErrorOriginacion::conflicto("El prospecto ya está {$p->estado->value}.", 'prospecto_cerrado');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(Prospecto $p): array
    {
        return [
            'estado' => $p->estado->value,
            'origen' => $p->origen,
            'asignado_usuario_id' => $p->asignado_usuario_id,
            'sucursal_id' => $p->sucursal_id,
            'monto_interes' => $p->monto_interes === null ? null : (string) $p->monto_interes,
        ];
    }
}
