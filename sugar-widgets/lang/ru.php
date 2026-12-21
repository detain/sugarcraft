<?php

/**
 * Russian translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'индекс вкладки вне диапазона',
    'tabs.neg_width'              => 'ширина вкладок должна быть >= 0',
    'tabs.neg_padding'            => 'отступ метки вкладки должен быть >= 0',
    'tabs.zone_key_empty'         => 'ключ зоны вкладки не должен быть пустым',
    'tabs.close_glyph_empty'      => 'символ закрытия вкладки не должен быть пустым',
    'tabs.scroll_mark_empty'      => 'метка прокрутки вкладки не должна быть пустой',
    'progress.width_nonneg'       => 'ширина прогресса должна быть >= 0',
    'tree.dim_nonneg'             => 'ширина/высота дерева должна быть >= 0',
    'help.width_nonneg'           => 'ширина справки должна быть >= 0',
    'stopwatch.interval_positive' => 'интервал секундомера должен быть > 0',
    'timer.duration_nonneg'       => 'длительность таймера должна быть >= 0',
    'timer.interval_positive'     => 'интервал таймера должен быть > 0',
    'paginator.arabic_format_invalid' => 'арабский формат должен содержать ровно два спецификатора %d (например, "%d/%d") и не содержать других спецификаторов %',
    'progress.bad_percent_format' => 'формат процентов должен быть корректным форматом с одним целым числом',
    'progress.bad_value_format' => 'формат значения должен быть корректным форматом с двумя целыми числами',
    'progress.rune_cell_width' => 'символы полосы должны занимать ровно одну ячейку',
    'progress.color_func_type' => 'функция цвета должна возвращать значение цвета',
    'progress.percent_scale' => 'ошибка масштаба процентов: withPercent({value}) больше 1.0 — масштаб 0..1, поэтому проценты 0-100, как {value}, означают withPercent({fraction}) (делите на 100)',
    'tabs.next_tab' => 'следующая вкладка',
    'tabs.prev_tab' => 'предыдущая вкладка',
    'tabs.jump_to' => 'перейти на вкладку {index}',
    'tabs.close_tab' => 'закрыть вкладку',
    'timer.paused_tag' => 'приостановлено',
    'timer.timeout_tag' => 'время истекло',
    'timer.not_started_tag' => 'не запущено',
    'stopwatch.not_started_tag' => 'не запущено',
    'stopwatch.paused_tag' => 'приостановлено',
    'key.bad_binding' => 'недопустимое сочетание клавиш {key}: используйте строчное имя клавиши (ctrl+c, shift+tab, pageup, f5) или один печатный символ',
    'key.bad_binding_type' => 'клавиши привязки должны быть строками, получен тип {type}',
    'tree.use_branch_for_children' => 'используйте фабрику branch(), когда узел имеет дочерние узлы',
    'button.pressed' => '{label} активировано',
    'rule.length_nonneg' => 'длина линии должна быть >= 0',
    'rule.bad_rune' => 'символ линии должен занимать ровно одну ячейку',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'высота оверлея справки должна быть >= 1',
    'help_overlay.more_marker' => '… ещё …',
    'key_view.bad_columns' => 'столбцы представления клавиш должны быть списком списков имён действий',
    'key_view.column_size_nonneg' => 'размер столбца представления клавиш должен быть >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'слово подтверждения для ввода не должно быть пустым',
    'confirm.affirmatives_empty' => 'набор клавиш подтверждения должен содержать хотя бы одну непустую клавишу',
    'confirm.affirmative_not_string' => 'клавиши подтверждения должны быть строками, получено {type}',
    'confirm.affirmative_not_single_key' => 'клавиша подтверждения «{key}» длиннее одного символа, поэтому одно нажатие никогда с ней не совпадёт',
    'confirm.affirmative_whitespace' => 'клавиши подтверждения не могут быть пробельными: Пробел, Enter и Tab не являются символьными клавишами, поэтому нажатие никогда с ними не совпадёт',
    'confirm.rejected_hint' => '«{typed}» не совпадает с «{word}»',
];
