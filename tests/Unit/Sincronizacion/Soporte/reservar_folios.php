<?php

/*
| Proceso hijo de la prueba de concurrencia de folios: arranca Laravel y reserva $veces bloques de $cantidad números
| (cada uno en su transacción) para la serie/ámbito dados. Imprime "desde-hasta" por línea.
| Uso: php reservar_folios.php <empresa_id> <ambito> <veces> <cantidad>
*/

use App\Dominios\Sincronizacion\Servicios\ServicioFoliosCampo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$_, $empresaId, $ambito, $veces, $cantidad] = $argv;

for ($i = 0; $i < (int) $veces; $i++) {
    [$desde, $hasta] = DB::transaction(function () use ($empresaId, $ambito, $cantidad) {
        $rango = ServicioFoliosCampo::reservarRango((int) $empresaId, 'campo_concurrencia', $ambito, '', 6, (int) $cantidad);
        usleep(random_int(0, 3000)); // mantiene el bloqueo un momento para forzar contención

        return $rango;
    });
    echo "{$desde}-{$hasta}\n";
}
