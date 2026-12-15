<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Cli\ParsedArgs;
use SugarCraft\Code\Cli\Subcommands;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionResolver;
use SugarCraft\Code\Session\TitleSource;
use SugarCraft\Code\Support\ReservedSessionGrammar;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * P-A3 — `candy-code session list|show|import|rename|delete|pin|unpin|
 * archive|unarchive` and the subcommand-scoped flags that make `session list
 * --archived` parse at all (Appendix P §3.4; the `import` verb arrived with
 * C-SES-7.b and its own door-matrix file, SessionImportSubcommandTest).
 *
 * In-process, the way SubcommandsMcpImportTest drives its verb: ArgvParser →
 * Subcommands::dispatch with `HOME` pointed at a private directory, so
 * Bootstrap::sessionStore() opens the fixture database the test seeded.
 * stdout is ob-captured; stderr is not capturable in-process, so every
 * failure arm is asserted through the `--output-format json` document.
 */
final class SessionSubcommandsTest extends TestCase
{
    use HomeSandboxTrait;

    private string $home;
    private string|false $originalRetention;
    private EnhancedSessionStore $store;
    private string $kid;

    protected function setUp(): void
    {
        $this->home = (string) realpath(sys_get_temp_dir()) . '/pa3-' . uniqid((string) getmypid(), true);
        self::assertTrue(mkdir($this->home . '/.candy-code', 0700, true));
        chmod($this->home, 0700);
        $this->originalRetention = getenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        $this->useHomeSandbox($this->home);
        putenv('CANDY_CODE_SESSION_RETENTION_DAYS');

        $this->store = new EnhancedSessionStore($this->home . '/.candy-code/session.db');
        $this->store->createSession('sess-main-0001', 'openai', 'gpt-4o', null, 'login work');
        $this->store->createSession('sess-arch-0002', 'openai', 'gpt-4o', null, 'old spike');
        $this->store->archive('sess-arch-0002');
        $this->kid = $this->store->createChildSession('sess-main-0001', SessionKind::Subagent, 'explore', 'call-1', 'openai', 'gpt-4o');
        $this->store->recordTurn('sess-main-0001', 'make the login controller use the guard');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        putenv($this->originalRetention === false
            ? 'CANDY_CODE_SESSION_RETENTION_DAYS'
            : 'CANDY_CODE_SESSION_RETENTION_DAYS=' . $this->originalRetention);
        $this->removeTree($this->home);
    }

    // ── the parser: scoped flags ─────────────────────────────────────────

    public function testAVerbsOwnFlagsParseAfterItAndNowhereElse(): void
    {
        $args = ArgvParser::parse(['candy-code', 'session', 'list', '--archived', '--limit', '5', '--children']);
        self::assertSame([], $args->unknownFlags);
        self::assertNull($args->usageError);
        self::assertSame(['list'], $args->subcommandArgs);
        self::assertSame(['--archived' => true, '--limit' => '5', '--children' => true], $args->subcommandFlags);

        $inline = ArgvParser::parse(['candy-code', 'session', 'list', '--limit=7']);
        self::assertSame(['--limit' => '7'], $inline->subcommandFlags);

        // Before the verb, or after a verb that does not own it, it is unknown.
        self::assertSame(['--all'], ArgvParser::parse(['candy-code', '--all', 'session', 'list'])->unknownFlags);
        self::assertSame(['--all'], ArgvParser::parse(['candy-code', 'models', '--all'])->unknownFlags);
        self::assertSame(['--all'], ArgvParser::parse(['candy-code', '--all'])->unknownFlags);

        // A global flag after the verb keeps its global meaning.
        self::assertSame('json', ArgvParser::parse(['candy-code', 'session', 'list', '--output-format', 'json'])->outputFormat);

        // `--` still makes a dash-led token an operand, not a flag.
        $sep = ArgvParser::parse(['candy-code', 'session', 'delete', '--', '--all']);
        self::assertSame(['delete', '--all'], $sep->subcommandArgs);
        self::assertSame([], $sep->subcommandFlags);
    }

