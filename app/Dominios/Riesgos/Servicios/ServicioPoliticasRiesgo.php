<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Riesgos\Enums\EstadoPolitica;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Dominios\Riesgos\Modelos\ReglaPoliticaRiesgo;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Políticas de riesgo versionadas: borrador (editable) → publicada (una por clave) → retirada.
 * Cambiar una política publicada = nueva versión (copia en borrador) + publicar.
 */
final class ServicioPoliticasRiesgo
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  clave, nombre, descripcion?, producto_crediticio_id?, resultado_dato_faltante?, reglas
     */
    public function crear(array $datos, int $usuarioId): PoliticaRiesgo
    {
        return DB::transaction(function () use ($datos, $usuarioId) {
            $clave = (string) $datos['clave'];
            /** @var list<array<string, mixed>> $reglas */
            $reglas = array_values((array) $datos['reglas']);
            if (PoliticaRiesgo::query()->where('clave', $clave)->exists()) {
                throw ErrorRiesgos::conflicto('politica_duplicada', 'Ya existe una política con esa clave; cree una nueva versión.');
            }
            $politica = PoliticaRiesgo::create([
                'clave' => $clave,
                'version' => 1,
                'nombre' => (string) $datos['nombre'],
                'descripcion' => $datos['descripcion'] ?? null,
                'producto_crediticio_id' => $datos['producto_crediticio_id'] ?? null,
                'estado' => EstadoPolitica::Borrador,
                'resultado_dato_faltante' => ResultadoRiesgo::from((string) ($datos['resultado_dato_faltante'] ?? 'revisar')),
                'creado_por' => $usuarioId,
            ]);
            $this->reemplazarReglas($politica, $reglas);
            $this->auditoria->registrar('riesgos.politica.creada', $politica, null, ['clave' => $politica->clave, 'version' => 1, 'reglas' => count($reglas)]);

            return $politica->load('reglas');
        });
    }

    /**
     * @param  array<string, mixed>  $datos  nombre?, descripcion?, producto_crediticio_id?, resultado_dato_faltante?, reglas?
     */
    public function actualizar(PoliticaRiesgo $politica, array $datos): PoliticaRiesgo
    {
        return DB::transaction(function () use ($politica, $datos) {
            $fila = $this->bloquear($politica);
            if ($fila->estado !== EstadoPolitica::Borrador) {
                throw ErrorRiesgos::conflicto('politica_no_editable', 'Solo se editan políticas en borrador; cree una nueva versión.');
            }
            if (array_key_exists('nombre', $datos)) {
                $fila->nombre = (string) $datos['nombre'];
            }
            if (array_key_exists('descripcion', $datos)) {
                $fila->descripcion = $datos['descripcion'] === null ? null : (string) $datos['descripcion'];
            }
            if (array_key_exists('producto_crediticio_id', $datos)) {
                $fila->producto_crediticio_id = $datos['producto_crediticio_id'] === null ? null : (int) $datos['producto_crediticio_id'];
            }
            if (array_key_exists('resultado_dato_faltante', $datos)) {
                $fila->resultado_dato_faltante = ResultadoRiesgo::from((string) $datos['resultado_dato_faltante']);
            }
            $fila->save();
            if (array_key_exists('reglas', $datos)) {
                /** @var list<array<string, mixed>> $reglas */
                $reglas = array_values((array) $datos['reglas']);
                $this->reemplazarReglas($fila, $reglas);
            }
            $this->auditoria->registrar('riesgos.politica.editada', $fila, null, ['clave' => $fila->clave, 'version' => $fila->version, 'campos' => array_keys($datos)]);

            return $fila->load('reglas');
        });
    }

    public function publicar(PoliticaRiesgo $politica, int $usuarioId): PoliticaRiesgo
    {
        return DB::transaction(function () use ($politica, $usuarioId) {
            $fila = $this->bloquear($politica);
            if ($fila->estado !== EstadoPolitica::Borrador) {
                throw ErrorRiesgos::conflicto('politica_no_publicable', 'Solo se publica una versión en borrador.');
            }
            if (! ReglaPoliticaRiesgo::query()->where('politica_riesgo_id', $fila->id)->exists()) {
                throw new ErrorRiesgos('politica_sin_reglas', 'La política debe tener al menos una regla.');
            }
            $ahora = CarbonImmutable::now();
            $anteriores = PoliticaRiesgo::query()->where('clave', $fila->clave)->where('estado', EstadoPolitica::Publicada->value)->lockForUpdate()->get();
            foreach ($anteriores as $anterior) {
                $anterior->forceFill(['estado' => EstadoPolitica::Retirada, 'retirada_en' => $ahora])->save();
            }
            $fila->forceFill(['estado' => EstadoPolitica::Publicada, 'publicada_en' => $ahora, 'publicada_por' => $usuarioId])->save();

            $this->auditoria->registrar('riesgos.politica.publicada', $fila, ['estado' => 'borrador'], [
                'estado' => 'publicada', 'clave' => $fila->clave, 'version' => $fila->version,
                'versiones_retiradas' => $anteriores->pluck('version')->all(),
            ]);
            $this->outbox->registrar('riesgos.politica_publicada', 'politica_riesgo', $fila->id, [
                'politica_uuid' => $fila->uuid, 'clave' => $fila->clave, 'version' => $fila->version,
            ]);

            return $fila->load('reglas');
        });
    }

    public function retirar(PoliticaRiesgo $politica): PoliticaRiesgo
    {
        return DB::transaction(function () use ($politica) {
            $fila = $this->bloquear($politica);
            if ($fila->estado !== EstadoPolitica::Publicada) {
                throw ErrorRiesgos::conflicto('politica_no_publicada', 'Solo se retira una política publicada.');
            }
            $fila->forceFill(['estado' => EstadoPolitica::Retirada, 'retirada_en' => CarbonImmutable::now()])->save();
            $this->auditoria->registrar('riesgos.politica.retirada', $fila, ['estado' => 'publicada'], ['estado' => 'retirada']);

            return $fila->load('reglas');
        });
    }

    /** Copia la versión indicada a un nuevo borrador (versión máxima + 1). */
    public function nuevaVersion(PoliticaRiesgo $origen, int $usuarioId): PoliticaRiesgo
    {
        return DB::transaction(function () use ($origen, $usuarioId) {
            $fila = $this->bloquear($origen);
            $versiones = PoliticaRiesgo::query()->where('clave', $fila->clave)->lockForUpdate()->get();
            if ($versiones->contains(fn (PoliticaRiesgo $p) => $p->estado === EstadoPolitica::Borrador)) {
                throw ErrorRiesgos::conflicto('borrador_existente', 'Ya existe una versión en borrador de esta política.');
            }
            $nueva = PoliticaRiesgo::create([
                'clave' => $fila->clave,
                'version' => (int) $versiones->max('version') + 1,
                'nombre' => $fila->nombre,
                'descripcion' => $fila->descripcion,
                'producto_crediticio_id' => $fila->producto_crediticio_id,
                'estado' => EstadoPolitica::Borrador,
                'resultado_dato_faltante' => $fila->resultado_dato_faltante,
                'creado_por' => $usuarioId,
            ]);
            $this->reemplazarReglas($nueva, ReglaPoliticaRiesgo::query()->where('politica_riesgo_id', $fila->id)->orderBy('orden')->get()
                ->map(fn (ReglaPoliticaRiesgo $r) => [
                    'clave' => $r->clave, 'variable' => $r->variable->value, 'operador' => $r->operador->value, 'valor' => (string) $r->valor,
                    'resultado_incumplimiento' => $r->resultado_incumplimiento->value, 'explicacion' => $r->explicacion,
                ])->values()->all());
            $this->auditoria->registrar('riesgos.politica.version_creada', $nueva, null, ['clave' => $nueva->clave, 'version' => $nueva->version, 'desde_version' => $fila->version]);

            return $nueva->load('reglas');
        });
    }

    private function bloquear(PoliticaRiesgo $politica): PoliticaRiesgo
    {
        /** @var PoliticaRiesgo */
        return PoliticaRiesgo::query()->whereKey($politica->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<int, array<string, mixed>>  $reglas  En el orden deseado
     */
    private function reemplazarReglas(PoliticaRiesgo $politica, array $reglas): void
    {
        ReglaPoliticaRiesgo::query()->where('politica_riesgo_id', $politica->id)->delete();
        $claves = [];
        $orden = 0;
        foreach ($reglas as $r) {
            if (isset($claves[$r['clave']])) {
                throw new ErrorRiesgos('regla_duplicada', 'Clave de regla repetida: '.$r['clave']);
            }
            $claves[$r['clave']] = true;
            ReglaPoliticaRiesgo::create([
                'politica_riesgo_id' => $politica->id,
                'orden' => ++$orden,
                'clave' => $r['clave'],
                'variable' => $r['variable'],
                'operador' => $r['operador'],
                'valor' => (string) $r['valor'],
                'resultado_incumplimiento' => $r['resultado_incumplimiento'],
                'explicacion' => $r['explicacion'],
            ]);
        }
    }
}
