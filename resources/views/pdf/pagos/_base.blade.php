{{--
    Base de los PDF de Pagos (recibo, estado de cuenta, historial). Sin recursos externos: el logo llega
    como data URI y el QR como SVG en línea. La vista no calcula: montos ya vienen como cadena decimal.
    Variables: $marca = ['logo' => ?string, 'color' => '#RRGGBB'], $empresa = ['nombre', 'razon_social', 'rfc'],
    $titulo, $folio (opcional), $fechaDocumento, $marcaAgua (opcional, p. ej. «REIMPRESIÓN 2»).
--}}
@php($color = $marca['color'] ?? '#0f4c81')
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }}{{ !empty($folio) ? ' '.$folio : '' }}</title>
    <style>
        @page { margin: 12mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 9.5pt; line-height: 1.4; color: #0f172a;
               -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .encabezado { display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid {{ $color }}; padding-bottom: 8px; margin-bottom: 12px; }
        .encabezado .marca { display: flex; align-items: center; gap: 10px; }
        .encabezado img { max-height: 46px; max-width: 160px; }
        .encabezado .nombre { font-size: 14pt; font-weight: 700; color: {{ $color }}; }
        .encabezado .datos { font-size: 8pt; color: #475569; }
        .encabezado .doc { text-align: right; }
        .encabezado .titulo { font-size: 12pt; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; }
        .encabezado .folio { font-size: 11pt; font-weight: 700; color: {{ $color }}; }
        .encabezado .meta { font-size: 8pt; color: #475569; }
        h2 { font-size: 10pt; margin: 14px 0 5px; padding-bottom: 2px; border-bottom: 1px solid #cbd5e1; color: {{ $color }}; text-transform: uppercase; letter-spacing: .03em; }
        table { width: 100%; border-collapse: collapse; margin: 4px 0 8px; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 3px 5px; border-bottom: 1px solid #e2e8f0; vertical-align: top; text-align: left; }
        th { background: #f1f5f9; font-size: 7.5pt; text-transform: uppercase; letter-spacing: .03em; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .total td { font-weight: 700; border-top: 1.5px solid #0f172a; }
        .rejilla { display: flex; gap: 14px; }
        .rejilla > div { flex: 1; }
        .caja { border: 1px solid #cbd5e1; border-radius: 4px; padding: 8px 10px; }
        .etiqueta { font-size: 7.5pt; color: #64748b; text-transform: uppercase; letter-spacing: .03em; }
        .valor { font-weight: 700; }
        .importe { font-size: 20pt; font-weight: 800; color: {{ $color }}; }
        .letras { font-size: 9pt; font-weight: 600; }
        .nota { font-size: 7.5pt; color: #475569; }
        .alerta { border: 1.5px solid #b91c1c; color: #b91c1c; background: #fef2f2; font-weight: 700; text-align: center; padding: 5px; margin-bottom: 10px; }
        .marca-agua { position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 64pt; font-weight: 900;
                      color: rgba(185, 28, 28, .14); transform: rotate(-24deg); z-index: 0; pointer-events: none; }
        main { position: relative; z-index: 1; }
    </style>
</head>
<body>
    @if(!empty($marcaAgua))<div class="marca-agua">{{ $marcaAgua }}</div>@endif
    <header class="encabezado">
        <div class="marca">
            @if(!empty($marca['logo']))<img src="{{ $marca['logo'] }}" alt="">@endif
            <div>
                <div class="nombre">{{ $empresa['nombre'] ?? '' }}</div>
                <div class="datos">{{ $empresa['razon_social'] ?? '' }}@if(!empty($empresa['rfc'])) · RFC {{ $empresa['rfc'] }}@endif</div>
            </div>
        </div>
        <div class="doc">
            <div class="titulo">{{ $titulo }}</div>
            @if(!empty($folio))<div class="folio">{{ $folio }}</div>@endif
            <div class="meta">{{ $fechaDocumento }}</div>
        </div>
    </header>
    <main>
        @yield('contenido')
    </main>
</body>
</html>
