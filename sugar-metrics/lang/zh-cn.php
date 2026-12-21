<?php

/**
 * Simplified Chinese translations for sugar-metrics.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'jsonstream.cannot_open_target'   => '无法打开指标目标：{target}',
    'jsonstream.cannot_open_stderr'   => '无法打开 php://stderr',
    'jsonstream.invalid_target'       => '目标必须是路径、资源或 null',
    'jsonstream.write_failed'         => 'JsonStream 写入失败：{name}',
    'statsd.socket_not_resource'      => 'existingSocket 必须是资源',
    'statsd.negative_packet'      => 'maxPacketBytes 不能为负数',
    'exposition.write_failed'      => '暴露响应写入失败',
    'exposition.socket_not_resource'  => '客户端流必须是资源',
    'exposition.negative_timeout'      => 'timeoutSeconds 不能为负数',
    'exposition.write_timeout'         => '暴露响应写入超时：已发送 {written} / {total} 字节，超过 {timeout} 秒期限',
    'statsd.connect_failed'           => 'StatsD 连接 {endpoint} 失败：{errstr} ({errno})',
    'prom.cannot_open'                => 'prometheus textfile：无法打开 {path}',
    'prom.rename_failed'              => 'prometheus textfile：重命名失败：{tmp} -> {dest}',
    'multibackend.aggregate'          => 'MultiBackend：{count} 个子后端失败。错误：{errors}',
    'descriptor.help_empty'           => '描述符 help 不能为空',
    'descriptor.help_invalid'         => '描述符 help 不能包含控制字符',
    'descriptor.label_duplicate'       => '描述符标签键不得包含重复项：{key}',
    'descriptor.label_empty'          => '描述符标签键必须为非空字符串',
    'descriptor.label_invalid'        => '描述符标签键不是有效的 Prometheus 标签名称：{key}',
    'descriptor.name_empty'           => '描述符名称不能为空',
    'descriptor.name_invalid'         => '描述符名称不是有效的 Prometheus 指标名称：{name}',
    'descriptor.type_invalid'         => '描述符类型必须是 counter、gauge、histogram、summary、upDownCounter、asyncCounter、asyncGauge 之一：{type}',
    'jsonstream.encode_failed'        => 'JsonStream 无法编码指标记录：{name}',
    'jsonstream.flush_failed'         => 'JsonStream 刷新失败',
    'memory.max_samples'              => 'maxSamplesPerKey 必须 >= 1，实际为 {value}',
    'memory.max_series'               => 'maxSeries 必须 >= 0，实际为 {value}',
    'multibackend.no_children'        => 'MultiBackend 至少需要一个子后端',
    'prom.buckets_fold_collision'     => '直方图边界必须折叠为不同的 le 标签；索引 {index} 处发生冲突',
    'prom.buckets_invalid'            => '直方图边界必须有限且严格递增；首个违规位于索引 {index}',
    'prom.duplicate_series'           => 'prometheus textfile：重复序列 {name}，标签 {labels}',
    'prom.max_series'                 => 'maxSeriesPerFamily 必须 >= 1，实际为 {limit}',
    'prom.name_collision'             => 'prometheus textfile："{first}" 与 "{second}" 被净化为同一指标名 "{folded}"',
    'prom.name_empty'                  => 'prometheus textfile：指标名 "{name}" 净化后为空；拒绝发布无法解析的 exposition',
    'prom.label_key_empty'              => 'prometheus textfile：标签键 "{key}"（指标 "{name}"）净化后为空；拒绝发布无法解析的 exposition',
    'prom.kind_switch'                 => 'prometheus textfile："{name}" 已作为 {first} 输出；拒绝再将其作为 {second} 输出；一个指标名称不能承载两种类型',
    'prom.bad_line'                    => 'prometheus textfile：拒绝发布格式错误的 exposition 行 "{line}"',
    'prom.reserved_label'             => '直方图指标 "{name}" 不能接受调用方提供的 "le" 标签',
    'prom.summary_reserved_label'     => '摘要指标 "{name}" 不能接受调用方提供的 "quantile" 标签',
    'prom.two_kinds'                  => 'prometheus textfile："{name}" 同时作为{first}和 {kind} 输出；一个指标名称不能承载两种类型',
    'prom.write_incomplete'           => 'prometheus textfile：写入 {path} 不完整：{reason}',
    'prom.chmod_failed'               => 'Prometheus 文本文件：无法为 {path} 设置文件权限模式',
    'prom.file_mode'                  => 'Prometheus 指标：fileMode 必须是 0-0777 的八进制权限掩码，实际为 {mode}',
    'registry.cardinality_limit'      => 'cardinalityLimit 必须 >= 1，实际为 {limit}',
    'registry.negative_monotonic'     => '单调 {kind} "{name}" 拒绝负值 {value}',
    'registry.register_conflict'      => '指标 "{name}" 已注册为 {existing}；无法重新注册为 {incoming}',
    'statsd.write_failed'             => 'StatsD 写入 {endpoint} 失败',
];
