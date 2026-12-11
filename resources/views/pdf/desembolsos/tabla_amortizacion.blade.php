{{--
    Tabla de amortización definitiva (calendario vigente generado por Créditos con la fecha real de desembolso).
    Datos: EncabezadoDocumento::datos() + $tabla (GeneradorDocumentosDesembolso::datosTabla()). La vista no calcula.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    @php($t = $tabla)
    <table class="tabla-datos">
        <tr><td>Contrato</td><td>{{ $t['numero_contrato'] }}</td></tr>
        <tr><td>Cliente</td><td>{{ $t['cliente'] }}</td></tr>
        <tr><td>Monto financiado</td><td>{{ $t['monto'] }}</td></tr>
        <tr><td>Tasa anual</td><td>{{ $t['tasa_anual'] }}</td></tr>
        <tr><td>Plazo</td><td>{{ $t['plazo'] }} pagos ({{ $t['frecuencia'] }})</td></tr>
        <tr><td>Fecha de desembolso</td><td>{{ $t['fecha_desembolso'] }}</td></tr>
    </table>

    <table class="tabla-compacta">
        <thead>
            <tr><th class="num">#</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">IVA</th><th class="num">Cargos</th><th class="num">Total</th><th class="num">Saldo</th></tr>
        </thead>
        <tbody>
        @foreach($t['renglones'] as $r)
            <tr><td class="num">{{ $r['numero'] }}</td><td>{{ $r['fecha'] }}</td><td class="num">{{ $r['capital'] }}</td><td class="num">{{ $r['interes'] }}</td><td class="num">{{ $r['iva'] }}</td><td class="num">{{ $r['cargos'] }}</td><td class="num">{{ $r['total'] }}</td><td class="num">{{ $r['saldo'] }}</td></tr>
        @endforeach
            <tr class="total"><td></td><td>Totales</td><td class="num">{{ $t['totales']['capital'] }}</td><td class="num">{{ $t['totales']['interes'] }}</td><td class="num">{{ $t['totales']['iva'] }}</td><td class="num">{{ $t['totales']['cargos'] }}</td><td class="num">{{ $t['totales']['total'] }}</td><td></td></tr>
        </tbody>
    </table>
    <p class="nota">Las fechas de pago se calcularon a partir de la fecha real de desembolso. Los pagos anticipados y moratorios se rigen por el contrato.</p>
@endsection
