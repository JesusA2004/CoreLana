<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Contratos\ProveedorSms;
use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ProveedorSmsBitacora implements ProveedorSms
{
    public function nombre(): string
    {
        return 'log';
    }

    public function enviar(int $empresaId, string $telefono, string $mensaje): ResultadoEnvio
    {
        $destino = Enmascarar::telefono($telefono);
        Log::info('comunicaciones.sms.simulado', ['empresa_id' => $empresaId, 'destino' => $destino, 'longitud' => mb_strlen($mensaje)]);

        return ResultadoEnvio::enviado('log-'.Str::uuid7(), $destino);
    }
}
