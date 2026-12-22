<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventEnvelope;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\InstructionDocument;
use SugarCraft\Code\Protocol\InstructionFile;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\TrustAsks;
use SugarCraft\Code\Support\AtomicFileWriter;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\PrivateDir;

/**
 * `context.sources` (WEB-3a): the `/context` panel's data as structure —
 * the instruction documents the prompt splices, the memory notes of both
 * stores, the skills inventory, the declared MCP servers, the paths the
 * loader refused, and the token breakdown. Read-only, nothing dialed,
 * nothing run: every section is a read of state the host already holds
 * ({@see \SugarCraft\Code\Host\ContextSources}).
 *
 * WHY A SESSION CALL. The breakdown is per-session — history, pruning
 * ledger and cache breaks belong to the host, and its anchored context
 * figure lives there, not in a recomputable global. A client wanting the
 * workspace halves without a session can read `memory.list`, the skills
 * prompt listing and `candy-code mcp list` surfaces it already has.
 *
 * WEB-3b joined the measurement with the trust prompt: the same answer that
 * reports a pending project-trust verdict is where that verdict is DISCOVERED
 * over the wire, so the first sighting mints that target's prompt once per
 * (root, target) ({@see TrustAsks}) — the discovery is a notification raised
 * by a read, the same posture as the launch notices the CLI prints while
 * answering any question (added the same discovery to
 * `session.subscribe`, so prompts reach a watcher without the panel having to
 * mount first); answering still takes a write, `context.trust`, under the
 * Approve scope. widened the answer from the one MCP verdict to the
 * whole 5.a launch census: every pending target (`.mcp.json`, a drifted pin
 * re-approval, hooks, command shell forms, the project settings layer) mints
 * its own row of the `trusts` list, and a grant persists through the census's
 * own writer door, `Bootstrap::grantProjectTrust()`.
 */
