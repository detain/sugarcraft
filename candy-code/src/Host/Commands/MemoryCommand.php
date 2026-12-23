<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Agents\MemoryScope;
use SugarCraft\Code\Commands\MemoryHistoryCommand;
use SugarCraft\Code\Commands\ShareCommand;
use SugarCraft\Code\Context\MemoryBlock;
use SugarCraft\Code\Context\ProjectMemoryWriter;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Memory\ForeignMemoryImporter;
use SugarCraft\Code\Memory\MemoryEntry;
use SugarCraft\Code\Memory\MemoryHistory;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Memory\MemoryWriter;
use SugarCraft\Code\Memory\UnreadableNotes;
use SugarCraft\Code\Message;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\ProjectRoot;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Core\Util\AtomicTextFile;
use Symfony\Component\Yaml\Yaml;

/**
 * `/memory list|add|search|delete|edit|clear|import|export|log|restore` (moved out of
 * `Chat::handleMemoryCommand()` in roadmap O-2h, which now delegates here).
 *
 * Every sub-command reads the session's HOME store and its project root, and
 * routes through {@see MemoryWriter} — the router the `Memory` tool and
 * auto-memory use — so a note typed here, a note the model saves and the note
 * the prompt shows are the same note. Answers are UI-only exchanges; a change
 * is its own commit in the home memory history (roadmap 5.4-2), and a
 * history warning rides after the answer as one more row.
 */
final class MemoryCommand implements HostCommand
{
    public function run(CommandContext $context, string $inputText): CommandResult
    {
        $home = $context->memoryStore;
        if ($home === null) {
            return self::respond($inputText, Lang::t('host.memory.not_configured'), true);
        }
        $root = $context->projectRoot();

        $afterMemory = CommandText::argument($inputText);
        if ($afterMemory === '') {
            return self::help($inputText);
        }

        $parts = preg_split('/\s+/', $afterMemory, 2) ?: [$afterMemory];
        $command = $parts[0];
        $args = $parts[1] ?? '';

        // These cover every scope, the operator's own notes for all projects too.
        if (\in_array($command, ['search', 'export', 'log', 'restore'], true)) {
            $context->chat?->holdToNamed();
        }

        // Roadmap 5.4-2: the HOME memory directory is a git repository (null
        // for a repository store - see MemoryHistory). A change a `/memory`
        // command makes is its own commit, and whatever changed since the
        // last one (the Memory tool, auto-memory, a hand edit) is committed
        // first under its own subject, so `/memory log` never credits a
        // command with a change it did not make.
        $history = MemoryHistory::forStore($home);
        $mutates = \in_array($command, ['add', 'delete', 'clear', 'edit', 'import'], true);
        $warnings = [];
        if ($mutates) {
            $warnings[] = MemoryHistoryCommand::record($history, MemoryHistoryCommand::OUTSIDE_SUBJECT);
        }

        $result = match ($command) {
            'list' => self::list($home, $root, $inputText, $args, $context),
            'add' => self::add($home, $root, $inputText, $args, $context),
            'search' => self::search($home, $root, $inputText, $args),
            'delete' => self::delete($home, $root, $inputText, $args, $context),
            'clear' => self::clear($home, $root, $inputText, $args, $context),
            'edit' => self::edit($home, $root, $inputText, $args, $context),
            // `/memory open` is a TUI command: the Chat dispatch arms the
            // editor before this router ever sees it. Reaching this arm means
            // there is no terminal to hand over, so the honest answer is the
            // notice, never a silent success.
            'open' => self::respond($inputText, Lang::t('host.memory.open-needs-terminal')),
            'import' => self::import($home, $root, $inputText, $args),
            'export' => self::export($home, $context, $inputText, $args),
            'log' => self::respond($inputText, MemoryHistoryCommand::log($history, $args)),
            'restore' => self::respond($inputText, MemoryHistoryCommand::restore($history, $args)),
            default => self::help($inputText, Lang::t('host.memory.unknown_command', ['command' => $command])),
        };

        if ($mutates) {
            $warnings[] = MemoryHistoryCommand::record($history, "memory: /memory {$command}");
        }

        foreach ($warnings as $warning) {
            if ($warning !== null) {
                $result = $result->withRows(Message::assistant($warning)->withUiOnly());
            }
        }

        return $result;
    }

    /**
     * Hold a chat's sender who is no named approver to the notes of the
     * project: the home store keeps the other scopes for all projects at once.
     */
    private static function holdToScope(string $scope, CommandContext $context): void
    {
        if ($scope !== MemoryScope::Project->value) {
            $context->chat?->holdToNamed();
        }
    }

