<?php

/**
 * English (default) translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'tab index out of range',
    'tabs.neg_width'              => 'tab width must be >= 0',
    'tabs.neg_padding'            => 'tab label padding must be >= 0',
    'tabs.zone_key_empty'         => 'tab zone key must not be empty',
    'tabs.close_glyph_empty'      => 'tab close glyph must not be empty',
    'tabs.scroll_mark_empty'      => 'tab scroll mark must not be empty',
    'progress.width_nonneg'       => 'progress width must be >= 0',
    'tree.dim_nonneg'             => 'tree width/height must be >= 0',
    'help.width_nonneg'           => 'help width must be >= 0',
    'stopwatch.interval_positive' => 'stopwatch interval must be > 0',
    'timer.duration_nonneg'       => 'timer duration must be >= 0',
    'timer.interval_positive'     => 'timer interval must be > 0',
    'paginator.arabic_format_invalid' => 'Arabic format must contain exactly two %d placeholders (e.g. "%d/%d") and no other % sequences',
    'progress.bad_percent_format' => 'percent format must be a valid format of one integer',
    'progress.bad_value_format' => 'value format must be a valid format of two integers',
    'progress.rune_cell_width' => 'bar runes must be exactly one display cell',
    'progress.color_func_type' => 'color function must return a color',
    'progress.percent_scale' => 'percent scale error: withPercent({value}) is above 1.0 — the scale is 0..1, so a 0-100 percent like {value} means withPercent({fraction}) (divide by 100)',
    'tabs.next_tab' => 'next tab',
    'tabs.prev_tab' => 'prev tab',
    'tabs.jump_to' => 'jump to tab {index}',
    'tabs.close_tab' => 'close tab',
    'timer.paused_tag' => 'paused',
    'timer.timeout_tag' => 'timeout',
    'timer.not_started_tag' => 'not started',
    'stopwatch.not_started_tag' => 'not started',
    'stopwatch.paused_tag' => 'paused',
    'key.bad_binding' => 'invalid key binding "{key}": use a lowercase key name (ctrl+c, shift+tab, pageup, f5) or a single printable character',
    'key.bad_binding_type' => 'binding keys must be strings, got {type}',
    'tree.use_branch_for_children' => 'use the branch() factory when a node has children',
    'button.pressed' => '{label} activated',
    'rule.length_nonneg' => 'rule length must be >= 0',
    'rule.bad_rune' => 'rule rune must occupy exactly one cell',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'help overlay height must be >= 1',
    'help_overlay.more_marker' => '… more …',
    'key_view.bad_columns' => 'key view columns must be a list of lists of action names',
    'key_view.column_size_nonneg' => 'key view column size must be >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'typed confirmation word must not be empty',
    'confirm.affirmatives_empty' => 'affirmative key set must hold at least one non-empty key',
    'confirm.affirmative_not_string' => 'affirmative keys must be strings, got {type}',
    'confirm.affirmative_not_single_key' => 'affirmative key "{key}" is longer than one character, so a single key press can never match it',
    'confirm.affirmative_whitespace' => 'affirmative keys must not be whitespace: Space, Enter and Tab are not character keys, so a key press can never match them',
    'confirm.rejected_hint' => '"{typed}" does not match "{word}"',
];
