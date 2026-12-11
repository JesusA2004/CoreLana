<?php

namespace App\Dominios\Personas\Integraciones\People;

use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Enums\OrigenColaborador;
use App\Dominios\Personas\Excepciones\PersonaDuplicada;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\IntegracionPeople;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Modelos\Puesto;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sincroniza colaboradores desde People (altas, cambios, bajas, reactivaciones).
 *
 *  - Alta: liga a la persona existente por hash de CURP/RFC (p. ej. un cliente que
 *    entra a trabajar) o la crea; nunca duplica la persona.
 *  - Cambio: detectado por huella SHA-256 del payload relevante.
 *  - Baja (activo=false con fecha_baja): GestionarRoles::bajaColaborador, que emite
 *    personas.colaborador_dado_de_baja por outbox (Seguridad revoca accesos/cajas/dispositivos).
 *  - Los colaboradores manuales con el mismo número de empleado se ligan a People.
 *  - Empleados que ya llegan dados de baja y no existen en CoreLana se omiten.
 * Incremental por meta.server_time (actualizado_desde). Cada empleado se aplica en su
 * propia transacción: un error no detiene el lote y queda en el resumen.
 */
final class SincronizadorColaboradores
{
    public function __construct(
        private readonly ClientePeople $cliente,
        private readonly RegistrarPersona $registrarPersona,
        private readonly GestionarRoles $roles,
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @return array<string, int>
     */
    public function sincronizar(int $empresaId, bool $completa = false): array
    {
        return $this->contexto->ejecutarEn($empresaId, function () use ($completa) {
            $integracion = IntegracionPeople::query()->where('activa', true)->first();
            if ($integracion === null) {
                throw new RuntimeException('La empresa no tiene integración activa con People.');
            }

            $resumen = ['altas' => 0, 'cambios' => 0, 'bajas' => 0, 'reactivaciones' => 0, 'sin_cambios' => 0, 'omitidos' => 0, 'errores' => 0];
            $desde = $completa ? null : $integracion->ultimo_server_time?->toIso8601String();
            $cursor = null;
            $serverTime = null;

            do {
                $pagina = $this->cliente->listarColaboradores($integracion->people_empresa_id, $desde, $cursor);
                $serverTime ??= $pagina['server_time'];
                foreach ($pagina['data'] as $empleado) {
                    $resumen[$this->aplicarSeguro($empleado)]++;
                }
                $cursor = $pagina['siguiente_cursor'];
            } while ($pagina['hay_mas'] && $cursor !== null);

            $integracion->forceFill([
                'ultimo_server_time' => $serverTime !== null ? Carbon::parse($serverTime) : $integracion->ultimo_server_time,
                'ultima_sincronizacion_en' => Carbon::now(),
                'ultimo_resumen' => $resumen,
                'ultimo_error' => null,
            ])->save();

            // integraciones_people no tiene uuid (no se expone): se audita sin recurso.
            DB::transaction(fn () => $this->auditoria->registrar('personas.people.sincronizado', null, null, $resumen, ['completa' => $completa]));

            return $resumen;
        });
    }

    /**
     * Sincroniza un solo colaborador (webhook).
     */
    public function sincronizarColaborador(int $peopleId): string
    {
        return $this->aplicar($this->cliente->obtenerColaborador($peopleId));
    }

    /**
     * @param  array<string, mixed>  $empleado
     */
    private function aplicarSeguro(array $empleado): string
    {
        try {
            return $this->aplicar($empleado);
        } catch (Throwable $e) {
            Log::warning('People: no se pudo aplicar colaborador', ['people_id' => $empleado['id'] ?? null, 'error' => $e->getMessage()]);

            return 'errores';
        }
    }

    /**
     * @param  array<string, mixed>  $e
     * @return string Clave del resumen: altas|cambios|bajas|reactivaciones|sin_cambios|omitidos
     */
    public function aplicar(array $e): string
    {
        $peopleId = (int) ($e['id'] ?? 0);
        if ($peopleId <= 0) {
            throw new RuntimeException('Colaborador de People sin id.');
        }
        $activo = (bool) ($e['activo'] ?? false);
        $huella = self::huella($e);

        return DB::transaction(function () use ($e, $peopleId, $activo, $huella) {
            $colaborador = Colaborador::query()->where('people_id', $peopleId)->lockForUpdate()->first()
                ?? Colaborador::query()->whereNull('people_id')->where('numero_empleado', (string) $e['numero_empleado'])->lockForUpdate()->first();

            if ($colaborador === null) {
                if (! $activo) {
                    return 'omitidos';
                }
                $persona = $this->personaPara($e);
                $this->roles->altaColaborador($persona, [
                    'numero_empleado' => (string) $e['numero_empleado'],
                    'puesto_id' => $this->puestoPara($e['puesto'] ?? null)?->id,
                    'fecha_alta' => $e['fecha_ingreso'] ?? Carbon::today()->toDateString(),
                    'origen' => OrigenColaborador::People,
                    'people_id' => $peopleId,
                    'huella_people' => $huella,
                    'sincronizado_en' => Carbon::now(),
                ]);

                return 'altas';
            }

            if ($colaborador->huella_people === $huella && $colaborador->people_id === $peopleId) {
                return 'sin_cambios';
            }

            $resultado = 'cambios';
            $colaborador->forceFill([
                'people_id' => $peopleId,
                'origen' => OrigenColaborador::People,
                'numero_empleado' => (string) $e['numero_empleado'],
                'puesto_id' => $this->puestoPara($e['puesto'] ?? null)->id ?? $colaborador->puesto_id,
                'huella_people' => $huella,
                'sincronizado_en' => Carbon::now(),
            ])->save();
            $this->actualizarNombre($colaborador->persona, $e);

            if (! $activo && $colaborador->estado !== EstadoColaborador::Baja) {
                $this->roles->bajaColaborador($colaborador, Carbon::parse((string) ($e['fecha_baja'] ?? Carbon::today()->toDateString())), 'Baja en People: '.($e['estatus']['etiqueta'] ?? 'inactivo'), 'people');
                $resultado = 'bajas';
            } elseif ($activo && $colaborador->estado === EstadoColaborador::Baja) {
                $this->roles->reactivarColaborador($colaborador, 'people');
                $resultado = 'reactivaciones';
            } else {
                $this->auditoria->registrar('personas.colaborador.actualizado_people', $colaborador, null, ['people_id' => $peopleId]);
            }

            return $resultado;
        });
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function personaPara(array $e): Persona
    {
        $empresaId = $this->contexto->idRequerido();
        $curp = $e['identificacion']['curp'] ?? null;
        $rfc = $e['identificacion']['rfc'] ?? null;

        foreach (['curp' => $curp, 'rfc' => $rfc] as $campo => $valor) {
            if (is_string($valor) && $valor !== '') {
                $personaId = PersonaFisica::query()->where($campo.'_hash', $this->hasher->hash($campo, $valor, $empresaId))->value('persona_id');
                if ($personaId !== null) {
                    return Persona::query()->whereKey($personaId)->firstOrFail();
                }
            }
        }

        [$primer, $segundo] = self::separarApellidos((string) ($e['apellidos'] ?? ''));
        try {
            return $this->registrarPersona->ejecutar(array_filter([
                'tipo' => 'fisica',
                'nombres' => (string) ($e['nombres'] ?? ''),
                'primer_apellido' => $primer,
                'segundo_apellido' => $segundo,
                'curp' => $curp,
                'rfc' => $rfc,
            ], fn ($v) => $v !== null && $v !== ''));
        } catch (PersonaDuplicada $d) {
            return Persona::query()->where('uuid', $d->personaExistenteUuid)->firstOrFail();
        }
    }

    /**
     * @param  array<string, mixed>|null  $puesto
     */
    private function puestoPara(?array $puesto): ?Puesto
    {
        if ($puesto === null || ! isset($puesto['id'])) {
            return null;
        }

        $existente = Puesto::query()->where('people_id', (int) $puesto['id'])->first();
        if ($existente !== null) {
            if ($existente->nombre !== ($puesto['nombre'] ?? $existente->nombre)) {
                $existente->forceFill(['nombre' => (string) $puesto['nombre']])->save();
            }

            return $existente;
        }

        return Puesto::create([
            'clave' => 'PPL-'.(int) $puesto['id'],
            'nombre' => (string) ($puesto['nombre'] ?? 'Puesto '.$puesto['id']),
            'people_id' => (int) $puesto['id'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function actualizarNombre(Persona $persona, array $e): void
    {
        $fisica = $persona->fisica;
        if ($fisica === null || ! isset($e['nombres'], $e['apellidos'])) {
            return;
        }
        [$primer, $segundo] = self::separarApellidos((string) $e['apellidos']);
        $fisica->fill(['nombres' => (string) $e['nombres'], 'primer_apellido' => $primer, 'segundo_apellido' => $segundo]);
        if ($fisica->isDirty()) {
            $fisica->save();
            $nombre = $fisica->nombreCompleto();
            $persona->forceFill(['nombre_completo' => $nombre, 'nombre_completo_busqueda' => HasherPii::nombreBusqueda($nombre)])->save();
        }
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private static function separarApellidos(string $apellidos): array
    {
        $partes = preg_split('/\s+/', trim($apellidos), 2) ?: [];

        return [$partes[0] ?? '', $partes[1] ?? null];
    }

    /**
     * @param  array<string, mixed>  $e
     */
    public static function huella(array $e): string
    {
        $relevante = [
            $e['numero_empleado'] ?? null, $e['nombres'] ?? null, $e['apellidos'] ?? null,
            $e['activo'] ?? null, $e['fecha_baja'] ?? null, $e['estatus']['valor'] ?? null,
            $e['puesto']['id'] ?? null, $e['puesto']['nombre'] ?? null, $e['sucursal']['id'] ?? null,
        ];

        return hash('sha256', json_encode($relevante, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
