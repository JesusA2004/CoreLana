{{--
    Simulación comparativa (antes vs después) para el cliente. Datos de la simulación inmutable.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    <table class="tabla-datos">
        <tr><td>Solicitud</td><td>{{ $solicitud['folio'] }} — {{ $solicitud['tipo_etiqueta'] }}</td></tr>
        <tr><td>Cliente</td><td>{{ $solicitud['cliente'] }}</td></tr>
        <tr><td>Fecha de cálculo</td><td>{{ $solicitud['fecha_efectiva'] }}</td></tr>
        <tr><td>Total para liquidar a la fecha</td><td>{{ $comparativo['total_liquidacion'] }}</td></tr>
    </table>

    @include('pdf.reestructuras._comparativo')

    <p class="nota">Los importes se calcularon a la fecha indicada; los pagos, cargos o moratorios posteriores modifican el resultado. El CAT se presenta sin IVA, para fines informativos y de comparación.</p>
@endsection
