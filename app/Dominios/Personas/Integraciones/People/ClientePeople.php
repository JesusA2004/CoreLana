<?php

declare(strict_types=1);

namespace App\Dominios\Personas\Integraciones\People;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Adaptador HTTP de solo lectura de la API de integración de People (contrato people-integracion/1,
 * base /api/integracion/v1, `Authorization: Bearer ppl_int_...`). Ver docs/clientes.md («People»).
 *
 * Habilidades que debe tener el token (se conceden en People con `integraciones:clientes conceder`):
 *   catalogos:leer            /sucursales, /puestos, /departamentos
 *   colaboradores:leer        /colaboradores, /colaboradores/{id}
 *   colaboradores:identificacion  incluir=identificacion (CURP/RFC para no duplicar personas) — SENSIBLE,
 *                             nunca entra por perfil: sin ella People responde 403 habilidad_requerida
 *   movimientos:leer          /movimientos/altas, /movimientos/bajas
 *
 * Disciplina de red:
 *  - 429 limite_excedido: espera `Retry-After` (segundos o fecha HTTP; tope
 *    services.people.espera_maxima_429) y reintenta; 5xx/red: espera exponencial 300 ms·2^n;
 *    services.people.reintentos intentos en total. 4xx (401/403/404/422) no se reintentan.
 *  - ETag: las respuestas NO sensibles (catálogos, movimientos) se revalidan con If-None-Match; un 304
 *    devuelve RespuestaPeople::noModificado. Con incluir=identificacion People responde no-store sin ETag.
 *  - El cursor está firmado y ligado a los filtros: el llamador arma los filtros UNA vez y solo agrega
 *    `cursor` (cambiar filtros a media paginación da 422 parametros_invalidos).
 */
final class ClientePeople
{
    public const CONTRATO = 'people-integracion/1';

    /**
     * Filtros de /colaboradores (fijos durante toda la paginación).
     *
     * @return array<string, scalar>
     */
    public static function filtrosColaboradores(int $peopleEmpresaId, ?string $actualizadoDesde): array
    {
        return array_filter([
            'empresa_id' => $peopleEmpresaId,
            'estatus' => 'todos',
            'actualizado_desde' => $actualizadoDesde,
            'por_pagina' => max(1, min(1000, (int) config('services.people.por_pagina', 200))),
            'incluir' => 'identificacion',
        ], fn ($v) => $v !== null);
    }

    /**
     * GET /colaboradores — una página. $filtros SIEMPRE los mismos de la primera página.
     *
     * @param  array<string, scalar>  $filtros
     */
    public function paginaColaboradores(array $filtros, ?string $cursor = null): RespuestaPeople
    {
        return $this->consultar('colaboradores', $cursor === null ? $filtros : $filtros + ['cursor' => $cursor]);
    }

    /**
     * Compatibilidad: una página con los filtros estándar.
     *
     * @return array{data: list<array<string, mixed>>, siguiente_cursor: string|null, hay_mas: bool, server_time: string|null}
     */
    public function listarColaboradores(int $peopleEmpresaId, ?string $actualizadoDesde = null, ?string $cursor = null): array
    {
        $r = $this->paginaColaboradores(self::filtrosColaboradores($peopleEmpresaId, $actualizadoDesde), $cursor);

        return ['data' => $r->data, 'siguiente_cursor' => $r->siguienteCursor(), 'hay_mas' => $r->hayMas(), 'server_time' => $r->serverTime()];
    }

    /**
     * GET /colaboradores/{id}?incluir=identificacion
     *
     * @return array<string, mixed>
     */
    public function obtenerColaborador(int $id): array
    {
        $r = $this->consultar("colaboradores/{$id}", ['incluir' => 'identificacion']);

        return $r->registro ?? ($r->data[0] ?? []);
    }

    public function sucursales(int $peopleEmpresaId, ?string $actualizadoDesde = null, ?string $etag = null): RespuestaPeople
    {
        return $this->consultar('sucursales', array_filter(['empresa_id' => $peopleEmpresaId, 'actualizado_desde' => $actualizadoDesde], fn ($v) => $v !== null), $etag);
    }

    public function puestos(?string $actualizadoDesde = null, ?string $etag = null): RespuestaPeople
    {
        return $this->consultar('puestos', array_filter(['actualizado_desde' => $actualizadoDesde], fn ($v) => $v !== null), $etag);
    }

    public function departamentos(?string $actualizadoDesde = null, ?string $etag = null): RespuestaPeople
    {
        return $this->consultar('departamentos', array_filter(['actualizado_desde' => $actualizadoDesde], fn ($v) => $v !== null), $etag);
    }

    /** GET /movimientos/altas|bajas?desde&hasta (AAAA-MM-DD, rango ≤ 731 días). */
    public function movimientos(string $tipo, int $peopleEmpresaId, string $desde, string $hasta, ?string $etag = null): RespuestaPeople
    {
        $tipo = $tipo === 'bajas' ? 'bajas' : 'altas';

        return $this->consultar("movimientos/{$tipo}", ['desde' => $desde, 'hasta' => $hasta, 'empresa_id' => $peopleEmpresaId], $etag);
    }

