<?php

/**
 * Brazilian Portuguese translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'braillegrid.dim_positive' => 'as colunas/linhas do BrailleGrid devem ser > 0',
    'sparkline.width_nonneg'   => 'a largura do sparkline deve ser >= 0',
    'barchart.dim_nonneg'      => 'a largura/altura do gráfico de barras deve ser >= 0',
    'barchart.bar_width_min'   => 'barWidth deve ser >= 1',
    'barchart.bar_gap_nonneg'  => 'barGap deve ser >= 0',
    'barchart.value_numeric'   => 'o valor da barra deve ser numérico, {given} informado',
    'barchart.color_return'   => 'o resolvedor de cor do gráfico de barras deve retornar {expected} ou null, recebido {given}',
    'heatmap.dim_nonneg'       => 'a largura/altura do heatmap deve ser >= 0',
    'heatmap.coords_nonneg'    => 'as coordenadas do ponto de calor devem ser >= 0',
    'heatmap.palette_min'      => 'a paleta precisa de pelo menos 2 cores (ou vazia para desativar)',
    'linechart.dim_nonneg'     => 'a largura/altura do gráfico de linhas deve ser >= 0',
    'linechart.color_return'  => 'o resolvedor de cor de série do gráfico de linhas deve retornar {expected} ou null, recebido {given}',
    'waveline.dim_nonneg'      => 'a largura/altura da waveline deve ser >= 0',
    'waveline.point_shape'    => 'o ponto de waveline no índice {index} deve ser [x numérico, y numérico], {given} informado',
    'waveline.point_finite'   => 'o ponto de waveline no índice {index} deve ter coordenadas finitas',
    'ohlc.dim_nonneg'          => 'a largura/altura do gráfico OHLC deve ser >= 0',
    'scatter.dim_nonneg'       => 'a largura/altura do gráfico de dispersão deve ser >= 0',
    'scatter.point_numeric'    => 'o ponto de dispersão deve ser [x numérico, y numérico], {given} informado',
    'chart.dim_nonneg'         => 'a largura/altura do gráfico deve ser >= 0',
    'chart.duration_nonneg'     => 'a duração da animação do gráfico deve ser >= 0 milissegundos',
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
    'finite.non_finite'        => 'o valor do gráfico deve ser finito, obtido {value}',
// Support/Rune.php
    'rune.empty'               => '{name} deve ser uma única célula visível, não vazia',
    'rune.width_one'           => '{name} deve ocupar exatamente uma célula, {cells} células fornecidas',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'Os pontos do TimeSeries devem ser tuplas [DateTimeImmutable, numérico], {given} fornecido',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'A lista de barras OHLC deve conter apenas instâncias de Candle, {given} fornecido',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => 'Títulos {side} não têm espaço na composição horizontal; use Position::Top ou Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'O LineChart não pode imprimir rótulos de valores; use BarChart::withDataLabels() ou renderize os números dos seus próprios dados',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries rejeita formatos de hora que o runtime não consegue renderizar: {fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => 'a largura e a altura da tela devem ser cada uma >= 1',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => 'rótulo X "{label}" omitido: sobrepõe "{kept}"',
    'graph.ylabel_clipped' => 'rótulo Y "{label}" cortado para "{shown}" para manter a coluna do eixo livre',
    'timeseries.line_style' => 'Os estilos de linha do TimeSeries devem ser um conjunto de runas Graph::LINE_* indexado pelo nome da runa, {given} fornecido',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} mais',
    'legend.width_positive' => 'a largura da legenda deve ser >= 1, informado {given}',
    'legend.strict_color' => 'a cor da legenda "{color}" não é um nome de cor conhecido nem um valor hex (strictColors está ativado)',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => 'Gráfico de cascata',
    'chart.waterfall.label_header' => 'Rótulo',
    'chart.funnel.title' => 'Gráfico de funil',
    'chart.heatmap.low' => 'Baixo',
    'chart.heatmap.high' => 'Alto',
];
