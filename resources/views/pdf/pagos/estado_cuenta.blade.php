{{-- ESTADO DE CUENTA del crédito (ServicioDocumentosPago::datosEstadoCuenta). --}}
@php($m = fn ($v) => \App\Nucleo\Documentos\FormatoDocumento::moneda($v))
@php($p = fn ($v) => \App\Nucleo\Documentos\FormatoDocumento::porcentaje($v))
@extends('pdf.pagos._base', [
    'titulo' => 'Estado de cuenta',
    'folio' => $credito['numero_contrato'],
    'fechaDocumento' => 'Periodo '.$periodo['desde'].' al '.$periodo['hasta'],
])

@section('contenido')
    <div class="rejilla">
        <div class="caja">
            <div class="etiqueta">Cliente</div><div class="valor">{{ $cliente['nombre'] ?? '—' }}</div>
            <div class="nota">No. cliente {{ $cliente['numero'] ?? '—' }}</div>
            <div class="etiqueta" style="margin-top:6px">Producto</div><div>{{ $credito['producto'] ?? '—' }}</div>
        </div>
        <div class="caja">
            <div class="etiqueta">Condiciones</div>
            <div>Monto {{ $m($credito['monto']) }} · {{ $credito['plazo'] }} pagos {{ $credito['frecuencia'] }}</div>
            <div>Tasa anual {{ $p($credito['tasa_anual']) }} · Moratoria {{ $p($credito['tasa_moratoria_anual']) }}</div>
            <div>Disposición {{ $credito['fecha_desembolso'] ?? '—' }} · Vencimiento {{ $credito['fecha_vencimiento'] ?? '—' }}</div>
            <div class="valor" style="margin-top:4px">CAT {{ $credito['cat'] !== null ? $credito['cat'].' %' : 'N/D' }} sin IVA. Para fines informativos y de comparación.</div>
        </div>
        <div class="caja">
            <div class="etiqueta">Saldo total al corte</div>
            <div class="importe">{{ $m($saldos['total'] ?? '0.00') }}</div>
            <div>Días de atraso: <strong>{{ $saldos['dias_atraso'] ?? 0 }}</strong></div>
            <div>Fecha de corte {{ $periodo['fecha_corte'] }}</div>
        </div>
    </div>

    @if($saldos !== null)
    <h2>Saldos por concepto</h2>
    <table>
        <thead><tr><th>Capital</th><th>Interés</th><th>IVA interés</th><th>Moratorio</th><th>IVA moratorio</th><th>Cargos</th><th>Seguros</th><th>Total</th><th>Saldo a favor</th></tr></thead>
        <tbody><tr>
            <td class="num">{{ $m($saldos['capital']) }}</td><td class="num">{{ $m($saldos['interes']) }}</td><td class="num">{{ $m($saldos['iva_interes']) }}</td>
            <td class="num">{{ $m($saldos['moratorio']) }}</td><td class="num">{{ $m($saldos['iva_moratorio']) }}</td><td class="num">{{ $m($saldos['cargos']) }}</td>
            <td class="num">{{ $m($saldos['seguros']) }}</td><td class="num"><strong>{{ $m($saldos['total']) }}</strong></td><td class="num">{{ $m($saldos['saldo_a_favor']) }}</td>
        </tr></tbody>
    </table>
    @endif

    <h2>Movimientos del periodo</h2>
    <table>
        <thead><tr><th>Fecha</th><th>Descripción</th><th class="num">Cargo</th><th class="num">Abono</th><th class="num">Saldo</th></tr></thead>
        <tbody>
            <tr><td>{{ $periodo['desde'] }}</td><td>Saldo inicial</td><td></td><td></td><td class="num">{{ $m($saldo_inicial) }}</td></tr>
            @foreach($movimientos as $mv)
                <tr>
                    <td>{{ $mv['fecha'] }}</td>
                    <td>{{ $mv['descripcion'] }}@if($mv['saldo_a_favor'] !== null) <span class="nota">(saldo a favor {{ $m($mv['saldo_a_favor']) }})</span>@endif</td>
                    <td class="num">{{ $mv['cargo'] !== null ? $m($mv['cargo']) : '' }}</td>
                    <td class="num">{{ $mv['abono'] !== null ? $m($mv['abono']) : '' }}</td>
                    <td class="num">{{ $m($mv['saldo']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Calendario de pagos</h2>
    <table>
        <thead><tr><th>#</th><th>Vencimiento</th><th class="num">Programado</th><th class="num">Pagado</th><th class="num">Saldo</th><th>Estado</th><th class="num">Días atraso</th></tr></thead>
        <tbody>
            @foreach($cuotas as $c)
                <tr><td>{{ $c['numero'] }}</td><td>{{ $c['fecha_vencimiento'] }}</td><td class="num">{{ $m($c['programado']) }}</td><td class="num">{{ $m($c['pagado']) }}</td>
                    <td class="num">{{ $m($c['saldo']) }}</td><td>{{ $c['estado'] }}</td><td class="num">{{ $c['dias_atraso'] }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <div class="rejilla">
        <div class="caja">
            <div class="etiqueta">Próximos vencimientos</div>
            @forelse($proximos_vencimientos as $c)
                <div>Pago {{ $c['numero'] }} · {{ $c['fecha_vencimiento'] }} · <strong>{{ $m($c['saldo']) }}</strong></div>
            @empty
                <div>Sin vencimientos pendientes.</div>
            @endforelse
        </div>
        <div class="caja">
            <div class="etiqueta">Dónde pagar</div>
            @if(!empty($deposito['banco']))
                <div>{{ $deposito['banco'] }} · CLABE {{ $deposito['clabe_enmascarada'] }}</div>
                @if(!empty($deposito['beneficiario']))<div>Beneficiario {{ $deposito['beneficiario'] }}</div>@endif
                @if(!empty($deposito['convenio']))<div>Convenio {{ $deposito['convenio'] }}</div>@endif
            @else
                <div>Acuda a su sucursal.</div>
            @endif
            @if(!empty($deposito['referencia']))<div class="valor">Referencia: {{ $deposito['referencia'] }}</div>@endif
        </div>
    </div>

    <h2>Avisos</h2>
    @if(!empty($une))<p class="nota"><strong>UNE:</strong> {{ $une }}</p>@endif
    @foreach($leyendas as $leyenda)
        <p class="nota">{{ $leyenda }}</p>
    @endforeach
@endsection
