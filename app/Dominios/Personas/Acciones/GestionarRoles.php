<?php

namespace App\Dominios\Personas\Acciones;

use App\Dominios\Personas\Enums\EstadoCliente;
use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Enums\OrigenColaborador;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Roles cliente y colaborador sobre la MISMA persona (sin duplicarla).
 */
final class GestionarRoles
{
    public function __construct(
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  sucursal_id, nodo_id, gestor_usuario_id, segmento, clasificacion, estado
     */
    public function altaCliente(Persona $persona, array $datos = [], ?int $usuarioId = null): Cliente
    {
        $this->exigirPersonaActiva($persona);

        return DB::transaction(function () use ($persona, $datos, $usuarioId) {
            if (Cliente::query()->where('persona_id', $persona->id)->lockForUpdate()->exists()) {
                throw new ReglaNegocioPersonas('La persona ya es cliente.', 409);
            }

            $cliente = new Cliente(array_intersect_key($datos, array_flip(['sucursal_id', 'nodo_id', 'gestor_usuario_id', 'segmento', 'clasificacion'])) + [
                'persona_id' => $persona->id,
                'estado' => EstadoCliente::from((string) ($datos['estado'] ?? EstadoCliente::Prospecto->value)),
                'alta_en' => Carbon::now(),
                'creado_por' => $usuarioId,
            ]);
            $cliente->numero_cliente = $this->folios->siguiente('cliente', '', 'C', 8);
            $cliente->save();

            $this->auditoria->registrar('personas.cliente.creado', $cliente, null, ['persona_uuid' => $persona->uuid, 'numero_cliente' => $cliente->numero_cliente]);
            $this->outbox->registrar('personas.cliente_creado', 'cliente', $cliente->id, ['cliente_uuid' => $cliente->uuid, 'persona_uuid' => $persona->uuid]);

            return $cliente;
        });
    }

    public function cambiarEstadoCliente(Cliente $cliente, EstadoCliente $destino, string $motivo): Cliente
    {
        return DB::transaction(function () use ($cliente, $destino, $motivo) {
            /** @var Cliente $fila */
            $fila = Cliente::query()->whereKey($cliente->id)->lockForUpdate()->firstOrFail();
            $origen = $fila->estado;
            if (! $origen->puedeTransitarA($destino)) {
                throw new ReglaNegocioPersonas("Transición de cliente no permitida: {$origen->value} → {$destino->value}.");
            }
            $fila->estado = $destino;
            if ($destino === EstadoCliente::Baja) {
                $fila->setAttribute('baja_en', Carbon::now());
            }
            $fila->save();
            $this->auditoria->registrar('personas.cliente.estado_cambiado', $fila, ['estado' => $origen->value], ['estado' => $destino->value, 'motivo' => $motivo]);

            return $fila;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  numero_empleado, puesto_id, sucursal_id, usuario_id, fecha_alta, origen, people_id
     */
    public function altaColaborador(Persona $persona, array $datos): Colaborador
    {
        $this->exigirPersonaActiva($persona);

        return DB::transaction(function () use ($persona, $datos) {
            if (Colaborador::query()->where('persona_id', $persona->id)->lockForUpdate()->exists()) {
                throw new ReglaNegocioPersonas('La persona ya es colaborador.', 409);
            }

            $colaborador = Colaborador::create(array_intersect_key($datos, array_flip(['numero_empleado', 'puesto_id', 'sucursal_id', 'usuario_id', 'people_id', 'sincronizado_en', 'huella_people'])) + [
                'persona_id' => $persona->id,
                'fecha_alta' => $datos['fecha_alta'] ?? Carbon::today(),
                'estado' => EstadoColaborador::Activo,
                'origen' => $datos['origen'] ?? OrigenColaborador::Manual,
            ]);

            $this->auditoria->registrar('personas.colaborador.creado', $colaborador, null, ['persona_uuid' => $persona->uuid, 'origen' => $colaborador->origen->value]);
            $this->outbox->registrar('personas.colaborador_dado_de_alta', 'colaborador', $colaborador->id, [
                'colaborador_uuid' => $colaborador->uuid, 'persona_uuid' => $persona->uuid, 'usuario_id' => $colaborador->usuario_id,
            ]);

            return $colaborador;
        });
    }

    /**
     * Baja: marca al colaborador y emite personas.colaborador_dado_de_baja para que
     * Seguridad revoque accesos, cajas y dispositivos (consumidor idempotente).
     */
    public function bajaColaborador(Colaborador $colaborador, Carbon $fechaBaja, string $motivo, string $origen = 'manual'): Colaborador
    {
        return DB::transaction(function () use ($colaborador, $fechaBaja, $motivo, $origen) {
            /** @var Colaborador $fila */
            $fila = Colaborador::query()->whereKey($colaborador->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado === EstadoColaborador::Baja) {
                return $fila; // idempotente
            }

            $antes = $fila->estado->value;
            $fila->forceFill(['estado' => EstadoColaborador::Baja, 'fecha_baja' => $fechaBaja->toDateString(), 'motivo_baja' => $motivo])->save();

            $this->auditoria->registrar('personas.colaborador.baja', $fila, ['estado' => $antes], ['estado' => 'baja', 'fecha_baja' => $fechaBaja->toDateString(), 'origen' => $origen]);
            $this->outbox->registrar('personas.colaborador_dado_de_baja', 'colaborador', $fila->id, [
                'colaborador_uuid' => $fila->uuid,
                'persona_uuid' => $fila->persona()->value('uuid'),
                'usuario_id' => $fila->usuario_id,
                'fecha_baja' => $fechaBaja->toDateString(),
                'origen' => $origen,
            ]);

            return $fila;
        });
    }

    public function reactivarColaborador(Colaborador $colaborador, string $origen = 'manual'): Colaborador
    {
        return DB::transaction(function () use ($colaborador, $origen) {
            /** @var Colaborador $fila */
            $fila = Colaborador::query()->whereKey($colaborador->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoColaborador::Baja) {
                return $fila;
            }
            $fila->forceFill(['estado' => EstadoColaborador::Activo, 'fecha_baja' => null, 'motivo_baja' => null])->save();
            $this->auditoria->registrar('personas.colaborador.reactivado', $fila, ['estado' => 'baja'], ['estado' => 'activo', 'origen' => $origen]);
            $this->outbox->registrar('personas.colaborador_reactivado', 'colaborador', $fila->id, ['colaborador_uuid' => $fila->uuid]);

            return $fila;
        });
    }

    private function exigirPersonaActiva(Persona $persona): void
    {
        if ($persona->estaFusionada()) {
            throw new ReglaNegocioPersonas('La persona fue fusionada; use la persona destino.');
        }
    }
}
