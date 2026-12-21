<?php

/**
 * Turkish translations for sugar-metrics.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'jsonstream.cannot_open_target'   => 'metrik hedefi açılamadı: {target}',
    'jsonstream.cannot_open_stderr'   => 'php://stderr açılamadı',
    'jsonstream.invalid_target'       => 'hedef bir yol, kaynak veya null olmalıdır',
    'jsonstream.write_failed'         => 'jsonstream yazımı başarısız: {name}',
    'statsd.socket_not_resource'      => 'existingSocket bir kaynak olmalıdır',
    'statsd.negative_packet'      => 'maxPacketBytes negatif olmamalıdır',
    'exposition.write_failed'      => 'sunum yanıtı yazma başarısız',
    'exposition.socket_not_resource'  => 'istemci akışı bir resource olmalıdır',
    'exposition.negative_timeout'      => 'timeoutSeconds negatif olmamalıdır',
    'exposition.write_timeout'         => 'sunum yanıtı yazma zaman aşımı: {written}/{total} bayt gönderildi, {timeout} s son tarihi aşıldı',
    'statsd.connect_failed'           => 'StatsD bağlantısı başarısız ({endpoint}): {errstr} ({errno})',
    'prom.cannot_open'                => 'prometheus textfile: açılamadı {path}',
    'prom.rename_failed'              => 'prometheus textfile: yeniden adlandırma başarısız: {tmp} -> {dest}',
    'multibackend.aggregate'          => 'MultiBackend: {count} alt arka uç başarısız. Hatalar: {errors}',
    'descriptor.help_empty'           => 'tanımlayıcı yardımı boş olmamalıdır',
    'descriptor.help_invalid'         => 'tanımlayıcı yardımı denetim karakterleri içermemelidir',
    'descriptor.label_duplicate'       => 'tanımlayıcı etiket anahtarları yinelenen içeremez: {key}',
    'descriptor.label_empty'          => 'tanımlayıcı etiket anahtarları boş olmayan dizeler olmalıdır',
    'descriptor.label_invalid'        => 'tanımlayıcı etiket anahtarı geçerli bir Prometheus etiket adı değil: {key}',
    'descriptor.name_empty'           => 'tanımlayıcı adı boş olmamalıdır',
    'descriptor.name_invalid'         => 'tanımlayıcı adı geçerli bir Prometheus metrik adı değil: {name}',
    'descriptor.type_invalid'         => 'tanimlayici turi counter, gauge, histogram, summary, upDownCounter, asyncCounter, asyncGauge deerlerinden biri olmalidr: {type}',
    'jsonstream.encode_failed'        => 'jsonstream, metrik kaydını kodlayamadı: {name}',
    'jsonstream.flush_failed'         => 'jsonstream akıtma başarısız',
    'memory.max_samples'              => 'maxSamplesPerKey >= 1 olmalıdır, alınan {value}',
    'memory.max_series'               => 'maxSeries >= 0 olmalıdır, alınan {value}',
    'multibackend.no_children'        => 'MultiBackend en az bir alt arka uç gerektirir',
    'prom.buckets_fold_collision'     => 'histogram sınırları farklı le etiketlerine katlanmalıdır; dizin {index} içinde çakışma',
    'prom.buckets_invalid'            => 'histogram sınırları sonlu ve kesin artan olmalıdır; ilk ihlal dizin {index}',
    'prom.duplicate_series'           => 'prometheus textfile: yinelenen seri {name}, etiketler {labels}',
    'prom.max_series'                 => 'maxSeriesPerFamily >= 1 olmalıdır, alınan {limit}',
    'prom.name_collision'             => 'prometheus textfile: "{first}" ve "{second}" aynı metrik adına temizlendi: "{folded}"',
    'prom.name_empty'                  => 'prometheus textfile: "{name}" metrik adı temizlendiğinde boşalıyor; çözümlenemeyen sunumun yayınlanması reddedildi',
    'prom.label_key_empty'              => 'prometheus textfile: etiket anahtarı "{key}" (metrik "{name}") temizlendiğinde boşalıyor; çözümlenemeyen sunumun yayınlanması reddedildi',
    'prom.kind_switch'                 => 'prometheus textfile: "{name}" zaten {first} olarak yayınlandı; {second} olarak da yayınlanması reddedildi; bir metrik adı iki tür taşıyamaz',
    'prom.bad_line'                    => 'prometheus textfile: hatalı sunum satırı "{line}" yayınlanması reddedildi',
    'prom.reserved_label'             => 'histogram metriği "{name}", çağıranın verdiği "le" etiketini kabul edemez',
    'prom.summary_reserved_label'     => 'özet metriği "{name}", çağıranın verdiği "quantile" etiketini kabul edemez',
    'prom.two_kinds'                  => 'prometheus textfile: "{name}" hem {first} hem de {kind} olarak yayınlanıyor; bir metrik adı iki tür taşıyamaz',
    'prom.write_incomplete'           => 'prometheus textfile: eksik yazma, {path}: {reason}',
    'prom.chmod_failed'               => 'Prometheus metin dosyası: {path} üzerinde dosya modu ayarlanamadı',
    'prom.file_mode'                  => 'Prometheus ölçümleri: fileMode, 0-0777 sekizlik izin maskesi olmalı, alınan {mode}',
    'registry.cardinality_limit'      => 'cardinalityLimit >= 1 olmalıdır, alınan {limit}',
    'registry.negative_monotonic'     => 'monotonik {kind} "{name}" için negatif değer {value} reddedildi',
    'registry.register_conflict'      => '"{name}" metriği zaten {existing} olarak kayıtlı; {incoming} olarak yeniden kaydedilemez',
    'statsd.write_failed'             => 'StatsD yazması başarısız ({endpoint})',
];
