<?php

/**
 * Simplified Chinese translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'braillegrid.dim_positive' => 'BrailleGrid 列/行必须 > 0',
    'sparkline.width_nonneg'   => '迷你图宽度必须 >= 0',
    'barchart.dim_nonneg'      => '条形图宽/高必须 >= 0',
    'barchart.bar_width_min'   => 'barWidth 必须 >= 1',
    'barchart.bar_gap_nonneg'  => 'barGap 必须 >= 0',
    'barchart.value_numeric'   => '条形值必须为数值，收到 {given}',
    'barchart.color_return'   => '柱状图颜色解析器必须返回 {expected} 或 null，实际为 {given}',
    'heatmap.dim_nonneg'       => '热力图宽/高必须 >= 0',
    'heatmap.coords_nonneg'    => '热点坐标必须 >= 0',
    'heatmap.palette_min'      => '调色板至少需要 2 种颜色（或留空以禁用）',
    'linechart.dim_nonneg'     => '折线图宽/高必须 >= 0',
    'linechart.color_return'  => '折线图系列颜色解析器必须返回 {expected} 或 null，实际为 {given}',
    'waveline.dim_nonneg'      => '波形线宽/高必须 >= 0',
    'waveline.point_shape'    => '索引 {index} 处的 waveline 点必须为 [数值 x, 数值 y]，收到 {given}',
    'waveline.point_finite'   => '索引 {index} 处的 waveline 点必须具有有限坐标',
    'ohlc.dim_nonneg'          => 'OHLC 图宽/高必须 >= 0',
    'scatter.dim_nonneg'       => '散点图宽/高必须 >= 0',
    'scatter.point_numeric'    => '散点必须为 [数值 x, 数值 y]，收到 {given}',
    'chart.dim_nonneg'         => '图表宽度/高度必须 >= 0',
    'chart.duration_nonneg'     => '图表动画时长必须 >= 0 毫秒',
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
    'finite.non_finite'        => '图表值必须是有限值，实际为 {value}',
// Support/Rune.php
    'rune.empty'               => '{name} 必须是单个可见单元格，不能为空',
    'rune.width_one'           => '{name} 必须恰好占一个单元格，给定 {cells} 个单元格',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'TimeSeries 点必须是 [DateTimeImmutable, 数值] 元组，给定 {given}',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'OHLC 条形列表只能包含 Candle 实例，给定 {given}',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => '{side} 标题在水平布局中没有边栏；请使用 Position::Top 或 Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'LineChart 无法打印数值标签；请使用 BarChart::withDataLabels() 或从你自己的数据渲染数值',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries 拒绝运行时无法渲染的时间格式：{fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => '画布宽度和高度必须各自 >= 1',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => '已跳过 X 轴标签 "{label}"：与 "{kept}" 重叠',
    'graph.ylabel_clipped' => 'Y 轴标签 "{label}" 已截断为 "{shown}"，以保持轴列空闲',
    'timeseries.line_style' => 'TimeSeries 线样式必须是以符名键控的 Graph::LINE_* 符文集，给定 {given}',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} 更多',
    'legend.width_positive' => '图例宽度必须 >= 1，给定 {given}',
    'legend.strict_color' => '图例颜色 "{color}" 不是已知的颜色名或十六进制值（strictColors 已开启）',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => '瀑布图',
    'chart.waterfall.label_header' => '标签',
    'chart.funnel.title' => '漏斗图',
    'chart.heatmap.low' => '低',
    'chart.heatmap.high' => '高',
];
