<?php

/**
 * German translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Canvas/Canvas.php

    // Canvas/BrailleGrid.php
    'braillegrid.dim_positive' => 'BrailleGrid-Spalten/-Zeilen müssen > 0 sein',

    // Sparkline/Sparkline.php
    'sparkline.width_nonneg'   => 'Sparkline-Breite muss >= 0 sein',

    // BarChart/BarChart.php
    'barchart.dim_nonneg'      => 'Balken.diagramm-Breite/-Höhe muss >= 0 sein',
    'barchart.bar_width_min'   => 'barWidth muss >= 1 sein',
    'barchart.bar_gap_nonneg'  => 'barGap muss >= 0 sein',
    'barchart.value_numeric'   => 'Balkenwert muss numerisch sein, {given} übergeben',
    'barchart.color_return'   => 'Farbfunktion des Balkendiagramms muss {expected} oder null zurückgeben, {given} erhalten',

    // Heatmap/Heatmap.php
    'heatmap.dim_nonneg'       => 'Heatmap-Breite/-Höhe muss >= 0 sein',
    'heatmap.coords_nonneg'    => 'Heatpunkt-Koordinaten müssen >= 0 sein',
    'heatmap.palette_min'      => 'Palette benötigt mindestens 2 Farben (oder leer zum Deaktivieren)',

    // LineChart/LineChart.php
    'linechart.dim_nonneg'     => 'Liniendiagramm-Breite/-Höhe muss >= 0 sein',
    'linechart.color_return'  => 'Reihenfarbfunktion des Liniendiagramms muss {expected} oder null zurückgeben, {given} erhalten',

    // LineChart/Waveline.php
    'waveline.dim_nonneg'      => 'Wellenlinien-Breite/-Höhe muss >= 0 sein',
    'waveline.point_shape'    => 'Waveline-Punkt an Index {index} muss [numerisches x, numerisches y] sein, {given} übergeben',
    'waveline.point_finite'   => 'Waveline-Punkt an Index {index} muss endliche Koordinaten haben',

    // OHLC/OHLCChart.php
    'ohlc.dim_nonneg'          => 'OHLC-Diagramm-Breite/-Höhe muss >= 0 sein',

    // Scatter/Scatter.php
    'scatter.dim_nonneg'       => 'Streudiagramm-Breite/-Höhe muss >= 0 sein',
    'scatter.point_numeric'    => 'Streudiagrammpunkt muss [numerisches x, numerisches y] sein, {given} übergeben',
    'chart.dim_nonneg'         => 'Diagrammbreite/-höhe muss >= 0 sein',
    'chart.duration_nonneg'     => 'Animationsdauer des Diagramms muss >= 0 Millisekunden sein',
    'resample.row_shape' => 'Resample erwartet eine Liste von [\'ts\'=>..,\'value\'=>..]-Zeilen oder [ts,value]-Tupeln; Zeile #{index} hat eine nicht unterstuetzte Form ({given})',
        'resample.output_cap' => 'Die Hochrechnung wuerde {points} Zeilen erzeugen, ueber der Grenze von {cap}; mit withMaxPoints() erhoehen oder ein groesseres Intervall waehlen.',
        'resample.max_points_positive' => 'Maximale Punkte müssen > 0 sein, erhalten {given}',
        'range.min_exceeds_max' => 'Ungueltiger {axis}-Bereich: min ({min}) darf max ({max}) nicht ueberschreiten',
        'range.pinned_min_exceeds_max' => 'Ungueltiger {axis}-Bereich: min ({min}) darf max ({max}) nicht ueberschreiten — ein einzelner festgelegter Rand, der den gesamten Datensatz ausschliesst, laesst keinen darstellbaren Bereich',
        'ohlc.high_below_low' => 'Ungueltiger OHLC-Bar: high ({high}) darf nicht unter low ({low}) liegen',
        'markline.empty_dataset' => 'MarkLine kann nicht aus einem leeren Datensatz abgeleitet werden',
        'markline.invalid_type' => 'Ungueltiger MarkLine-Typ: {type} (erwartet einer von: {allowed})',
        'movingaverage.window_positive' => 'Fenstergröße muss > 0 sein, erhalten {given}',
        'movingaverage.alpha_range' => 'EMA-Alpha muss in (0, 1] liegen, erhalten {given}',
        'bucketbytime.interval_positive' => 'Bucket-Intervall muss > 0 sein, erhalten {given}',
        'resample.interval_positive' => 'Zielintervall muss > 0 sein, erhalten {given}',
    'bucket.row_shape' => 'Binning erwartet eine Liste von [\'ts\'=>..,\'value\'=>..]-Zeilen oder [ts,value]-Tupeln; Zeile #{index} hat eine nicht unterstuetzte Form ({given})',
    'legend.item_shape' => 'Legend erwartet Eintraege der Form [\'label\'=>string,\'color\'=>string]; Eintrag #{index} hat eine nicht unterstuetzte Form ({given})',
    'finite.non_finite'        => 'Diagrammwert muss endlich sein, erhalten: {value}',
// Support/Rune.php
    'rune.empty'               => '{name} muss eine einzelne sichtbare Zelle sein, nicht leer',
    'rune.width_one'           => '{name} muss genau eine Zelle belegen, {cells} Zellen angegeben',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'TimeSeries-Punkte müssen [DateTimeImmutable, numerisch]-Tupel sein, {given} angegeben',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'Die OHLC-Balkenliste darf nur Candle-Instanzen enthalten, {given} angegeben',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => '{side}-Titel haben in der waagerechten Komposition keinen Platz; verwende Position::Top oder Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'LineChart kann keine Wertelabels drucken; verwende BarChart::withDataLabels() oder gebe die Zahlen aus deinen eigenen Daten aus',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries verwirft Zeitformate, die die Laufzeitumgebung nicht rendern kann: {fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => 'Breite und Höhe der Leinwand müssen je >= 1 sein',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => 'X-Beschriftung "{label}" übersprungen: überlappt "{kept}"',
    'graph.ylabel_clipped' => 'Y-Beschriftung "{label}" auf "{shown}" gekürzt, damit die Achsenspalte frei bleibt',
    'timeseries.line_style' => 'TimeSeries-Linienstile müssen ein Graph::LINE_*-Runenset mit Rune-Namen als Schlüsseln sein, {given} angegeben',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} weitere',
    'legend.width_positive' => 'Legendenbreite muss >= 1 sein, {given} angegeben',
    'legend.strict_color' => 'Legendenfarbe "{color}" ist kein bekannter Farbname oder Hex-Wert (strictColors ist an)',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => 'Wasserdiagramm',
    'chart.waterfall.label_header' => 'Beschriftung',
    'chart.funnel.title' => 'Trichterdiagramm',
    'chart.heatmap.low' => 'Niedrig',
    'chart.heatmap.high' => 'Hoch',
];
