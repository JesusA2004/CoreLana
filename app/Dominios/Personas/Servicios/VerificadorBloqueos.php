<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Datos\BloqueoAplicable;
use App\Dominios\Personas\Enums\AlcanceBloqueo;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Modelos\PersonaMoral;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * CONTRATO PÚBLICO para Originación, Renovaciones, Reestructuras y Desembolsos:
 *
 *   $bloqueos = app(VerificadorBloqueos::class)->verificar($personaId, OperacionBloqueo::Desembolso->value);
 *   if ($bloqueos !== []) { rechazar... }
 *
 * Devuelve los bloqueos VIGENTES que aplican a la operación:
 *  - de la propia empresa sobre la persona (incluye personas fusionadas en ella), y
 *  - de alcance corporativo emitidos por OTRA empresa del mismo corporativo, detectados
 *    por hash corporativo de CURP/RFC (sin compartir PII; el motivo no se revela).
 */
final class VerificadorBloqueos
{
    public function __construct(
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return list<BloqueoAplicable>
     */
    public function verificar(int $personaId, string $operacion): array
    {
        $persona = Persona::query()->findOrFail($personaId);
        $ids = Persona::query()->where('persona_destino_id', $persona->id)->pluck('id')->push($persona->id)->all();

        $propios = BloqueoPersona::query()->vigentes()->whereIn('persona_id', $ids)->get()
            ->filter(fn (BloqueoPersona $b) => $b->aplicaA($operacion))
            ->map(fn (BloqueoPersona $b) => BloqueoAplicable::propio($b))
            ->values()->all();

        return array_merge($propios, $this->corporativos($this->documentosDe($persona), $operacion));
    }

    /**
     * Para prospectos aún sin persona: verifica por CURP o RFC en la empresa y su corporativo.
     *
     * @return list<BloqueoAplicable>
     */
    public function verificarPorDocumento(string $tipo, string $valor, string $operacion): array
    {
        if (! in_array($tipo, ['curp', 'rfc'], true)) {
            throw new \InvalidArgumentException('Tipo de documento no soportado: use curp o rfc.');
        }

        $hash = $this->hasher->hash($tipo, $valor, $this->contexto->idRequerido());
        $personaId = PersonaFisica::query()->where($tipo.'_hash', $hash)->value('persona_id');
        if ($personaId === null && $tipo === 'rfc') {
            $personaId = PersonaMoral::query()->where('rfc_hash', $hash)->value('persona_id');
        }

        if ($personaId !== null) {
            return $this->verificar((int) $personaId, $operacion);
        }

        return $this->corporativos([$tipo => $valor], $operacion);
    }

    public function estaBloqueada(int $personaId, string $operacion): bool
    {
        return $this->verificar($personaId, $operacion) !== [];
    }

    /**
     * @param  array<string, string>  $documentos
     * @return list<BloqueoAplicable>
     */
    private function corporativos(array $documentos, string $operacion): array
    {
        $empresaId = $this->contexto->idRequerido();
        $corporativoId = Empresa::query()->whereKey($empresaId)->value('corporativo_id');
        if ($corporativoId === null || $documentos === []) {
            return [];
        }

        $hashes = [];
        foreach ($documentos as $tipo => $valor) {
            $hashes[] = $this->hasher->hashCorporativo($tipo, $valor, (int) $corporativoId);
        }

        // Lectura entre empresas del corporativo: solo por hash, sin PII ni motivo.
        return array_values(app(ContextoEmpresa::class)->ejecutarComoSistema(fn () => BloqueoPersona::query()
            ->vigentes()
            ->where('alcance', AlcanceBloqueo::Corporativo->value)
            ->where('corporativo_id', $corporativoId)
            ->where('empresa_id', '<>', $empresaId)
            ->whereIn('hash_corporativo', $hashes)
            ->get()
            ->filter(fn (BloqueoPersona $b) => $b->aplicaA($operacion))
            ->map(fn (BloqueoPersona $b) => BloqueoAplicable::corporativo($b))
            ->all()));
    }

    /**
     * @return array<string, string>
     */
    private function documentosDe(Persona $persona): array
    {
        $fisica = $persona->fisica;

        return array_filter([
            'curp' => $fisica?->curp_cifrado,
            'rfc' => $fisica !== null ? $fisica->rfc_cifrado : $persona->moral?->rfc_cifrado,
        ]);
    }
}
