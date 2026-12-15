<?php

/**
 * Simplified Chinese translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => '致命日志：{message}',
    'logger.invalid_stream' => '流必须是有效的资源',
    'logger.unwritable_stream' => '流不可写',
    'logger.unwritable_path' => "日志路径 '{path}' 不是常规文件",
    'psrbridge.not_string' => '日志级别必须是 PSR-3 LogLevel 常量之一；收到 {got}',
    'psrbridge.unknown_level' => '未知日志级别 \'{level}\'；期望 PSR-3 LogLevel 常量之一',
    'parts.unknown' => '未知的日志行部件：{parts}',
    'parts.duplicate' => '重复的日志行部件：{parts}',
    'log.fatal_error' => '致命错误',
    'log.fatal_parse' => '解析错误',
    'log.fatal_core' => '核心错误',
    'log.fatal_compile' => '编译错误',
    'log.fatal_user' => '用户错误',
    'log.fatal_shutdown' => '关闭错误',
    'logger.unopenable_stream' => '无法打开日志文件 \'{path}\'',
    'reader.negative_count' => '行数必须为零或更大；收到 {count}',
    'reader.unreadable' => '无法读取日志文件 \'{path}\'',
    'rotator.non_positive_bytes' => '轮转字节上限必须大于 0；收到 {value}',
    'rotator.negative_keep' => '轮转保留的代数必须不小于 0；收到 {value}',
    'rotator.rotate_failed' => '无法轮转日志文件 \'{path}\'',
    'viewer.not_positive' => '{name} 必须大于零；收到 {value}',
    'window.growth_too_small' => '{name} 必须不小于 2；收到 {value}',
];
