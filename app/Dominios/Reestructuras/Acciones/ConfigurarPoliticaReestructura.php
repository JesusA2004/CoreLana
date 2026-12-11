<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Alta/cambio de la política de reestructuras de la empresa (auditado, montos como cadena). */
final class ConfigurarPoliticaReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /** @param  array<string, mixed>  $d */
    public function ejecutar(array $d, User $usuario): PoliticaReestructura
    {
        $this->autorizador->verificar($usuario, Permisos::POLITICA_CONFIGURAR, AmbitoOperacion::empresa($this->contexto->idRequerido()));
        $v = [];
        foreach (['permite_capitalizar_intereses', 'permite_capitalizar_moratorios', 'requiere_evaluacion_riesgo'] as $b) {
            if (array_key_exists($b, $d)) {
                is_bool($d[$b]) || throw new ErrorReestructura('dato_invalido', "{$b} debe ser booleano.", [$b => ['Booleano.']]);
                $v[$b] = $d[$b];
            }
        }
        foreach (['limite_dual_condonacion' => 2, 'limite_dual_castigo' => 2, 'ratio_capacidad_pago' => 12] as $campo => $escala) {
            if (array_key_exists($campo, $d)) {
                try {
                    $x = Decimal::desdeEntrada($d[$campo])->toScale($escala, RoundingMode::Unnecessary);
                } catch (InvalidArgumentException|MathException $e) {
                    throw new ErrorReestructura('monto_invalido', "{$campo}: cadena decimal con máximo {$escala} decimales (no float).", [$campo => [$e->getMessage()]]);
                }
                if ($x->isNegative() || ($campo === 'ratio_capacidad_pago' && $x->isGreaterThan(1))) {
                    throw new ErrorReestructura('monto_invalido', "{$campo} fuera de rango.", [$campo => ['Fuera de rango.']]);
                }
                $v[$campo] = (string) $x;
            }
        }
        foreach (['dias_minimos_castigo' => [0, 3650], 'pagos_sostenidos_requeridos' => [0, 60]] as $campo => [$min, $max]) {
            if (array_key_exists($campo, $d)) {
                (is_int($d[$campo]) && $d[$campo] >= $min && $d[$campo] <= $max) || throw new ErrorReestructura('dato_invalido', "{$campo} debe ser entero entre {$min} y {$max}.", [$campo => ['Inválido.']]);
                $v[$campo] = $d[$campo];
            }
        }
        if (array_key_exists('clausulas_convenio', $d)) {
            $t = $d['clausulas_convenio'];
            if ($t !== null && (! is_string($t) || mb_strlen($t) > 20000)) {
                throw new ErrorReestructura('dato_invalido', 'Las cláusulas deben ser texto (máx. 20,000 caracteres).');
            }
            $v['clausulas_convenio'] = $t !== null ? strip_tags($t) : null;
        }

        return DB::transaction(function () use ($v): PoliticaReestructura {
            /** @var PoliticaReestructura|null $p */
            $p = PoliticaReestructura::query()->lockForUpdate()->first();
            $antes = $p?->only(PoliticaReestructura::CAMPOS);
            if ($p === null) {
                $p = PoliticaReestructura::vigente();
            }
            $p->fill($v)->save();
            // La política no tiene uuid público (una fila por empresa): se audita sin recurso.
            $this->auditoria->registrar('reestructuras.politica.configurada', null, $antes, $p->only(PoliticaReestructura::CAMPOS), ['politica_id' => $p->id]);

            return $p;
        });
    }
}
