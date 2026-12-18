<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Procesadores;

use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Modelos\MapeoMigracion;
use App\Dominios\Migracion\Servicios\Normalizador;
use App\Dominios\Migracion\Servicios\PersonasMigracion;
use App\Dominios\Migracion\Servicios\ResolutorMapeos;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Seguridad\Acciones\AsignarUsuarioOrganizacion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Empleados de Lendus → colaboradores (Personas) con numero_empleado = CODIGO; opcionalmente usuario
 * interno (si el lote pide crear usuarios y la fila trae correo) con ámbito de su sucursal y sin rol
 * (los roles se asignan después). El código queda mapeado a su usuario (mapeo «usuario») para
 * resolver promotores y gestores de la cartera. Los de estatus BAJA se dan de alta y de baja (KPIs
 * históricos).
 */
final class ProcesadorEmpleados extends BaseProcesador
{
    public function __construct(
        private readonly PersonasMigracion $personas,
        private readonly GestionarRoles $roles,
        private readonly AsignarUsuarioOrganizacion $asignar,
    ) {}

    public function tipoPrincipal(): string
    {
        return 'empleado';
    }

    public function validar(LoteMigracion $lote, ResolutorMapeos $mapeos): void
    {
        $duplicados = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'empleado')->whereNotNull('clave')
            ->groupBy('clave')->havingRaw('count(*) > 1')->pluck('clave')->all();
        foreach ($this->filas($lote, 'empleado') as $fila) {
            $d = $fila->datos;
            $err = [];
            $adv = [];
            $n = ['codigo' => $fila->clave];
            if ($fila->clave === null) {
                self::nota($err, 'codigo', 'requerido', 'Falta el código del empleado.');
            } elseif (in_array($fila->clave, $duplicados, true)) {
                self::nota($err, 'codigo', 'codigo_duplicado', 'El código aparece más de una vez en el archivo.');
            }
            [$nombres, $paterno, $materno, $dividido] = self::nombre($d);
            if ($nombres === null || $paterno === null) {
                self::nota($err, 'nombre', 'requerido', 'Falta el nombre (NOMBRE o Nombre(s) + Apellido paterno).');
            } elseif ($dividido) {
                self::nota($adv, 'nombre', 'nombre_dividido', 'El nombre completo se dividió automáticamente en nombre(s) y apellidos.');
            }
            $estatus = Normalizador::codigo($d['estatus'] ?? null);
            $n['estatus'] = match ($estatus) {
                'ACTIVO', 'ACTIVA', 'A' => 'activo',
                'BAJA', 'INACTIVO', 'B' => 'baja',
                default => null,
            };
            if ($n['estatus'] === null) {
                self::nota($err, 'estatus', 'formato', 'Estatus desconocido (ACTIVO o BAJA).');
            }
            $n['fecha_inicio'] = Normalizador::fecha($d['fecha_inicio'] ?? null);
            if ($n['fecha_inicio'] === null) {
                self::nota($err, 'fecha_inicio', 'formato', 'Fecha de inicio inválida.');
            }
            $n['fecha_baja'] = Normalizador::fecha($d['fecha_baja'] ?? null);
            $n['sucursal_id'] = $mapeos->id(TipoMapeo::Sucursal, $d['oficina'] ?? null);
            if (($d['oficina'] ?? null) !== null && $n['sucursal_id'] === null) {
                self::nota($adv, 'oficina', 'sucursal_sin_mapeo', 'La oficina no tiene sucursal mapeada; el colaborador queda sin sucursal.');
            }
            $n['puesto_id'] = $mapeos->id(TipoMapeo::Puesto, $d['puesto'] ?? null);
            if (($d['puesto'] ?? null) !== null && $n['puesto_id'] === null) {
                self::nota($adv, 'puesto', 'puesto_sin_mapeo', 'El puesto no tiene equivalente en CoreLana.');
            }
            $n['promotor'] = Normalizador::siNo($d['promotor'] ?? null);
            $n['crear_usuario'] = $lote->crear_usuarios && ($d['correo'] ?? null) !== null && $n['estatus'] === 'activo';
            if ($n['crear_usuario'] && filter_var($d['correo'], FILTER_VALIDATE_EMAIL) === false) {
                self::nota($err, 'correo', 'formato', 'Correo inválido.');
            } elseif ($n['crear_usuario'] && User::query()->where('email', mb_strtolower((string) $d['correo']))->exists()) {
                self::nota($adv, 'correo', 'usuario_existente', 'Ya existe un usuario con ese correo: se liga al colaborador.');
            }
            if ($fila->clave !== null && Colaborador::query()->where('numero_empleado', $fila->clave)->exists()) {
                self::nota($adv, 'codigo', 'colaborador_existente', 'Ya existe un colaborador con ese número de empleado: se reutiliza.');
            }
            $this->guardar($fila, $n, $err, $adv, $this->personas->clave($d['curp'] ?? null, $d['rfc'] ?? null));
        }
    }

    public function aplicarFila(LoteMigracion $lote, FilaMigracion $fila, User $usuario, ResolutorMapeos $mapeos): void
    {
        $n = $fila->normalizado;
        $d = $fila->datos;
        /** @var Colaborador|null $colaborador */
        $colaborador = Colaborador::query()->where('numero_empleado', $fila->clave)->first();
        if ($colaborador === null) {
            [$nombres, $paterno, $materno] = self::nombre($d);
            [$personaId] = $this->personas->obtenerOCrear([
                'nombres' => $nombres, 'apellido_paterno' => $paterno, 'apellido_materno' => $materno,
                'curp' => $d['curp'] ?? null, 'rfc' => $d['rfc'] ?? null,
            ], null, $usuario->id);
            /** @var Persona $persona */
            $persona = Persona::query()->findOrFail($personaId);
            $colaborador = Colaborador::query()->where('persona_id', $personaId)->first()
                ?? $this->roles->altaColaborador($persona, array_filter([
                    'numero_empleado' => (string) $fila->clave,
                    'puesto_id' => $n['puesto_id'] ?? null,
                    'sucursal_id' => $n['sucursal_id'] ?? null,
                    'fecha_alta' => $n['fecha_inicio'],
                ], fn ($v) => $v !== null));
        }
        if (($n['crear_usuario'] ?? false) && $colaborador->usuario_id === null) {
            $usuarioId = $this->usuario($colaborador, (string) $d['correo'], $n['sucursal_id'] ?? null);
            $colaborador->forceFill(['usuario_id' => $usuarioId])->save();
        }
        if ($colaborador->usuario_id !== null) {
            MapeoMigracion::query()->firstOrCreate(
                ['tipo' => TipoMapeo::Usuario->value, 'valor_origen' => (string) Normalizador::codigo($fila->clave)],
                ['destino_id' => $colaborador->usuario_id, 'automatico' => true, 'creado_por' => $usuario->id],
            );
        }
        if (($n['estatus'] ?? null) === 'baja' && $colaborador->estado !== EstadoColaborador::Baja) {
            $colaborador = $this->roles->bajaColaborador($colaborador, Carbon::parse((string) ($n['fecha_baja'] ?? $n['fecha_inicio'])), 'Baja en el sistema anterior (migración)', 'migracion');
        }
        $this->marcarAplicada($fila, 'colaborador', $colaborador->id, $colaborador->uuid);
    }

    private function usuario(Colaborador $colaborador, string $correo, mixed $sucursalId): int
    {
        $correo = mb_strtolower(trim($correo));
        /** @var User|null $u */
        $u = User::query()->where('email', $correo)->first();
        if ($u === null) {
            $persona = Persona::query()->findOrFail($colaborador->persona_id);
            $u = new User(['name' => mb_substr($persona->nombre_completo, 0, 255), 'email' => $correo, 'password' => Hash::make(Str::random(40))]);
            $u->forceFill(['tipo_usuario' => 'interno', 'persona_id' => $persona->id])->save();
        }
        $sucursal = $sucursalId !== null ? Sucursal::query()->find((int) $sucursalId) : null;
        if (! DB::table('asignaciones_organizacionales')->where('usuario_id', $u->id)->where('empresa_id', $colaborador->empresa_id)->where('activa', true)->exists()) {
            $this->asignar->ejecutar($u, $sucursal);
        }

        return $u->id;
    }

    /**
     * @param  array<string, string|null>  $d
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: bool}
     */
    private static function nombre(array $d): array
    {
        if (($d['nombres'] ?? null) !== null) {
            return [$d['nombres'], $d['apellido_paterno'] ?? null, $d['apellido_materno'] ?? null, false];
        }
        $partes = preg_split('/\s+/', trim((string) ($d['nombre'] ?? ''))) ?: [];
        $partes = array_values(array_filter($partes, fn ($p) => $p !== ''));
        if (count($partes) < 2) {
            return [null, null, null, false];
        }
        if (count($partes) === 2) {
            return [$partes[0], $partes[1], null, true];
        }
        $materno = array_pop($partes);
        $paterno = array_pop($partes);

        return [implode(' ', $partes), $paterno, $materno, true];
    }

    public function bloqueosReversion(LoteMigracion $lote): array
    {
        $motivos = [];
        foreach (Colaborador::query()->whereIn('id', $this->entidades($lote, 'colaborador'))->whereNotNull('usuario_id')->get() as $c) {
            $usado = DB::table('asignaciones_cartera')->where('usuario_id', $c->usuario_id)->exists()
                || DB::table('movimientos_credito')->where('operado_por', $c->usuario_id)->exists();
            if ($usado) {
                $motivos[] = "{$c->numero_empleado}: el usuario ya tiene cartera u operaciones";
            }
        }

        return $motivos;
    }

    public function revertir(LoteMigracion $lote, User $usuario, string $motivo): void
    {
        foreach (Colaborador::query()->whereIn('id', $this->entidades($lote, 'colaborador'))->get() as $c) {
            if ($c->estado !== EstadoColaborador::Baja) {
                $this->roles->bajaColaborador($c, Carbon::now(), mb_substr('Reversión de migración: '.$motivo, 0, 300), 'migracion');
            }
            MapeoMigracion::query()->where('tipo', TipoMapeo::Usuario->value)->where('automatico', true)
                ->where('valor_origen', (string) Normalizador::codigo($c->numero_empleado))->delete();
        }
    }
}
