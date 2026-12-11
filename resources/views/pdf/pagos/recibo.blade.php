{{-- RECIBO OFICIAL de pago. Datos: fotografía inmutable de recibos.datos + marca, leyendas, qr_svg, reimpresion, reversado. --}}
@php($m = fn ($v) => \App\Nucleo\Documentos\FormatoDocumento::moneda($v))
@extends('pdf.pagos._base', [
    'titulo' => 'Recibo oficial',
    'folio' => $recibo['folio'],
    'fechaDocumento' => $fecha_hora,
    'marcaAgua' => $reimpresion !== null ? 'REIMPRESIÓN '.$reimpresion : null,
])

@section('contenido')
    @if($reversado)<div class="alerta">PAGO REVERSADO — ESTE RECIBO NO AMPARA SALDO</div>@endif
    @if($reimpresion !== null)<div class="alerta">REIMPRESIÓN {{ $reimpresion }} — el original se emitió el {{ $fecha_hora }}</div>@endif

    <div class="rejilla">
        <div class="caja">
            <div class="etiqueta">Recibimos de</div>
            <div class="valor">{{ $cliente['nombre'] ?? '—' }}</div>
            <div class="etiqueta" style="margin-top:6px">Contrato</div>
            <div class="valor">{{ $credito['numero_contrato'] }}</div>
            <div class="etiqueta" style="margin-top:6px">Sucursal</div>
            <div>{{ $sucursal ?? '—' }}</div>
        </div>
        <div class="caja">
            <div class="etiqueta">La cantidad de</div>
            <div class="importe">{{ $m($pago['monto']) }}</div>
            <div class="letras">({{ $pago['monto_letras'] }})</div>
            <div class="nota" style="margin-top:6px">Fecha valor {{ $pago['fecha_valor'] }} · Medio: {{ $pago['medio'] ?? '—' }}@if(!empty($pago['referencia_externa'])) · Ref. {{ $pago['referencia_externa'] }}@endif · Pago {{ $pago['folio'] }}</div>
        </div>
    </div>

    <h2>Aplicación del pago</h2>
    <table>
        <thead><tr><th>Concepto</th><th class="num">Importe</th></tr></thead>
        <tbody>
            @forelse($desglose as $d)
                <tr><td>{{ $d['concepto'] }}</td><td class="num">{{ $m($d['monto']) }}</td></tr>
            @empty
                <tr><td colspan="2">Sin aplicación a conceptos.</td></tr>
            @endforelse
            <tr class="total"><td>Total recibido</td><td class="num">{{ $m($pago['monto']) }}</td></tr>
        </tbody>
    </table>

    <div class="rejilla">
        <div class="caja">
            <div class="etiqueta">Saldo anterior</div><div class="valor">{{ $m($saldo['anterior']) }}</div>
            <div class="etiqueta" style="margin-top:6px">Saldo actual</div><div class="valor">{{ $m($saldo['actual']) }}</div>
            @if(($pago['saldo_a_favor'] ?? '0.00') !== '0.00')
                <div class="etiqueta" style="margin-top:6px">Saldo a favor</div><div class="valor">{{ $m($pago['saldo_a_favor']) }}</div>
            @endif
        </div>
        <div class="caja">
            <div class="etiqueta">Próximo pago</div>
            <div class="valor">{{ $proximo_pago['fecha'] ?? '—' }} @if(!empty($proximo_pago['monto'])) · {{ $m($proximo_pago['monto']) }}@endif</div>
            <div class="etiqueta" style="margin-top:6px">{{ $operador['rol'] ?? 'Registró' }}</div>
            <div>{{ $operador['nombre'] ?? '—' }}</div>
            @if(!empty($referencia_pago))
                <div class="etiqueta" style="margin-top:6px">Referencia para depósito</div>
                <div class="valor">{{ $referencia_pago }}@if(!empty($cuenta_deposito['banco'])) · {{ $cuenta_deposito['banco'] }} {{ $cuenta_deposito['clabe_enmascarada'] }}@endif</div>
            @endif
        </div>
        <div class="caja" style="flex:0 0 150px; text-align:center">
            {!! $qr_svg !!}
            <div class="nota">Valide este recibo</div>
        </div>
    </div>

    @foreach($leyendas as $leyenda)
        <p class="nota">{{ $leyenda }}</p>
    @endforeach
    <p class="nota">Recibo {{ $recibo['folio'] }} · {{ $recibo['uuid'] }}</p>
@endsection
