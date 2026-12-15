<?php

/**
 * Japanese translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => '致命的ログ：{message}',
    'logger.invalid_stream' => 'ストリームは有効なリソースである必要があります',
    'logger.unwritable_stream' => 'ストリームは書き込み可能ではありません',
    'logger.unwritable_path' => "ログパス '{path}' は通常のファイルではありません",
    'psrbridge.not_string' => 'ログレベルは PSR-3 LogLevel 定数のいずれかでなければなりません。取得値: {got}',
    'psrbridge.unknown_level' => '不明なログレベル \'{level}\'。PSR-3 LogLevel 定数のいずれかを期待しています',
    'parts.unknown' => '不明なログ行の項目: {parts}',
    'parts.duplicate' => '重複したログ行の項目: {parts}',
    'log.fatal_error' => '致命的エラー',
    'log.fatal_parse' => '構文解析エラー',
    'log.fatal_core' => 'コアエラー',
    'log.fatal_compile' => 'コンパイルエラー',
    'log.fatal_user' => 'ユーザエラー',
    'log.fatal_shutdown' => 'シャットダウンエラー',
    'logger.unopenable_stream' => 'ログファイル \'{path}\' を開けません',
    'reader.negative_count' => '行数は 0 以上である必要があります（{count} が指定されました）',
    'reader.unreadable' => 'ログファイル \'{path}\' を読み取れません',
    'rotator.non_positive_bytes' => 'ローテーションのバイト上限は 0 より大きい値である必要があります（{value} が指定されました）',
    'rotator.negative_keep' => 'ローテーションで保持する世代数は 0 以上である必要があります（{value} が指定されました）',
    'rotator.rotate_failed' => 'ログファイル \'{path}\' をローテートできません',
    'viewer.not_positive' => '{name} は 0 より大きい必要があります（{value} が指定されました）',
    'window.growth_too_small' => '{name} は 2 以上である必要があります（{value} が指定されました）',
];
