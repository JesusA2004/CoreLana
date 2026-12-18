<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use Brick\Math\BigDecimal;

/**
 * Políticas de rastreo configurables por empresa (tabla `configuraciones`, clave `rutas.*`).
 * Los valores por defecto están aquí y en docs/rutas.md.
 */
final class ConfiguracionRutas
{
    /** @var array<string, int|float|bool|string|list<string>> */
    public const DEFECTOS = [
        'rutas.rastreo.max_puntos_por_lote' => 50,
        'rutas.rastreo.lote_sincrono_max' => 50,
        'rutas.rastreo.permitir_sin_horario' => false,
        'rutas.rastreo.minutos_margen_horario' => 0,
        'rutas.rastreo.horas_gracia_sincronizacion' => 24,
        'rutas.rastreo.precision_umbral_metros' => 100,
        'rutas.rastreo.velocidad_maxima_mps' => 55.6,
        'rutas.rastreo.minutos_inactividad' => 30,
        // Plausibilidad del reloj del dispositivo por punto (rechazo individual, no del lote).
        'rutas.rastreo.segundos_tolerancia_futuro' => 120,
        'rutas.rastreo.horas_antiguedad_maxima' => 24,
        // Cadencia sugerida al dispositivo (se devuelve en cada respuesta de rastreo).
        'rutas.rastreo.intervalo_foreground_s' => 15,
        'rutas.rastreo.intervalo_background_s' => 60,
        'rutas.rastreo.distancia_background_metros' => 50,
        // Ventana de jornada de la empresa (HH:MM, zona de la empresa) usada si la ruta no tiene
        // horarios de operación; inicio > fin cruza la medianoche (22:00–06:00). Vacía = sin ventana.
        'rutas.rastreo.ventana_inicio' => '',
        'rutas.rastreo.ventana_fin' => '',
        // Frescura de la última posición en el mapa en vivo.
        'rutas.rastreo.segundos_frescura_reciente' => 120,
        'rutas.rastreo.segundos_frescura_antigua' => 900,
        // A lo más una difusión en vivo por gestor cada N segundos.
        'rutas.rastreo.segundos_difusion_minima' => 10,
        'rutas.geocerca.puntos_consecutivos' => 3,
        'rutas.geocerca.minutos_sostenidos' => 5,
        'rutas.alertas.roles_destinatarios' => ['supervisor', 'gerente_sucursal'],
        'rutas.visitas.precision_umbral_metros' => 100,
        'rutas.visitas.radio_metros' => 150,
        'rutas.evidencias.max_kb' => 8192,
        'rutas.evidencias.minutos_url_temporal' => 10,
        'rutas.aviso_privacidad.version_vigente' => '',
        'rutas.retencion.meses_puntos' => 6,
        'rutas.retencion.dias_ultima_posicion' => 7,
        'rutas.cobertura.volante_multiples_rutas' => true,
        'rutas.gestor_una_ruta' => false,
        'rutas.rotacion.movimientos_sincronos_max' => 20,
    ];

    /** @var array<string, mixed> */
    private array $memoria = [];

    public function __construct(private readonly ServicioConfiguracion $configuraciones) {}

    public function entero(int $empresaId, string $clave): int
    {
        $valor = $this->valor($empresaId, $clave);

        return is_numeric($valor) ? (int) $valor : (int) self::DEFECTOS[$clave];
    }

    public function decimal(int $empresaId, string $clave): float
    {
        $valor = $this->valor($empresaId, $clave);

        return match (true) {
            $valor instanceof BigDecimal => $valor->toFloat(),
            is_numeric($valor) => (float) $valor,
            default => (float) self::DEFECTOS[$clave],
        };
    }

    public function booleano(int $empresaId, string $clave): bool
    {
        $valor = $this->valor($empresaId, $clave);

        return is_bool($valor) ? $valor : (bool) self::DEFECTOS[$clave];
    }

    public function texto(int $empresaId, string $clave): string
    {
        $valor = $this->valor($empresaId, $clave);

        return is_string($valor) ? $valor : (string) (is_string(self::DEFECTOS[$clave]) ? self::DEFECTOS[$clave] : '');
    }

    /**
     * @return list<string>
     */
    public function lista(int $empresaId, string $clave): array
    {
        $valor = $this->valor($empresaId, $clave);
        $lista = is_array($valor) ? $valor : self::DEFECTOS[$clave];

        return is_array($lista) ? array_values(array_map('strval', $lista)) : [];
    }

    private function valor(int $empresaId, string $clave): mixed
    {
        $llave = $empresaId.'|'.$clave;

        if (! array_key_exists($llave, $this->memoria)) {
            $this->memoria[$llave] = $this->configuraciones->obtener($empresaId, $clave);
        }

        return $this->memoria[$llave];
    }
}
