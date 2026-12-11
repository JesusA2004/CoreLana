{{--
    Convenio de reestructura / renovación / refinanciamiento / unificación / quita.
    Datos: EncabezadoDocumento::datos() + DocumentosReestructura::datos() + $clausulas (texto plano ya
    sustituido con marcadores de lista blanca; se escapa aquí). La vista no calcula.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    <table class="tabla-datos">
        <tr><td>Folio</td><td>{{ $solicitud['folio'] }}</td></tr>
        <tr><td>Cliente</td><td>{{ $solicitud['cliente'] }}</td></tr>
        <tr><td>Operación</td><td>{{ $solicitud['tipo_etiqueta'] }}</td></tr>
        <tr><td>Fecha efectiva</td><td>{{ $solicitud['fecha_efectiva'] }}</td></tr>
    </table>

    @include('pdf.reestructuras._comparativo')

    <h2>Cláusulas</h2>
    @foreach($clausulas as $clausula)
        <p>{{ $clausula }}</p>
    @endforeach

    <div class="firmas">
        <div class="firma"><div class="linea"></div>{{ $solicitud['cliente'] }}<br>EL CLIENTE</div>
        <div class="firma"><div class="linea"></div>{{ $empresa['razon_social'] }}<br>REPRESENTANTE LEGAL</div>
    </div>
@endsection
