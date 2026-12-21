<?php

/**
 * Russian translations for sugar-metrics.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'jsonstream.cannot_open_target'   => 'невозможно открыть цель метрик: {target}',
    'jsonstream.cannot_open_stderr'   => 'невозможно открыть php://stderr',
    'jsonstream.invalid_target'       => 'цель должна быть путём, ресурсом или null',
    'jsonstream.write_failed'         => 'запись jsonstream не выполнена: {name}',
    'statsd.socket_not_resource'      => 'existingSocket должен быть ресурсом',
    'statsd.negative_packet'      => 'maxPacketBytes не должен быть отрицательным',
    'exposition.write_failed'      => 'не удалось записать ответ экспозиции',
    'exposition.socket_not_resource'  => 'поток клиента должен быть ресурсом',
    'exposition.negative_timeout'      => 'timeoutSeconds не должен быть отрицательным',
    'exposition.write_timeout'         => 'превышено время записи ответа экспозиции: отправлено {written} из {total} байт до истечения лимита {timeout} с',
    'statsd.connect_failed'           => 'подключение StatsD к {endpoint} не удалось: {errstr} ({errno})',
    'prom.cannot_open'                => 'prometheus textfile: невозможно открыть {path}',
    'prom.rename_failed'              => 'prometheus textfile: переименование не удалось: {tmp} -> {dest}',
    'multibackend.aggregate'          => 'MultiBackend: сбой {count} дочерних бэкэндов. Ошибки: {errors}',
    'descriptor.help_empty'           => 'описание дескриптора не должно быть пустым',
    'descriptor.help_invalid'         => 'описание дескриптора не должно содержать управляющие символы',
    'descriptor.label_duplicate'       => 'ключи меток дескриптора не должны содержать дубликатов: {key}',
    'descriptor.label_empty'          => 'ключи меток дескриптора должны быть непустыми строками',
    'descriptor.label_invalid'        => 'ключ метки дескриптора не является допустимым именем метки Prometheus: {key}',
    'descriptor.name_empty'           => 'имя дескриптора не должно быть пустым',
    'descriptor.name_invalid'         => 'имя дескриптора не является допустимым именем метрики Prometheus: {name}',
    'descriptor.type_invalid'         => 'тип дескриптора должен быть одним из counter, gauge, histogram, summary, upDownCounter, asyncCounter, asyncGauge: {type}',
    'jsonstream.encode_failed'        => 'jsonstream не смог закодировать запись метрики: {name}',
    'jsonstream.flush_failed'         => 'сброс буфера jsonstream не выполнен',
    'memory.max_samples'              => 'maxSamplesPerKey должен быть >= 1, получено {value}',
    'memory.max_series'               => 'maxSeries должен быть >= 0, получено {value}',
    'multibackend.no_children'        => 'MultiBackend требует хотя бы один дочерний бэкэнд',
    'prom.buckets_fold_collision'     => 'границы гистограммы должны сворачиваться в различные метки le; коллизия на индексе {index}',
    'prom.buckets_invalid'            => 'границы гистограммы должны быть конечными и строго возрастающими; первое нарушение на индексе {index}',
    'prom.duplicate_series'           => 'prometheus textfile: дублирующаяся серия {name} с метками {labels}',
    'prom.max_series'                 => 'maxSeriesPerFamily должен быть >= 1, получено {limit}',
    'prom.name_collision'             => 'prometheus textfile: "{first}" и "{second}" после санитизации дают одно имя метрики "{folded}"',
    'prom.name_empty'                  => 'prometheus textfile: имя метрики "{name}" после санитизации пусто; публикация неразбираемой экспозиции отклонена',
    'prom.label_key_empty'             => 'prometheus textfile: ключ метки "{key}" метрики "{name}" после санитизации пуст; публикация неразбираемой экспозиции отклонена',
    'prom.kind_switch'                 => 'prometheus textfile: "{name}" уже выводится как {first}; вывод его же как {second} отклонён; одно имя метрики не может иметь два типа',
    'prom.bad_line'                    => 'prometheus textfile: отклонена публикация некорректной строки экспозиции "{line}"',
    'prom.reserved_label'             => 'метрика гистограммы "{name}" не может принимать метку "le" от вызывающего кода',
    'prom.summary_reserved_label'     => 'метрика сводки "{name}" не может принимать метку "quantile" от вызывающего кода',
    'prom.two_kinds'                  => 'prometheus textfile: "{name}" выводится и как {first}, и как {kind}; одно имя метрики не может иметь два типа',
    'prom.write_incomplete'           => 'prometheus textfile: неполная запись в {path}: {reason}',
    'prom.chmod_failed'               => 'Текстовый файл Prometheus: не удалось установить режим файла для {path}',
    'prom.file_mode'                  => 'Метрики Prometheus: fileMode должен быть восьмеричной маской прав 0-0777, получено {mode}',
    'registry.cardinality_limit'      => 'cardinalityLimit должен быть >= 1, получено {limit}',
    'registry.negative_monotonic'     => 'монотонный {kind} "{name}" отклонил отрицательное значение {value}',
    'registry.register_conflict'      => 'метрика "{name}" уже зарегистрирована как {existing}; повторная регистрация как {incoming} невозможна',
    'statsd.write_failed'             => 'запись StatsD в {endpoint} не выполнена',
];
