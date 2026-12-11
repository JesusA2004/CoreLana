{{--
    Relación de gastos del periodo, agrupada por sucursal.
    Datos: EncabezadoDocumento::datos() + $relacion (GeneradorRelacionGastos::datos()).
    La vista no calcula: montos ya formateados como cadena. Los gastos CANCELADOS (rechazados,
    cancelados o reversados) se listan pero no suman.
--}}
@extends('pdf.layouts.documento')

@push('estilos')
    <style>
        .resumen { display: flex; gap: 12px; margin: 0 0 12px; }
        .resumen .dato { flex: 1; border: 1px solid #cbd5e1; border-radius: 4px; padding: 6px 10px; }
        .resumen .etiqueta { font-size: 7.5pt; color: #475569; text-transform: uppercase; letter-spacing: 0.04em; }
        .resumen .valor { font-size: 12pt; font-weight: 700; font-variant-numeric: tabular-nums; }
        .sucursal { font-size: 10.5pt; margin: 14px 0 4px; padding: 3px 6px; background: #0f172a; color: #fff; }
        .estatus { font-size: 7pt; font-weight: 700; letter-spacing: 0.03em; }
        .estatus-CANCELADO { color: #b91c1c; text-decoration: line-through; }
        .estatus-PENDIENTE { color: #a16207; }
        .estatus-AUTORIZADO { color: #1d4ed8; }
        .estatus-APLICADO { color: #15803d; }
        .concepto { max-width: 230px; }
    </style>
@endpush

@section('contenido')
    @php($r = $relacion)
    <div class="resumen">
        <div class="dato"><div class="etiqueta">Periodo</div><div class="valor">{{ $r['periodo']['desde'] }} – {{ $r['periodo']['hasta'] }}</div></div>
        <div class="dato"><div class="etiqueta">Gastos</div><div class="valor">{{ $r['gastos'] }}</div></div>
        <div class="dato"><div class="etiqueta">Monto total</div><div class="valor">{{ $r['total'] }}</div></div>
        <div class="dato"><div class="etiqueta">Pagado por la empresa</div><div class="valor">{{ $r['total_empresa'] }}</div></div>
    </div>

    @forelse($r['grupos'] as $grupo)
        <div class="sucursal">{{ $grupo['sucursal'] }} · {{ $grupo['gastos'] }} gasto(s)</div>
        <table class="tabla-compacta">
            <thead>
            <tr>
                <th>Fecha</th><th>Folio</th><th>Empleado</th><th>Categoría</th><th>Concepto</th><th>Medio</th><th>Estatus</th>
                <th class="num">Monto</th><th class="num">Empresa</th>
            </tr>
            </thead>
            <tbody>
            @foreach($grupo['filas'] as $f)
                <tr>
                    <td>{{ $f['fecha'] }}</td>
                    <td>{{ $f['folio'] }}</td>
                    <td>{{ $f['empleado'] }}</td>
                    <td>{{ $f['categoria'] }}</td>
                    <td class="concepto">{{ $f['concepto'] }}</td>
                    <td>{{ $f['medio'] }}</td>
                    <td><span class="estatus estatus-{{ $f['estatus'] }}">{{ $f['estatus'] }}</span></td>
                    <td class="num">{{ $f['total'] }}</td>
                    <td class="num">{{ $f['empresa'] }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="7">Total {{ $grupo['sucursal'] }}</td>
                <td class="num">{{ $grupo['total'] }}</td>
                <td class="num">{{ $grupo['empresa'] }}</td>
            </tr>
            </tbody>
        </table>
    @empty
        <p class="nota">No hay gastos registrados en el periodo.</p>
    @endforelse

    @if(count($r['grupos']) > 1)
        <table>
            <tr class="total"><td>Total general</td><td class="num">{{ $r['total'] }}</td><td class="num">{{ $r['total_empresa'] }}</td></tr>
        </table>
    @endif

    <p class="nota">Los gastos con estatus CANCELADO (rechazados, cancelados o reversados) se muestran tachados y no se suman.</p>

    <div class="firmas">
        <div class="firma"><div class="linea">Elaboró</div></div>
        <div class="firma"><div class="linea">Revisó</div></div>
    </div>
@endsection
