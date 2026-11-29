<?php

/**
 * Spanish translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'column.width_nonneg'         => 'El ancho de columna debe ser >= 0',
    'tabs.bad_index'              => 'índice de pestaña fuera de rango',
    'tabs.neg_width'              => 'el ancho de pestañas debe ser >= 0',
    'tabs.neg_padding'            => 'el relleno de la etiqueta de pestaña debe ser >= 0',
    'tabs.zone_key_empty'         => 'la clave de zona de pestaña no debe estar vacía',
    'tabs.close_glyph_empty'      => 'el símbolo de cierre de pestaña no debe estar vacío',
    'tabs.scroll_mark_empty'      => 'la marca de desplazamiento de pestaña no debe estar vacía',
    'table.dim_nonneg'            => 'el ancho/alto de la tabla debe ser >= 0',
    'table.page_size_nonneg'      => 'el tamaño de página debe ser >= 0',
    'table.set_columns_type'      => 'las columnas deben ser instancias de columna',
    'table.sort_unknown_column'   => 'columna de ordenación no encontrada: {column}',
    'progress.width_nonneg'       => 'el ancho del progreso debe ser >= 0',
    'tree.dim_nonneg'             => 'el ancho/alto del árbol debe ser >= 0',
    'help.width_nonneg'           => 'el ancho de la ayuda debe ser >= 0',
    'stopwatch.interval_positive' => 'el intervalo del cronómetro debe ser > 0',
    'timer.duration_nonneg'       => 'la duración del temporizador debe ser >= 0',
    'timer.interval_positive'     => 'el intervalo del temporizador debe ser > 0',
    'paginator.arabic_format_invalid' => 'el formato arábigo debe ser un formato válido de dos enteros',
    'progress.bad_percent_format' => 'el formato de porcentaje debe ser un formato válido de un entero',
    'progress.bad_value_format' => 'el formato de valor debe ser un formato válido de dos enteros',
    'progress.rune_cell_width' => 'los caracteres de la barra deben medir exactamente una celda',
    'progress.color_func_type' => 'la función de color debe devolver un color',
    'tabs.next_tab' => 'siguiente pestaña',
    'tabs.prev_tab' => 'anterior pestaña',
    'tabs.jump_to' => 'pestaña {index}',
    'tabs.close_tab' => 'cerrar pestaña',
    'timer.paused_tag' => 'en pausa',
    'timer.timeout_tag' => 'tiempo agotado',
    'stopwatch.not_started_tag' => 'sin iniciar',
    'stopwatch.paused_tag' => 'en pausa',
    'key.bad_binding' => 'combinación de teclas no válida {key}: use un nombre de tecla en minúsculas (ctrl+c, shift+tab, pageup, f5) o un carácter imprimible',
    'key.bad_binding_type' => 'las teclas de la combinación deben ser cadenas, se obtuvo {key}',
    'tree.use_branch_for_children' => 'utilice el constructor branch() cuando un nodo tiene hijos',
    'button.pressed' => '{label} activado',
    'rule.length_nonneg' => 'la longitud de la regla debe ser >= 0',
    'rule.bad_rune' => 'el carácter de la regla debe ocupar exactamente una celda',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'la altura de la superposición de ayuda debe ser >= 1',
    'key_view.bad_columns' => 'las columnas de la vista de teclas deben ser una lista de listas de nombres de acción',
    'key_view.column_size_nonneg' => 'el tamaño de columna de la vista de teclas debe ser >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'la palabra de confirmación que se debe escribir no puede estar vacía',
    'confirm.affirmatives_empty' => 'el conjunto de teclas afirmativas debe contener al menos una tecla no vacía',
    'confirm.affirmative_not_string' => 'las teclas afirmativas deben ser cadenas, se recibió {type}',
    'confirm.affirmative_not_single_key' => 'la tecla afirmativa "{key}" tiene más de un carácter, así que una sola pulsación nunca puede coincidir con ella',
    'confirm.affirmative_whitespace' => 'las teclas afirmativas no pueden ser espacios en blanco: Espacio, Enter y Tab no son teclas de carácter, así que una pulsación nunca puede coincidir con ellas',
];