    public function testAValueFlagWithoutAValueAndASwitchWithOneAreUsageErrors(): void
    {
        self::assertSame(
            'candy-code: session --limit expects a value, but the argument list ended',
            ArgvParser::parse(['candy-code', 'session', 'list', '--limit'])->usageError,
        );
        self::assertSame(
            'candy-code: session --limit expects a value, but the next argument is the option --all',
            ArgvParser::parse(['candy-code', 'session', 'list', '--limit', '--all'])->usageError,
        );
        self::assertSame(
            'candy-code: session --limit expects a value, but the value is empty',
            ArgvParser::parse(['candy-code', 'session', 'list', '--limit='])->usageError,
        );
        self::assertSame(
            'candy-code: session --all takes no value',
            ArgvParser::parse(['candy-code', 'session', 'list', '--all=yes'])->usageError,
        );
    }

    public function testEveryScopedFlagBelongsToAVerbTheParserAccepts(): void
    {
        foreach (array_keys(ParsedArgs::SUBCOMMAND_FLAGS) as $verb) {
            self::assertContains($verb, ParsedArgs::SUBCOMMANDS);
        }
    }

    // ── list ─────────────────────────────────────────────────────────────

    public function testListShowsTheUsersOwnLiveSessionsByDefault(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'list']);

        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('sess-main-0001', $out);
        self::assertStringContainsString('login work', $out);
        // C-SES-1.a: the spend column sits between turns and provider/model;
        // a never-billed row prints the em dash.
        self::assertMatchesRegularExpression('/sess-main-0001\s+\S+ \S+\s+main\s+1t\s+—\s+openai\/gpt-4o\s+login work/', $out);
        self::assertStringNotContainsString('sess-arch-0002', $out, 'archived rows are hidden by default');
        self::assertStringNotContainsString($this->kid, $out, 'sub-agent rows are hidden by default');
    }

    public function testListFlagsWidenTheQueryAndMarkPinnedAndArchivedRows(): void
    {
        $this->store->setPinned('sess-main-0001', true);

        [, $archived] = $this->dispatch(['session', 'list', '--archived']);
        self::assertStringContainsString('old spike [archived]', $archived);
        self::assertStringNotContainsString($this->kid, $archived);
        self::assertMatchesRegularExpression('/^★ sess-main-0001/m', $archived);

        [, $children] = $this->dispatch(['session', 'list', '--children']);
        self::assertMatchesRegularExpression('/' . $this->kid . '\s+\S+ \S+\s+subagent/', $children);
        self::assertStringNotContainsString('sess-arch-0002', $children);

        [, $all] = $this->dispatch(['session', 'list', '--all']);
        foreach (['sess-main-0001', 'sess-arch-0002', $this->kid] as $id) {
            self::assertStringContainsString($id, $all);
        }

        [, $one] = $this->dispatch(['session', 'list', '--all', '--limit', '1']);
        // NN-09 (OD-1 clause j): a limited table still leads with the fixed-width
        // untranslated header, so `--limit 1` is header plus the one row. The
        // header is byte-pinned at its exact column shape (id width 14, forced
        // by sess-main-0001) because that shape IS the feature; BinCandyCode
        // DispatchTest holds the offset-agreement legs beside it.
        self::assertSame(2, substr_count(trim($one), "\n") + 1, $one);
        // rtrim only — the header's two leading star-slot spaces are part of
        // its fixed-width shape and trim() would eat them before the byte-pin.
        $oneLines = explode("\n", rtrim($one));
        self::assertSame('  ID              UPDATED              KIND        TURNS  SPEND      PROVIDER/MODEL            NAME', $oneLines[0], 'the header names every column at its fixed offset: ' . $one);
        self::assertStringStartsWith('★ sess-main-0001', $oneLines[1], 'pinned rows list first — under the header, one line below');
    }

    public function testListJsonCarriesTheNewColumns(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'list', '--all', '--output-format', 'json']);
        self::assertSame(0, $rc);
        $rows = json_decode($out, true)['result']['sessions'];
        $byId = array_column($rows, null, 'id');

        self::assertSame('main', $byId['sess-main-0001']['kind']);
        self::assertSame(1, $byId['sess-main-0001']['turns']);
        self::assertSame('gpt-4o', $byId['sess-main-0001']['model']);
        self::assertFalse($byId['sess-main-0001']['pinned']);
        self::assertNull($byId['sess-main-0001']['archived_at']);
        self::assertNotNull($byId['sess-arch-0002']['archived_at']);
        self::assertSame('subagent', $byId[$this->kid]['kind']);
        self::assertSame('sess-main-0001', $byId[$this->kid]['parent_id']);
    }

    public function testListPrintsTheCachedLedgerSpendAndTheJsonRowsCarryIt(): void
    {
        // Priced: one accounted call, spelled by the SAME formatter the
        // tracker readout uses — the exact figure, not a substring.
        $this->store->appendUsageRecord('sess-main-0001', Usage::new(totalTokens: 18, costUsd: 0.025, inputTokens: 11, outputTokens: 7), 'gpt-4o');
        // Unpriced: a lower bound, `≥$`, never a bare `$`.
        $this->store->appendUsageRecord('sess-arch-0002', Usage::new(totalTokens: 10, costUsd: 0.5, inputTokens: 6, outputTokens: 4, unpricedModel: 'mystery-model'), 'mystery-model');

        [, $out] = $this->dispatch(['session', 'list', '--all']);
        self::assertMatchesRegularExpression('/sess-main-0001\s+\S+ \S+\s+main\s+1t\s+\$0\.0250\s+openai\/gpt-4o/', $out);
        self::assertMatchesRegularExpression('/sess-arch-0002\s+\S+ \S+\s+main\s+0t\s+≥\$0\.5000\s+openai\/gpt-4o/', $out);
        self::assertMatchesRegularExpression('/' . $this->kid . '\s+\S+ \S+\s+subagent\s+\d+t\s+—\s/', $out, 'an unaccounted row prints the dash');

        [$rc, $json] = $this->dispatch(['session', 'list', '--all', '--output-format', 'json']);
        self::assertSame(0, $rc);
        $byId = array_column(json_decode($json, true)['result']['sessions'], null, 'id');

        self::assertSame(0.025, $byId['sess-main-0001']['spentUsd']);
        self::assertFalse($byId['sess-main-0001']['spendUnpriced']);
        self::assertSame(0.5, $byId['sess-arch-0002']['spentUsd']);
        self::assertTrue($byId['sess-arch-0002']['spendUnpriced']);
        self::assertNull($byId[$this->kid]['spentUsd'], 'never-billed is null, not zero');
        self::assertFalse($byId[$this->kid]['spendUnpriced']);
    }

    public function testABadLimitAndAFlagForAnotherActionAreUsageErrors(): void
    {
        // 1021 F-7 (w1a follow-up): these envelope pins previously carried the
        // `candy-code: ` label inside `error.message` — the contaminated
        // contract F-7 removed. Under the single choke the document carries
        // the raw sentence and stderr carries the label; the strings below
        // are the Subcommands' own messages, label-free.
        self::assertSame(
            'session list --limit 0: not a positive whole number',
            $this->usageDoor(['session', 'list', '--limit', '0']),
        );
        self::assertSame(
            'session show: --all does not apply to this action',
            $this->usageDoor(['session', 'show', 'sess-main-0001', '--all']),
        );
        self::assertSame(
            'session list: --with-children does not apply to this action',
            $this->usageDoor(['session', 'list', '--with-children']),
        );
        self::assertSame('session list extra: unexpected operand', $this->usageDoor(['session', 'list', 'extra']));
        self::assertSame('session frob: unknown action', $this->usageDoor(['session', 'frob']));
        // C-SES-7.b grew the action list to nine, so `import` clears the
        // unknown-action door: the verb now reports its own missing operand.
        self::assertSame('session import: no transcript file given', $this->usageDoor(['session', 'import']));
    }

    // ── target resolution ────────────────────────────────────────────────

    public function testTargetsResolveByIdNamePrefixAcrossKindsAndArchivedRows(): void
    {
        self::assertSame('sess-main-0001', SessionResolver::find($this->store, 'sess-main-0001')?->id);
        self::assertSame('sess-main-0001', SessionResolver::find($this->store, 'login work')?->id);
        self::assertSame('sess-arch-0002', SessionResolver::find($this->store, 'sess-a')?->id, 'an archived row resolves by prefix');
        self::assertSame($this->kid, SessionResolver::find($this->store, substr($this->kid, 0, 8))?->id, 'a sub-agent row resolves by prefix');
        self::assertNull(SessionResolver::find($this->store, 'sess-'), 'an ambiguous prefix names nothing');
        self::assertCount(2, SessionResolver::matches($this->store, 'sess-'));
        self::assertSame([], SessionResolver::matches($this->store, ''));
    }

    public function testAnAmbiguousPrefixIsExitTwoAndListsTheCandidates(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'pin', 'sess-', '--output-format', 'json']);

        self::assertSame(NonInteractive::EXIT_CONFIG, $rc);
        $error = json_decode($out, true)['error'];
        self::assertSame('usage', $error['type']);
        // 1021 F-7: the envelope message is the raw sentence (stderr owns the label).
        self::assertSame('session pin sess-: ambiguous id prefix, 2 sessions match', $error['message']);
        self::assertFalse($this->store->listSessionsFiltered(
            \SugarCraft\Code\Session\SessionQuery::new()->withPinnedFirst(),
        )[0]->pinned, 'nothing was pinned');
    }

    public function testAnUnknownTargetIsExitOneAndAMissingOneIsExitTwo(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'show', 'zzzz', '--output-format', 'json']);
        self::assertSame(NonInteractive::EXIT_FAILURE, $rc);
        self::assertSame('not-found', json_decode($out, true)['error']['type']);

        // 1021 F-7: raw envelope sentences, label lives on stderr.
        self::assertSame('session show: no session id given', $this->usageDoor(['session', 'show']));
        self::assertSame('session rename: no title given', $this->usageDoor(['session', 'rename', 'sess-main-0001']));
    }

    /**
     * m54: 'agent:' is bridge channel-policy grammar — the rename verb refuses
     * it at the usage door before any store write, same exit as every other
     * usage error.
     */
    public function testRenamingIntoTheReservedAgentPrefixIsExitTwoAndWritesNothing(): void
    {
        self::assertSame(
            'the "agent:" session-name prefix is reserved for bridge channel policy',
            $this->usageDoor(['session', 'rename', 'sess-main-0001', 'agent:spy']),
        );
        self::assertSame('login work', $this->store->getSession('sess-main-0001')['name'], 'nothing was renamed');
    }

    /**
     * candy-code-016 (STEP-88): the reserved-prefix refusal is catalogue
     * copy, not a hardcoded English string — under a non-en locale the
     * sentence resolves through the de catalogue (the exact-bytes pin
     * above proves the en half; reverting refusalMessage() to a literal
     * reddens THIS arm, not that one).
     */
    public function testTheReservedPrefixRefusalTravelsThroughTheLangCatalogue(): void
    {
        $german = require \dirname(__DIR__, 2) . '/lang/de.php';

        $translated = Lang::inLocale('de', static fn (): string => ReservedSessionGrammar::refusalMessage());

        self::assertSame(
            $german['cli.session.rename.reserved'],
            $translated,
            'the refusal resolves through the de catalogue, not a hardcoded string',
        );
        self::assertStringNotContainsString('session-name prefix', $translated, 'the German copy carries no English sentence');
    }

    // ── show / rename / pin / archive / delete ───────────────────────────

    public function testShowPrintsTheRowAndTheTranscript(): void
    {
        $this->store->saveTranscript('sess-main-0001', [
            Message::user('make the login controller use the guard'),
            Message::assistant('Done: LoginController now uses the session guard.'),
        ]);

        [$rc, $out] = $this->dispatch(['session', 'show', 'login work']);
        self::assertSame(0, $rc, $out);
        self::assertStringStartsWith("# login work\n", $out);
        self::assertStringContainsString('- id: sess-main-0001', $out);
        self::assertStringContainsString('- model: openai/gpt-4o', $out);
        self::assertStringContainsString('LoginController now uses the session guard', $out);

        [$rc, $json] = $this->dispatch(['session', 'show', 'sess-m', '--output-format', 'json']);
        self::assertSame(0, $rc);
        $result = json_decode($json, true)['result'];
        self::assertSame('sess-main-0001', $result['session']['id']);
        self::assertCount(2, $result['messages']);
    }

    public function testRenameRecordsAUserTitleFromEveryWordAfterTheTarget(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'rename', 'sess-m', 'Auth', 'refactor']);

        self::assertSame(0, $rc, $out);
        $row = $this->store->getSession('sess-main-0001');
        self::assertSame('Auth refactor', $row['name']);
        self::assertSame(TitleSource::User->value, $row['title_source']);
    }

    public function testPinArchiveAndTheirInversesAreIdempotent(): void
    {
        [$rc, $out] = $this->dispatch(['session', 'pin', 'sess-m']);
        self::assertSame(0, $rc);
        self::assertSame("Pinned session sess-main-0001\n", $out);
        self::assertSame(1, (int) $this->store->getSession('sess-main-0001')['pinned']);

        [, $again] = $this->dispatch(['session', 'pin', 'sess-m']);
        self::assertSame("Session sess-main-0001 is already pinned\n", $again);

        [, $unpin] = $this->dispatch(['session', 'unpin', 'sess-m', '--output-format', 'json']);
        self::assertSame(['session' => 'sess-main-0001', 'action' => 'unpin', 'changed' => true], json_decode($unpin, true)['result']);

        [, $unarchive] = $this->dispatch(['session', 'unarchive', 'sess-a']);
        self::assertSame("Unarchived session sess-arch-0002\n", $unarchive);
        self::assertNull($this->store->getSession('sess-arch-0002')['archived_at']);

        [, $archive] = $this->dispatch(['session', 'archive', 'old spike']);
        self::assertSame("Archived session sess-arch-0002\n", $archive);
        self::assertNotNull($this->store->getSession('sess-arch-0002')['archived_at']);
    }

    public function testDeleteTakesSubAgentChildrenAndWithChildrenTakesBranchesToo(): void
    {
        $branch = $this->store->forkSession('sess-main-0001');

        [$rc, $out] = $this->dispatch(['session', 'delete', 'sess-m', '--output-format', 'json']);
        self::assertSame(0, $rc, $out);
        $result = json_decode($out, true)['result'];
        self::assertSame('sess-main-0001', $result['deleted']);
        self::assertSame(['sess-main-0001', $this->kid], $result['deletedIds']);
        self::assertNotNull($this->store->getSession($branch), 'a branch is detached and kept by default');

        $kid = $this->store->createChildSession($branch, SessionKind::Background, 'bg', null, 'openai', 'gpt-4o');
        [$rc, $text] = $this->dispatch(['session', 'delete', $branch, '--with-children']);
        self::assertSame(0, $rc, $text);
        self::assertSame('Deleted session ' . $branch . "; child sessions removed with it: 1\n", $text);
        self::assertNull($this->store->getSession($kid));
    }

    /**
     * CC-QA-1: a corrupt `session.db` is a stated funnel notice at exit 1,
     * not an uncaught `PDOException` at exit 255. At base every verb below
     * died inside the store constructor — the file is not a database, and
     * the first `PRAGMA` says so — so each arm was RED first, naming the 255
     * or the raw trace (or both; the JSON arms were empty pipes on top). The
     * store's own constructor KEEPS that loud failure (a library caller must
     * still see it); the funnel is the verb's job. `usage` rides as the
     * control: its door predates this change and stays green across it,
     * pinning the degraded-RESULT shape the fix reuses.
     */
    public function testACorruptStoreIsAFunnelNoticeAtExitOneOnEveryVerbNotATrace(): void
    {
        $this->corruptStore();

        [$rc, $out] = $this->dispatch(['session', 'list', '--output-format', 'json']);
        self::assertSame(NonInteractive::EXIT_FAILURE, $rc, $out);
        self::assertStringNotContainsString('PDOException', $out);
        $decoded = json_decode(trim($out), true);
        self::assertIsArray($decoded, "stdout was not a JSON envelope: {$out}");
        self::assertFalse($decoded['result']['opened'] ?? 'unset', $out);
        self::assertStringContainsString('cannot open the session store', $out);

        file_put_contents($this->home . '/transcript.jsonl', "{\n");

        foreach ([['show', 'sess-m'], ['rename', 'sess-m', 'New'], ['delete', 'sess-m'],
                 ['pin', 'sess-m'], ['import', $this->home . '/transcript.jsonl']] as $verb) {
            [$rc, $out] = $this->dispatch(['session', ...$verb, '--output-format', 'json']);
            self::assertSame(NonInteractive::EXIT_FAILURE, $rc, $verb[0] . ': ' . $out);
            self::assertStringNotContainsString('PDOException', $out, $verb[0] . ': ' . $out);
        }

        // The text path: the notice rides stderr, so stdout stays clean.
        [$rc, $out] = $this->dispatch(['session', 'list']);
        self::assertSame(NonInteractive::EXIT_FAILURE, $rc, $out);
        self::assertSame('', $out);

        // The control: `usage` already funneled this exact construction before
        // CC-QA-1; its stated-reason exit 1 must not regress.
        [$rc, $out] = $this->dispatch(['usage', '--output-format', 'json']);
        self::assertSame(NonInteractive::EXIT_FAILURE, $rc, $out);
        $usage = json_decode(trim($out), true);
        self::assertStringContainsString('file is not a database', (string) $usage['result']['usage']['reason'], $out);
    }

    /**
     * Replace the seeded store with bytes that are not a database, dropping
     * the WAL sidecars with them — a valid WAL header shadows a rewritten
     * main file for a fresh connection, so the corruption only bites once the
     * sidecars are gone. The seeded $this->store connection is released
     * first: Windows holds SQLite's byte-range locks and sharing mode on an
     * open database, so neither the unlink nor the rewrite lands while it
     * lives. Every arm below builds a FRESH connection, which is what reads
     * the dead bytes.
     */
    private function corruptStore(): void
    {
        unset($this->store);
        gc_collect_cycles();
        @unlink($this->home . '/.candy-code/session.db-wal');
        @unlink($this->home . '/.candy-code/session.db-shm');
        file_put_contents($this->home . '/.candy-code/session.db', str_repeat('not a database ', 400));
    }

    /**
     * @param list<string> $args
     *
     * @return array{0:int,1:string}
     */
    private function dispatch(array $args): array
    {
        ob_start();
        $rc = Subcommands::dispatch(ArgvParser::parse(['candy-code', ...$args]));

        return [$rc, (string) ob_get_clean()];
    }

    /**
     * @param list<string> $args
     */
    private function usageDoor(array $args): string
    {
        [$rc, $stdout] = $this->dispatch([...$args, '--output-format', 'json']);
        self::assertSame(NonInteractive::EXIT_CONFIG, $rc, $stdout);
        $decoded = json_decode(trim($stdout), true);
        self::assertIsArray($decoded, "stdout was not a JSON envelope: {$stdout}");
        self::assertSame('usage', $decoded['error']['type'] ?? null, $stdout);

        return (string) ($decoded['error']['message'] ?? '');
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
