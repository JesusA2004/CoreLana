<?php

namespace App\Dominios\Personas\Excepciones;

/**
 * 409: ya existe en la empresa una persona con el mismo CURP/RFC (por hash).
 */
final class PersonaDuplicada extends ReglaNegocioPersonas
{
    public function __construct(public readonly string $personaExistenteUuid, string $campo)
    {
        parent::__construct("Ya existe una persona con el mismo {$campo} en la empresa.", 409);
    }
}
