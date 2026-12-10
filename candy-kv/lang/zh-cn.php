<?php

/**
 * Simplified Chinese translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => '条目已写入但不再可读（已过期、已删除或已损坏）',
    'store.cannot_read'         => '无法读取文件：{path}',
    'cli.usage_set'             => '用法：{bin} set <键> [值] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => '用法：{bin} get <键> [--sanitize]',
    'cli.usage_delete'          => '用法：{bin} delete <键>',
    'cli.usage_import'           => '用法：{bin} import <json|yaml|yml> <路径> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => '用法：{bin} export <json|yaml|yml> [数据库] [模式]',
    'cli.deleted_n'             => '已删除 {count} 个条目。',
    'cli.unknown_command'       => '未知命令：{cmd}',
    'cli.deleted_none'           => '未删除任何内容：没有条目匹配 "{key}"。',
    'cli.dryrun_none'            => '不会删除任何内容：没有条目匹配 "{key}"。',
    'cli.pattern_not_supported'  => 'get 需要精确的键，而不是模式。使用 "{bin} list <pattern>" 来匹配通配符模式。',
    'cli.db_deleted'             => '已删除数据库 "{name}"。',
    'cli.db_not_found'           => '未找到数据库：{db}',
    'cli.db_did_you_mean'        => '您是指数据库 \'{db}\' 吗？',
    'store.did_you_mean'         => '未找到键；您是想要 \'{key}\' 吗？',
    'cli.key_not_found'          => '未找到键：{key}',
    'cli.deleted_one'            => '已删除 1 个条目。',
    'cli.imported_one'           => '已导入 1 个条目。',
    'cli.imported_n'             => '已导入 {count} 个条目。',
    'cli.overwrote_one'          => '已覆盖 1 个条目。',
    'cli.overwrote_n'            => '已覆盖 {count} 个条目。',
    'cli.would_delete_one'       => '将删除 1 个条目。',
    'cli.would_delete_n'         => '将删除 {count} 个条目。',
    'cli.pruned_n'               => '已移除 {count} 个过期条目。',
    'cli.pruned_one'             => '已移除 1 个过期条目。',
    'cli.pruned_none'            => '没有需要移除的过期条目。',
    'cli.encrypt_no_key'         => '系统密钥库中没有可用的 candy-kv 加密密钥；请参阅 README 了解如何存储。',
    'cli.encrypt_no_openssl'     => '此 PHP 不支持 OpenSSL，无法封存值。',
    'cli.sealed_none'            => '没有需要封存的明文条目。',
    'cli.sealed_one'             => '已封存 1 个条目。',
    'cli.sealed_n'               => '已封存 {count} 个条目。',
    'cli.would_seal_one'         => '将封存 1 个条目。',
    'cli.would_seal_n'           => '将封存 {count} 个条目。',
    'cli.already_sealed_one'     => '此前已封存：1 个条目。',
    'cli.already_sealed_n'       => '此前已封存：{count} 个条目。',

];
