<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Normaliza y valida las condiciones de una solicitud (alta o re-simulación) a columnas de
 * solicitudes_reestructura. Montos y tasas SOLO como cadena decimal (un float se rechaza).
 */
final class CondicionesSolicitud
{
    public const CAMPOS = [
        'motivo', 'fecha_efectiva', 'nuevo_plazo', 'nueva_frecuencia', 'nueva_tasa_anual', 'fecha_primer_pago',
        'capitalizar_intereses', 'capitalizar_moratorios', 'dinero_nuevo', 'monto_condonacion', 'categorias_condonacion', 'monto_no_reservado',
    ];

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    public static function normalizar(array $d, TipoReestructura $tipo, bool $alta): array
    {
        $r = [];
        if (array_key_exists('motivo', $d) || $alta) {
            $motivo = trim((string) ($d['motivo'] ?? ''));
            if (mb_strlen($motivo) < 5) {
                throw new ErrorReestructura('motivo_requerido', 'El motivo es obligatorio (mínimo 5 caracteres).', ['motivo' => ['Obligatorio.']]);
            }
            $r['motivo'] = mb_substr($motivo, 0, 1000);
        }
        if (array_key_exists('fecha_efectiva', $d) || $alta) {
            $r['fecha_efectiva'] = self::fecha($d['fecha_efectiva'] ?? null, 'fecha_efectiva', true)?->toDateString();
        }
        if (array_key_exists('fecha_primer_pago', $d)) {
            $r['fecha_primer_pago'] = self::fecha($d['fecha_primer_pago'], 'fecha_primer_pago', false)?->toDateString();
        }
        if (array_key_exists('nuevo_plazo', $d)) {
            $plazo = $d['nuevo_plazo'];
            if ($plazo !== null && (! is_int($plazo) || $plazo < 1 || $plazo > 1000)) {
                throw new ErrorReestructura('plazo_invalido', 'El plazo debe ser un entero entre 1 y 1000.', ['nuevo_plazo' => ['Inválido.']]);
            }
            $r['nuevo_plazo'] = $plazo;
        }
        if (array_key_exists('nueva_frecuencia', $d)) {
            $f = $d['nueva_frecuencia'];
            if ($f !== null && Frecuencia::tryFrom((string) $f) === null) {
                throw new ErrorReestructura('frecuencia_invalida', 'Frecuencia no soportada.', ['nueva_frecuencia' => ['Inválida.']]);
            }
            $r['nueva_frecuencia'] = $f;
        }
        if (array_key_exists('nueva_tasa_anual', $d)) {
            $r['nueva_tasa_anual'] = $d['nueva_tasa_anual'] === null ? null : self::decimal($d['nueva_tasa_anual'], 'nueva_tasa_anual', 12);
        }
        foreach (['capitalizar_intereses', 'capitalizar_moratorios'] as $b) {
            if (array_key_exists($b, $d)) {
                if (! is_bool($d[$b])) {
                    throw new ErrorReestructura('dato_invalido', "{$b} debe ser booleano.", [$b => ['Debe ser verdadero o falso.']]);
                }
                if ($d[$b] && $tipo !== TipoReestructura::Reestructura) {
                    throw new ErrorReestructura('capitalizacion_no_aplica', 'La capitalización solo aplica a reestructuras del mismo crédito.');
                }
                $r[$b] = $d[$b];
            }
        }
        if (array_key_exists('dinero_nuevo', $d)) {
            if (! $tipo->creaCreditoNuevo() && $d['dinero_nuevo'] !== null && $d['dinero_nuevo'] !== '0' && $d['dinero_nuevo'] !== '0.00') {
                throw new ErrorReestructura('dinero_nuevo_no_aplica', 'El dinero nuevo solo aplica a renovación, refinanciamiento o unificación.');
            }
            $r['dinero_nuevo'] = self::decimal($d['dinero_nuevo'] ?? '0', 'dinero_nuevo', 2);
        }
        if (array_key_exists('monto_condonacion', $d)) {
            $r['monto_condonacion'] = $d['monto_condonacion'] === null ? null : self::decimal($d['monto_condonacion'], 'monto_condonacion', 2, true);
        }
        if (array_key_exists('categorias_condonacion', $d)) {
            $cats = $d['categorias_condonacion'] ?? [];
            if (! is_array($cats)) {
                throw new ErrorReestructura('dato_invalido', 'categorias_condonacion debe ser una lista.');
            }
            foreach ($cats as $c) {
                if (CategoriaConcepto::tryFrom((string) $c) === null) {
                    throw new ErrorReestructura('categoria_invalida', "Categoría de concepto inválida: {$c}.", ['categorias_condonacion' => ['Inválida.']]);
                }
            }
            $r['categorias_condonacion'] = array_values(array_unique(array_map('strval', $cats)));
        }
        if (array_key_exists('monto_no_reservado', $d)) {
            $r['monto_no_reservado'] = self::decimal($d['monto_no_reservado'] ?? '0', 'monto_no_reservado', 2);
        }

        if ($alta) {
            if ($tipo === TipoReestructura::Reestructura && ! isset($r['nuevo_plazo'])) {
                throw new ErrorReestructura('plazo_requerido', 'La reestructura requiere el nuevo plazo.', ['nuevo_plazo' => ['Obligatorio.']]);
            }
            if ($tipo === TipoReestructura::Condonacion && ! isset($r['monto_condonacion'])) {
                throw new ErrorReestructura('monto_requerido', 'La condonación requiere el monto.', ['monto_condonacion' => ['Obligatorio.']]);
            }
        }

        return $r;
    }

    /** @param  int<0, max>  $escala */
    private static function decimal(mixed $valor, string $campo, int $escala, bool $positivo = false): string
    {
        try {
            $v = Decimal::desdeEntrada($valor)->toScale($escala, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|MathException $e) {
            throw new ErrorReestructura('monto_invalido', "{$campo}: envíe una cadena decimal con máximo {$escala} decimales (no se aceptan float).", [$campo => [$e->getMessage()]]);
        }
        if ($v->isNegative() || ($positivo && ! $v->isPositive())) {
            throw new ErrorReestructura('monto_invalido', "{$campo} debe ser ".($positivo ? 'mayor a cero.' : 'no negativo.'), [$campo => ['Fuera de rango.']]);
        }

        return (string) $v;
    }

    private static function fecha(mixed $valor, string $campo, bool $requerida): ?CarbonImmutable
    {
        if ($valor === null || $valor === '') {
            if ($requerida) {
                throw new ErrorReestructura('fecha_invalida', "{$campo} es obligatoria (AAAA-MM-DD).", [$campo => ['Obligatoria.']]);
            }

            return null;
        }
        $f = is_string($valor) ? CarbonImmutable::createFromFormat('!Y-m-d', $valor) : false;
        if ($f === false || $f->format('Y-m-d') !== $valor) {
            throw new ErrorReestructura('fecha_invalida', "{$campo} inválida (AAAA-MM-DD).", [$campo => ['Formato inválido.']]);
        }

        return $f;
    }
}
