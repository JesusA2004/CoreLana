{{--
    Reporte tabular de CoreLana (motor de reportes, dominio Reportes). Datos YA formateados (texto): la vista no calcula.
    $empresa  = ['nombre_comercial', 'razon_social', 'rfc']
    $marca    = ['color' => '#0F766E', 'logo' => data URI opcional]
    $reporte  = ['titulo', 'subtitulo', 'generado_en', 'generado_por', 'filtros' => [[etiqueta, valor]], 'filas']
    $columnas = [['encabezado', 'num' => bool]]
    $bloques  = [[ ['tipo' => fila|grupo|subtotal|total, 'celdas' => [['texto','num']], 'etiqueta', 'nivel'] ]]
    Sin recursos externos (el logo llega como data URI). Pie con «Página X de Y»: OpcionesPdf.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $reporte['titulo'] }}</title>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 7.5pt; color: #0f172a;
               -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .marca { display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid {{ $marca['color'] }}; padding-bottom: 6px; margin-bottom: 8px; }
        .marca img { max-height: 34px; max-width: 160px; margin-right: 10px; }
        .marca .empresa { display: flex; align-items: center; }
        .marca .nombre { font-size: 13pt; font-weight: 700; color: {{ $marca['color'] }}; }
        .marca .datos { font-size: 7pt; color: #475569; }
        .marca .doc { text-align: right; }
        .marca .titulo { font-size: 11pt; font-weight: 700; }
        .marca .subtitulo { font-size: 8pt; color: #475569; }
        .filtros { font-size: 7pt; color: #334155; background: #f1f5f9; border-radius: 3px; padding: 4px 6px; margin-bottom: 6px; }
        .filtros span { margin-right: 12px; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: {{ $marca['color'] }}; color: #fff; font-size: 7pt; text-align: left; padding: 3px 4px; font-weight: 700; }
        td { padding: 2px 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        tr.grupo td { background: #f1f5f9; color: {{ $marca['color'] }}; font-weight: 700; }
        tr.grupo.n1 td { padding-left: 14px; } tr.grupo.n2 td { padding-left: 24px; }
        tr.subtotal td { background: #e2e8f0; font-weight: 700; }
        tr.total td { background: {{ $marca['color'] }}; color: #fff; font-weight: 700; }
        tr.fila:nth-child(even) td { background: #fafafa; }
        .vacio { text-align: center; color: #64748b; padding: 20px; }
    </style>
</head>
<body>
<header class="marca">
    <div class="empresa">
        @if(!empty($marca['logo']))<img src="{{ $marca['logo'] }}" alt="">@endif
        <div>
            <div class="nombre">{{ $empresa['nombre_comercial'] }}</div>
            <div class="datos">{{ $empresa['razon_social'] }}@if(!empty($empresa['rfc'])) · RFC {{ $empresa['rfc'] }}@endif</div>
        </div>
    </div>
    <div class="doc">
        <div class="titulo">{{ $reporte['titulo'] }}</div>
        @if(!empty($reporte['subtitulo']))<div class="subtitulo">{{ $reporte['subtitulo'] }}</div>@endif
        <div class="subtitulo">Generado {{ $reporte['generado_en'] }} por {{ $reporte['generado_por'] }} · {{ number_format($reporte['filas']) }} filas</div>
    </div>
</header>
@if(!empty($reporte['filtros']))
    <div class="filtros">@foreach($reporte['filtros'] as $f)<span><strong>{{ $f[0] }}:</strong> {{ $f[1] }}</span>@endforeach</div>
@endif
<table>
    <thead>
        <tr>@foreach($columnas as $c)<th class="{{ $c['num'] ? 'num' : '' }}">{{ $c['encabezado'] }}</th>@endforeach</tr>
    </thead>
    @forelse($bloques as $bloque)
        <tbody>
        @foreach($bloque as $r)
            @if($r['tipo'] === 'grupo')
                <tr class="grupo n{{ $r['nivel'] }}"><td colspan="{{ count($columnas) }}">{{ $r['etiqueta'] }}</td></tr>
            @elseif($r['tipo'] === 'fila')
                <tr class="fila">@foreach($r['celdas'] as $celda)<td class="{{ $celda['num'] ? 'num' : '' }}">{{ $celda['texto'] }}</td>@endforeach</tr>
            @else
                <tr class="{{ $r['tipo'] }}">
                    @foreach($r['celdas'] as $i => $celda)
                        @if($i === 0 && $celda['texto'] === '')<td>{{ $r['etiqueta'] }}</td>@else<td class="num">{{ $celda['texto'] }}</td>@endif
                    @endforeach
                </tr>
            @endif
        @endforeach
        </tbody>
    @empty
        <tbody><tr><td class="vacio" colspan="{{ count($columnas) }}">Sin información para los filtros seleccionados.</td></tr></tbody>
    @endforelse
</table>
</body>
</html>
