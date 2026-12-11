{{--
    Comprobante de caja (apertura, arqueo, corte parcial, cierre, transferencias).
    Datos: EncabezadoDocumento::datos() + $comprobante (contenido congelado de comprobantes_caja.datos).
    La vista no calcula: todos los montos llegan como cadena.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    @php($c = $comprobante)
    <h2>Datos de la operación</h2>
    <table class="tabla-datos">
        <tr><td>Caja</td><td>{{ $c['caja']['codigo'] ?? '' }} · {{ $c['caja']['nombre'] ?? '' }}</td></tr>
        @if(!empty($c['sesion']))
            <tr><td>Sesión</td><td>{{ $c['sesion']['folio'] }} (fecha operativa {{ $c['sesion']['fecha_operativa'] }})</td></tr>
        @endif
        <tr><td>Emitido por</td><td>{{ $c['emitido_por']['nombre'] ?? '' }}</td></tr>
        <tr><td>Emitido en</td><td>{{ $c['emitido_en'] ?? '' }}</td></tr>
        @foreach(['entrego' => 'Entregó', 'recibe' => 'Recibe', 'recibio' => 'Recibió'] as $clave => $etiqueta)
            @if(!empty($c[$clave]['nombre']))
                <tr><td>{{ $etiqueta }}</td><td>{{ $c[$clave]['nombre'] }}</td></tr>
            @endif
        @endforeach
        @foreach(['folio_entrega' => 'Entrega', 'boveda' => 'Bóveda', 'monto_recibido' => 'Monto recibido', 'efectivo_a_entregar' => 'Efectivo a entregar', 'fondo_esperado' => 'Fondo esperado', 'fondo_contado' => 'Fondo contado', 'efectivo_esperado' => 'Efectivo esperado', 'efectivo_contado' => 'Efectivo contado', 'diferencia' => 'Diferencia', 'monto' => 'Monto', 'caja_origen' => 'Caja origen', 'caja_destino' => 'Caja destino', 'folio_transferencia' => 'Transferencia', 'motivo' => 'Motivo'] as $clave => $etiqueta)
            @if(isset($c[$clave]) && $c[$clave] !== '')
                <tr><td>{{ $etiqueta }}</td><td class="{{ in_array($clave, ['caja_origen', 'caja_destino', 'folio_transferencia', 'motivo', 'folio_entrega', 'boveda'], true) ? '' : 'num' }}">{{ $c[$clave] }}</td></tr>
            @endif
        @endforeach
    </table>

    @if(!empty($c['conteo']))
        <h2>Conteo por denominación</h2>
        <table class="tabla-compacta">
            <thead><tr><th>Tipo</th><th class="num">Denominación</th><th class="num">Piezas</th><th class="num">Importe</th></tr></thead>
            <tbody>
            @foreach($c['conteo'] as $renglon)
                <tr><td>{{ $renglon['tipo'] }}</td><td class="num">{{ $renglon['valor'] }}</td><td class="num">{{ $renglon['cantidad'] }}</td><td class="num">{{ $renglon['importe'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if(!empty($c['totales']['por_medio']))
        <h2>Totales por medio</h2>
        <table class="tabla-compacta">
            <thead><tr><th>Medio</th><th class="num">Entradas</th><th class="num">Salidas</th><th class="num">Neto</th></tr></thead>
            <tbody>
            @foreach($c['totales']['por_medio'] as $medio => $t)
                <tr><td>{{ $medio }}</td><td class="num">{{ $t['entradas'] }}</td><td class="num">{{ $t['salidas'] }}</td><td class="num">{{ $t['neto'] }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <div class="firmas">
        @foreach(($c['firmas'] ?? ['Cajero', 'Supervisor']) as $firma)
            <div class="firma"><div class="linea">{{ $firma }}</div></div>
        @endforeach
    </div>
@endsection