    /**
     * What {@see locate()} found, if $context's sender may change it: a note
     * of another scope is not there for a chat's sender who is no named
     * approver.
     */
    private static function inReach(?MemoryEntry $entry, CommandContext $context): ?MemoryEntry
    {
        return $context->onlyOwn() && $entry?->scope() !== MemoryScope::Project->value ? null : $entry;
    }

    /** A `/memory` answer: the echo and the reply, UI-only. */
    private static function respond(string $inputText, string $response, bool $error = false): CommandResult
    {
        return CommandResult::reply($inputText, $response);
    }

    /**
     * Show help text for /memory command.
     */
    private static function help(string $inputText, ?string $error = null): CommandResult
    {
        $lines = [];
        if ($error !== null) {
            $lines[] = Lang::t('host.memory.error', ['error' => $error]);
            $lines[] = '';
        }
        $lines[] = Lang::t('host.memory.help.heading');
        $lines[] = '';
        $lines[] = Lang::t('host.memory.help.list');
        $lines[] = Lang::t('host.memory.help.add');
        $lines[] = Lang::t('host.memory.help.search');
        $lines[] = Lang::t('host.memory.help.delete');
        $lines[] = Lang::t('host.memory.help.edit');
        $lines[] = Lang::t('host.memory.help.open');
        $lines[] = Lang::t('host.memory.help.clear');
        $lines[] = Lang::t('host.memory.help.import');
        $lines[] = Lang::t('host.memory.help.export');
        $lines[] = Lang::t('host.memory.help.log', ['count' => MemoryHistory::DEFAULT_LOG_ENTRIES]);
        $lines[] = Lang::t('host.memory.help.restore');
        $lines[] = Lang::t('host.memory.help.self');
        $lines[] = '';
        $lines[] = Lang::t('host.memory.help.scopes', [
            'max' => MemoryBlock::empty()->withSettings()->limits()['userMaxEntries'],
        ]);
        $lines[] = Lang::t('host.memory.help.history');

        // A help screen reached THROUGH an error leads with the error sentence
        // (ISS-097): the row conveys a failure, so the flag lands here.
        return self::respond($inputText, implode("\n", $lines), $error !== null);
    }

