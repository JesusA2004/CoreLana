{{--
    Comprobante de desembolso.
    Datos: EncabezadoDocumento::datos() + $comprobante (GeneradorDocumentosDesembolso::datosComprobante()).
    La vista no calcula: todos los montos llegan formateados como cadena.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    @php($c = $comprobante)
    <h2>Crédito</h2>
    <table class="tabla-datos">
        <tr><td>Contrato</td><td>{{ $c['credito']['numero_contrato'] }}</td></tr>
        <tr><td>Cliente</td><td>{{ $c['cliente']['nombre'] }}@if(!empty($c['cliente']['numero'])) ({{ $c['cliente']['numero'] }})@endif</td></tr>
        @if(!empty($c['credito']['producto']))
            <tr><td>Producto</td><td>{{ $c['credito']['producto'] }}</td></tr>
        @endif
        <tr><td>Plazo</td><td>{{ $c['credito']['plazo'] }}</td></tr>
        <tr><td>Tasa anual</td><td>{{ $c['credito']['tasa_anual'] }}</td></tr>
        <tr><td>Solicitud de desembolso</td><td>{{ $c['solicitud_folio'] }}</td></tr>
    </table>

    <h2>Entrega</h2>
    <table class="tabla-datos">
        <tr><td>Método</td><td>{{ $c['metodo'] }}</td></tr>
        @if(!empty($c['medio']))<tr><td>Medio</td><td>{{ $c['medio'] }}</td></tr>@endif
        @if(!empty($c['beneficiario']))<tr><td>Beneficiario</td><td>{{ $c['beneficiario'] }}</td></tr>@endif
        @if(!empty($c['clabe']))<tr><td>CLABE</td><td>{{ $c['clabe'] }}</td></tr>@endif
        @if(!empty($c['referencia']))<tr><td>Referencia</td><td>{{ $c['referencia'] }}</td></tr>@endif
        @if(!empty($c['clave_rastreo']))<tr><td>Clave de rastreo</td><td>{{ $c['clave_rastreo'] }}</td></tr>@endif
        <tr><td>Fecha valor</td><td>{{ $c['fecha_valor'] }}</td></tr>
        @if(!empty($c['operado_por']))<tr><td>Operó</td><td>{{ $c['operado_por'] }}</td></tr>@endif
    </table>

    <h2>Desglose</h2>
    <table class="tabla-compacta">
        <thead><tr><th>Concepto</th><th class="num">Importe</th><th class="num">IVA</th><th class="num">Total</th></tr></thead>
        <tbody>
            <tr><td>Monto del crédito</td><td class="num"></td><td class="num"></td><td class="num">{{ $c['monto_credito'] }}</td></tr>
            @foreach($c['descuentos'] as $d)
                <tr><td>(−) {{ $d['descripcion'] }}</td><td class="num">{{ $d['monto'] }}</td><td class="num">{{ $d['iva'] }}</td><td class="num">{{ $d['total'] }}</td></tr>
            @endforeach
            <tr><td>Total de descuentos</td><td class="num"></td><td class="num"></td><td class="num">{{ $c['total_descuentos'] }}</td></tr>
            <tr class="total"><td>Neto entregado</td><td class="num"></td><td class="num"></td><td class="num">{{ $c['neto'] }}</td></tr>
        </tbody>
    </table>
    <p><strong>Monto del crédito:</strong> ({{ $c['monto_credito_letra'] }})</p>
    <p><strong>Neto entregado:</strong> ({{ $c['neto_letra'] }})</p>

    <div class="firmas">
        @foreach($c['firmas'] as $firma)
            <div class="firma"><div class="linea">{{ $firma }}</div></div>
        @endforeach
    </div>
@endsection