final class ContextMethods
{
    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('context.sources', Scope::Read, 'What the session\'s context is built from: instruction files, memory notes, skills, declared MCP servers, refused paths, the token breakdown, and this root\'s pending project-trust prompts.', self::sources(...)));
        $registry->add(MethodSpec::new('context.trust', Scope::Approve, 'Answer one project-trust prompt (permission.asked with kind "trust") by its askId: grant or reject; a user-tier remember writes the answering prompt\'s target list (trustedProjectMcp for an mcp or mcp-pin row, the matching trustedProject* key for the others) in your own config, a project-tier one is refused.', self::trust(...)));
        $registry->add(MethodSpec::new('context.instructionRead', Scope::Write, 'The text of one instruction document context.sources listed, named by its row\'s entry (no path is accepted), with the revision a save must name. A document past the loader\'s size cap refuses instruction_too_large, one that is not UTF-8 text instruction_not_text, a link instruction_symlink, and a name the listing no longer holds instruction_not_listed.', self::instructionRead(...)));
        $registry->add(MethodSpec::new('context.instructionWrite', Scope::Write, 'Write one instruction document the session already reads — replace it by spelling content, or append raw bytes by spelling append (exactly one). The jail is the listing itself: entry names a context.sources instructionFiles row, and path takes only "personal", for your own ~/.candy-code/AGENTS.md. A write whose expectRevision or expectBytes no longer matches the file on disk refuses instruction_changed; a document past the loader\'s size cap refuses instruction_too_large; a path that now resolves through a symlink outside its jail refuses instruction_symlink. A landed write announces context.changed (reason "instructions") so the panel re-measures.', self::instructionWrite(...), true));
    }

    /** @return array<string, mixed> */
    private static function sources(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = $call->host($sessionId);
        $answer = $host->contextSources();
        $root = $host->workspace()->root;

        // The 5.a launch census replaces the single MCP verdict.
        // Every pending target mints (once) and rides the answer as its own
        // row; settled rows restate their truth so a session grant that
        // expires with the process, or a rejection that must not nag, still
        // shows on the panel.
        TrustAsks::discoverPending($root, static function (array $record) use ($call, $sessionId): void {
            $call->server->broadcast(EventEnvelope::server(EventType::PERMISSION_ASKED, ['sessionId' => $sessionId] + $record));
        });
        $answer['trusts'] = TrustAsks::records($root);

        return $answer;
    }

    /** @return array<string, mixed> */
    private static function trust(CallContext $call, Params $params): array
    {
        // The sessionId routes the answer to the process that minted
        // the prompt (a gateway's workspace host holds its own TrustAsks
        // statics) and roots it: settle() refuses a prompt from any other
        // root, so a misroute can never answer a different project's question.
        $sessionId = SessionMethods::sessionId($params);
        $host = $call->host($sessionId);
        $root = $host->workspace()->root;
        $askId = $params->string('askId', 16);
        $decision = $params->enum('decision', ['grant', 'reject']);
        $remember = $params->has('remember') ? $params->enum('remember', ['session', 'user', 'project']) : null;

        // The answering session's own settings writer is the door
        // non-MCP grants land in (the SettingsMethods precedent — the same
        // service the live settings surface uses); settle() falls back to the
        // launch's writer when a workspace carries none, and the MCP door
        // never consults it.
        $service = $host->workspace()->service(SettingsWriter::class);
        $record = TrustAsks::settle($askId, $decision, $remember, $root, $service instanceof SettingsWriter ? $service : null);

        return [
            'askId' => $record['askId'],
            'status' => $record['status'],
            'persisted' => $record['persisted'],
        ];
    }

    /**
     * `context.instructionRead`: the text of one listed instruction document,
     * so an edit starts from what is there. It asks for the write scope: only
     * a client that may replace the file has a use for it, and a viewer is
     * never sent the user's own instructions.
     *
     * @return array{entry: string, bytes: int, revision: string, content: string}
     */
    private static function instructionRead(CallContext $call, Params $params): array
    {
        $host = $call->host(SessionMethods::sessionId($params));
        $entry = $params->string('entry', 64);

        return ['entry' => $entry] + InstructionDocument::listed($host->workspace()->root, $entry)->read();
    }

    /**
     * The listed document a write names, judged; null for the `personal`
     * sentinel, whose file need not exist yet.
     *
     * @throws RpcError
     */
    private static function writtenDocument(?string $root, Params $params): ?InstructionDocument
    {
        if ($params->has('entry') === $params->has('path')) {
            throw RpcError::invalidParams('spell exactly one of entry or path', 'instruction_mode');
        }
        if ($params->has('path')) {
            if ($params->string('path', 4096) !== self::PERSONAL_PATH) {
                // What a page from before `entry` sends. Its own message box
                // is all it can show, so the sentence says what helps there.
                throw RpcError::invalidParams(Lang::t('server.instruction_path_retired'), 'instruction_path_retired');
            }

            return null;
        }
        $document = InstructionDocument::listed($root, $params->string('entry', 64));
        $document->verify();

        return $document;
    }

    /**
     * `context.instructionWrite` (C-CTX-3.c): the write half of the panel.
     * The jail is the read answer — the document is named by the `entry` of an
     * `instructionFiles` row, never by a path, and the personal file is
     * spelled through the sentinel the browser can resolve even when it does
     * not exist yet, mirroring the TUI's `/instructions`-open laws
     * ({@see \SugarCraft\Code\Chat}). Containment is re-checked at write time
     * ({@see InstructionDocument::verify()}) so a listing that raced into a
     * symlink cannot write outside its tier's boundary. The size cap is the
     * loader's own constant — writing bytes it would later refuse to read back
     * would only teach the session a silent truncation.
     *
     * @return array{path: string, bytes: int, mode: string}
     */
    private static function instructionWrite(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = $call->host($sessionId);

        $hasContent = $params->has('content');
        $hasAppend = $params->has('append');
        if ($hasContent === $hasAppend) {
            throw RpcError::invalidParams('spell exactly one of content or append', 'instruction_mode');
        }
        // Emptying a file is an edit like any other, for a client that shows it
        // knows what it empties.
        $payload = $hasContent && $params->raw('content') === '' && $params->has('expectRevision')
            ? ''
            : $params->string($hasContent ? 'content' : 'append', InstructionFileLoader::MAX_DOCUMENT_BYTES);

        $root = $host->workspace()->root;
        $home = HomeDirectory::owned();
        $document = self::writtenDocument($root, $params);
        $target = $document === null ? self::personalWriteTarget($home) : $document->path;

        // Round-1 fix (MAJOR-1): the sentinel resolves WITHOUT creating (see
        // personalWriteTarget). The latch below therefore still measures an
        // absent primary as zero, so a panel save of the ~/.claude/CLAUDE.md
        // stand-in row refuses `instruction_changed` and costs NOTHING —
        // an eager 0-byte create before this point made that save refuse AND
        // mask the stand-in (loadPersonal takes the primary whenever it
        // exists), evicting the operator's personal instructions while landing
        // nothing. Only the success path below creates it, with 0600; a
        // listed document was verified to exist, so nothing else is created.
        \clearstatcache(true, $target);
        $exists = is_file($target);
        $currentBytes = $exists ? (int) filesize($target) : 0;
        if ($params->has('expectBytes') && $params->int('expectBytes', 0, 0) !== $currentBytes) {
            throw RpcError::of(ErrorCode::Conflict, 'the file on disk now holds a different byte count than the panel measured', 'instruction_changed');
        }
        if ($params->has('expectRevision') && $params->string('expectRevision', 64) !== InstructionDocument::revisionAt($target)) {
            throw RpcError::of(ErrorCode::Conflict, 'the file on disk is no longer the one that was opened', 'instruction_changed');
        }
        $resulting = $hasAppend ? $currentBytes + strlen($payload) : strlen($payload);
        if ($resulting > InstructionFileLoader::MAX_DOCUMENT_BYTES) {
            throw InstructionFile::tooLarge();
        }

        try {
            if (!$exists && $document === null) {
                AtomicFileWriter::write($target, $payload, 0o600);
            } elseif ($hasAppend) {
                InstructionFile::append($target, $payload, $document);
            } else {
                InstructionFile::replace($target, $payload);
            }
        } catch (RpcError $refused) {
            throw $refused;
        } catch (\Throwable) {
            throw RpcError::of(ErrorCode::Conflict, 'the instruction document could not be written', 'instruction_write_failed');
        }

        // The pre-write filesize() above primed PHP's stat cache and the
        // append branch (file_put_contents) does not clear it; without this
        // the reply would promise the old byte count.
        \clearstatcache(true, $target);
        $bytes = is_file($target) ? (int) filesize($target) : 0;
        $host->announce(SessionEvent::new(SessionEvent::CONTEXT_CHANGED, ['reason' => 'instructions'], $sessionId));

        return ['path' => $target, 'bytes' => $bytes, 'mode' => $hasAppend ? 'append' : 'replace'];
    }

    /**
     * The personal file the sentinel writes, resolved under the same laws as
     * the TUI's open-arm: owned home, private directory, no symlink. The file
     * itself is deliberately NOT created here — a resolve that mints would
     * leave a refused write an empty primary masking the {@see
     * InstructionFileLoader::loadPersonal()} stand-in (MAJOR-1). The
     * first write creates it, with 0600.
     */
    private static function personalWriteTarget(?string $home): string
    {
        if ($home === null) {
            throw RpcError::of(ErrorCode::Forbidden, 'no owned home directory is available for the personal instruction file', 'instruction_home_unavailable');
        }
        $dir = rtrim($home, '/') . '/.candy-code';
        $unavailable = static fn (): RpcError => RpcError::of(ErrorCode::Forbidden, 'the personal instruction directory could not be settled inside the owned home', 'instruction_home_unavailable');

        if (is_link($dir)) {
            throw $unavailable();
        }
        if (!is_dir($dir)) {
            try {
                PrivateDir::ensure($dir, 'personal instruction directory');
            } catch (\Throwable) {
                throw $unavailable();
            }
        }
        $resolvedDir = realpath($dir);
        if ($resolvedDir === false || !self::held($resolvedDir, [$home])) {
            throw $unavailable();
        }
        $target = $resolvedDir . '/' . InstructionFileLoader::PERSONAL_FILENAME;
        if (is_link($target)) {
            throw RpcError::of(ErrorCode::Forbidden, 'the personal instruction file is a symlink and will not be written through', 'instruction_symlink');
        }

        return $target;
    }

    /** The sentinel spelling of the personal file (its absolute path may not exist yet). */
    public const PERSONAL_PATH = 'personal';

    /**
     * Whether $path resolves inside ANY boundary — the one routed
     * {@see \SugarCraft\Core\Util\PathJail::within} compare this class carries (C-CTX-3.c).
     *
     * @param list<string> $boundaries
     */
    private static function held(string $path, array $boundaries): bool
    {
        foreach ($boundaries as $boundary) {
            if (\SugarCraft\Core\Util\PathJail::within($path, $boundary)) {
                return true;
            }
        }

        return false;
    }
}
