<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use App\Dominios\Riesgos\Enums\TipoConsultaBuro;

/**
 * Datos que se envían al proveedor de buró. Contiene PII descifrada: vive solo en memoria durante
 * la llamada; nunca se serializa a logs, auditoría ni colas.
 */
final readonly class SolicitudConsultaBuro
{
    /**
     * @param  array{calle?: string|null, numero_exterior?: string|null, colonia?: string|null, municipio?: string|null, estado?: string|null, codigo_postal?: string|null}|null  $domicilio
     */
    public function __construct(
        public TipoConsultaBuro $tipo,
        public string $folioInterno,
        public string $tipoPersona,
        public string $nombres,
        public string $primerApellido,
        public ?string $segundoApellido,
        public ?string $fechaNacimiento,
        public ?string $curp,
        public ?string $rfc,
        public ?array $domicilio = null,
    ) {}

    /** Identificador determinista para el simulador: CURP, si no RFC, si no nombre + fecha de nacimiento. */
    public function llaveDeterminista(): string
    {
        if ($this->curp !== null && $this->curp !== '') {
            return 'curp:'.strtoupper($this->curp);
        }
        if ($this->rfc !== null && $this->rfc !== '') {
            return 'rfc:'.strtoupper($this->rfc);
        }

        return 'nombre:'.mb_strtolower(trim($this->nombres.' '.$this->primerApellido.' '.($this->segundoApellido ?? ''))).'|'.($this->fechaNacimiento ?? '');
    }

    /** Evita volcar PII si alguien hace dump/var_export del objeto. */
    public function __debugInfo(): array
    {
        return ['tipo' => $this->tipo->value, 'folioInterno' => $this->folioInterno, 'pii' => '[oculta]'];
    }
}
