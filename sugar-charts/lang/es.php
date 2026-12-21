<?php

/**
 * Spanish translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Canvas/Canvas.php

    // Canvas/BrailleGrid.php
    'braillegrid.dim_positive' => 'las columnas/filas de BrailleGrid deben ser > 0',

    // Sparkline/Sparkline.php
    'sparkline.width_nonneg'   => 'el ancho del sparkline debe ser >= 0',

    // BarChart/BarChart.php
    'barchart.dim_nonneg'      => 'el ancho/alto del gráfico de barras debe ser >= 0',
    'barchart.bar_width_min'   => 'barWidth debe ser >= 1',
    'barchart.bar_gap_nonneg'  => 'barGap debe ser >= 0',
    'barchart.value_numeric'   => 'el valor de la barra debe ser numérico, {given} recibido',
    'barchart.color_return'   => 'el resolvedor de color del gráfico de barras debe devolver {expected} o null, se recibió {given}',

    // Heatmap/Heatmap.php
    'heatmap.dim_nonneg'       => 'el ancho/alto del heatmap debe ser >= 0',
    'heatmap.coords_nonneg'    => 'las coordenadas del punto de calor deben ser >= 0',
    'heatmap.palette_min'      => 'la paleta necesita al menos 2 colores (o vacío para desactivar)',

    // LineChart/LineChart.php
    'linechart.dim_nonneg'     => 'el ancho/alto del gráfico de líneas debe ser >= 0',
    'linechart.color_return'  => 'el resolvedor de color de series del gráfico de líneas debe devolver {expected} o null, se recibió {given}',

    // LineChart/Waveline.php
    'waveline.dim_nonneg'      => 'el ancho/alto de la waveline debe ser >= 0',
    'waveline.point_shape'    => 'el punto de waveline en el índice {index} debe ser [x numérico, y numérico], {given} recibido',
    'waveline.point_finite'   => 'el punto de waveline en el índice {index} debe tener coordenadas finitas',

    // OHLC/OHLCChart.php
    'ohlc.dim_nonneg'          => 'el ancho/alto del gráfico OHLC debe ser >= 0',

    // Scatter/Scatter.php
    'scatter.dim_nonneg'       => 'el ancho/alto del diagrama de dispersión debe ser >= 0',
    'scatter.point_numeric'    => 'el punto de dispersión debe ser [x numérico, y numérico], {given} recibido',
    'chart.dim_nonneg'         => 'el ancho/alto del gráfico debe ser >= 0',
    'chart.duration_nonneg'     => 'la duración de animación del gráfico debe ser >= 0 milisegundos',
    'resample.row_shape' => 'Resample expects a list of [\'ts\'=>..,\'value\'=>..] rows or [ts,value] tuples; row #{index} has unsupported shape ({given})',
        'resample.output_cap' => 'Upsample would emit {points} rows, above the {cap} ceiling; raise it with withMaxPoints() or use a larger interval.',
        'resample.max_points_positive' => 'Max points must be > 0, got {given}',
        'range.min_exceeds_max' => 'Invalid {axis} range: min ({min}) must not exceed max ({max})',
        'range.pinned_min_exceeds_max' => 'Invalid {axis} range: min ({min}) must not exceed max ({max}) — a lone pinned end that excludes the whole data set leaves no drawable domain',
        'ohlc.high_below_low' => 'Invalid OHLC bar: high ({high}) must not be below low ({low})',
        'markline.empty_dataset' => 'Cannot derive MarkLine from empty dataset',
        'markline.invalid_type' => 'Invalid MarkLine type: {type} (expected one of: {allowed})',
        'movingaverage.window_positive' => 'Window size must be > 0, got {given}',
        'movingaverage.alpha_range' => 'EMA alpha must be in (0, 1], got {given}',
        'bucketbytime.interval_positive' => 'Bucket interval must be > 0, got {given}',
        'resample.interval_positive' => 'Target interval must be > 0, got {given}',
    'bucket.row_shape' => 'Binning expects a list of [\'ts\'=>..,\'value\'=>..] rows or [ts,value] tuples; row #{index} has unsupported shape ({given})',
    'legend.item_shape' => 'Legend expects items shaped [\'label\'=>string,\'color\'=>string]; item #{index} has unsupported shape ({given})',
    'finite.non_finite'        => 'el valor del gráfico debe ser finito, se obtuvo {value}',
// Support/Rune.php
    'rune.empty'               => '{name} debe ser una sola celda visible, no vacía',
    'rune.width_one'           => '{name} debe ocupar exactamente una celda, se indicaron {cells} celdas',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'Los puntos de TimeSeries deben ser tuplas [DateTimeImmutable, numérico], se recibió {given}',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'La lista de barras OHLC debe contener solo instancias de Candle, se recibió {given}',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => 'Los títulos {side} no tienen hueco en la composición horizontal; usa Position::Top o Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'LineChart no puede imprimir etiquetas de valores; usa BarChart::withDataLabels() o muestra los números de tus propios datos',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries rechaza formatos de hora que el entorno no puede renderizar: {fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => 'el ancho y el alto del lienzo deben ser >= 1 cada uno',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => 'etiqueta X "{label}" omitida: se solapa con "{kept}"',
    'graph.ylabel_clipped' => 'etiqueta Y "{label}" recortada a "{shown}" para dejar libre la columna del eje',
    'timeseries.line_style' => 'Los estilos de línea de TimeSeries deben ser un conjunto de glifos Graph::LINE_* indexado por nombre de glifo, se recibió {given}',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} más',
    'legend.width_positive' => 'el ancho de la leyenda debe ser >= 1, se dio {given}',
    'legend.strict_color' => 'el color de la leyenda "{color}" no es un nombre de color conocido ni un valor hex (strictColors está activo)',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => 'Gráfico de cascada',
    'chart.waterfall.label_header' => 'Etiqueta',
    'chart.funnel.title' => 'Gráfico de embudo',
    'chart.heatmap.low' => 'Bajo',
    'chart.heatmap.high' => 'Alto',
];
