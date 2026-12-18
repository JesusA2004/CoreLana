<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Datos;

/**
 * Acción que la mesa de control puede ejecutar sobre un caso (la ejecuta el dominio dueño).
 */
final readonly class AccionCaso
{
    /**
     * @param  array<string, list<mixed>|string>  $reglas  reglas de validación Laravel de los datos de la acción
     * @param  string|null  $permisoDueno  permiso del dominio dueño que se exige (informativo; lo verifica el adaptador)
     */
    public function __construct(
        public string $clave,
        public string $etiqueta,
        public array $reglas = [],
        public bool $cierraCaso = true,
        public ?string $permisoDueno = null,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'clave' => $this->clave,
            'etiqueta' => $this->etiqueta,
            'campos' => array_keys($this->reglas),
            'cierra_caso' => $this->cierraCaso,
            'permiso_dueno' => $this->permisoDueno,
        ];
    }
}
