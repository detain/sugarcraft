<?php

/**
 * Italian translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => 'La voce è stata scritta ma non è più leggibile (scaduta, eliminata o corrotta)',
    'store.cannot_read'         => 'Impossibile leggere il file: {path}',
    'cli.usage_set'             => 'Uso: {bin} set <chiave> [valore] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => 'Uso: {bin} get <chiave> [--sanitize]',
    'cli.usage_delete'          => 'Uso: {bin} delete <chiave>',
    'cli.usage_import'           => 'Uso: {bin} import <json|yaml|yml> <percorso> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => 'Uso: {bin} export <json|yaml|yml> [db] [pattern]',
    'cli.deleted_n'             => '{count} voci eliminate.',
    'cli.unknown_command'       => 'Comando sconosciuto: {cmd}',
    'cli.deleted_none'           => 'Niente eliminato: nessuna voce corrisponde a "{key}".',
    'cli.dryrun_none'            => 'Non verrebbe eliminato nulla: nessuna voce corrisponde a "{key}".',
    'cli.pattern_not_supported'  => 'get richiede una chiave esatta, non un pattern. Usa "{bin} list <pattern>" per i pattern glob.',
    'cli.db_deleted'             => 'Database "{name}" eliminato.',
    'cli.db_not_found'           => 'Database non trovato: {db}',
    'cli.db_did_you_mean'        => 'Intendevi il database \'{db}\'?',
    'store.did_you_mean'         => 'Chiave non trovata; intendevi \'{key}\'?',
    'cli.key_not_found'          => 'Chiave non trovata: {key}',
    'cli.deleted_one'            => '1 voce eliminata.',
    'cli.imported_one'           => '1 voce importata.',
    'cli.imported_n'             => '{count} voci importate.',
    'cli.overwrote_one'          => '1 voce sovrascritta.',
    'cli.overwrote_n'            => '{count} voci sovrascritte.',
    'cli.would_delete_one'       => 'Verrà eliminata 1 voce.',
    'cli.would_delete_n'         => 'Verranno eliminate {count} voci.',
    'cli.pruned_n'               => 'Rimosse {count} voci scadute.',
    'cli.pruned_one'             => 'Rimossa 1 voce scaduta.',
    'cli.pruned_none'            => 'Nessuna voce scaduta da rimuovere.',
    'cli.encrypt_no_key'         => 'Nessun segreto di cifratura candy-kv disponibile nel portachiavi di sistema; vedi il README per salvarne uno.',
    'cli.encrypt_no_openssl'     => 'Questo PHP non supporta OpenSSL, i valori non possono essere sigillati.',
    'cli.sealed_none'            => 'Nessuna voce in chiaro da sigillare.',
    'cli.sealed_one'             => '1 voce sigillata.',
    'cli.sealed_n'               => '{count} voci sigillate.',
    'cli.would_seal_one'         => 'Sigillerebbe 1 voce.',
    'cli.would_seal_n'           => 'Sigillerebbe {count} voci.',
    'cli.already_sealed_one'     => 'Già sigillata: 1 voce.',
    'cli.already_sealed_n'       => 'Già sigillate: {count} voci.',

];