    /**
     * @param  array<string, scalar>  $parametros
     */
    public function consultar(string $ruta, array $parametros = [], ?string $etag = null): RespuestaPeople
    {
        $token = (string) config('services.people.token');

        if ($token === '') {
            throw new ErrorPeople('People no está configurado: falta PEOPLE_API_TOKEN.', 'sin_configuracion');
        }

        $url = rtrim((string) config('services.people.base_url'), '/').'/'.ltrim($ruta, '/');
        $intentos = max(1, (int) config('services.people.reintentos', 3));

        for ($intento = 1; ; $intento++) {
            try {
                $peticion = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout((int) config('services.people.timeout', 15));

                if ($etag !== null && $etag !== '') {
                    $peticion = $peticion->withHeaders(['If-None-Match' => $etag]);
                }

                $respuesta = $peticion->get($url, $parametros);
            } catch (ConnectionException) {
                if ($intento >= $intentos) {
                    throw new ErrorPeople('No se pudo conectar con People.', 'conexion');
                }
                Sleep::for(300 * 2 ** ($intento - 1))->milliseconds();

                continue;
            }

            if ($respuesta->status() === 304) {
                return new RespuestaPeople(etag: $etag, noModificado: true);
            }

            if ($respuesta->successful()) {
                $cuerpo = $respuesta->json();
                $data = is_array($cuerpo) && is_array($cuerpo['data'] ?? null) ? $cuerpo['data'] : [];
                $esLista = array_is_list($data);
                $filas = [];
                if ($esLista) {
                    foreach ($data as $fila) {
                        if (is_array($fila)) {
                            $filas[] = self::conLlavesTexto($fila);
                        }
                    }
                }
                $etiqueta = $respuesta->header('ETag');

                return new RespuestaPeople(
                    $filas,
                    is_array($cuerpo) && is_array($cuerpo['meta'] ?? null) ? self::conLlavesTexto($cuerpo['meta']) : [],
                    $etiqueta !== '' ? $etiqueta : null,
                    registro: $esLista ? null : self::conLlavesTexto($data),
                );
            }

            if ($respuesta->status() === 429 && $intento < $intentos) {
                Sleep::for(self::esperaRetryAfter($respuesta))->seconds();

                continue;
            }

            if ($respuesta->serverError() && $intento < $intentos) {
                Sleep::for(300 * 2 ** ($intento - 1))->milliseconds();

                continue;
            }

            throw self::error($respuesta);
        }
    }

    /**
     * @param  array<mixed>  $fila
     * @return array<string, mixed>
     */
    private static function conLlavesTexto(array $fila): array
    {
        $salida = [];
        foreach ($fila as $llave => $valor) {
            $salida[(string) $llave] = $valor;
        }

        return $salida;
    }

    /** Segundos de `Retry-After` (entero o fecha HTTP), entre 1 y services.people.espera_maxima_429. */
    public static function esperaRetryAfter(Response $respuesta): int
    {
        $tope = max(1, (int) config('services.people.espera_maxima_429', 60));
        $valor = trim($respuesta->header('Retry-After'));

        if ($valor === '') {
            return min($tope, 1);
        }

        if (ctype_digit($valor)) {
            return max(1, min($tope, (int) $valor));
        }

        try {
            return max(1, min($tope, CarbonImmutable::parse($valor)->getTimestamp() - CarbonImmutable::now()->getTimestamp()));
        } catch (Throwable) {
            return min($tope, 1);
        }
    }

    private static function error(Response $respuesta): ErrorPeople
    {
        $cuerpo = $respuesta->json();
        $cuerpo = is_array($cuerpo) ? $cuerpo : [];
        $codigo = is_string($cuerpo['codigo'] ?? null) ? $cuerpo['codigo'] : match (true) {
            $respuesta->status() === 401 => 'no_autenticado',
            $respuesta->status() === 403 => 'sin_permiso',
            $respuesta->status() === 404 => 'no_encontrado',
            $respuesta->status() === 422 => 'parametros_invalidos',
            $respuesta->status() === 429 => 'limite_excedido',
            $respuesta->serverError() => 'servidor',
            default => 'error_http',
        };
        $habilidad = is_string($cuerpo['habilidad_requerida'] ?? null) ? $cuerpo['habilidad_requerida'] : null;

        $mensaje = match ($codigo) {
            'no_autenticado' => 'People rechazó el token de integración (inválido o revocado).',
            'sin_permiso' => 'El token de People no tiene la habilidad '.($habilidad ?? 'requerida').': pídela en People con «integraciones:clientes conceder».',
            'parametros_invalidos' => 'People rechazó los filtros de la consulta (cursor de otra consulta o filtros cambiados a media paginación).',
            'limite_excedido' => 'People limitó las solicitudes (429): se reintentará en la siguiente corrida.',
            'no_encontrado', 'empresa_no_encontrada', 'sucursal_no_encontrada' => 'People no encontró el recurso o la empresa no está permitida para este token.',
            'servidor' => 'People no respondió correctamente (HTTP '.$respuesta->status().').',
            default => 'Respuesta inesperada de People (HTTP '.$respuesta->status().').',
        };

        return new ErrorPeople($mensaje, $codigo, $respuesta->status(), $habilidad, is_array($cuerpo['errors'] ?? null) ? $cuerpo['errors'] : []);
    }
}
