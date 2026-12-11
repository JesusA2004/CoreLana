<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Personas\Enums\TipoConsentimiento;
use App\Dominios\Personas\Modelos\Consentimiento;
use Carbon\CarbonImmutable;

/**
 * Consentimientos de la persona (dominio Personas): vigente = otorgado y no revocado.
 */
final class VerificadorConsentimiento
{
    public function vigente(int $personaId, TipoConsentimiento $tipo, ?CarbonImmutable $ahora = null): bool
    {
        $ahora ??= CarbonImmutable::now();

        return Consentimiento::query()
            ->where('persona_id', $personaId)
            ->where('tipo', $tipo->value)
            ->where('otorgado_en', '<=', $ahora)
            ->where(fn ($q) => $q->whereNull('revocado_en')->orWhere('revocado_en', '>', $ahora))
            ->exists();
    }
}
