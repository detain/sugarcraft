<?php

/**
 * Russian translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'неизвестная тема: {name} — JSON-файлы стилей передавайте через --theme-config',
    'render.style_overrides_theme' => 'примечание: --style "{style}" перекрывает --theme "{theme}"',
    'render.config_unreadable' => 'файл конфигурации не читается: {path}',
    'render.config_too_large' => 'файл конфигурации превышает {limit}-байтовый лимит: {path}',
    'render.config_invalid' => 'файл конфигурации не является допустимым объектом JSON: {path} ({error})',
    'render.config_unknown_key' => 'неизвестные ключи в файле конфигурации {path}: {keys}',
    'render.config_bad_value' => 'недопустимое значение {key} в {path}: ожидалось {expected}',
    'render.theme_config_unreadable' => 'конфигурация темы нечитабельна: {path}',
    'render.theme_config_too_large' => 'конфигурация темы превышает {limit}-байтовый лимит: {path}',
    'render.theme_config_unrecognized' => 'конфигурация темы не соответствует ни плоской, ни glamour-схеме: {path}',
    'glamour.decoration_unsafe' => 'поле темы {slot} должно содержать только переводы строк, табуляции и пробелы',
    'render.no_input_tty' => 'нет ввода: укажите файл, передайте Markdown на стандартный ввод или запустите с --help',
    'render.no_input_empty' => 'нет ввода: стандартный ввод пуст',
    'render.stdin_label' => 'стандартный ввод',
    'render.pager_needs_tty' => 'пагинатору нужен терминал; выполните рендер в стандартный вывод без -p',
    'render.file_missing' => 'не удаётся открыть {path}: файл не найден',
    'render.file_is_directory' => 'не удаётся открыть {path}: это каталог',
    'render.file_unreadable' => 'не удаётся открыть {path}: файл нечитабелен',
    'render.binary_input' => 'отказ рендеринга {path}: это не текстовый файл',
    'render.input_too_large' => 'вход превышает {limit}-байтовый лимит: {path}',
    'render.output_truncated' => 'выход превышает {limit}-байтовый лимит: отброшено {dropped} байт',
    'render.pathological_input' => 'отказ рендеринга {path}: серия символов выделения длиннее {run} знаков',
    'render.fetch_failed' => 'не удалось получить {url}: {reason}',
    'render.directory_empty' => 'в {path} нет документа Markdown: искали README.md, README.markdown, index.md или единственный *.md',
    'render.directory_ambiguous' => 'в {path} нет единственного документа: найдено {found} — укажите один явно',
    'render.directory_chosen' => 'отображение {chosen} из аргумента-каталога {path}',
    'render.width_invalid' => 'недопустимое значение --width: {value} (ожидалось целое число от 0 до 9999; 0 отключает перенос)',
    'render.expected_non_empty_string' => 'непустая строка',
    'render.expected_width_range' => 'целое число от 0 до 9999',
    'render.expected_boolean' => 'логическое значение',
    'render.expected_keymap_object' => 'объект пар действие: комбинация клавиш',
    'render.expected_chord_form' => 'комбинация клавиш вида "x", "ctrl-x" или "alt-x"',
];
