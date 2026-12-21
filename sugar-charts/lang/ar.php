<?php

/**
 * Arabic translations for sugar-charts.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'braillegrid.dim_positive' => 'أعمدة/صفوف BrailleGrid يجب أن تكون > 0',
    'sparkline.width_nonneg'   => 'عرض خط الرسم يجب أن يكون >= 0',
    'barchart.dim_nonneg'      => 'عرض/ارتفاع الرسم البياني الشريطي يجب أن يكون >= 0',
    'barchart.bar_width_min'   => 'barWidth يجب أن يكون >= 1',
    'barchart.bar_gap_nonneg'  => 'barGap يجب أن يكون >= 0',
    'barchart.value_numeric'   => 'يجب أن تكون قيمة العمود رقميًا، تم تقديم {given}',
    'barchart.color_return'   => 'يجب أن تُرجع دالة ألوان الرسم البياني الشريطي {expected} أو null، تم تمرير {given}',
    'heatmap.dim_nonneg'       => 'عرض/ارتفاع خريطة الحرارة يجب أن يكون >= 0',
    'heatmap.coords_nonneg'    => 'إحداثيات نقطة الحرارة يجب أن تكون >= 0',
    'heatmap.palette_min'      => 'لوحة الألوان تتطلب لونين على الأقل (أو فارغة للتعطيل)',
    'linechart.dim_nonneg'     => 'عرض/ارتفاع الرسم البياني الخطي يجب أن يكون >= 0',
    'linechart.color_return'  => 'يجب أن تُرجع دالة ألوان سلاسل الرسم البياني الخطي {expected} أو null، تم تمرير {given}',
    'waveline.dim_nonneg'      => 'عرض/ارتفاع خط الموجة يجب أن يكون >= 0',
    'waveline.point_shape'    => 'يجب أن تكون نقطة waveline عند الفهرس {index} على الشكل [س رقميًا، ص رقميًا]، تم تقديم {given}',
    'waveline.point_finite'   => 'يجب أن تحتوي نقطة waveline عند الفهرس {index} على إحداثيات منتهية',
    'ohlc.dim_nonneg'          => 'عرض/ارتفاع مخطط OHLC يجب أن يكون >= 0',
    'scatter.dim_nonneg'       => 'عرض/ارتفاع الرسم البياني المبعثر يجب أن يكون >= 0',
    'scatter.point_numeric'    => 'يجب أن تكون النقطة [س رقميًا، ص رقميًا]، تم تقديم {given}',
    'chart.dim_nonneg'         => 'يجب أن يكون عرض/ارتفاع الرسم >= 0',
    'chart.duration_nonneg'     => 'يجب أن تكون مدة حركة الرسم البياني >= 0 مللي ثانية',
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
    'finite.non_finite'        => 'يجب أن تكون قيمة الرسم نهائية، وقد حصل على {value}',
// Support/Rune.php
    'rune.empty'               => 'يجب أن يكون {name} خانة واحدة مرئية، لا فارغة',
    'rune.width_one'           => 'يجب أن يشغل {name} خانة واحدة بالضبط، تم تقديم {cells} خانات',

    // LineChart/TimeSeries.php
    'timeseries.point_shape'   => 'يجب أن تكون نقاط TimeSeries أزواجًا [DateTimeImmutable، رقمي]، تم تقديم {given}',

    // OHLC/OHLCChart.php
    'ohlc.bar_type'            => 'يجب أن تحتوي قائمة أعمدة OHLC على نسخ Candle فقط، تم تقديم {given}',
// Chart/Chart.php + ChartExtras compositor doors
    'chart.title_side'         => 'عناوين {side} لا مكان لها في التركيب الأفقي؛ استخدم Position::Top أو Position::Bottom',

    // LineChart/LineChart.php
    'chart.datalabels_unsupported' => 'لا يمكن لـ LineChart طباعة تسميات القيم؛ استخدم BarChart::withDataLabels() أو اعرض الأرقام من بياناتك',

    // LineChart/TimeSeries.php withTimeFormat door
    'timeseries.time_format' => 'TimeSeries يرفض تنسيقات الوقت التي لا يستطيع وقت التشغيل عرضها: {fmt}',

    // Canvas/Canvas.php off-switch closure (CH-08)
    'canvas.dim_positive' => 'يجب أن يكون عرض ولوحة كل منهما >= 1',

    // Canvas/Graph.php axis-label overdraw policy (CH-32a/b)
    'graph.xlabel_skipped' => 'تم تخطي تسمية المحور X "{label}": تتداخل مع "{kept}"',
    'graph.ylabel_clipped' => 'تم قص تسمية المحور Y "{label}" إلى "{shown}" لإبقاء عمود المحور خالياً',
    'timeseries.line_style' => 'يجب أن تكون أنماط خطوط TimeSeries مجموعة رموز Graph::LINE_* مفهرسة بأسماء الرموز، تم تقديم {given}',

    // Legend/Legend.php width law + strict-color door (SC-HH06)
    'legend.more' => '+{n} أخرى',
    'legend.width_positive' => 'يجب أن يكون عرض وسيلة الإيضاح >= 1، المُعطى: {given}',
    'legend.strict_color' => 'لون وسيلة الإيضاح "{color}" ليس اسم لون معروفًا ولا قيمة سداسية عشرية (strictColors مفعّل)',

    // Plot/Chart/{Waterfall,Funnel,HeatMapChart}.php chrome (SC-HH07)
    'chart.waterfall.title' => 'مخطط الشلال',
    'chart.waterfall.label_header' => 'تسمية',
    'chart.funnel.title' => 'مخطط القمع',
    'chart.heatmap.low' => 'منخفض',
    'chart.heatmap.high' => 'مرتفع',
];
