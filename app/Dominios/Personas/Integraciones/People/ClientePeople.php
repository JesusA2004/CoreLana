<?php

namespace App\Dominios\Personas\Integraciones\People;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Adaptador HTTP de la API de integración de People (contrato people-integracion/1,
 * base /api/integracion/v1, auth Bearer ppl_int_...). Solo lectura.
 *
 * Habilidades del token: colaboradores:leer, colaboradores:identificacion (CURP/RFC para
 * dedupe), colaboradores:contacto (opcional), catalogos:leer.
 */
final class ClientePeople
{
    /**
     * GET /colaboradores — paginación por cursor ordenada por (actualizado_en, id).
     *
     * @return array{data: list<array<string, mixed>>, siguiente_cursor: string|null, hay_mas: bool, server_time: string|null}
     */
    public function listarColaboradores(int $peopleEmpresaId, ?string $actualizadoDesde = null, ?string $cursor = null): array
    {
        $respuesta = $this->http()->get('colaboradores', array_filter([
            'empresa_id' => $peopleEmpresaId,
            'estatus' => 'todos',
            'actualizado_desde' => $actualizadoDesde,
            'por_pagina' => (int) config('services.people.por_pagina', 200),
            'cursor' => $cursor,
            'incluir' => 'identificacion',
        ], fn ($v) => $v !== null))->throw()->json();

        $meta = $respuesta['meta'] ?? [];

        return [
            'data' => array_values($respuesta['data'] ?? []),
            'siguiente_cursor' => $meta['siguiente_cursor'] ?? null,
            'hay_mas' => (bool) ($meta['hay_mas'] ?? false),
            'server_time' => $meta['server_time'] ?? null,
        ];
    }

    /**
     * GET /colaboradores/{id}
     *
     * @return array<string, mixed>
     */
    public function obtenerColaborador(int $id): array
    {
        $respuesta = $this->http()->get("colaboradores/{$id}", ['incluir' => 'identificacion'])->throw()->json();

        return (array) ($respuesta['data'] ?? []);
    }

    private function http(): PendingRequest
    {
        $token = (string) config('services.people.token');
        if ($token === '') {
            throw new RuntimeException('People no está configurado (PEOPLE_API_TOKEN).');
        }

        return Http::baseUrl(rtrim((string) config('services.people.base_url'), '/').'/')
            ->withToken($token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout((int) config('services.people.timeout', 15))
            ->retry(
                max(1, (int) config('services.people.reintentos', 3)),
                fn (int $intento) => 300 * $intento,
                // Reintenta solo fallas transitorias: red, 5xx y 429 (límite de People).
                fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
            );
    }
}
