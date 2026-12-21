<?php

/**
 * Arabic translations for sugar-datepicker.
 *
 * Contract: the day.0–day.6 keys are POSITIONAL, SUNDAY-FIRST (index equals
 * PHP date('w')), so index 0 is Sunday. DatePicker::withFirstDayOfWeek() may
 * rotate which weekday the leftmost column shows, but it moves whole columns
 * and never remaps these keys, so index 0 stays the Sunday name of this
 * locale. day.* fit 3 display columns, month.* fit 16; the header keeps both
 * {month} and {year} tokens intact.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Day of week abbreviations (0=Sun, 1=Mon, ..., 6=Sat). Every value is a
    // CLDR-attested short form (sugar-datepicker-031): the 3-char abbreviated
    // forms where CLDR ships them within the 3-col budget, and the 1-char
    // narrow pattern for the rest — the other abbreviated forms (إثنين, ثلاثاء,
    // ...) run 4-6 chars, and ad-hoc truncations are attested nowhere.
    'day.0' => 'أحد',
    'day.1' => 'ن',
    'day.2' => 'ث',
    'day.3' => 'ر',
    'day.4' => 'خ',
    'day.5' => 'ج',
    'day.6' => 'سبت',

    // Month names (1=January, ..., 12=December)
    'month.1'   => 'يناير',
    'month.2'   => 'فبراير',
    'month.3'   => 'مارس',
    'month.4'   => 'أبريل',
    'month.5'   => 'مايو',
    'month.6'   => 'يونيو',
    'month.7'   => 'يوليو',
    'month.8'   => 'أغسطس',
    'month.9'   => 'سبتمبر',
    'month.10'  => 'أكتوبر',
    'month.11'  => 'نوفمبر',
    'month.12'  => 'ديسمبر',

    // Month-grid header template (dp-15): {month} and {year} are PROTECTED
    // placeholder tokens — a locale may reorder them but never drop or rename them.
    'header' => '{month} {year}',
];
