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
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sincroniza colaboradores desde People (altas, cambios, bajas, reactivaciones). Docs: docs/clientes.md.
 *
 * Orden de una corrida:
 *  1. Catálogos /sucursales, /puestos, /departamentos con actualizado_desde (server_time de su primera
 *     respuesta) e If-None-Match (304 = sin cambios). Sin la habilidad catalogos:leer se omiten (403).
 *  2. Incremental: /movimientos/bajas y /movimientos/altas desde el último día revisado (−7 días de
 *     margen por bajas capturadas tarde) hasta hoy; cada movimiento que cambia algo se aplica con el
 *     detalle /colaboradores/{id} (la baja guarda forma de salida y causal).
 *  3. /colaboradores?actualizado_desde=<server_time de la PRIMERA página de la corrida anterior> siguiendo
 *     el cursor con los MISMOS filtros (un cambio daría 422). El server_time nuevo solo se guarda si la
 *     paginación terminó completa; ante cualquier error se guarda `ultimo_error` y no se avanza.
 *
 * Reglas de aplicación: alta liga a la persona existente por hash de CURP/RFC (o la crea; nunca duplica);
 * cambio por huella SHA-256 del payload relevante; baja (activo=false) por GestionarRoles::bajaColaborador
 * (outbox personas.colaborador_dado_de_baja → Seguridad revoca accesos/cajas/dispositivos); los
 * colaboradores manuales con el mismo número de empleado se ligan; los que llegan ya dados de baja y no
 * existen se omiten. Empresa, sucursal, departamento, clave NOI y tipo de contratación quedan en
 * colaboradores_people; la sucursal de CoreLana sale del mapeo sucursales_people (configurable, revisado
 * a mano). El CRUD manual de colaboradores sigue siendo independiente. Cada empleado se aplica en su
 * propia transacción: un error no detiene el lote y queda en el resumen.
 */
final class SincronizadorColaboradores
{
    private const DIAS_MARGEN_MOVIMIENTOS = 7;

    private const DIAS_PRIMERA_REVISION = 30;