    /**
     * Handle /memory add <content> [--scope <scope>].
     */
    private static function add(MemoryStore $home, string $root, string $inputText, string $args, CommandContext $context): CommandResult
    {
        if ($args === '') {
            return self::help($inputText, Lang::t('host.memory.usage.add'));
        }

        // Parse --scope flag if present (can be before or after content).
        // Defaults to `project` (roadmap 0.6): a note typed without a scope
        // is almost always about the repository in front of the user, and
        // the old `user` default sent it to the one scope the prompt did not
        // read at the time.
        $scope = 'project';
        $content = $args;

        if (preg_match('/^--scope\s+(user|project|agent)\s+(.*)$/s', $args, $m)) {
            $scope = $m[1];
            $content = trim($m[2]);
        } elseif (preg_match('/^(.*?)\s+--scope\s+(user|project|agent)\s*$/s', $args, $m)) {
            $content = trim($m[1]);
            $scope = $m[2];
        }

        if ($content === '') {
            return self::help($inputText, Lang::t('host.memory.usage.add'));
        }
        self::holdToScope($scope, $context);

        try {
            // Routed through MemoryWriter (roadmap 5.1-2), the same router the
            // `Memory` tool uses, so a note typed here and a note the model
            // saves land in the same place. E25 piece 2: a project note goes to
            // the repo-local `.candy-code/memory/` whenever the tree can host
            // one, and degrades to the home store otherwise — a headless
            // `--root ''`, a read-only checkout, or a `.candy-code` planted as a
            // symlink out of the tree should cost the user their note, not their
            // command. The reply SAYS when the note fell back (15d-05 residual).
            $writer = MemoryWriter::new($home, $root);
            $saved = $writer->save($content, $scope);
            $response = Lang::t('host.memory.created', ['id' => $saved->id, 'scope' => $scope]);
            // ISS-019: name the directory the note actually landed in, so a
            // "project" save is not an abstraction when the repository's
            // store and the home store are a whole `cd` apart.
            $landed = ($saved->inRepository ? $writer->repository() : $writer->home())?->path();
            if ($landed !== null && $landed !== '') {
                $response .= "\n\n" . Lang::t('host.memory.saved_to', ['dir' => $landed]);
            }
            if ($saved->ignorePlanted) {
                $response .= "\n\n" . Lang::t('host.memory.repo_ignore_planted');
            }
            if ($saved->fellBackToHome) {
                $response .= "\n\n" . Lang::t('host.memory.fell_back_home');
            }
            // 0.6: say so when a note lands where the model will never read it.
            if ($scope === 'agent') {
                $response .= "\n\n" . Lang::t('host.memory.agent_scope_note');
            }
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * Handle `/memory import claude|opencode` — the runtime trigger point of
     * {@see ForeignMemoryImporter}, wired P7.S6 per the importer's own docblock
     * contract (the sentinel lives HERE, at the caller, because only the caller
     * knows whether a re-import was intentional).
     *
     * Two guards run before a single foreign byte reaches the store: a
     * determinable project root (the sentinel must live inside the project),
     * and an absent `.imported-{target}` sentinel (imports are not idempotent
     * — `MemoryStore::add()` mints a fresh UUID per entry, so the one-shot
     * guard IS the de-duplication).
     *
     * There is deliberately NO entry cap on the default path. Imports land
     * in the `agent` scope (`MemoryScope::Local`, which the store persists
     * under the string 'agent'), and `MemoryBlock` folds only the project
     * and user scopes into the prompt — its own docblock lists the agent
     * scope under "WHAT IS DELIBERATELY NOT HERE" and `capture()` reads
     * exactly `list(MemoryScope::Project)` and `list(MemoryScope::User)`. No
     * number of imported entries can therefore crowd the prompt's memory
     * index, and agent scope is the point, not an oversight: the provenance-
     * badge attack story in {@see ForeignMemoryImporter::importClaudeCode()}
     * is why another tool's memory bodies do not get direct prompt access on
     * this command's own decision. An explicit `--scope project|user` is the
     * USER electing that access with their own hand at the trigger point; a
     * promoted import then files through {@see MemoryWriter::save()} exactly
     * as `/memory add` does, so the note is indexed, recalled and folded —
     * which is precisely why the flag exists and the default does not move.
     *
     * Refusals the importer records ({@see ForeignMemoryImporter::refusedDirectories()})
     * surface in the response text — the command answers, it does not warn
     * through the transcript seams.
     */
    public static function import(MemoryStore $home, string $root, string $inputText, string $args): CommandResult
    {
        // `--scope user|project|agent` is accepted in either position around
        // the target, mirroring how `/memory add` reads its own scope flag;
        // an unknown scope word never strips, so it falls through to the
        // usage answer below rather than importing under a misread scope.
        $rest = trim($args);
        $scope = 'agent';
        if (preg_match('/^--scope\s+(user|project|agent)\s+(.*)$/s', $rest, $m) === 1) {
            $scope = $m[1];
            $rest = trim($m[2]);
        } elseif (preg_match('/^(.*?)\s+--scope\s+(user|project|agent)\s*$/s', $rest, $m) === 1) {
            $rest = trim($m[1]);
            $scope = $m[2];
        }
        $target = strtolower($rest);
        if ($target === '' || str_starts_with($target, '--scope')) {
            return self::help($inputText, Lang::t('host.memory.usage.import'));
        }
        if ($target !== 'claude' && $target !== 'opencode') {
            return self::help($inputText, Lang::t('host.memory.import.unknown_target', ['target' => $target]));
        }

        // Defense-in-depth, not a behaviorally reachable branch: projectRoot()
        // falls back to getcwd(), so '' is observable only when neither an
        // explicit root nor a working directory exists. The guard is still
        // answered rather than letting the sentinel path dangle at a bare
        // '/.candy-code/...'.
        $projectRoot = $root;
        if ($projectRoot === '') {
            return self::respond(
                $inputText,
                Lang::t('host.memory.import.no_root', ['target' => $target])
            );
        }

        // Under the REPOSITORY root, not the launch directory (15d-05/15d-13
        // residual): every other `.candy-code/*` lookup walks up to the repo
        // root, so a sentinel written beside a subdirectory launch was a second
        // `.candy-code/` the next launch from the top never saw, and the same
        // project re-imported from there.
        $sentinel = ProjectRoot::resolve($projectRoot) . '/.candy-code/memory/.imported-' . $target;
        if (file_exists($sentinel)) {
            return self::respond(
                $inputText,
                Lang::t('host.memory.import.already', ['sentinel' => $sentinel])
            );
        }

        try {
            $memoryScope = match ($scope) {
                'project' => MemoryScope::Project,
                'user' => MemoryScope::User,
                default => MemoryScope::Local,
            };
            // The default path keeps the pre-C-CTX-3.e shape: the importer
            // writes straight into the home store's `agent` directory. A
            // promoted scope hands the importer the SAME router `/memory add`
            // and the `Memory` tool share, so each note files (and indexes)
            // through one writer, not a second copy of that policy.
            $importer = $scope === 'agent'
                ? new ForeignMemoryImporter($home)
                : new ForeignMemoryImporter($home, self::writer($home, $root));
            $imported = $target === 'claude'
                ? $importer->importClaudeCode($projectRoot, scope: $memoryScope)
                : $importer->importOpencode($projectRoot, scope: $memoryScope);
            $refused = $importer->refusedDirectories();

            $lines = [];
            if ($imported > 0) {
                $sentinelNote = self::writeImportSentinel($root, $sentinel, $target, $imported);
                $params = ['count' => $imported, 'target' => $target];
                if ($scope !== 'agent') {
                    $params['scope'] = $scope;
                }
                $lines[] = Lang::t(
                    $scope === 'agent' ? 'host.memory.import.done' : 'host.memory.import.done_promoted',
                    $params
                ) . $sentinelNote;
            } else {
                $lines[] = Lang::t($refused === [] ? 'host.memory.import.none' : 'host.memory.import.none_refused', [
                    'target' => $target,
                ]);
            }
            if ($refused !== []) {
                $lines[] = '';
                $lines[] = Lang::t('host.memory.import.refused_heading');
                foreach ($refused as $path => $why) {
                    $lines[] = "- `{$path}`: {$why}";
                }
            }

            return self::respond($inputText, implode("\n", $lines));
        } catch (\Throwable $e) {
            return self::respond(
                $inputText,
                Lang::t('host.memory.import.failed', ['error' => $e->getMessage()])
            );
        }
    }

    /**
     * Write the re-import sentinel, creating its directories defensively; a
     * foreign tree that imported but could not record its sentinel would be
     * silently re-importable, so the response says so when that happens
     * rather than pretending the guard exists.
     *
     * The sentinel's DIRECTORY is under project control like everything else
     * this command reads, so both write hazards of a repository-chosen path
     * are closed HERE rather than named as a gap to fix later. Containment is
     * judged BEFORE the recursive create: a committed `.candy-code ->
     * <outside>` symlink would otherwise have its outside target mkdir'd by
     * this call and only refused afterwards. Then again after the create —
     * the only way a symlink appears at the checked path between check and
     * write is a race, and the re-check plus temp-create-and-rename turns
     * even that into a refusal or a replaced directory entry rather than a
     * write THROUGH a planted symlink — the same atomic-rename answer this
     * repo's GIF writer ships for the same CWE-59 shape, and what makes a
     * pre-planted `.imported-<target>` symlink a refusal the user can see
     * (via the exists-check in the caller) rather than an arbitrary-file
     * truncation performed by this launch.
     */
    private static function writeImportSentinel(string $root, string $sentinel, string $target, int $imported): string
    {
        $dir = dirname($sentinel);
        // First of the two containment gates the docblock above describes
        // (pre-check here, post-mkdir re-check below): this one is reachable
        // through /memory import whenever a planted out-of-tree `.candy-code`
        // symlink points the sentinel directory outside the project, while it
        // also re-derives the caller's non-empty-root precondition as defense
        // in depth; only the re-check below has no reachable path absent a
        // race.
        if (!self::importSentinelDirIsContained($root, $dir)) {
            return Lang::t('host.memory.sentinel.outside');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return Lang::t('host.memory.sentinel.no_dir');
        }
        // The post-create re-check: defensive against a symlink appearing at
        // the checked path between the gates above and this moment.
        if (!self::importSentinelDirIsContained($root, $dir)) {
            return Lang::t('host.memory.sentinel.escaped');
        }

        try {
            AtomicTextFile::at($sentinel)->write(
                "{$imported} {$target} memories imported by /memory import at " . date('c') . "\n"
            );
        } catch (\RuntimeException) {
            return Lang::t('host.memory.sentinel.unwritten');
        }

        return Lang::t('host.memory.sentinel.written', ['sentinel' => $sentinel]);
    }

    /**
     * Whether the sentinel directory resolves inside this project, judging the
     * deepest EXISTING ancestor when the directory itself does not exist yet.
     *
     * WHY NOT ASK {@see \SugarCraft\Core\Util\PathJail::below()} ABOUT THE LEAF DIRECTLY: its
     * containment verdict is `realpath()`-based, so a not-yet-existing path —
     * the normal state of a fresh project's `.candy-code/memory` — answers
     * false, which would refuse every legitimate first sentinel. The climb is
     * sound because a component that does not exist cannot be a symlink at
     * check time (a broken one still stops the climb via `is_link()`, and
     * `below()` then refuses it on the unresolvable realpath), and a probe
     * that lands exactly on the project root is containment's floor, not a
     * violation — `below()` is strict-below by design, so that case is
     * answered by equality rather than handed to a predicate built to say no
     * to it. The post-write moment is covered by re-calling this method after
     * the mkdir, not by anything in here.
     */
    private static function importSentinelDirIsContained(string $root, string $dir): bool
    {
        // The same root the sentinel path was built under (import()).
        $root = ProjectRoot::resolve($root);
        $probe = $dir;
        while ($probe !== '/' && !file_exists($probe) && !is_link($probe)) {
            $probe = dirname($probe);
        }

        return $probe === $root || \SugarCraft\Core\Util\PathJail::below($probe, $root);
    }

    /**
     * Handle /memory list [scope].
     */
    private static function list(MemoryStore $home, string $root, string $inputText, string $args, CommandContext $context): CommandResult
    {
        // `project`, the same default `/memory add` takes (0.6), so a bare
        // `/memory add` followed by a bare `/memory list` shows the note.
        $scope = 'project';
        if ($args !== '') {
            $trimmed = trim($args);
            // Handle --scope <scope> syntax
            if (str_starts_with($trimmed, '--scope ')) {
                $scopeCandidate = trim(substr($trimmed, 8));
                if (in_array($scopeCandidate, ['user', 'project', 'agent'], true)) {
                    $scope = $scopeCandidate;
                }
            } elseif (in_array($trimmed, ['user', 'project', 'agent'], true)) {
                $scope = $trimmed;
            }
        }
        self::holdToScope($scope, $context);

        try {
            // E694 slice-A: project notes can live in EITHER store since E25p2,
            // so the listing reads both, grouped and store-named — an id does
            // not say which tree holds the file. The repo store is consulted
            // only for the scope that can host repo notes, and when it has
            // nothing to show the pre-grouping home-only bytes come back
            // verbatim (the same degradation locate() promises per id).
            $repoStore = $scope === 'project' ? self::writer($home, $root)->repository() : null;
            $repoEntries = $repoStore?->list($scope) ?? [];
            $entries = $home->list($scope);
            // C-CTX-3.f welder seam: armed intents are partitioned out into
            // their own heading below, deduped repo-first like
            // MemoryWriter::intentNotes(); with none the listing is unchanged.
            $intents = [];
            $split = static function (array $pool) use (&$intents): array {
                $plain = [];
                foreach ($pool as $entry) {
                    if ($entry->type() === 'intent' && $entry->when() !== '') {
                        $intents[$entry->id()] ??= $entry;
                        continue;
                    }

                    $plain[] = $entry;
                }

                return $plain;
            };

            $repoEntries = $split($repoEntries);
            $entries = $split($entries);

            if ($repoEntries === []) {
                if ($entries === []) {
                    $response = Lang::t('host.memory.list.none', ['scope' => $scope]);
                } else {
                    $lines = [Lang::t('host.memory.list.heading', ['scope' => $scope]), ''];
                    foreach ($entries as $entry) {
                        $lines = [...$lines, ...self::entryRows($entry, withScope: false)];
                    }
                    $response = implode("\n", $lines);
                }
            } else {
                $lines = [Lang::t('host.memory.list.heading', ['scope' => $scope]), '', self::storeBanner(isRepo: true)];
                foreach ($repoEntries as $entry) {
                    $lines = [...$lines, ...self::entryRows($entry, withScope: false)];
                }
                if ($entries !== []) {
                    $lines = [...$lines, '', self::storeBanner(isRepo: false)];
                    foreach ($entries as $entry) {
                        $lines = [...$lines, ...self::entryRows($entry, withScope: false)];
                    }
                }
                $response = implode("\n", $lines);
            }

            if ($intents !== []) {
                $intentLines = [];
                foreach ($intents as $entry) {
                    $intentLines = [...$intentLines, ...self::entryRows($entry, withScope: false, withWhen: true)];
                }

                $response .= "\n\n" . Lang::t('host.memory.intents.heading') . "\n" . implode("\n", $intentLines);
            }

            // The notes of this scope the stores could not read — the user's
            // only view of them outside the prompt (audit 15d-04 follow-up).
            $response .= self::unreadableSection([
                ...($repoStore?->skipped($scope) ?? []),
                ...$home->skipped($scope),
            ]);
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * The unreadable-notes section a `/memory` answer ends with, or '' when
     * every note read — so a clean store's answer is byte-identical to before.
     *
     * @param array<string, string> $unreadable path => reason
     */
    private static function unreadableSection(array $unreadable): string
    {
        $rows = UnreadableNotes::rows($unreadable);

        return $rows === [] ? '' : "\n\n" . implode("\n", $rows);
    }

    /**
     * Handle /memory search <query>.
     */
    private static function search(MemoryStore $home, string $root, string $inputText, string $query): CommandResult
    {
        if ($query === '') {
            return self::help($inputText, Lang::t('host.memory.usage.search'));
        }

        try {
            // E694 slice-A: repo notes are searchable too. Same byte-stability
            // rule as list() — the grouped banners join the answer only
            // when the repo store actually contributes a hit. Both stores come
            // from MemoryWriter, the router the Memory tool's `recall` uses,
            // so the command and the tool search the same notes; each store
            // answers best match first (MemoryStore::search(), BM25, 5.3-1).
            $repoStore = self::writer($home, $root)->repository();
            $repoEntries = $repoStore?->search($query) ?? [];
            $entries = $home->search($query);
            $total = count($repoEntries) + count($entries);
            if ($total === 0) {
                $response = Lang::t('host.memory.search.none', ['query' => $query]);
            } elseif ($repoEntries === []) {
                $lines = [self::searchHeading($query, $total), ''];
                foreach ($entries as $entry) {
                    $lines = [...$lines, ...self::entryRows($entry, withScope: true)];
                }
                $response = implode("\n", $lines);
            } else {
                $lines = [self::searchHeading($query, $total), '', self::storeBanner(isRepo: true)];
                foreach ($repoEntries as $entry) {
                    $lines = [...$lines, ...self::entryRows($entry, withScope: true)];
                }
                if ($entries !== []) {
                    $lines = [...$lines, '', self::storeBanner(isRepo: false)];
                    foreach ($entries as $entry) {
                        $lines = [...$lines, ...self::entryRows($entry, withScope: true)];
                    }
                }
                $response = implode("\n", $lines);
            }
            // search() reads every scope, so a note that could not be read is
            // a note that could not be searched — say so (audit 15d-04).
            $response .= self::unreadableSection([
                ...($repoStore?->skipped() ?? []),
                ...$home->skipped(),
            ]);
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * Resolve a memory id against BOTH stores in the order the fold uses.
     *
     * E25 piece 2 moved `--scope project` writes into the repo-local store,
     * which made the per-id commands self-contradictory: the surface could
     * answer "Memory created with ID: X" and then "Memory `X` not found.".
     * Resolution order is {@see \SugarCraft\Code\Context\MemoryBlock::capture()}'s
     * fold law restated for ops — the repo copy claims shared ids, so the
     * entry the prompt SHOWS is the entry the command removes; a home-first
     * lookup would delete an invisible twin and leave the shown note standing.
     * The OWNING store rides back with the entry so delete()/update() mutate
     * the file the operator saw. No repo store resolvable (absent dir,
     * `''`-root, read-only tree, symlink escape — every {@see ProjectMemoryWriter::forRoot()}
     * refusal) degrades to the home-only behaviour that predates E25p2.
     *
     * @return array{0: ?\SugarCraft\Code\Memory\MemoryEntry, 1: MemoryStore} the resolved
     *         pair: [0] the located entry, or NULL when the id lives in neither store;
     *         [1] the OWNING store — the one whose delete()/update() mutates the file
     *         behind the entry the operator saw. No-owner sentinel: when [0] is null the
     *         tuple is always [null, $home] — the HOME store rides back as a
     *         placeholder so the shape stays a pair, and callers MUST branch on element 0
     *         before touching the returned store (mutating the sentinel would aim at the
     *         wrong tree).
     */
    private static function locate(MemoryStore $home, string $root, string $id): array
    {
        return self::writer($home, $root)->locate($id) ?? [null, $home];
    }

    /**
     * The router `/memory` shares with the `Memory` tool and auto-memory
     * ({@see \SugarCraft\Code\Memory\MemoryWriter}), over the session's home
     * store and project root — so a command, the tool and the consolidator
     * agree on which store an id names and which repository store exists.
     */
    private static function writer(MemoryStore $home, string $root): MemoryWriter
    {
        $home = $home;

        return MemoryWriter::new(static fn (): ?MemoryStore => $home, $root);
    }

    /**
     * The two display lines one entry claims in a list/search answer — the
     * exact row shape both commands shipped before store grouping. Search has
     * always named the scope inside the row; list never has, so $withScope is
     * the only dial the grouping needed.
     *
     * @return list<string>
     */
    private static function entryRows(MemoryEntry $entry, bool $withScope, bool $withWhen = false): array
    {
        $tags = empty($entry->tags()) ? '' : ' [' . implode(', ', $entry->tags()) . ']';
        $preview = mb_strlen($entry->content()) > 80
            ? mb_substr($entry->content(), 0, 80) . '…'
            : $entry->content();
        $scope = $withScope ? ' (scope: ' . $entry->scope() . ')' : '';
        // The trigger rides the row in the intents section (C-CTX-3.f): a
        // steer that arms later turns is auditable only where its condition
        // is visible. Plain listings never pass the flag, so their bytes hold.
        $when = $withWhen && $entry->when() !== '' ? ' (when: ' . $entry->when() . ')' : '';

        return [
            '- **[' . $entry->type() . ']** `' . $entry->id() . '`' . $when . $scope . $tags,
            '  ' . $preview,
        ];
    }

    /**
     * Section header naming the store the rows beneath it live in (E694
     * slice-A) — an id does not say which tree holds its file, so the group
     * says it. The repo banner spells the path through
     * {@see ProjectMemoryWriter::RELATIVE_DIRECTORY}: the dot-path literal
     * stays in exactly one source file, which is what the containment
     * inventories enumerate.
     */
    private static function storeBanner(bool $isRepo): string
    {
        return $isRepo
            ? Lang::t('host.memory.banner.repo', ['dir' => ProjectMemoryWriter::RELATIVE_DIRECTORY])
            : Lang::t('host.memory.banner.home');
    }

    /**
     * Handle /memory delete <id>.
     */
    private static function delete(MemoryStore $home, string $root, string $inputText, string $args, CommandContext $context): CommandResult
    {
        $id = trim($args);
        if ($id === '') {
            return self::help($inputText, Lang::t('host.memory.usage.delete'));
        }

        try {
            [$entry, $store] = self::locate($home, $root, $id);
            $entry = self::inReach($entry, $context);
            if ($entry === null) {
                $response = Lang::t('host.memory.not_found', ['id' => $id]);
            } else {
                $store->delete($id);
                $response = Lang::t('host.memory.deleted', ['id' => $id]);
            }
        } catch (\InvalidArgumentException $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * Handle /memory clear --scope <scope> --confirm.
     */
    private static function clear(MemoryStore $home, string $root, string $inputText, string $args, CommandContext $context): CommandResult
    {
        // Parse --scope and --confirm flags
        if (!preg_match('/--scope\s+(user|project|agent)\s+--confirm/s', $args, $m)) {
            return self::help($inputText, Lang::t('host.memory.usage.clear'));
        }

        $scope = $m[1];
        self::holdToScope($scope, $context);

        // E694 ruling: bulk clear NEVER touches the repo store.
        // When the tree holds repo-local project notes, a `--scope project`
        // clear would wipe only the home half of "project memory" — exactly
        // the silent partial wipe of possibly-committed files the ruling
        // forbids. The refusal is unconditional (no escape flag exists);
        // per-id delete is the door. With the repo store empty there is
        // nothing to half-wipe and the pre-E25p2 home clear stands.
        if ($scope === 'project') {
            $repoNotes = ProjectMemoryWriter::forRoot($root)?->store()->list('project') ?? [];
            if ($repoNotes !== []) {
                return self::respond(
                    $inputText,
                    Lang::t('host.memory.clear.refused', ['dir' => ProjectMemoryWriter::RELATIVE_DIRECTORY]),
                );
            }
        }

        try {
            $home->clear($scope);
            $response = Lang::t('host.memory.cleared', ['scope' => $scope]);
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * Handle /memory edit <id> <new_content>.
     */
    private static function edit(MemoryStore $home, string $root, string $inputText, string $args, CommandContext $context): CommandResult
    {
        // Parse: <id> <new_content> — split on first whitespace, id is first token, rest is content
        $firstSpace = strpos($args, ' ');
        if ($firstSpace === false) {
            return self::help($inputText, Lang::t('host.memory.usage.edit'));
        }

        $id = trim(substr($args, 0, $firstSpace));
        $newContent = trim(substr($args, $firstSpace + 1));

        if ($id === '' || $newContent === '') {
            return self::help($inputText, Lang::t('host.memory.usage.edit'));
        }

        try {
            [$entry, $store] = self::locate($home, $root, $id);
            $entry = self::inReach($entry, $context);
            if ($entry === null) {
                $response = Lang::t('host.memory.not_found', ['id' => $id]);
            } else {
                $store->update($id, \SugarCraft\Code\Memory\AutoNotes::takenOver($entry->withContent($newContent)));
                $response = Lang::t('host.memory.updated', ['id' => $id]);
            }
        } catch (\InvalidArgumentException $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $response = Lang::t('host.memory.error', ['error' => $e->getMessage()]);
        }

        return self::respond($inputText, $response);
    }

    /**
     * The search answer's heading. One whole sentence per number, so a
     * translation agrees its noun in its own grammar rather than through an
     * English pluraliser.
     */
    private static function searchHeading(string $query, int $total): string
    {
        return Lang::t($total === 1 ? 'host.memory.search.heading.one' : 'host.memory.search.heading.other', [
            'query' => $query,
            'count' => $total,
        ]);
    }

    /**
     * Handle `/memory export [path]` — bundle every note in both stores into
     * ONE markdown file. Each note carries the same frontmatter fields, in
     * the same order, that {@see MemoryStore::writeEntry()} persists, so the
     * bundle reads back the way a store file does. This arm is READ-ONLY: no
     * history commit, no scope mutation, and no jail escape — the path is
     * anchored like `/export`'s, inside the project root or inside the
     * `~/.candy-code` shelf, and the file lands mode 0600 through
     * {@see AtomicTextFile} because a memory bundle is the user's own
     * words with no regeneration story.
     */
    private static function export(
        MemoryStore $home,
        CommandContext $context,
        string $inputText,
        string $args,
    ): CommandResult {
        $root = $context->projectRoot();
        $sessionId = $context->currentSessionId();
        $stores = ['home' => $home];
        $repository = self::writer($home, $root)->repository();
        if ($repository !== null && $repository->path() !== $home->path()) {
            $stores['repo'] = $repository;
        }

        $sections = [];
        $total = 0;
        foreach ($stores as $which => $store) {
            $blocks = [];
            foreach (['user', 'project', 'agent'] as $scope) {
                foreach ($store->list($scope) as $entry) {
                    $blocks[] = self::exportBlock($entry);
                    ++$total;
                }
            }
            if ($blocks !== []) {
                $sections[] = Lang::t($which === 'home' ? 'host.memory.export.section.home' : 'host.memory.export.section.repo', ['path' => $store->path()])
                    . "\n\n" . implode("\n\n", $blocks);
            }
        }
        if ($total === 0) {
            return self::respond($inputText, Lang::t('host.memory.export.none'));
        }
        $body = "# Candy-Code memory export\n\n" . implode("\n\n", $sections) . "\n";

        $path = trim($args);
        $owned = HomeDirectory::owned();
        if ($path === '') {
            if ($owned === null) {
                return self::respond($inputText, Lang::t('host.memory.export.no_home'));
            }
            $target = rtrim($owned, '/') . '/' . ShareCommand::EXPORTS_SUBDIR . '/' . self::exportName($sessionId);
        } else {
            $probe = $path;
            if ($owned !== null && ($probe === '~' || str_starts_with($probe, '~/'))) {
                $probe = rtrim($owned, '/') . substr($probe, 1);
            }
            $target = $root === '' ? null : PathJail::resolveForCreate($root, $probe);
            if ($target === null && $owned !== null) {
                $shelf = rtrim($owned, '/') . '/.candy-code';
                $underShelf = PathJail::resolveForCreate($owned, $probe);
                // The jail answers in `\` on Windows; the shelf is spelled with `/`.
                [$seen, $shelf] = \DIRECTORY_SEPARATOR === '\\' ? [\strtr((string) $underShelf, '\\', '/'), \strtr($shelf, '\\', '/')] : [(string) $underShelf, $shelf];
                if ($underShelf !== null
                    && ($seen === $shelf || str_starts_with($seen, $shelf . '/'))) {
                    $target = $underShelf;
                }
            }
            if ($target === null) {
                $context->fileToWrite($probe); // a chat's own answer, which names no directory

                return self::respond($inputText, Lang::t('host.memory.export.outside', [
                    'path' => $path,
                    'exports' => ShareCommand::EXPORTS_SUBDIR,
                ]));
            }
            if (is_dir($target)) {
                $target .= '/' . self::exportName($sessionId);
            } elseif (pathinfo($target, PATHINFO_EXTENSION) === '') {
                $target .= '.md';
            }
        }

        $target = $context->fileToWrite($target);
        try {
            AtomicTextFile::at($target)->withPermissions(0600)->write($body);
        } catch (\Throwable $e) {
            return self::respond($inputText, Lang::t('host.memory.error', ['error' => $e->getMessage()]));
        }

        return self::respond($inputText, implode("\n", [
            Lang::t('host.memory.export.done', ['count' => $total, 'path' => $target]),
            '',
            Lang::t('host.memory.export.note'),
        ]));
    }

    /** The bundle entry for one note — a frontmatter copy of what a store file holds. */
    private static function exportBlock(MemoryEntry $entry): string
    {
        $frontmatter = Yaml::dump([
            'id' => $entry->id(),
            'type' => $entry->type(),
            'tags' => $entry->tags(),
            'scope' => $entry->scope(),
            'createdAt' => $entry->createdAt()->format(\DateTimeInterface::ATOM),
            'modifiedAt' => $entry->modifiedAt()->format(\DateTimeInterface::ATOM),
        ]);

        return "---\n" . $frontmatter . "---\n" . $entry->content();
    }

    /** The session-stamped default file name, filesystem-safe and UTC-stamped. */
    private static function exportName(?string $sessionId): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]+/', '-', $sessionId ?? '') ?: 'session';
        $stamp = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd\THis\Z');

        return 'memory-' . $clean . '-' . $stamp . '.md';
    }
}
