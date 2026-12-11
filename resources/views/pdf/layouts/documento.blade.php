{{--
    Layout base de documentos PDF de CoreLana (contratos, estados de cuenta, recibos, calendarios, convenios).
    Uso:
        @extends('pdf.layouts.documento')
        @section('contenido') ... @endsection
    Datos esperados (App\Nucleo\Documentos\EncabezadoDocumento::datos()):
        $empresa   = ['nombre_comercial', 'razon_social', 'rfc']
        $documento = ['titulo', 'folio', 'fecha', 'leyenda' (opcional)]
    Reglas: sin CDN ni recursos externos; montos ya formateados como cadena (la vista no calcula);
    numeración de páginas en el pie de Chrome (OpcionesPdf::pieEfectivo()).
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $documento['titulo'] ?? 'Documento' }}{{ !empty($documento['folio']) ? ' '.$documento['folio'] : '' }}</title>
    <style>
        /* Mismos márgenes que OpcionesPdf por defecto: el pie de Chrome (folio de página) vive en el margen inferior. */
        @page { margin: 18mm 15mm 20mm 15mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body {
            font-family: "Helvetica Neue", Helvetica, Arial, sans-serif;
            font-size: 10pt;
            line-height: 1.45;
            color: #0f172a;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .encabezado {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            border-bottom: 2px solid #0f172a;
            padding-bottom: 8px;
            margin-bottom: 14px;
        }
        .encabezado .empresa-nombre { font-size: 15pt; font-weight: 700; letter-spacing: -0.01em; }
        .encabezado .empresa-datos { font-size: 8.5pt; color: #475569; }
        .encabezado .doc { text-align: right; }
        .encabezado .doc-titulo { font-size: 12pt; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
        .encabezado .doc-meta { font-size: 8.5pt; color: #475569; }
        .leyenda {
            border: 1.5px solid #b91c1c;
            color: #b91c1c;
            background: #fef2f2;
            font-weight: 700;
            text-align: center;
            padding: 6px 10px;
            margin: 0 0 12px 0;
            font-size: 9pt;
        }
        h2 { font-size: 11pt; margin: 16px 0 6px; padding-bottom: 2px; border-bottom: 1px solid #cbd5e1; }
        h3 { font-size: 10pt; margin: 12px 0 4px; }
        p { margin: 0 0 6px; text-align: justify; }
        table { width: 100%; border-collapse: collapse; margin: 6px 0 10px; page-break-inside: auto; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 3px 5px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        th { background: #f1f5f9; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.03em; text-align: left; }
        td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tabla-datos td:first-child { width: 38%; color: #475569; }
        .tabla-compacta { font-size: 8pt; }
        .total td { font-weight: 700; border-top: 1.5px solid #0f172a; }
        .firmas { display: flex; flex-wrap: wrap; gap: 24px 40px; margin-top: 36px; page-break-inside: avoid; }
        .firma { width: 44%; text-align: center; font-size: 9pt; }
        .firma .linea { border-top: 1px solid #0f172a; margin-top: 48px; padding-top: 4px; }
        .nota { font-size: 8pt; color: #475569; }
        .salto { page-break-before: always; }
    </style>
    @stack('estilos')
</head>
<body>
    <header class="encabezado">
        <div>
            <div class="empresa-nombre">{{ $empresa['nombre_comercial'] ?? '' }}</div>
            <div class="empresa-datos">
                {{ $empresa['razon_social'] ?? '' }}@if(!empty($empresa['rfc'])) · RFC {{ $empresa['rfc'] }}@endif
            </div>
        </div>
        <div class="doc">
            <div class="doc-titulo">{{ $documento['titulo'] ?? '' }}</div>
            <div class="doc-meta">
                @if(!empty($documento['folio']))Folio <strong>{{ $documento['folio'] }}</strong> · @endif
                Fecha {{ $documento['fecha'] ?? '' }}
            </div>
        </div>
    </header>

    @if(!empty($documento['leyenda']))
        <div class="leyenda">{{ $documento['leyenda'] }}</div>
    @endif

    <main>
        @yield('contenido')
    </main>

    @if(!empty($documento['leyenda']))
        <div class="leyenda" style="margin-top:18px;">{{ $documento['leyenda'] }}</div>
    @endif
</body>
</html>
