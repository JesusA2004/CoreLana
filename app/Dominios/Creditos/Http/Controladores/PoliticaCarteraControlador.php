<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Controladores;

use App\Dominios\Creditos\Enums\UsoSaldoAFavor;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Creditos\Modelos\PoliticaCarteraCredito;
use App\Dominios\Creditos\Permisos;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\PoliticasCartera;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Política de cartera (empresa o producto) y aplicación a solicitud del saldo a favor.
 */
final class PoliticaCarteraControlador extends ControladorCreditos
{
    public function show(Request $request, PoliticasCartera $politicas): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_CARTERA_VER);
        $d = $request->validate(['producto' => ['sometimes', 'uuid']]);
        $productoId = isset($d['producto']) ? $this->productoId($d['producto']) : null;

        return response()->json(['data' => self::politica($politicas->deProducto($productoId), $d['producto'] ?? null)]);
    }

    public function update(Request $request, PoliticasCartera $politicas): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::POLITICA_CARTERA_CONFIGURAR);
        $d = $request->validate([
            'producto' => ['sometimes', 'nullable', 'uuid'],
            'dias_traspaso_vencida' => ['sometimes', 'integer', 'between:1,3650'],
            'uso_saldo_a_favor' => ['sometimes', Rule::enum(UsoSaldoAFavor::class)],
            'regreso_vigente_requiere_pago_sostenido' => ['sometimes', 'boolean'],
            'pago_sostenido_periodos' => ['sometimes', 'integer', 'between:0,60'],
            'pago_sostenido_porcentaje_capital' => ['sometimes', 'string', 'regex:/^(0(\.\d{1,12})?|1(\.0{1,12})?)$/'],
            'pago_sostenido_modo' => ['sometimes', Rule::in(PoliticaCarteraCredito::MODOS)],
        ]);
        $productoUuid = $d['producto'] ?? null;
        $productoId = $productoUuid !== null ? $this->productoId($productoUuid) : null;
        unset($d['producto']);

        return response()->json(['data' => self::politica($politicas->configurar($productoId, $d, $usuario), $productoUuid)]);
    }

    /** Aplica a solicitud el saldo a favor a las cuotas exigibles (y, si se pide, a las siguientes). Idempotency-Key. */
    public function aplicarSaldoAFavor(Request $request, string $credito, ServicioCredito $servicio): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $usuario = $this->autorizar($request, Permisos::SALDO_FAVOR_APLICAR, $c);
        $d = $request->validate(['incluir_futuras' => ['sometimes', 'boolean']]);

        return $this->idempotente($request, 'creditos.saldo_favor', $d + ['credito' => $c->uuid], function () use ($c, $d, $usuario, $servicio) {
            $r = $servicio->aplicarSaldoAFavor($c->uuid, app(FechaNegocio::class)->hoy(), $usuario, (string) Str::uuid7(), (bool) ($d['incluir_futuras'] ?? false))
                ?? throw new ErrorCredito('sin_saldo_a_favor_aplicable', 'El crédito no tiene saldo a favor o no hay adeudo al cual aplicarlo.', [], 409);

            return [$r->aArreglo(), MovimientoCredito::query()->where('uuid', $r->movimientoUuid)->firstOrFail()];
        });
    }

    private function productoId(string $uuid): int
    {
        $id = ProductoCrediticio::query()->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorCredito('producto_no_encontrado', 'El producto no existe en la empresa.', [], 404);
    }

    /** @return array<string, mixed> */
    private static function politica(PoliticaCarteraCredito $p, ?string $productoUuid): array
    {
        return [
            'uuid' => $p->exists ? $p->uuid : null,
            'producto_uuid' => $productoUuid,
            'origen' => $p->exists ? ($p->producto_crediticio_id !== null ? 'producto' : 'empresa') : 'por_defecto',
            'dias_traspaso_vencida' => $p->dias_traspaso_vencida,
            'uso_saldo_a_favor' => $p->uso_saldo_a_favor->value,
            'regreso_vigente_requiere_pago_sostenido' => $p->regreso_vigente_requiere_pago_sostenido,
            'pago_sostenido_periodos' => $p->pago_sostenido_periodos,
            'pago_sostenido_porcentaje_capital' => (string) $p->pago_sostenido_porcentaje_capital,
            'pago_sostenido_modo' => $p->pago_sostenido_modo,
        ];
    }
}
