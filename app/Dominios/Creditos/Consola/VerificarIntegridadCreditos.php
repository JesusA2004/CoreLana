<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consola;

use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:creditos:verificar-integridad — compara la proyección (conceptos_cuota, saldos_credito)
 * contra Σ movimientos (detalles_movimiento_credito) y Σ devengos. Sale con código 1 si hay diferencias.
 */
final class VerificarIntegridadCreditos extends Command
{
    protected $signature = 'corelana:creditos:verificar-integridad {--empresa= : uuid de una sola empresa}';

    protected $description = 'Verifica que los saldos de los créditos cuadren con la suma de sus movimientos';

    public function handle(ContextoEmpresa $contexto, VerificadorIntegridad $verificador): int
    {
        $uuid = $this->option('empresa');
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()
            ->when(is_string($uuid) && $uuid !== '', fn ($q) => $q->where('uuid', $uuid))->pluck('id')->all());
        $errores = 0;
        foreach ($ids as $empresaId) {
            $diferencias = $contexto->ejecutarEn((int) $empresaId, fn () => $verificador->verificar());
            foreach ($diferencias as $d) {
                $errores++;
                $this->error("Empresa {$empresaId} crédito {$d['credito_id']}: {$d['tipo']} esperado {$d['esperado']} actual {$d['actual']}");
            }
        }
        $errores === 0 ? $this->info('Integridad correcta.') : $this->error("{$errores} diferencias.");

        return $errores === 0 ? self::SUCCESS : self::FAILURE;
    }
}
