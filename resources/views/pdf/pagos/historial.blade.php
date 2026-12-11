{{-- HISTORIAL DE PAGOS del crédito (ServicioDocumentosPago::datosHistorial). --}}
@php($m = fn ($v) => \App\Nucleo\Documentos\FormatoDocumento::moneda($v))
@extends('pdf.pagos._base', [
    'titulo' => 'Historial de pagos',
    'folio' => $credito['numero_contrato'],
    'fechaDocumento' => 'Al '.$fecha,
])

@section('contenido')
    <div class="rejilla">
        <div class="caja"><div class="etiqueta">Cliente</div><div class="valor">{{ $cliente['nombre'] ?? '—' }}</div></div>
        <div class="caja"><div class="etiqueta">Monto del crédito</div><div class="valor">{{ $m($credito['monto']) }}</div></div>
        <div class="caja"><div class="etiqueta">Total pagado</div><div class="valor">{{ $m($total_pagado) }}</div></div>
        <div class="caja"><div class="etiqueta">Saldo actual</div><div class="valor">{{ $m($saldo_actual) }}</div></div>
    </div>

    <h2>Pagos</h2>
    <table>
        <thead><tr><th>Folio</th><th>Fecha valor</th><th class="num">Monto</th><th class="num">Aplicado</th><th class="num">Saldo a favor</th><th>Estado</th><th>Recibo</th><th class="num">Saldo posterior</th></tr></thead>
        <tbody>
            @forelse($pagos as $pg)
                <tr>
                    <td>{{ $pg['folio'] }}</td><td>{{ $pg['fecha_valor'] }}</td><td class="num">{{ $m($pg['monto']) }}</td>
                    <td class="num">{{ $pg['aplicado'] !== null ? $m($pg['aplicado']) : '—' }}</td>
                    <td class="num">{{ $pg['saldo_a_favor'] !== null ? $m($pg['saldo_a_favor']) : '' }}</td>
                    <td>{{ str_replace('_', ' ', $pg['estado']) }}</td><td>{{ $pg['recibo'] ?? '—' }}</td>
                    <td class="num">{{ $pg['saldo_posterior'] !== null ? $m($pg['saldo_posterior']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8">Sin pagos registrados.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p class="nota">Los pagos reversados o en revisión no se suman al total pagado.</p>
@endsection
