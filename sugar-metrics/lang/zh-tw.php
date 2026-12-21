<?php

/**
 * Traditional Chinese translations for sugar-metrics.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'jsonstream.cannot_open_target'   => '無法打開指標目標：{target}',
    'jsonstream.cannot_open_stderr'   => '無法打開 php://stderr',
    'jsonstream.invalid_target'       => '目標必須是路徑、資源或 null',
    'jsonstream.write_failed'         => 'JsonStream 寫入失敗：{name}',
    'statsd.socket_not_resource'      => 'existingSocket 必須是資源',
    'statsd.negative_packet'      => 'maxPacketBytes 不能為負數',
    'exposition.write_failed'      => '暴露響應寫入失敗',
    'exposition.socket_not_resource'  => '客戶端流必須是資源',
    'exposition.negative_timeout'      => 'timeoutSeconds 不能為負數',
    'exposition.write_timeout'         => '暴露響應寫入逾時：已傳送 {written} / {total} 位元組，超過 {timeout} 秒期限',
    'statsd.connect_failed'           => 'StatsD 連接 {endpoint} 失敗：{errstr} ({errno})',
    'prom.cannot_open'                => 'prometheus textfile：無法打開 {path}',
    'prom.rename_failed'              => 'prometheus textfile：重新命名失敗：{tmp} -> {dest}',
    'multibackend.aggregate'          => 'MultiBackend：{count} 個子後端失敗。錯誤：{errors}',
    'descriptor.help_empty'           => '描述元 help 不能為空',
    'descriptor.help_invalid'         => '描述元 help 不能包含控制字元',
    'descriptor.label_duplicate'       => '描述元標籤鍵不得包含重複項：{key}',
    'descriptor.label_empty'          => '描述元標籤鍵必須為非空字串',
    'descriptor.label_invalid'        => '描述元標籤鍵不是有效的 Prometheus 標籤名稱：{key}',
    'descriptor.name_empty'           => '描述元名稱不能為空',
    'descriptor.name_invalid'         => '描述元名稱不是有效的 Prometheus 指標名稱：{name}',
    'descriptor.type_invalid'         => '描述元類型必須是 counter、gauge、histogram、summary、upDownCounter、asyncCounter、asyncGauge 之一：{type}',
    'jsonstream.encode_failed'        => 'JsonStream 無法編碼指標記錄：{name}',
    'jsonstream.flush_failed'         => 'JsonStream 刷新失敗',
    'memory.max_samples'              => 'maxSamplesPerKey 必須 >= 1，實際為 {value}',
    'memory.max_series'               => 'maxSeries 必須 >= 0，實際為 {value}',
    'multibackend.no_children'        => 'MultiBackend 至少需要一個子後端',
    'prom.buckets_fold_collision'     => '直方圖邊界必須摺疊為不同的 le 標籤；索引 {index} 處發生衝突',
    'prom.buckets_invalid'            => '直方圖邊界必須有限且嚴格遞增；首個違規位於索引 {index}',
    'prom.duplicate_series'           => 'prometheus textfile：重複序列 {name}，標籤 {labels}',
    'prom.max_series'                 => 'maxSeriesPerFamily 必須 >= 1，實際為 {limit}',
    'prom.name_collision'             => 'prometheus textfile："{first}" 與 "{second}" 被淨化為同一指標名 "{folded}"',
    'prom.name_empty'                  => 'prometheus textfile：指標名 "{name}" 淨化後為空；拒絕發布無法解析的 exposition',
    'prom.label_key_empty'              => 'prometheus textfile：標籤鍵 "{key}"（指標 "{name}"）淨化後為空；拒絕發布無法解析的 exposition',
    'prom.kind_switch'                 => 'prometheus textfile："{name}" 已作為 {first} 輸出；拒絕再將其作為 {second} 輸出；一個指標名稱不能承載兩種類型',
    'prom.bad_line'                    => 'prometheus textfile：拒絕發布格式錯誤的 exposition 行 "{line}"',
    'prom.reserved_label'             => '直方圖指標 "{name}" 不能接受呼叫端提供的 "le" 標籤',
    'prom.summary_reserved_label'     => '摘要指標 "{name}" 不能接受呼叫端提供的 "quantile" 標籤',
    'prom.two_kinds'                  => 'prometheus textfile："{name}" 同時作為{first}和 {kind} 輸出；一個指標名稱不能承載兩種類型',
    'prom.write_incomplete'           => 'prometheus textfile：寫入 {path} 不完整：{reason}',
    'prom.chmod_failed'               => 'Prometheus 文字檔案：無法為 {path} 設定檔案權限模式',
    'prom.file_mode'                  => 'Prometheus 指標：fileMode 必須是 0-0777 的八進位權限遮罩，實際為 {mode}',
    'registry.cardinality_limit'      => 'cardinalityLimit 必須 >= 1，實際為 {limit}',
    'registry.negative_monotonic'     => '單調 {kind} "{name}" 拒絕負值 {value}',
    'registry.register_conflict'      => '指標 "{name}" 已註冊為 {existing}；無法重新註冊為 {incoming}',
    'statsd.write_failed'             => 'StatsD 寫入 {endpoint} 失敗',
];
