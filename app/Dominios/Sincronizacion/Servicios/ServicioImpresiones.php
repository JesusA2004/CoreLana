<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bitácora de impresiones y reimpresiones de comprobantes en campo (ADR 0007). Idempotente por
 * (empresa, dispositivo, uuid_cliente); inmutable. Una impresión original (numero_reimpresion = 0, no fallida)
 * con folio de un bloque del dispositivo registra además el uso del folio.
 */
final class ServicioImpresiones
{
    /** @var array<string, list<string>> */
    public const REGLAS = [
        'uuid_cliente' => ['required', 'uuid'],
        'folio' => ['nullable', 'string', 'max:80'],
        'tipo_comprobante' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
        'numero_reimpresion' => ['nullable', 'integer', 'min:0', 'max:999'],
        'resultado' => ['nullable', 'in:impreso,fallido,enviado_digital'],
        'impreso_en' => ['required', 'date'],
        'operacion_uuid_cliente' => ['nullable', 'uuid'],
        'impresora' => ['nullable', 'string', 'max:100'],
    ];

    public function __construct(private readonly ServicioFoliosCampo $folios) {}

    /**
     * @param  array<string, mixed>  $datos  validado con REGLAS
     * @return array{uuid_cliente: string, servidor_uuid: string, estado: string}
     */
    public function registrar(User $usuario, Dispositivo $dispositivo, array $datos): array
    {
        $uuidCliente = strtolower((string) $datos['uuid_cliente']);
        $reimpresion = (int) ($datos['numero_reimpresion'] ?? 0);
        $resultado = (string) ($datos['resultado'] ?? 'impreso');
        $folio = isset($datos['folio']) && $datos['folio'] !== '' ? (string) $datos['folio'] : null;
        $operacion = isset($datos['operacion_uuid_cliente']) ? strtolower((string) $datos['operacion_uuid_cliente']) : null;

        return DB::transaction(function () use ($usuario, $dispositivo, $datos, $uuidCliente, $reimpresion, $resultado, $folio, $operacion): array {
            $insertada = DB::selectOne(
                'INSERT INTO bitacora_impresiones (uuid, empresa_id, dispositivo_id, usuario_id, uuid_cliente, folio, tipo_comprobante, numero_reimpresion,
                    resultado, operacion_uuid_cliente, impresora, impreso_en, recibido_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (empresa_id, dispositivo_id, uuid_cliente) DO NOTHING RETURNING uuid',
                [
                    (string) Str::uuid7(), $dispositivo->empresa_id, $dispositivo->id, $usuario->id, $uuidCliente, $folio, (string) $datos['tipo_comprobante'],
                    $reimpresion, $resultado, $operacion, $datos['impresora'] ?? null, CarbonImmutable::parse((string) $datos['impreso_en']), CarbonImmutable::now(),
                ]
            );

            if ($insertada === null) {
                $uuid = (string) DB::table('bitacora_impresiones')->where('dispositivo_id', $dispositivo->id)->where('uuid_cliente', $uuidCliente)->value('uuid');

                return ['uuid_cliente' => $uuidCliente, 'servidor_uuid' => $uuid, 'estado' => 'repetida'];
            }

            if ($folio !== null && $reimpresion === 0 && $resultado !== 'fallido') {
                $this->folios->registrarUsoDesdeImpresion($dispositivo, $folio, (string) $datos['tipo_comprobante'], $operacion, (string) $datos['impreso_en']);
            }

            return ['uuid_cliente' => $uuidCliente, 'servidor_uuid' => (string) $insertada->uuid, 'estado' => 'registrada'];
        });
    }
}
