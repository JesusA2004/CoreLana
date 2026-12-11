{{--
    Convenio de pago (Cobranza). Vista con espacio de nombres `cobranza::convenio` (registrado por ServicioConvenios).
    Datos: EncabezadoDocumento::datos() + $convenio (montos ya formateados como cadena; la vista no calcula).
    Un convenio NO modifica el contrato de crédito: es un compromiso de pago adicional.
--}}
@extends('pdf.layouts.documento')

@section('contenido')
    @php($c = $convenio)
    <h2>Datos del convenio</h2>
    <table class="tabla-datos">
        <tr><td>Folio</td><td>{{ $c['folio'] }}</td></tr>
        <tr><td>Contrato de crédito</td><td>{{ $c['numero_contrato'] }}</td></tr>
        <tr><td>Cliente</td><td>{{ $c['cliente'] }}</td></tr>
        <tr><td>Monto total convenido</td><td class="num">{{ $c['monto_total'] }}</td></tr>
        <tr><td>Número de pagos</td><td class="num">{{ $c['numero_pagos'] }}</td></tr>
        <tr><td>Motivo</td><td>{{ $c['motivo'] }}</td></tr>
        <tr><td>Elaboró</td><td>{{ $c['creado_por'] }}</td></tr>
        <tr><td>Autorizó</td><td>{{ $c['autorizado_por'] }} {{ $c['autorizado_en'] }}</td></tr>
    </table>

    <h2>Calendario de pagos acordado</h2>
    <table class="tabla-compacta">
        <thead><tr><th class="num">No.</th><th>Fecha</th><th class="num">Monto</th></tr></thead>
        <tbody>
        @foreach($c['pagos'] as $p)
            <tr><td class="num">{{ $p['numero'] }}</td><td>{{ $p['fecha'] }}</td><td class="num">{{ $p['monto'] }}</td></tr>
        @endforeach
        </tbody>
    </table>

    <h2>Condiciones</h2>
    <p>El cliente se compromete a realizar los pagos en las fechas indicadas. Se considera cumplido cada pago cuando la
        suma de lo pagado desde la firma cubre los pagos acordados hasta esa fecha, con una tolerancia de
        {{ $c['dias_tolerancia'] }} día(s). El incumplimiento de cualquier pago da por terminado el convenio.</p>
    <p>Este convenio no modifica las condiciones del contrato de crédito: los pagos se aplican conforme al orden de
        prelación pactado en el contrato y los intereses y cargos siguen corriendo en sus términos.</p>

    <div class="firmas">
        <div class="firma"><div class="linea">Cliente</div></div>
        <div class="firma"><div class="linea">Por la empresa</div></div>
    </div>
@endsection
