{{--
    Plantilla de EJEMPLO de contrato de crédito (PlantillaContrato::VISTA_EJEMPLO).
    No es un texto legal: el layout muestra "Plantilla de ejemplo — requiere revisión legal"
    arriba y abajo, y OpcionesPdf la repite en el pie de cada página.
    Datos: $contrato, $titular, $avales, $condiciones (RegistroCondicionesAprobadas::aArreglo), $empresa, $documento.
--}}
@php($f = \App\Nucleo\Documentos\FormatoDocumento::class)
@extends('pdf.layouts.documento')

@section('contenido')
    <h2>Partes</h2>
    <table class="tabla-datos">
        <tr><td>Acreditante</td><td>{{ $empresa['razon_social'] ?? $empresa['nombre_comercial'] ?? '' }}</td></tr>
        <tr><td>Acreditado</td><td>{{ $titular['nombre'] }}</td></tr>
        @foreach ($avales as $aval)
            <tr><td>{{ $aval['tipo'] === 'obligado_solidario' ? 'Obligado solidario' : 'Aval' }}</td><td>{{ $aval['nombre'] }}</td></tr>
        @endforeach
        <tr><td>Solicitud</td><td>{{ $contrato['solicitud_folio'] }}</td></tr>
        <tr><td>Producto</td><td>{{ $contrato['producto'] }}</td></tr>
        <tr><td>Sucursal</td><td>{{ $contrato['sucursal'] }}</td></tr>
        @if (!empty($contrato['numero_reca']))
            <tr><td>Registro RECA</td><td>{{ $contrato['numero_reca'] }}</td></tr>
        @endif
    </table>

    <h2>Condiciones del crédito</h2>
    <table class="tabla-datos">
        <tr><td>Monto del crédito</td><td class="num">{{ $f::moneda($condiciones['monto']) }}</td></tr>
        <tr><td>Monto neto a recibir</td><td class="num">{{ $f::moneda($condiciones['desembolso_neto']) }}</td></tr>
        <tr><td>Plazo</td><td class="num">{{ $condiciones['plazo'] }} pagos {{ $condiciones['frecuencia'] }}es</td></tr>
        <tr><td>Tasa de interés ordinaria anual</td><td class="num">{{ $f::porcentaje($condiciones['tasa_anual']) }}</td></tr>
        <tr><td>Tasa moratoria anual</td><td class="num">{{ $f::porcentaje($condiciones['tasa_moratoria_anual']) }}</td></tr>
        <tr><td>Pago periódico</td><td class="num">{{ $f::moneda($condiciones['cuota_nivelada']) }}</td></tr>
        <tr><td>Monto total a pagar</td><td class="num">{{ $f::moneda($condiciones['total_pagos']) }}</td></tr>
        <tr><td>CAT (sin IVA, informativo)</td><td class="num">{{ $condiciones['cat_porcentaje'] !== null ? $f::numero($condiciones['cat_porcentaje'], 1).' %' : '—' }}</td></tr>
        <tr><td>Fecha estimada de disposición</td><td class="num">{{ $condiciones['fecha_desembolso_estimada'] }}</td></tr>
    </table>
    @if (!empty($condiciones['nota_cat']))
        <p class="nota">{{ $condiciones['nota_cat'] }}</p>
    @endif

    @if (!empty($condiciones['conceptos']))
        <h3>Comisiones y accesorios</h3>
        <table class="tabla-compacta">
            <thead><tr><th>Concepto</th><th>Momento</th><th class="num">Monto inicial</th><th class="num">IVA</th></tr></thead>
            <tbody>
            @foreach ($condiciones['conceptos'] as $c)
                <tr><td>{{ $c['nombre'] }}</td><td>{{ $c['momento'] }}</td><td class="num">{{ $f::moneda($c['monto_inicial']) }}</td><td class="num">{{ $f::moneda($c['iva_inicial']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>Cláusulas (texto de ejemplo)</h2>
    <p><strong>Primera.</strong> Texto ilustrativo. Sustituya esta plantilla por el contrato revisado por el área legal y registrado ante la autoridad que corresponda.</p>
    <p><strong>Segunda.</strong> Las fechas de pago definitivas se calculan con la fecha real de disposición; la tabla siguiente es preliminar.</p>

    <h2 class="salto">Tabla de amortización preliminar</h2>
    <table class="tabla-compacta">
        <thead>
        <tr><th class="num">#</th><th>Vencimiento</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">IVA</th><th class="num">Accesorios</th><th class="num">Pago</th><th class="num">Saldo</th></tr>
        </thead>
        <tbody>
        @foreach ($condiciones['tabla_preliminar'] ?? [] as $q)
            <tr>
                <td class="num">{{ $q['numero'] }}</td>
                <td>{{ $q['fecha_vencimiento'] }}</td>
                <td class="num">{{ $f::numero($q['capital']) }}</td>
                <td class="num">{{ $f::numero($q['interes']) }}</td>
                <td class="num">{{ $f::numero($q['iva_interes']) }}</td>
                <td class="num">{{ $f::numero($q['conceptos']) }}</td>
                <td class="num">{{ $f::numero($q['total']) }}</td>
                <td class="num">{{ $f::numero($q['saldo_final']) }}</td>
            </tr>
        @endforeach
        <tr class="total">
            <td colspan="2">Totales</td>
            <td class="num">{{ $f::numero($condiciones['total_capital']) }}</td>
            <td class="num">{{ $f::numero($condiciones['total_interes']) }}</td>
            <td class="num">{{ $f::numero($condiciones['total_iva']) }}</td>
            <td class="num">{{ $f::numero($condiciones['total_conceptos']) }}</td>
            <td class="num">{{ $f::numero($condiciones['total_pagos']) }}</td>
            <td></td>
        </tr>
        </tbody>
    </table>

    <div class="firmas">
        <div class="firma"><div class="linea">{{ $titular['nombre'] }}<br>Acreditado</div></div>
        @foreach ($avales as $aval)
            <div class="firma"><div class="linea">{{ $aval['nombre'] }}<br>{{ $aval['tipo'] === 'obligado_solidario' ? 'Obligado solidario' : 'Aval' }}</div></div>
        @endforeach
        <div class="firma"><div class="linea">{{ $empresa['razon_social'] ?? $empresa['nombre_comercial'] ?? '' }}<br>Acreditante</div></div>
    </div>
@endsection
