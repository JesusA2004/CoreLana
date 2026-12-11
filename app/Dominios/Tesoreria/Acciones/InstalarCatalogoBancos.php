<?php

namespace App\Dominios\Tesoreria\Acciones;

use App\Dominios\Tesoreria\Modelos\Banco;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala en la empresa en contexto las instituciones bancarias más comunes del SPEI
 * (clave Banxico de 3 dígitos = primeros dígitos de la CLABE). Idempotente: solo agrega
 * las que falten; la empresa puede agregar más por API. Validar contra el catálogo vigente
 * de Banxico antes de operar con instituciones poco comunes.
 */
final class InstalarCatalogoBancos
{
    /** @var list<array{0: string, 1: string, 2: string}> [clave, código SPEI, nombre] */
    public const BANCOS = [
        ['002', '40002', 'BANAMEX'],
        ['012', '40012', 'BBVA MEXICO'],
        ['014', '40014', 'SANTANDER'],
        ['021', '40021', 'HSBC'],
        ['030', '40030', 'BAJIO'],
        ['036', '40036', 'INBURSA'],
        ['042', '40042', 'MIFEL'],
        ['044', '40044', 'SCOTIABANK'],
        ['058', '40058', 'BANREGIO'],
        ['059', '40059', 'INVEX'],
        ['062', '40062', 'AFIRME'],
        ['072', '40072', 'BANORTE'],
        ['127', '40127', 'AZTECA'],
        ['130', '40130', 'COMPARTAMOS'],
        ['137', '40137', 'BANCOPPEL'],
        ['166', '37166', 'BANCO DEL BIENESTAR'],
        ['646', '90646', 'STP'],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(): int
    {
        return DB::transaction(function () {
            $existentes = Banco::query()->pluck('clave_banxico')->all();
            $nuevos = 0;
            foreach (self::BANCOS as [$clave, $spei, $nombre]) {
                if (in_array($clave, $existentes, true)) {
                    continue;
                }
                Banco::query()->create(['clave_banxico' => $clave, 'codigo_spei' => $spei, 'nombre' => $nombre, 'nombre_corto' => $nombre]);
                $nuevos++;
            }

            if ($nuevos > 0) {
                $this->auditoria->registrar('tesoreria.bancos.catalogo_instalado', null, null, ['agregados' => $nuevos]);
            }

            return $nuevos;
        });
    }
}
