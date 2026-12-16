<?php

/**
 * Czech translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => 'Záznam byl zapsán, ale není již čitelný (vypršel, smazán nebo poškozen)',
    'store.cannot_read'         => 'Nelze číst soubor: {path}',
    'cli.usage_set'             => 'Použití: {bin} set <klíč> [hodnota] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => 'Použití: {bin} get <klíč> [--sanitize]',
    'cli.usage_delete'          => 'Použití: {bin} delete <klíč>',
    'cli.usage_import'           => 'Použití: {bin} import <json|yaml|yml> <cesta> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => 'Použití: {bin} export <json|yaml|yml> [databáze] [vzor]',
    'cli.deleted_n'             => 'Smazáno {count} položek.',
    'cli.unknown_command'       => 'Neznámý příkaz: {cmd}',
    'cli.deleted_none'           => 'Nic nebylo smazáno: žádné záznamy neodpovídají "{key}".',
    'cli.dryrun_none'            => 'Nic by nebylo smazáno: žádné záznamy neodpovídají "{key}".',
    'cli.pattern_not_supported'  => 'get očekává přesný klíč, nikoli vzor. Pro glob vzory použijte "{bin} list <pattern>".',
    'cli.db_deleted'             => 'Databáze "{name}" smazána.',
    'cli.db_not_found'           => 'Databáze nenalezena: {db}',
    'cli.db_did_you_mean'        => 'Mysleli jste databázi \'{db}\'?',
    'store.did_you_mean'         => 'Klíč nenalezen; mysleli jste \'{key}\'?',
    'cli.key_not_found'          => 'Klíč nenalezen: {key}',
    'cli.deleted_one'            => 'Smazána 1 položka.',
    'cli.imported_one'           => 'Importována 1 položka.',
    'cli.imported_n'             => 'Importováno {count} položek.',
    'cli.overwrote_one'          => 'Přepsána 1 položka.',
    'cli.overwrote_n'            => 'Přepsáno {count} položek.',
    'cli.would_delete_one'       => '1 položka by byla smazána.',
    'cli.would_delete_n'         => '{count} položek by bylo smazáno.',
    'cli.pruned_n'               => 'Odstraněno {count} expirovaných položek.',
    'cli.pruned_one'             => 'Odstraněna 1 expirovaná položka.',
    'cli.pruned_none'            => 'Žádné expirované položky k odstranění.',
    'cli.encrypt_no_key'         => 'V systémové klíčenky není dostupné žádné šifrovací tajemství candy-kv; viz README, jak ho uložit.',
    'cli.encrypt_no_openssl'     => 'Toto PHP nemá podporu OpenSSL, hodnoty nelze utěsnit.',
    'cli.sealed_none'            => 'Žádné položky v prostém textu k utěsnění.',
    'cli.sealed_one'             => 'Utěsněna 1 položka.',
    'cli.sealed_n'               => 'Utěsněno {count} položek.',
    'cli.would_seal_one'         => 'Byla by utěsněna 1 položka.',
    'cli.would_seal_n'           => 'Bylo by utěsněno {count} položek.',
    'cli.already_sealed_one'     => 'Již utěsněno: 1 položka.',
    'cli.already_sealed_n'       => 'Již utěsněno: {count} položek.',

    'cli.deleted_few'            => 'Smazány {count} položky.',
    'cli.imported_few'           => 'Importovány {count} položky.',
    'cli.overwrote_few'          => 'Přepsány {count} položky.',
    'cli.would_delete_few'       => '{count} položky by byly smazány.',
    'cli.pruned_few'             => 'Odstraněny {count} expirované položky.',
    'cli.sealed_few'             => 'Utěsněny {count} položky.',
    'cli.would_seal_few'         => 'Byly by utěsněny {count} položky.',
    'cli.already_sealed_few'     => 'Již utěsněno: {count} položky.',
];