    public function __construct(
        private readonly ClientePeople $cliente,
        private readonly RegistrarPersona $registrarPersona,
        private readonly GestionarRoles $roles,
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function sincronizar(int $empresaId, bool $completa = false): array
    {
        return $this->contexto->ejecutarEn($empresaId, fn (): array => $this->sincronizarEnContexto($completa));
    }

    /**
     * @return array<string, int|string>
     */
    private function sincronizarEnContexto(bool $completa): array
    {
        $integracion = IntegracionPeople::query()->where('activa', true)->first();
        if ($integracion === null) {
            throw new RuntimeException('La empresa no tiene integración activa con People.');
        }

        $resumen = ['altas' => 0, 'cambios' => 0, 'bajas' => 0, 'reactivaciones' => 0, 'sin_cambios' => 0, 'omitidos' => 0, 'errores' => 0,
            'movimientos_altas' => 0, 'movimientos_bajas' => 0];
        $desde = $completa ? null : $integracion->ultimo_server_time?->toIso8601String();

        try {
            foreach ($this->sincronizarCatalogos($integracion) as $catalogo => $estado) {
                $resumen['catalogo_'.$catalogo] = $estado;
            }

            if (! $completa) {
                $this->sincronizarMovimientos($integracion, $resumen);
            }

            // Filtros FIJOS para toda la paginación (el cursor de People está ligado a ellos).
            $filtros = ClientePeople::filtrosColaboradores($integracion->people_empresa_id, $desde);
            $cursor = null;
            $serverTime = null;
            $primera = true;

            do {
                $pagina = $this->cliente->paginaColaboradores($filtros, $cursor);
                if ($primera) {
                    $serverTime = $pagina->serverTime(); // solo la PRIMERA página marca la siguiente corrida
                    $primera = false;
                }
                foreach ($pagina->data as $empleado) {
                    $clave = $this->aplicarSeguro($empleado);
                    $resumen[$clave] = (int) $resumen[$clave] + 1;
                }
                $cursor = $pagina->siguienteCursor();
            } while ($pagina->hayMas());
        } catch (ErrorPeople $e) {
            $integracion->forceFill(['ultimo_error' => mb_substr($e->getMessage(), 0, 2000), 'ultima_sincronizacion_en' => Carbon::now()])->save();

            throw $e;
        }

        $integracion->forceFill([
            // En UTC: el cast datetime guarda sin desplazamiento y perdería el -06:00 de People (6 h de cambios).
            'ultimo_server_time' => $serverTime !== null ? Carbon::parse($serverTime)->utc() : $integracion->ultimo_server_time,
            'ultima_sincronizacion_en' => Carbon::now(),
            'ultimo_resumen' => $resumen,
            'ultimo_error' => null,
        ])->save();

        // integraciones_people no tiene uuid (no se expone): se audita sin recurso.
        DB::transaction(fn () => $this->auditoria->registrar('personas.people.sincronizado', null, null, $resumen, ['completa' => $completa]));

        return $resumen;
    }

    /**
     * Catálogos espejo con actualizado_desde + ETag. Devuelve por catálogo: registros aplicados,
     * 'sin_cambios' (304) o 'sin_permiso' (el token no tiene catalogos:leer).
     *
     * @return array<string, int|string>
     */
    public function sincronizarCatalogos(IntegracionPeople $integracion): array
    {
        $etags = (array) ($integracion->getAttribute('etags') ?? []);
        $marcas = (array) ($integracion->getAttribute('marcas_catalogos') ?? []);
        $resultado = [];

        foreach (['sucursales', 'puestos', 'departamentos'] as $catalogo) {
            $marca = is_string($marcas[$catalogo] ?? null) ? $marcas[$catalogo] : null;
            $etag = is_string($etags[$catalogo] ?? null) ? $etags[$catalogo] : null;

            try {
                $respuesta = match ($catalogo) {
                    'sucursales' => $this->cliente->sucursales($integracion->people_empresa_id, $marca, $etag),
                    'puestos' => $this->cliente->puestos($marca, $etag),
                    default => $this->cliente->departamentos($marca, $etag),
                };
            } catch (ErrorPeople $e) {
                if ($e->codigo !== 'sin_permiso') {
                    throw $e;
                }
                Log::warning('People: el token no tiene catalogos:leer; catálogo omitido', ['catalogo' => $catalogo]);
                $resultado[$catalogo] = 'sin_permiso';

                continue;
            }

            if ($respuesta->noModificado) {
                $resultado[$catalogo] = 'sin_cambios';

                continue;
            }

            DB::transaction(function () use ($catalogo, $respuesta): void {
                foreach ($respuesta->data as $fila) {
                    match ($catalogo) {
                        'sucursales' => $this->guardarSucursal($fila),
                        'puestos' => $this->puestoPara($fila),
                        default => $this->guardarDepartamento($fila),
                    };
                }
            });

            $resultado[$catalogo] = count($respuesta->data);
            $etags[$catalogo] = $respuesta->etag;
            $marcas[$catalogo] = $respuesta->serverTime() ?? $marca;
        }

        $integracion->forceFill(['etags' => array_filter($etags), 'marcas_catalogos' => array_filter($marcas)])->save();

        return $resultado;
    }

    /**
     * Altas y bajas del rango (incremental). Solo pide el detalle de quien cambia algo en CoreLana.
     *
     * @param  array<string, int|string>  $resumen
     */
    public function sincronizarMovimientos(IntegracionPeople $integracion, array &$resumen, ?CarbonImmutable $hoy = null): void
    {
        $hoy ??= CarbonImmutable::now()->setTimezone((string) (DB::table('empresas')->where('id', $integracion->empresa_id)->value('zona_horaria') ?: 'America/Mexico_City'));
        $ultimo = $integracion->getAttribute('movimientos_hasta');
        $desde = $ultimo !== null
            ? CarbonImmutable::parse((string) $ultimo)->subDays(self::DIAS_MARGEN_MOVIMIENTOS)
            : $hoy->subDays(self::DIAS_PRIMERA_REVISION);
        $desde = $desde->max($hoy->subDays(730));

        foreach (['bajas', 'altas'] as $tipo) {
            $respuesta = $this->cliente->movimientos($tipo, $integracion->people_empresa_id, $desde->toDateString(), $hoy->toDateString());

            foreach ($respuesta->data as $movimiento) {
                $peopleId = (int) ($movimiento['colaborador_id'] ?? 0);
                if ($peopleId <= 0) {
                    continue;
                }
                $resumen['movimientos_'.$tipo] = (int) $resumen['movimientos_'.$tipo] + 1;
                $local = Colaborador::query()->where('people_id', $peopleId)->first();

                if ($tipo === 'bajas' && $local !== null) {
                    $this->guardarSalida($local, $movimiento);
                }

                $requiere = $tipo === 'bajas'
                    ? $local !== null && $local->estado !== EstadoColaborador::Baja
                    : $local === null;

                if (! $requiere) {
                    continue;
                }

                try {
                    $clave = $this->aplicar($this->cliente->obtenerColaborador($peopleId), $tipo === 'bajas' ? $movimiento : null);
                    $resumen[$clave] = (int) $resumen[$clave] + 1;
                } catch (Throwable $e) {
                    Log::warning('People: no se pudo aplicar movimiento', ['people_id' => $peopleId, 'tipo' => $tipo, 'error' => $e->getMessage()]);
                    $resumen['errores'] = (int) $resumen['errores'] + 1;
                }
            }
        }

        $integracion->forceFill(['movimientos_hasta' => $hoy->toDateString()])->save();
    }

    /**
     * Sincroniza un solo colaborador (webhook).
     */
    public function sincronizarColaborador(int $peopleId): string
    {
        return $this->aplicar($this->cliente->obtenerColaborador($peopleId));
    }

    /**
     * Mapeo sucursal de People → sucursal de CoreLana (null = quitar). Se aplica de inmediato a los
     * colaboradores de origen People de esa sucursal.
     */
    public function mapearSucursal(int $peoplesucursalId, ?int $sucursalId, int $usuarioId): int
    {
        return DB::transaction(function () use ($peoplesucursalId, $sucursalId, $usuarioId): int {
            $empresaId = $this->contexto->idRequerido();
            $fila = DB::table('sucursales_people')->where('empresa_id', $empresaId)->where('people_id', $peoplesucursalId)->lockForUpdate()->first();
            if ($fila === null) {
                throw new RuntimeException('La sucursal de People no existe en el catálogo sincronizado.');
            }

            DB::table('sucursales_people')->where('id', $fila->id)->update([
                'sucursal_id' => $sucursalId, 'mapeada_por' => $usuarioId, 'mapeada_en' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);

            $actualizados = 0;
            if ($sucursalId !== null) {
                $actualizados = DB::table('colaboradores')
                    ->where('empresa_id', $empresaId)->where('origen', OrigenColaborador::People->value)
                    ->whereIn('id', DB::table('colaboradores_people')->where('empresa_id', $empresaId)->where('people_sucursal_id', $peoplesucursalId)->select('colaborador_id'))
                    ->where(fn ($q) => $q->whereNull('sucursal_id')->orWhere('sucursal_id', '<>', $sucursalId))
                    ->update(['sucursal_id' => $sucursalId, 'updated_at' => Carbon::now()]);
            }

            $this->auditoria->registrar('personas.people.sucursal_mapeada', null, ['sucursal_id' => $fila->sucursal_id], ['sucursal_id' => $sucursalId], [
                'people_sucursal_id' => $peoplesucursalId, 'colaboradores_actualizados' => $actualizados,
            ]);

            return $actualizados;
        });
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
     * @param  array<string, mixed>|null  $salida  movimiento de /movimientos/bajas (forma de salida, causal)
     * @return string Clave del resumen: altas|cambios|bajas|reactivaciones|sin_cambios|omitidos
     */
    public function aplicar(array $e, ?array $salida = null): string
    {
        $peopleId = (int) ($e['id'] ?? 0);
        if ($peopleId <= 0) {
            throw new RuntimeException('Colaborador de People sin id.');
        }
        $activo = (bool) ($e['activo'] ?? false);
        $huella = self::huella($e);

        return DB::transaction(function () use ($e, $peopleId, $activo, $huella, $salida) {
            $colaborador = Colaborador::query()->where('people_id', $peopleId)->lockForUpdate()->first()
                ?? Colaborador::query()->whereNull('people_id')->where('numero_empleado', (string) $e['numero_empleado'])->lockForUpdate()->first();
            $sucursalId = $this->sucursalMapeada($e);

            if ($colaborador === null) {
                if (! $activo) {
                    return 'omitidos';
                }
                $persona = $this->personaPara($e);
                $colaborador = $this->roles->altaColaborador($persona, array_filter([
                    'numero_empleado' => (string) $e['numero_empleado'],
                    'puesto_id' => $this->puestoPara($e['puesto'] ?? null)?->id,
                    'sucursal_id' => $sucursalId,
                    'fecha_alta' => $e['fecha_ingreso'] ?? Carbon::today()->toDateString(),
                    'origen' => OrigenColaborador::People,
                    'people_id' => $peopleId,
                    'huella_people' => $huella,
                    'sincronizado_en' => Carbon::now(),
                ], fn ($v) => $v !== null));
                $this->guardarDatosLaborales($colaborador, $e);

                return 'altas';
            }

            if ($colaborador->huella_people === $huella && $colaborador->people_id === $peopleId) {
                return 'sin_cambios';
            }

            $resultado = 'cambios';
            $colaborador->forceFill(array_filter([
                'people_id' => $peopleId,
                'origen' => OrigenColaborador::People,
                'numero_empleado' => (string) $e['numero_empleado'],
                'puesto_id' => $this->puestoPara($e['puesto'] ?? null)->id ?? $colaborador->puesto_id,
                'sucursal_id' => $sucursalId ?? $colaborador->sucursal_id,
                'huella_people' => $huella,
                'sincronizado_en' => Carbon::now(),
            ], fn ($v) => $v !== null))->save();
            $this->actualizarNombre($colaborador->persona, $e);
            $this->guardarDatosLaborales($colaborador, $e);

            if (! $activo && $colaborador->estado !== EstadoColaborador::Baja) {
                $etiqueta = $salida['forma_salida']['etiqueta'] ?? $e['estatus']['etiqueta'] ?? 'inactivo';
                $this->roles->bajaColaborador($colaborador, Carbon::parse((string) ($e['fecha_baja'] ?? $salida['fecha_baja'] ?? Carbon::today()->toDateString())), 'Baja en People: '.$etiqueta, 'people');
                if ($salida !== null) {
                    $this->guardarSalida($colaborador, $salida);
                }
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
    private function sucursalMapeada(array $e): ?int
    {
        $peopleSucursal = $e['sucursal']['id'] ?? null;
        if (! is_numeric($peopleSucursal)) {
            return null;
        }

        $id = DB::table('sucursales_people')->where('empresa_id', $this->contexto->idRequerido())->where('people_id', (int) $peopleSucursal)->value('sucursal_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function guardarDatosLaborales(Colaborador $colaborador, array $e): void
    {
        $empresaId = $this->contexto->idRequerido();
        $ahora = Carbon::now();
        $texto = fn (mixed $v, int $max): ?string => is_scalar($v) && (string) $v !== '' ? mb_substr((string) $v, 0, $max) : null;
        $entero = fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;

        if (is_numeric($e['sucursal']['id'] ?? null)) {
            $this->guardarSucursal($e['sucursal'] + ['empresa' => $e['empresa'] ?? null], soloSiNueva: true);
        }

        DB::table('colaboradores_people')->upsert([[
            'empresa_id' => $empresaId,
            'colaborador_id' => $colaborador->id,
            'people_id' => (int) $e['id'],
            'clave_noi' => $texto($e['clave_noi'] ?? null, 40),
            'tipo_contratacion' => $texto($e['tipo_contratacion']['valor'] ?? null, 40),
            'tipo_contratacion_etiqueta' => $texto($e['tipo_contratacion']['etiqueta'] ?? null, 120),
            'people_empresa_id' => $entero($e['empresa']['id'] ?? null),
            'people_empresa_nombre' => $texto($e['empresa']['nombre'] ?? null, 200),
            'people_sucursal_id' => $entero($e['sucursal']['id'] ?? null),
            'people_departamento_id' => $entero($e['departamento']['id'] ?? null),
            'departamento_nombre' => $texto($e['departamento']['nombre'] ?? null, 200),
            'actualizado_en_people' => is_string($e['actualizado_en'] ?? null) ? Carbon::parse($e['actualizado_en'])->utc() : null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]], ['empresa_id', 'colaborador_id'], [
            'people_id', 'clave_noi', 'tipo_contratacion', 'tipo_contratacion_etiqueta', 'people_empresa_id', 'people_empresa_nombre',
            'people_sucursal_id', 'people_departamento_id', 'departamento_nombre', 'actualizado_en_people', 'updated_at',
        ]);
    }

    /**
     * @param  array<string, mixed>  $movimiento
     */
    private function guardarSalida(Colaborador $colaborador, array $movimiento): void
    {
        DB::table('colaboradores_people')->where('empresa_id', $this->contexto->idRequerido())->where('colaborador_id', $colaborador->id)->update([
            'forma_salida' => is_string($movimiento['forma_salida']['valor'] ?? null) ? mb_substr($movimiento['forma_salida']['valor'], 0, 10) : null,
            'clasificacion_salida' => is_string($movimiento['clasificacion']['valor'] ?? null) ? mb_substr($movimiento['clasificacion']['valor'], 0, 30) : null,
            'causal' => is_scalar($movimiento['causal']['etiqueta'] ?? $movimiento['causal'] ?? null) ? mb_substr((string) ($movimiento['causal']['etiqueta'] ?? $movimiento['causal']), 0, 200) : null,
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Sucursal del catálogo de People (nunca toca el mapeo a CoreLana).
     *
     * @param  array<string, mixed>  $s
     */
    private function guardarSucursal(array $s, bool $soloSiNueva = false): void
    {
        if (! is_numeric($s['id'] ?? null)) {
            return;
        }

        $empresaId = $this->contexto->idRequerido();
        $ahora = Carbon::now();
        $llave = ['empresa_id' => $empresaId, 'people_id' => (int) $s['id']];

        if ($soloSiNueva && DB::table('sucursales_people')->where($llave)->exists()) {
            return;
        }

        $nombre = (string) ($s['nombre'] ?? 'Sucursal '.$s['id']);
        DB::table('sucursales_people')->upsert([$llave + [
            'people_empresa_id' => is_numeric($s['empresa']['id'] ?? null) ? (int) $s['empresa']['id'] : null,
            'clave' => is_string($s['clave'] ?? null) ? mb_substr($s['clave'], 0, 40) : null,
            'nombre' => mb_substr($nombre, 0, 200),
            'nombre_normalizado' => is_string($s['nombre_normalizado'] ?? null) ? mb_substr($s['nombre_normalizado'], 0, 200) : null,
            'activa' => (bool) ($s['activo'] ?? true),
            'eliminada' => (bool) ($s['eliminado'] ?? false),
            'actualizado_en_people' => is_string($s['actualizado_en'] ?? null) ? Carbon::parse($s['actualizado_en'])->utc() : null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]], ['empresa_id', 'people_id'], ['people_empresa_id', 'clave', 'nombre', 'nombre_normalizado', 'activa', 'eliminada', 'actualizado_en_people', 'updated_at']);
    }

    /**
     * @param  array<string, mixed>  $d
     */
    private function guardarDepartamento(array $d): void
    {
        if (! is_numeric($d['id'] ?? null)) {
            return;
        }

        $ahora = Carbon::now();
        DB::table('departamentos_people')->upsert([[
            'empresa_id' => $this->contexto->idRequerido(),
            'people_id' => (int) $d['id'],
            'nombre' => mb_substr((string) ($d['nombre'] ?? 'Departamento '.$d['id']), 0, 200),
            'activo' => (bool) ($d['activo'] ?? true),
            'eliminado' => (bool) ($d['eliminado'] ?? false),
            'actualizado_en_people' => is_string($d['actualizado_en'] ?? null) ? Carbon::parse($d['actualizado_en'])->utc() : null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]], ['empresa_id', 'people_id'], ['nombre', 'activo', 'eliminado', 'actualizado_en_people', 'updated_at']);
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
            $cambios = array_filter([
                'nombre' => isset($puesto['nombre']) && $puesto['nombre'] !== $existente->nombre ? (string) $puesto['nombre'] : null,
                'activo' => array_key_exists('activo', $puesto) && (bool) $puesto['activo'] !== (bool) $existente->getAttribute('activo') ? (bool) $puesto['activo'] : null,
            ], fn ($v) => $v !== null);
            if ($cambios !== []) {
                $existente->forceFill($cambios)->save();
            }

            return $existente;
        }

        return Puesto::create([
            'clave' => 'PPL-'.(int) $puesto['id'],
            'nombre' => (string) ($puesto['nombre'] ?? 'Puesto '.$puesto['id']),
            'people_id' => (int) $puesto['id'],
            'activo' => (bool) ($puesto['activo'] ?? true),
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
            $e['clave_noi'] ?? null, $e['tipo_contratacion']['valor'] ?? null, $e['empresa']['id'] ?? null,
            $e['departamento']['id'] ?? null, $e['departamento']['nombre'] ?? null,
        ];

        return hash('sha256', json_encode($relevante, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
