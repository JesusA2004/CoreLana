<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Personas\Enums\TipoConsentimiento;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use Carbon\CarbonInterface;

/**
 * Consentimiento previo obligatorio (falla cerrado). Un consentimiento sirve para consultar buró solo si:
 *  - pertenece a la misma persona y empresa (alcance automático por PerteneceAEmpresa),
 *  - es de tipo consulta_buro,
 *  - no está revocado,
 *  - fue otorgado ANTES (o en el mismo instante) de la consulta,
 *  - no ha vencido: otorgado_en + vigencia (ParametrosRiesgos::vigenciaConsentimientoDias, 3 años).
 */
final class VerificadorConsentimientoBuro
{
    public function verificar(Persona $persona, int $consentimientoId, CarbonInterface $momento): Consentimiento
    {
        /** @var Consentimiento|null $c */
        $c = Consentimiento::query()->whereKey($consentimientoId)->first();
        if ($c === null || $c->persona_id !== $persona->id) {
            throw new ErrorRiesgos('consentimiento_invalido', 'El consentimiento no existe o no pertenece a la persona.');
        }
        if ($c->tipo !== TipoConsentimiento::ConsultaBuro->value) {
            throw new ErrorRiesgos('consentimiento_invalido', 'El consentimiento no autoriza la consulta a buró de crédito.');
        }
        if ($c->revocado_en !== null) {
            throw new ErrorRiesgos('consentimiento_revocado', 'El consentimiento de consulta a buró fue revocado.');
        }
        if ($c->otorgado_en->greaterThan($momento)) {
            throw new ErrorRiesgos('consentimiento_posterior', 'El consentimiento debe otorgarse antes de la consulta.');
        }
        if ($c->otorgado_en->copy()->addDays(ParametrosRiesgos::vigenciaConsentimientoDias())->lessThan($momento)) {
            throw new ErrorRiesgos('consentimiento_vencido', 'El consentimiento de consulta a buró está vencido.');
        }

        return $c;
    }
}
