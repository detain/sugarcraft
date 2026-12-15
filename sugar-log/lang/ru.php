<?php

/**
 * Russian translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'фатальный лог: {message}',
    'logger.invalid_stream' => 'Поток должен быть допустимым ресурсом',
    'logger.unwritable_stream' => 'Поток недоступен для записи',
    'logger.unwritable_path' => "Путь к журналу '{path}' не является обычным файлом",
    'psrbridge.not_string' => 'Уровень журнала должен быть одной из констант PSR-3 LogLevel; получено {got}',
    'psrbridge.unknown_level' => 'Неизвестный уровень журнала \'{level}\'; ожидалась одна из констант PSR-3 LogLevel',
    'parts.unknown' => 'неизвестные части строки журнала: {parts}',
    'parts.duplicate' => 'повторяющиеся части строки журнала: {parts}',
    'log.fatal_error' => 'Фатальная ошибка',
    'log.fatal_parse' => 'Ошибка разбора',
    'log.fatal_core' => 'Ошибка ядра',
    'log.fatal_compile' => 'Ошибка компиляции',
    'log.fatal_user' => 'Ошибка пользователя',
    'log.fatal_shutdown' => 'Ошибка завершения',
    'logger.unopenable_stream' => 'не удалось открыть файл журнала \'{path}\'',
    'reader.negative_count' => 'число строк должно быть нулём или больше; получено {count}',
    'reader.unreadable' => 'не удалось прочитать файл журнала \'{path}\'',
    'rotator.non_positive_bytes' => 'лимит ротации в байтах должен быть больше нуля; получено {value}',
    'rotator.negative_keep' => 'число сохраняемых поколений ротации должно быть не меньше нуля; получено {value}',
    'rotator.rotate_failed' => 'не удалось выполнить ротацию файла журнала \'{path}\'',
    'viewer.not_positive' => '{name} должно быть больше нуля; получено {value}',
    'window.growth_too_small' => '{name} должно быть не меньше 2; получено {value}',
];
