{{-- Parcial compartido por convenio y simulación: créditos anteriores, saldos, condiciones nuevas, comparativo y tabla. --}}
<h2>Créditos involucrados (condiciones anteriores)</h2>
<table class="tabla-compacta">
    <thead>
        <tr><th>Contrato</th><th>Estado</th><th class="num">Tasa anual</th><th>Frecuencia</th><th class="num">Cuotas</th><th class="num">Pendientes</th><th class="num">Cuota</th><th class="num">Saldo capital</th><th class="num">Días vencido</th></tr>
    </thead>
    <tbody>
    @foreach($anteriores as $a)
        <tr><td>{{ $a['numero_contrato'] }}</td><td>{{ $a['estado'] }}</td><td class="num">{{ $a['tasa'] }}</td><td>{{ $a['frecuencia'] }}</td><td class="num">{{ $a['cuotas'] }}</td><td class="num">{{ $a['cuotas_pendientes'] }}</td><td class="num">{{ $a['cuota'] }}</td><td class="num">{{ $a['saldo_capital'] }}</td><td class="num">{{ $a['dias_vencido'] }}</td></tr>
    @endforeach
    </tbody>
</table>

<h2>Saldo actual por concepto</h2>
@foreach($saldos as $sc)
    <table class="tabla-datos">
        <tr><td colspan="2"><strong>{{ $sc['numero_contrato'] }}</strong></td></tr>
        @foreach($sc['conceptos'] as $concepto => $monto)
            <tr><td>{{ str_replace('_', ' ', $concepto) }}</td><td class="num">{{ $monto }}</td></tr>
        @endforeach
        <tr class="total"><td>Total para liquidar a la fecha</td><td class="num">{{ $sc['liquidacion'] }}</td></tr>
    </table>
@endforeach

<h2>Condiciones nuevas</h2>
<table class="tabla-datos">
    @if($nuevas['plazo'])<tr><td>Plazo</td><td>{{ $nuevas['plazo'] }} pagos {{ $nuevas['frecuencia'] }}</td></tr>@endif
    @if($nuevas['tasa'])<tr><td>Tasa anual</td><td>{{ $nuevas['tasa'] }}</td></tr>@endif
    @if($nuevas['cuota'])<tr><td>Pago periódico</td><td>{{ $nuevas['cuota'] }}</td></tr>@endif
    <tr><td>Nuevo saldo de capital</td><td>{{ $nuevas['nuevo_principal'] }}</td></tr>
    <tr><td>Intereses capitalizados</td><td>{{ $nuevas['capitalizado'] }}</td></tr>
    @if($nuevas['remanente'])<tr><td>Saldo exigible no capitalizado</td><td>{{ $nuevas['remanente'] }}</td></tr>@endif
    @if($nuevas['dinero_nuevo'])<tr><td>Dinero nuevo</td><td>{{ $nuevas['dinero_nuevo'] }}</td></tr>@endif
    @if($nuevas['monto_condonacion'])<tr><td>Quita (condonación)</td><td>{{ $nuevas['monto_condonacion'] }}</td></tr>@endif
</table>

<h2>Comparativo</h2>
<table class="tabla-datos">
    <tr><td>Costo restante sin cambios</td><td class="num">{{ $comparativo['costo_anterior'] }}</td></tr>
    <tr><td>Costo total con las nuevas condiciones</td><td class="num">{{ $comparativo['costo_nuevo'] }}</td></tr>
    <tr class="total"><td>{{ $comparativo['diferencia_es_ahorro'] ? 'Ahorro para el cliente' : 'Costo adicional para el cliente' }}</td><td class="num">{{ $comparativo['diferencia'] }}</td></tr>
    <tr><td>CAT anterior / CAT nuevo (sin IVA, informativo)</td><td class="num">{{ $comparativo['cat_anterior'] }} / {{ $comparativo['cat_nuevo'] }}</td></tr>
</table>

@if(count($tabla) > 0)
    <h2>Tabla de amortización</h2>
    <table class="tabla-compacta">
        <thead>
            <tr><th class="num">#</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">IVA</th><th class="num">Otros</th><th class="num">Total</th><th class="num">Saldo</th></tr>
        </thead>
        <tbody>
        @foreach($tabla as $r)
            <tr><td class="num">{{ $r['numero'] }}</td><td>{{ $r['fecha'] }}</td><td class="num">{{ $r['capital'] }}</td><td class="num">{{ $r['interes'] }}</td><td class="num">{{ $r['iva'] }}</td><td class="num">{{ $r['otros'] }}</td><td class="num">{{ $r['total'] }}</td><td class="num">{{ $r['saldo'] }}</td></tr>
        @endforeach
        @if($totales)
            <tr class="total"><td></td><td>Totales</td><td class="num">{{ $totales['capital'] }}</td><td class="num">{{ $totales['interes'] }}</td><td class="num">{{ $totales['iva_interes'] }}</td><td class="num">{{ $totales['otros'] }}</td><td class="num">{{ $totales['total'] }}</td><td></td></tr>
        @endif
        </tbody>
    </table>
@endif
