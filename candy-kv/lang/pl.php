<?php

/**
 * Polish translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => 'Wpis został zapisany, ale nie jest już czytelny (wygasły, usunięty lub uszkodzony)',
    'store.cannot_read'         => 'Nie można odczytać pliku: {path}',
    'cli.usage_set'             => 'Użycie: {bin} set <klucz> [wartość] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => 'Użycie: {bin} get <klucz> [--sanitize]',
    'cli.usage_delete'          => 'Użycie: {bin} delete <klucz>',
    'cli.usage_import'           => 'Użycie: {bin} import <json|yaml|yml> <ścieżka> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => 'Użycie: {bin} export <json|yaml|yml> [baza] [wzorzec]',
    'cli.deleted_n'             => 'Usunięto {count} wpisów.',
    'cli.unknown_command'       => 'Nieznane polecenie: {cmd}',
    'cli.deleted_none'           => 'Nic nie usunięto: żadne wpisy nie pasują do "{key}".',
    'cli.dryrun_none'            => 'Nic nie zostałoby usunięte: żadne wpisy nie pasują do "{key}".',
    'cli.pattern_not_supported'  => 'get wymaga dokładnego klucza, nie wzorca. Użyj "{bin} list <pattern>", aby dopasować wzorce glob.',
    'cli.db_deleted'             => 'Baza danych "{name}" usunięta.',
    'cli.db_not_found'           => 'Nie znaleziono bazy danych: {db}',
    'cli.db_did_you_mean'        => 'Czy chodziło o bazę danych \'{db}\'?',
    'store.did_you_mean'         => 'Nie znaleziono klucza; czy chodziło o \'{key}\'?',
    'cli.key_not_found'          => 'Nie znaleziono klucza: {key}',
    'cli.deleted_one'            => 'Usunięto 1 wpis.',
    'cli.imported_one'           => 'Zaimportowano 1 wpis.',
    'cli.imported_n'             => 'Zaimportowano {count} wpisów.',
    'cli.overwrote_one'          => 'Nadpisano 1 wpis.',
    'cli.overwrote_n'            => 'Nadpisano {count} wpisów.',
    'cli.would_delete_one'       => '1 wpis zostałby usunięty.',
    'cli.would_delete_n'         => '{count} wpisów zostałoby usuniętych.',
    'cli.pruned_n'               => 'Usunięto {count} wygasłych wpisów.',
    'cli.pruned_one'             => 'Usunięto 1 wygasły wpis.',
    'cli.pruned_none'            => 'Brak wygasłych wpisów do usunięcia.',
    'cli.encrypt_no_key'         => 'Brak sekredu szyfrowania candy-kv w systemowej bazie kluczy; zobacz README, aby go zapisać.',
    'cli.encrypt_no_openssl'     => 'Ten PHP nie obsługuje OpenSSL, wartości nie mogą być opieczętowane.',
    'cli.sealed_none'            => 'Brak wpisów jawnych do opieczętowania.',
    'cli.sealed_one'             => 'Opieczętowano 1 wpis.',
    'cli.sealed_n'               => 'Opieczętowano {count} wpisów.',
    'cli.would_seal_one'         => 'Opieczętowałby 1 wpis.',
    'cli.would_seal_n'           => 'Opieczętowałby {count} wpisów.',
    'cli.already_sealed_one'     => 'Już opieczętowane: 1 wpis.',
    'cli.already_sealed_n'       => 'Już opieczętowane: {count} wpisów.',

    'cli.deleted_few'            => 'Usunięto {count} wpisy.',
    'cli.imported_few'           => 'Zaimportowano {count} wpisy.',
    'cli.overwrote_few'          => 'Nadpisano {count} wpisy.',
    'cli.would_delete_few'       => '{count} wpisy zostałyby usunięte.',
    'cli.pruned_few'             => 'Usunięto {count} wygasłe wpisy.',
    'cli.sealed_few'             => 'Opieczętowano {count} wpisy.',
    'cli.would_seal_few'         => 'Opieczętowałby {count} wpisy.',
    'cli.already_sealed_few'     => 'Już opieczętowane: {count} wpisy.',
];
