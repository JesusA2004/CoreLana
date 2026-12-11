<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Parámetros de Cobranza por empresa (tabla `configuraciones`, claves `cobranza.*`). Los pesos del puntaje
 * son decimales (cadena, nunca float). Valores por omisión aquí y en docs/cobranza.md.
 */
final class ConfiguracionCobranza
{
    /** @var array<string, array{0: TipoConfiguracion, 1: int|string|bool|list<int>}> */
    public const DEFECTOS = [
        'cobranza.promesas.dias_tolerancia' => [TipoConfiguracion::Entero, 1],
        'cobranza.promesas.dias_recordatorio' => [TipoConfiguracion::Entero, 1],
        'cobranza.convenios.dias_tolerancia' => [TipoConfiguracion::Entero, 2],
        'cobranza.efectividad.dias_tolerancia_sano' => [TipoConfiguracion::Entero, 0],
        'cobranza.cola.peso_dias_atraso' => [TipoConfiguracion::Decimal, '1'],
        'cobranza.cola.peso_monto_exigible' => [TipoConfiguracion::Decimal, '1'],
        'cobranza.cola.peso_promesa_hoy' => [TipoConfiguracion::Decimal, '50'],
        'cobranza.cola.peso_cuota_hoy' => [TipoConfiguracion::Decimal, '30'],
        'cobranza.cola.peso_sin_gestion' => [TipoConfiguracion::Decimal, '20'],
        'cobranza.cola.peso_siguiente_accion' => [TipoConfiguracion::Decimal, '25'],
        'cobranza.cola.dias_sin_gestion' => [TipoConfiguracion::Entero, 3],
        'cobranza.cola.tope_dias_atraso' => [TipoConfiguracion::Entero, 120],
        'cobranza.cola.volante_ve_ruta_completa' => [TipoConfiguracion::Booleano, false],
        'cobranza.alertas.umbrales_tramo' => [TipoConfiguracion::Lista, [30, 60, 90]],
    ];

    /** @var array<string, mixed> */
    private array $memoria = [];

    public function __construct(
        private readonly ServicioConfiguracion $configuraciones,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function entero(string $clave): int
    {
        $valor = $this->valor($clave);

        return is_int($valor) ? $valor : (int) self::DEFECTOS[$clave][1];
    }

    public function decimal(string $clave): BigDecimal
    {
        $valor = $this->valor($clave);
        if ($valor instanceof BigDecimal) {
            return $valor;
        }
        if (is_string($valor) || is_int($valor)) {
            return Decimal::de($valor);
        }

        $defecto = self::DEFECTOS[$clave][1];

        return Decimal::de(is_string($defecto) || is_int($defecto) ? $defecto : '0');
    }

    public function booleano(string $clave): bool
    {
        $valor = $this->valor($clave);

        return is_bool($valor) ? $valor : (bool) self::DEFECTOS[$clave][1];
    }

    /** @return list<int> */
    public function enteros(string $clave): array
    {
        $valor = $this->valor($clave);
        $lista = is_array($valor) ? $valor : self::DEFECTOS[$clave][1];
        $lista = is_array($lista) ? array_values(array_filter($lista, 'is_int')) : [];
        sort($lista);

        return $lista;
    }

    /**
     * Configuración efectiva completa (para GET /cobranza/configuracion). Decimales como cadena.
     *
     * @return array<string, int|string|bool|list<int>>
     */
    public function todo(): array
    {
        $r = [];
        foreach (self::DEFECTOS as $clave => [$tipo]) {
            $r[$clave] = match ($tipo) {
                TipoConfiguracion::Entero => $this->entero($clave),
                TipoConfiguracion::Decimal => (string) $this->decimal($clave),
                TipoConfiguracion::Booleano => $this->booleano($clave),
                default => $this->enteros($clave),
            };
        }

        return $r;
    }

    /**
     * Valida y guarda (auditado por ServicioConfiguracion). Rechaza float en decimales.
     *
     * @param  array<string, mixed>  $valores
     */
    public function guardar(array $valores, int $usuarioId): void
    {
        $empresaId = $this->contexto->idRequerido();
        foreach ($valores as $clave => $valor) {
            if (! isset(self::DEFECTOS[$clave])) {
                throw new InvalidArgumentException("Clave de configuración desconocida: {$clave}");
            }
            $tipo = self::DEFECTOS[$clave][0];
            $normal = match ($tipo) {
                TipoConfiguracion::Entero => is_int($valor) && $valor >= 0 && $valor <= 3650 ? $valor : throw new InvalidArgumentException("{$clave} debe ser un entero entre 0 y 3650."),
                TipoConfiguracion::Decimal => (string) Decimal::desdeEntrada($valor),
                TipoConfiguracion::Booleano => is_bool($valor) ? $valor : throw new InvalidArgumentException("{$clave} debe ser booleano."),
                default => is_array($valor) && array_is_list($valor) && $valor === array_filter($valor, fn ($v) => is_int($v) && $v > 0)
                    ? $valor : throw new InvalidArgumentException("{$clave} debe ser una lista de enteros positivos."),
            };
            if ($tipo === TipoConfiguracion::Decimal && Decimal::de($normal)->isNegative()) {
                throw new InvalidArgumentException("{$clave} no puede ser negativo.");
            }
            $this->configuraciones->establecer($empresaId, $clave, $tipo, $normal, $usuarioId);
            unset($this->memoria[$empresaId.'|'.$clave]);
        }
    }

    private function valor(string $clave): mixed
    {
        $empresaId = $this->contexto->idRequerido();
        $llave = $empresaId.'|'.$clave;
        if (! array_key_exists($llave, $this->memoria)) {
            $this->memoria[$llave] = $this->configuraciones->obtener($empresaId, $clave);
        }

        return $this->memoria[$llave];
    }
}
