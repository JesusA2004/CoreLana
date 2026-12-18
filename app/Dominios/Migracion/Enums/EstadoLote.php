<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Enums;

/**
 * Máquina de estados del lote:
 *
 *   cargando ─► cargado ─► validado | con_errores ─► simulado ─► autorizado ─► aplicando ─► aplicado ─► revertido
 *
 *  - Validar se puede repetir desde cargado, validado, con_errores o simulado (p. ej. tras corregir mapeos).
 *  - Simular exige validado (o con_errores con omitir_errores); autorizar exige simulado y otra persona.
 *  - aplicando → con_errores si alguna fila falla; volver a aplicar (idempotente) continúa con las pendientes.
 *  - aplicado → revertido solo si no hubo operaciones posteriores.
 */
enum EstadoLote: string
{
    case Cargando = 'cargando';
    case Cargado = 'cargado';
    case Validado = 'validado';
    case ConErrores = 'con_errores';
    case Simulado = 'simulado';
    case Autorizado = 'autorizado';
    case Aplicando = 'aplicando';
    case Aplicado = 'aplicado';
    case Revertido = 'revertido';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::Cargando => [self::Cargado, self::ConErrores],
            self::Cargado, self::Validado => [self::Validado, self::ConErrores, self::Simulado],
            self::Simulado => [self::Validado, self::ConErrores, self::Simulado, self::Autorizado],
            self::ConErrores => [self::Validado, self::ConErrores, self::Simulado, self::Aplicando],
            self::Autorizado => [self::Aplicando, self::Validado, self::ConErrores],
            self::Aplicando => [self::Aplicado, self::ConErrores],
            self::Aplicado => [self::Revertido],
            self::Revertido => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }
}
