<?php

/**
 * Russian translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'braillegrid.dim_positive' => 'столбцы/строки BrailleGrid должны быть > 0',
    'sparkline.width_nonneg'   => 'ширина спарклайна должна быть >= 0',
    'barchart.dim_nonneg'      => 'ширина/высота столбчатой диаграммы должна быть >= 0',
    'barchart.bar_width_min'   => 'barWidth должен быть >= 1',
    'barchart.bar_gap_nonneg'  => 'barGap должен быть >= 0',
    'barchart.value_numeric'   => 'значение столбца должно быть числовым, передано {given}',
    'barchart.color_return'   => 'функция цвета столбчатой диаграммы должна возвращать {expected} или null, получено {given}',
    'heatmap.dim_nonneg'       => 'ширина/высота тепловой карты должна быть >= 0',
    'heatmap.coords_nonneg'    => 'координаты тепловой точки должны быть >= 0',
    'heatmap.palette_min'      => 'палитра требует минимум 2 цветов (или пусто для отключения)',
    'linechart.dim_nonneg'     => 'ширина/высота линейного графика должна быть >= 0',
    'linechart.color_return'  => 'функция цвета рядов линейного графика должна возвращать {expected} или null, получено {given}',
    'waveline.dim_nonneg'      => 'ширина/высота волновой линии должна быть >= 0',
    'waveline.point_shape'    => 'точка waveline с индексом {index} должна быть [числовые x, числовые y], передано {given}',
    'waveline.point_finite'   => 'точка waveline с индексом {index} должна иметь конечные координаты',
    'ohlc.dim_nonneg'          => 'ширина/высота OHLC-графика должна быть >= 0',
    'scatter.dim_nonneg'       => 'ширина/высота точечной диаграммы должна быть >= 0',
    'scatter.point_numeric'    => 'точка диаграммы должна быть [числовые x, числовые y], передано {given}',
    'chart.dim_nonneg'         => 'ширина/высота диаграммы должны быть >= 0',
    'chart.duration_nonneg'     => 'длительность анимации графика должна быть >= 0 миллисекунд',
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
    'finite.non_finite'        => 'значение диаграммы должно быть конечным, получено {value}',
// Support/Rune.php
    'rune.empty'               => '{name} должен быть одной видимой ячейкой, а не пустым',
    'rune.width_one'           => '{name} должен занимать ровно одну ячейку, передано {cells} ячеек',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'Точки TimeSeries должны быть кортежами [DateTimeImmutable, число], передано {given}',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'Список столбцов OHLC должен содержать только экземпляры Candle, передано {given}',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => 'Заголовки {side} не имеют места в горизонтальной композиции; используйте Position::Top или Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'LineChart не может печатать подписи значений; используйте BarChart::withDataLabels() или выведите числа из своих данных',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries отклоняет форматы времени, которые среда выполнения не может отрисовать: {fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => 'ширина и высота холста должны быть не менее 1',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => 'подпись X "{label}" пропущена: перекрывает "{kept}"',
    'graph.ylabel_clipped' => 'подпись Y "{label}" обрезана до "{shown}", чтобы не задевать столбец оси',
    'timeseries.line_style' => 'Стили линий TimeSeries должны быть набором рун Graph::LINE_* с ключами-именами рун, передано {given}',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} ещё',
    'legend.width_positive' => 'ширина легенды должна быть >= 1, передано {given}',
    'legend.strict_color' => 'цвет легенды "{color}" не является известным именем цвета или hex-значением (strictColors включён)',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => 'Диаграмма «Водопад»',
    'chart.waterfall.label_header' => 'Метка',
    'chart.funnel.title' => 'Диаграмма-воронка',
    'chart.heatmap.low' => 'Низкий',
    'chart.heatmap.high' => 'Высокий',
];
