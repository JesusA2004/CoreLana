<?php

namespace App\Dominios\Personas\Acciones;

use App\Dominios\Personas\Enums\EstadoPersona;
use App\Dominios\Personas\Enums\TipoPersona;
use App\Dominios\Personas\Excepciones\PersonaDuplicada;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Modelos\PersonaMoral;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Alta de persona (física o moral) con dedupe por hash de CURP/RFC dentro de la empresa.
 * El índice único parcial (empresa_id, curp_hash) es la garantía final ante concurrencia.
 */
final class RegistrarPersona
{
    public function __construct(
        private readonly HasherPii $hasher,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Validados (ver GuardarPersonaSolicitud)
     */
    public function ejecutar(array $datos, ?int $usuarioId = null): Persona
    {
        $tipo = TipoPersona::from((string) $datos['tipo']);
        $this->verificarDuplicado($tipo, $datos);

        try {
            return DB::transaction(function () use ($tipo, $datos, $usuarioId) {
                $nombre = $tipo === TipoPersona::Fisica
                    ? trim(implode(' ', array_filter([$datos['nombres'], $datos['primer_apellido'], $datos['segundo_apellido'] ?? null])))
                    : (string) $datos['razon_social'];

                $persona = Persona::create([
                    'tipo' => $tipo,
                    'nombre_completo' => $nombre,
                    'nombre_completo_busqueda' => HasherPii::nombreBusqueda($nombre),
                    'estado' => EstadoPersona::Activa,
                    'creado_por' => $usuarioId,
                ]);

                $campos = self::camposDetalle($tipo, $datos);
                $tipo === TipoPersona::Fisica
                    ? PersonaFisica::create(['persona_id' => $persona->id] + $campos)
                    : PersonaMoral::create(['persona_id' => $persona->id] + $campos);

                $this->auditoria->registrar('personas.persona.creada', $persona, null, [
                    'tipo' => $tipo->value,
                    'curp' => $datos['curp'] ?? null,
                    'rfc' => $datos['rfc'] ?? null,
                ]);

                return $persona;
            });
        } catch (UniqueConstraintViolationException) {
            // Carrera: otra transacción registró el mismo CURP/RFC entre la verificación y el insert.
            $this->verificarDuplicado($tipo, $datos);
            throw new PersonaDuplicada('', 'CURP/RFC');
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function verificarDuplicado(TipoPersona $tipo, array $datos, ?int $excluirPersonaId = null): void
    {
        $empresaId = $this->contexto->idRequerido();
        $modelo = $tipo === TipoPersona::Fisica ? PersonaFisica::class : PersonaMoral::class;
        $campos = $tipo === TipoPersona::Fisica ? ['curp', 'rfc'] : ['rfc'];

        foreach ($campos as $campo) {
            $valor = $datos[$campo] ?? null;
            if (! is_string($valor) || $valor === '') {
                continue;
            }
            $existente = $modelo::query()
                ->where($campo.'_hash', $this->hasher->hash($campo, $valor, $empresaId))
                ->when($excluirPersonaId, fn ($q) => $q->where('persona_id', '<>', $excluirPersonaId))
                ->first();
            if ($existente !== null) {
                $uuid = (string) Persona::query()->whereKey($existente->persona_id)->value('uuid');
                throw new PersonaDuplicada($uuid, strtoupper($campo));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public static function camposDetalle(TipoPersona $tipo, array $datos): array
    {
        $permitidos = $tipo === TipoPersona::Fisica
            ? ['nombres', 'primer_apellido', 'segundo_apellido', 'fecha_nacimiento', 'sexo', 'nacionalidad', 'pais_nacimiento',
                'entidad_nacimiento', 'estado_civil', 'regimen_matrimonial', 'ocupacion', 'actividad_economica',
                'ingresos_mensuales', 'egresos_mensuales', 'dependientes_economicos', 'escolaridad']
            : ['razon_social', 'nombre_comercial', 'regimen_capital', 'fecha_constitucion', 'pais_constitucion',
                'actividad_economica', 'folio_mercantil', 'ingresos_mensuales', 'egresos_mensuales'];

        $campos = array_intersect_key($datos, array_flip($permitidos));
        if (array_key_exists('rfc', $datos)) {
            $campos['rfc_cifrado'] = $datos['rfc'];
        }
        if ($tipo === TipoPersona::Fisica && array_key_exists('curp', $datos)) {
            $campos['curp_cifrado'] = $datos['curp'];
        }

        return $campos;
    }
}
