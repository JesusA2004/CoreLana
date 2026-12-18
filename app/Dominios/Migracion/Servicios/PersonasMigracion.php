<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Modelos\MapeoMigracion;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Excepciones\PersonaDuplicada;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * Dedupe de personas del sistema de origen (modelo party: una persona por empresa):
 *  1) hash de CURP; 2) hash de RFC (HasherPii, el mismo índice único de Personas);
 *  3) código de cliente de Lendus ya migrado (mapeo automático «cliente»).
 * Si no existe, se registra con RegistrarPersona (que vuelve a verificar el duplicado).
 */
final class PersonasMigracion
{
    public function __construct(
        private readonly HasherPii $hasher,
        private readonly RegistrarPersona $registrar,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /** Clave de dedupe (hash) a partir de CURP o RFC; null si no trae ninguno. */
    public function clave(?string $curp, ?string $rfc): ?string
    {
        $empresa = $this->contexto->idRequerido();
        if ($curp !== null && HasherPii::normalizar($curp) !== '') {
            return $this->hasher->hash('curp', $curp, $empresa);
        }
        if ($rfc !== null && HasherPii::normalizar($rfc) !== '') {
            return $this->hasher->hash('rfc', $rfc, $empresa);
        }

        return null;
    }

    public function buscar(?string $curp, ?string $rfc, ?string $codigoCliente): ?int
    {
        $empresa = $this->contexto->idRequerido();
        foreach (['curp' => $curp, 'rfc' => $rfc] as $campo => $valor) {
            if ($valor === null || HasherPii::normalizar($valor) === '') {
                continue;
            }
            $id = PersonaFisica::query()->where($campo.'_hash', $this->hasher->hash($campo, $valor, $empresa))->value('persona_id');
            if ($id !== null) {
                return (int) $id;
            }
        }
        $codigo = Normalizador::codigo($codigoCliente);
        if ($codigo !== null) {
            $id = MapeoMigracion::query()->where('tipo', TipoMapeo::Cliente->value)->where('valor_origen', $codigo)->value('destino_id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|null>  $datos  nombres, apellido_paterno, apellido_materno, curp, rfc, fecha_nacimiento, sexo
     * @return array{0: int, 1: bool} [persona_id, creada]
     */
    public function obtenerOCrear(array $datos, ?string $codigoCliente, ?int $usuarioId): array
    {
        $existente = $this->buscar($datos['curp'] ?? null, $datos['rfc'] ?? null, $codigoCliente);
        if ($existente !== null) {
            $this->recordarCliente($codigoCliente, $existente, $usuarioId);

            return [$existente, false];
        }
        $sexo = Normalizador::codigo($datos['sexo'] ?? null);
        $sexo = match ($sexo) {
            'H', 'HOMBRE', 'MASCULINO' => 'H',
            'M', 'MUJER', 'FEMENINO', 'F' => 'M',
            default => null,
        };
        $registro = array_filter([
            'tipo' => 'fisica',
            'nombres' => $datos['nombres'] ?? null,
            'primer_apellido' => $datos['apellido_paterno'] ?? null,
            'segundo_apellido' => $datos['apellido_materno'] ?? null,
            'fecha_nacimiento' => Normalizador::fecha($datos['fecha_nacimiento'] ?? null),
            'sexo' => $sexo,
            'curp' => isset($datos['curp']) ? HasherPii::normalizar($datos['curp']) : null,
            'rfc' => isset($datos['rfc']) ? HasherPii::normalizar($datos['rfc']) : null,
        ], fn ($v) => $v !== null && $v !== '');
        try {
            $persona = $this->registrar->ejecutar($registro, $usuarioId);
        } catch (PersonaDuplicada $e) {
            $persona = Persona::query()->where('uuid', $e->personaExistenteUuid)->firstOrFail();
            $this->recordarCliente($codigoCliente, $persona->id, $usuarioId);

            return [$persona->id, false];
        }
        $this->recordarCliente($codigoCliente, $persona->id, $usuarioId);

        return [$persona->id, true];
    }

    private function recordarCliente(?string $codigoCliente, int $personaId, ?int $usuarioId): void
    {
        $codigo = Normalizador::codigo($codigoCliente);
        if ($codigo === null) {
            return;
        }
        MapeoMigracion::query()->firstOrCreate(
            ['tipo' => TipoMapeo::Cliente->value, 'valor_origen' => $codigo],
            ['destino_id' => $personaId, 'automatico' => true, 'creado_por' => $usuarioId],
        );
    }
}
