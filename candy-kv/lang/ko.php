<?php

/**
 * Korean translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => '항목을 저장했지만 더 이상 읽을 수 없습니다 (만료, 삭제 또는 손상)',
    'store.cannot_read'         => '파일을 읽을 수 없음: {path}',
    'cli.usage_set'             => '사용법: {bin} set <키> [값] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => '사용법: {bin} get <키> [--sanitize]',
    'cli.usage_delete'          => '사용법: {bin} delete <키>',
    'cli.usage_import'           => '사용법: {bin} import <json|yaml|yml> <경로> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => '사용법: {bin} export <json|yaml|yml> [데이터베이스] [패턴]',
    'cli.deleted_n'             => '{count}개 항목을 삭제했습니다.',
    'cli.unknown_command'       => '알 수 없는 명령: {cmd}',
    'cli.deleted_none'           => '삭제된 항목 없음: "{key}"와(과) 일치하는 항목이 없습니다.',
    'cli.dryrun_none'            => '삭제될 항목 없음: "{key}"와(과) 일치하는 항목이 없습니다.',
    'cli.pattern_not_supported'  => 'get은 정확한 키만 받으며 패턴은 받지 않습니다. 패턴 검색은 "{bin} list <pattern>"을(를) 사용하세요.',
    'cli.db_deleted'             => '데이터베이스 "{name}"을 삭제했습니다.',
    'cli.db_not_found'           => '데이터베이스를 찾을 수 없습니다: {db}',
    'cli.db_did_you_mean'        => '\'{db}\' 데이터베이스를 의미하셨나요?',
    'store.did_you_mean'         => '키를 찾을 수 없습니다; \'{key}\'을(를) 의미하셨나요?',
    'cli.key_not_found'          => '키를 찾을 수 없습니다: {key}',
    'cli.deleted_one'            => '1개를 삭제했습니다.',
    'cli.imported_one'           => '1개를 가져왔습니다.',
    'cli.imported_n'             => '{count}개를 가져왔습니다.',
    'cli.overwrote_one'          => '1개를 덮어썼습니다.',
    'cli.overwrote_n'            => '{count}개를 덮어썼습니다.',
    'cli.would_delete_one'       => '1개를 삭제합니다.',
    'cli.would_delete_n'         => '{count}개를 삭제합니다.',
    'cli.pruned_n'               => '만료된 항목 {count}개를 제거했습니다.',
    'cli.pruned_one'             => '만료된 항목 1개를 제거했습니다.',
    'cli.pruned_none'            => '제거할 만료된 항목이 없습니다.',
    'cli.encrypt_no_key'         => 'OS 키 저장소에 candy-kv 암호화 시크릿이 없습니다. 저장 방법은 README를 참조하세요.',
    'cli.encrypt_no_openssl'     => '이 PHP는 OpenSSL을 지원하지 않아 값을 봉인할 수 없습니다.',
    'cli.sealed_none'            => '봉인할 평문 항목이 없습니다.',
    'cli.sealed_one'             => '항목 1개를 봉인했습니다.',
    'cli.sealed_n'               => '항목 {count}개를 봉인했습니다.',
    'cli.would_seal_one'         => '항목 1개를 봉인합니다(미리보기).',
    'cli.would_seal_n'           => '항목 {count}개를 봉인합니다(미리보기).',
    'cli.already_sealed_one'     => '이미 봉인됨: 1개.',
    'cli.already_sealed_n'       => '이미 봉인됨: {count}개.',

];
