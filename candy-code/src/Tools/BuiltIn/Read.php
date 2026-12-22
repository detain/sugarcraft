<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\BuiltIn;

use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Context\RulePathNudge;
use SugarCraft\Code\Lang;
use SugarCraft\Code\LSP\LspClient;
use SugarCraft\Code\Notebook\Notebook;
use SugarCraft\Code\Notebook\NotebookPages;
use SugarCraft\Code\Providers\AnthropicProvider;
use SugarCraft\Code\Skills\SkillPathNudge;
use SugarCraft\Code\Tools\CarriesSessionState;
use SugarCraft\Code\Tools\Concerns\CapturesProcessOutput;
use SugarCraft\Code\Tools\Concerns\TruncatesOutput;
use SugarCraft\Code\Tools\ParallelSafe;
use SugarCraft\Code\Tools\PromptGuidance;
use SugarCraft\Code\Tools\AcceptsInstructionLoader;
use SugarCraft\Code\Tools\AcceptsExtraRoots;
use SugarCraft\Code\Tools\AcceptsWorktreeJail;
use SugarCraft\Code\Tools\Concerns\RebindsInstructionLoader;
use SugarCraft\Code\Tools\Concerns\RebindsExtraRoots;
use SugarCraft\Code\Tools\Concerns\RebindsWorktreeJail;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tools\ExtraRoots;
use SugarCraft\Code\Tools\FileToolConfinement;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\ReadLedger;
use SugarCraft\Code\Tools\Catalog\BuildsFromCatalog;
use SugarCraft\Code\Tools\Catalog\BuiltInTool;
use SugarCraft\Code\Tools\Catalog\ToolBuildContext;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\ToolResult as BootProbe;

#[BuiltInTool(name: 'Read', permission: ToolPermissionClass::Read, position: 2)]
final readonly class Read implements Tool, AcceptsExtraRoots, AcceptsWorktreeJail, AcceptsInstructionLoader, ParallelSafe, CarriesSessionState, PromptGuidance, BuildsFromCatalog
{
    use RebindsInstructionLoader;
    use RebindsExtraRoots;
    use RebindsWorktreeJail;
    use TruncatesOutput;
    use CapturesProcessOutput;

    /**
     * The hard ceiling on one call's page, and the base the instruction and
     * nudge reserves below are figured from. A page never exceeds it, but the
     * default page ({@see PAGE_BYTES}) is far smaller, so at the shipped
     * default this is the bound a caller-supplied `maxBytes` lowers rather
     * than the size a read comes back at. The `readMaxBytes` setting
     * replaces it per turn (roadmap N-P4c, {@see withReadLimits()}).
     */
    public const DEFAULT_MAX_BYTES = 1024 * 1024;

    /**
     * Lines one call returns when the caller names no `limit` (audit 0.12).
     * Paging by line rather than by byte is what lets a model ask for "the next
     * window" and know exactly where it starts. The default of
     * `readPageLines` ({@see withReadLimits()}).
     */
    public const PAGE_LINES = 2000;

    /**
     * Bytes one page may hold, line prefixes included, whatever `limit` asks
     * for: 50 KiB, so a call costs a bounded slice of context instead of the
     * whole 1 MiB ceiling. The effective page is the smaller of this and
     * $maxBytes. The default of `readPageBytes` ({@see withReadLimits()}).
     */
    public const PAGE_BYTES = 50 * 1024;

    /**
     * The largest single fread(). A file is scanned in blocks this size (or
     * $maxBytes, when that is smaller), so neither counting the lines of a huge
     * file nor skipping to a late offset ever holds more than one block.
     */
    private const SCAN_CHUNK = 64 * 1024;

    /**
     * ISS-060: bytes of the file's head the binary sniff looks at. 8 KiB is
     * past every magic number {@see FileMentions::sniffImage()} knows and
     * past the NUL-free prefix a text file could plausibly carry (UTF-16
     * text hits its first NUL inside two characters), so one fread decides.
     */
    private const BINARY_SNIFF_BYTES = 8 * 1024;

    /**
     * ISS-060: the most bytes pass 1 of {@see readPage()} reads while
     * counting lines. Counting is O(file): reading line 1 of a 700 MB blob
     * used to pay a full scan first, and the offset-past-end refusal the scan
     * exists to make needs the whole count anyway. Past the budget the count
     * is only a lower bound, so the footer says `of ≥N`, the ledger stores a
     * null hash (resting on the stat signature, which is what a null hash
     * means there), and the offset refusal is skipped — refusing an offset
     * needs knowing where the end is, and that is the one thing the budget
     * declined to learn. 8 MiB is two orders of magnitude of slack over any
     * file a session legitimately pages: at the shipped 64 KiB block the
     * budget is 128 blocks, well inside a tenth of a second, while a scan
     * without it grows with whatever junk the repository happens to hold.
     */
    private const LINE_SCAN_BUDGET = 8 * 1024 * 1024;

    /**
     * The most rows an outline lists, and the bytes it may take — whichever
     * binds first (step 3.F). The outline rides on a first page that already
     * holds up to {@see PAGE_BYTES}, so it is a map of where to read next,
     * never a second copy of the file.
     */
    private const OUTLINE_MAX_ROWS = 200;
    private const OUTLINE_MAX_BYTES = 8 * 1024;

    /**
     * Wall bound on one `pdftotext` run — a hang-guard on a LOCAL
     * parse, not a request timeout (blanket timeouts on LLM
     * calls; a subprocess drain is exactly what {@see
     * \SugarCraft\Code\Tools\Concerns\CapturesProcessOutput}'s bounded
     * capture exists to survive). A run that overruns answers through the
     * same fall-back as a failing one: the document leg, loudly captioned.
     */
    private const PDF_TEXT_TIMEOUT_SECONDS = 30.0;

    /**
     * $skillNudge turns a skill's `paths:` frontmatter into a live signal
     * (section 7 E4): reading a file a skill scopes itself to
     * announces that skill once, the way Claude Code loads skills on first
     * read inside a scoped subdirectory. Null keeps the tool standalone.
     */
    public function __construct(
        private ?string $root = null,
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
        private ?AgentPathJail $worktreeJail = null,
        private ?InstructionFileLoader $instructionLoader = null,
        private array $sessionCache = [],
        private ?SkillPathNudge $skillNudge = null,
        private ?RulePathNudge $ruleNudge = null,
        // Step 3.F: the launch's language servers, for the outline of a file
        // too long for one page. Null outlines from the source text alone.
        private ?LspClient $lsp = null,
        // Roadmap 3.I-2: the session's record of what the model has seen, so
        // Edit and Write can refuse to act on a file that changed since. Null
        // records nothing.
        private ?ReadLedger $readLedger = null,
        // Roadmap N-P4c: the page a call returns when it names no `limit`,
        // and the bytes any page may hold — the `readPageLines` /
        // `readPageBytes` settings, through withReadLimits().
        private int $pageLines = self::PAGE_LINES,
        private int $pageByteLimit = self::PAGE_BYTES,
        // Whether this host answers `pdftotext`. Null asks the
        // host at read time through Bootstrap::capabilityPresent() — a
        // memoized stat walk, never a subprocess, per the trait's own
        // failOnWarning doctrine. An explicit bool pins the answer for
        // tests and for a caller that already knows. description() NEVER
        // consults it: the prompt must not become a function of the shell
        // (the DetectsCapabilities carrier rule), so the tool text states
        // both outcomes of the PDF branch and the result says which one it
        // got — unlike Grep/Glob, whose boot factory carries the bool,
        // because ToolBuildContext is not this lane's file to widen.
        private ?bool $pdfTextAvailable = null,
        // Validated read-only reference roots (list<string> of
        // absolute directories) from the user-tier-only `references` setting.
        // The primary jail stays the first word; a path it refuses may still
        // be a READ under a reference. Writes never consult this list — the
        // Write/Edit tools do not take it at all.
        private array $readRoots = [],
        // The harness's own directories (workflow stage captures, skill base
        // directories): paths it hands the model, so the model's reads of
        // them must not be refused. Read-only, behind the jail like the list
        // above — see {@see \SugarCraft\Code\Tools\FileToolConfinement}.
        private array $harnessReadRoots = [],
        // The places outside the root this tool also reaches (the user's
        // `additionalDirectories`, the running preset's `jailAllow`); not
        // consulted under a worktree jail. See {@see ExtraRoots}.
        private ?ExtraRoots $extraRoots = null,
    ) {}

    /**
     * This tool with its read bound and page size replaced, every other field
     * kept — how the `read*` settings (roadmap N-P4c) reach the Read
     * built once at launch: {@see \SugarCraft\Code\Tools\ToolLimits::applyTo()}
     * rebinds the turn's copy. A null leaves that bound as it is; a bound
     * below 1 is refused rather than read as "no bound", because
     * {@see readPage()} hands $maxBytes to fread(), which throws on it.
     *
     * @throws \InvalidArgumentException for a bound below 1
     */
    public function withReadLimits(?int $maxBytes = null, ?int $pageLines = null, ?int $pageBytes = null): self
    {
        foreach ([$maxBytes, $pageLines, $pageBytes] as $bound) {
            if ($bound !== null && $bound < 1) {
                throw new \InvalidArgumentException('Read limits must be at least 1.');
            }
        }

        return new self(...array_replace(get_object_vars($this), array_filter(
            ['maxBytes' => $maxBytes, 'pageLines' => $pageLines, 'pageByteLimit' => $pageBytes],
            static fn (?int $bound): bool => $bound !== null,
        )));
    }

    /** The read ledger this instance records into, or null. */
    public function readLedger(): ?ReadLedger
    {
        return $this->readLedger;
    }

    /**
     * Opening a file mutates nothing a sibling call could observe, so a batch
     * of reads is the canonical case for
     * {@see \SugarCraft\Code\Runtime}'s concurrent dispatch.
     *
     * The one thing `execute()` DOES mutate — the announce-once marks of the
     * shared {@see InstructionFileLoader}/{@see SkillPathNudge} — would die
     * with the forked child, which is why this tool also implements
     * {@see CarriesSessionState} and hands those marks back.
     */
    public function isParallelSafe(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     *
     * The five announce-once keys are kept byte-identical to
     * {@see Glob::exportSessionState()}: both tools are wired to the SAME
     * collaborators (see {@see \SugarCraft\Code\Cli\Bootstrap::tools()}), so
     * a key one of them exported and the other did not would leave that half
     * re-announcing forever. The read ledger (roadmap 3.I-2) is Read's alone —
     * Glob lists paths, it never shows the model a file's content.
     */
    public function exportSessionState(): array
    {
        return [
            'emittedInstructionPaths' => $this->instructionLoader?->emittedPaths() ?? [],
            'announcedInstructionRefusals' => $this->instructionLoader?->announcedRefusals() ?? [],
            'announcedSkills' => $this->skillNudge?->announced() ?? [],
            'announcedRules' => $this->ruleNudge?->announcedPaths() ?? [],
            InstructionFileLoader::ANNOUNCED_UPDATES_KEY => $this->instructionLoader?->announcedInstructionUpdates() ?? [],
            ReadLedger::SESSION_STATE_KEY => $this->readLedger?->toArray() ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function mergeSessionState(array $state): void
    {
        $paths = $state['emittedInstructionPaths'] ?? null;
        if (is_array($paths)) {
            $this->instructionLoader?->markEmitted(array_values($paths));
        }

        $refusals = $state['announcedInstructionRefusals'] ?? null;
        if (is_array($refusals)) {
            $this->instructionLoader?->markRefusalsAnnounced(array_values($refusals));
        }

        $skills = $state['announcedSkills'] ?? null;
        if (is_array($skills)) {
            $this->skillNudge?->markAnnounced(array_values($skills));
        }

        $rules = $state['announcedRules'] ?? null;
        if (is_array($rules)) {
            $this->ruleNudge?->markAnnouncedPaths(array_values($rules));
        }

        // Last-recorded-wins per path, so the merge is order-independent —
        // the same rule on the same class-owned key shape as the ledger.
        $updates = $state[InstructionFileLoader::ANNOUNCED_UPDATES_KEY] ?? null;
        if (is_array($updates)) {
            $this->instructionLoader?->markInstructionUpdates(array_values($updates));
        }

        // Last-recorded-wins per path, so the merge is order-independent.
        $this->readLedger?->merge($state[ReadLedger::SESSION_STATE_KEY] ?? null);
    }

    public static function fromCatalog(ToolBuildContext $context): self
    {
        return new self($context->root, instructionLoader: $context->loader, skillNudge: $context->skillNudge, ruleNudge: $context->ruleNudge, lsp: $context->lsp, readLedger: $context->readLedger, readRoots: $context->readRoots, harnessReadRoots: $context->harnessReadRoots, extraRoots: $context->extraRoots);
    }

    /** Whether this Read is jailed to a sub-agent's worktree. */
    public function isWorktreeJailed(): bool
    {
        return $this->worktreeJail !== null;
    }

    /** The refusal of a path that is within reach and does not exist, else null. */
    private function missing(string $path): ?string
    {
        $primary = $this->worktreeJail?->root() ?? $this->root;

        return FileToolConfinement::missing($path, $primary === null ? ['/'] : [
            $primary,
            ...FileToolConfinement::fallbackRoots($this->readRoots, $this->harnessReadRoots, $this->worktreeJail),
            ...($this->worktreeJail === null ? $this->extraRoots?->directories() ?? [] : []),
        ], $this->worktreeJail);
    }

    /**
     * The reference-root fallback behind the primary jail. Only
     * absolute paths qualify — a relative path names a place inside the
     * primary root, and re-basing it under a reference would answer a
     * different question than was asked. PathJail::resolve() is the same
     * containment predicate the primary branches use, run once per
     * reference root, so symlink behaviour stays identical to the jailed
     * path (resolve() returns the canonical target, which is what then gets
     * opened). Existence strictness mirrors the calling branch.
     *
     * @param bool $mustExist Read's worktree branch is existence-strict; the
     *        root branch lets absence fall through to the missing-file
     *        handler below
     */
    private function resolveReferenceRead(string $path, bool $mustExist): ?string
    {
        $roots = FileToolConfinement::fallbackRoots($this->readRoots, $this->harnessReadRoots, $this->worktreeJail);
        if (!self::isAbsolutePath($path)) {
            return null;
        }
        foreach ($roots as $referenceRoot) {
            $resolved = PathJail::resolve($referenceRoot, $path);
            if ($resolved !== null && FileToolConfinement::hidden($this->worktreeJail, $resolved)) {
                continue;
            }
            if ($resolved !== null && (!$mustExist || file_exists($resolved))) {
                return $resolved;
            }
        }

        // A worktree jail states its whole reach; only a run without one has
        // the additional directories and grants behind the references.
        return $this->worktreeJail === null ? $this->extraRoots?->resolve($path) : null;
    }

    /**
     * POSIX absolute or Windows drive-letter path. Relative names — including
     * anything beginning with ./ or ../ — never reach a reference root: the
     * primary jail owns them, and its error must stand when it refuses.
     */
    private static function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        if ($path[0] === '/') {
            return true;
        }

        return strlen($path) >= 2 && ctype_alpha($path[0]) && $path[1] === ':';
    }

    public function name(): string
    {
        return 'Read';
    }
    /**
     * Paging is the behaviour worth stating: every line comes back
     * numbered, a file longer than one page comes back as a window that SAYS so
     * and names the call that continues it, and a model told only "read a file"
     * has no reason to suspect the content it got was the head of a larger one.
     *
     * The byte figure is read off the instance ({@see pageBytes()}) rather
     * than written out — a caller that passed its own cap would otherwise
     * advertise the default's number instead of its own. The prefer-this-over-
     * `cat` clauses are conditional for the same reason: containment and
     * instruction-file surfacing come from two DIFFERENT injected
     * collaborators, and an instance holding neither must not claim either.
     */
    public function description(): string
    {
        // Each advantage is claimed only by the instance that actually has
        // it: containment comes from a root or a worktree jail, and the
        // instruction-file surfacing comes from the loader. A standalone
        // instance has neither, and must not advertise them.
        $advantages = [];
        if ($this->worktreeJail !== null || $this->root !== null) {
            // The clause names the reference roots when they exist,
            // because a reader of the description must be able to predict
            // which absolute paths this tool will open. Nothing dynamic is
            // interpolated — the prompt stays byte-stable per configuration.
            $advantages[] = $this->readRoots === []
                ? 'it is confined to the workspace root'
                : 'it is confined to the workspace root, or to a read-only reference root listed in the environment';
        }
        if ($this->instructionLoader !== null) {
            $advantages[] = 'any CLAUDE.md/AGENTS.md governing the file\'s directory is '
                . 'surfaced with the content the first time that directory is touched';
        }
        $advantages[] = 'a read failure comes back as a tool error rather than as a crash';

        return 'Read a file from the local filesystem, one page at a time. Every line comes back '
            . 'as `N: text`; the `N: ` prefix is the 1-based line number and is NOT part of the '
            . 'file, so leave it out of an Edit\'s old_string. A page is at most '
            . number_format($this->pageLines) . ' lines and ' . number_format($this->pageBytes())
            . ' bytes; pass `offset` (the first line to return) and `limit` (how many lines) to '
            . 'read another window. When more of the file remains, the result ends with '
            . '"[lines a-b of N — call Read with offset=b+1 to continue]" (a file too long to '
            . 'count in full reports its floor, `of ≥N`), so a result without '
            . 'that footer reached the end of the file. A file longer than one page, read without '
            . '`offset` or `limit`, also gets an outline of its declarations and their line numbers '
            . 'after the first page, so you can read the part you need by offset. A single line longer '
            . 'than a page comes back cut short and marked. An image file (PNG, JPEG, GIF or WebP) no larger than '
            . number_format(FileMentions::IMAGE_MAX_BYTES) . ' bytes comes back as a caption of the image; the pixels always '
            . 'ride to the human-visible tool-result channel, and on a vision-capable wire within the '
            . number_format(FileMentions::TEXT_MAX_BYTES) . '-byte model budget they also enter your context as an image block — '
            . 'describe them when you see them, and when you do not, reason from the file\'s path and name instead. A PDF comes back '
            . 'as a page of its extracted text when this host has a PDF text extractor, and otherwise as the document '
            . 'itself within a ' . number_format(AnthropicProvider::TOOL_RESULT_DOCUMENT_MAX_BYTES)
            . '-byte result budget, which a document-capable wire renders as a real document block; when neither fits, '
            . 'the result is a notice that says so — never mojibake lines. A Jupyter notebook '
            . '(`.ipynb` that parses as nbformat v4) comes back as numbered cell pages — one header per cell, '
            . 'its source, and a digest of its outputs — and there `offset` and `limit` count cells, not lines; '
            . 'a notebook that does not parse comes back as ordinary text. Prefer this over `cat`/`head` through Bash: '
            . implode('; ', $advantages) . '.';
    }

    /**
     * The facts a model needs at session scale rather than per call: lines
     * are numbered and the numbers are not file content, a long file arrives a
     * page at a time with a footer naming the next call, a rejected path is an
     * error it can correct, and directory-level project rules arrive with the
     * first read there. Kept free of sibling-tool names so the fragment stays
     * true when this tool is wired alone ({@see PromptGuidance}).
     */
    public function promptGuidance(): string
    {
        return 'The Read tool returns file contents one page at a time, every line prefixed with '
            . 'its 1-based line number as `N: `. That prefix is not part of the file: never copy it '
            . 'into text you write back. A file longer than one page ends with a footer naming the '
            . 'offset to continue from, so a result without that footer is the rest of the file; '
            . 'read a specific region with `offset` and `limit` instead of the whole file. A path '
            . 'that resolves outside the allowed workspace root, or that cannot be opened, comes '
            . 'back as a readable tool error rather than a crash. When a directory carries project '
            . 'instruction files, the first read inside it surfaces those rules alongside the '
            . 'content.';
    }

    public function inputSchema(): array
    {
        return [
        'type' => 'object',
        'properties' => [
            'file_path' => ['type' => 'string', 'description' => 'Path to file to read'],
            'offset' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'The 1-based line number to start reading from. Omit to start at line 1; '
                    . 'to continue a paged read, pass the offset its footer names.',
            ],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'description' => 'The most lines to return (default ' . number_format($this->pageLines)
                    . '). A page is also bounded in bytes, so it may stop earlier.',
            ],
            'description' => [
                'type' => 'string',
                'description' => 'Clear, concise 5-10 word description in active voice of why this file is being read (e.g. "Inspect the chat model constructor", not "reads a file").',
            ],
        ],
        'required' => ['file_path', 'description'],
        ];
    }

    public function execute(array $args): ToolResult
    {
        $path = $args['file_path'] ?? '';

        // The type check is part of the same guard, not a separate nicety: this
        // sits ABOVE the try/catch below, and under strict_types str_contains()
        // raises a TypeError on a non-string. Without it, `file_path: 123` --
        // which the untyped tool-call JSON can carry -- turned the very crash
        // the NUL guard exists to remove back into an uncaught throw out of
        // execute(), where it had previously been caught and reported as a tool
        // error. A throw that escapes execute() does reach the dispatcher's
        // generic Throwable catch, but it lands there as a generic execution
        // failure — never as this tool's curated, model-readable error result.
        if (!is_string($path)) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: 'Error: file_path must be a string',
                isError: true,
            );
        }

        // A NUL byte makes realpath()/filesize() throw a ValueError rather than
        // fail, which escaped execute() as an uncaught crash instead of a tool
        // error the model can read and correct. It is not a containment bypass
        // -- both jail branches below reject the path anyway -- but the throw
        // happened before they got the chance on the no-jail path.
        if (str_contains($path, "\0")) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: 'Error: file_path contains a NUL byte',
                isError: true,
            );
        }

        $offset = self::lineArgument($args, 'offset');
        $limit = self::lineArgument($args, 'limit');
        if (is_string($offset) || is_string($limit)) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: is_string($offset) ? $offset : (string) $limit,
                isError: true,
            );
        }

        if ($this->worktreeJail !== null) {
            // resolve() proves containment AND returns the canonical path, so
            // the bytes read below are the bytes that were checked. The old
            // jailPath()+isAllowed() pairing proved containment on the
            // realpath() of $path and then re-opened the UNRESOLVED $path --
            // a symlink component swapped between the two calls resolved
            // somewhere else on the second pass (P8.14/15).
            //
            // The file_exists() half is isAllowed()'s existence-strictness,
            // kept verbatim: resolve() also accepts a not-yet-existing file
            // whose parent is in the jail, which is not something Read may
            // open, and rejecting it here preserves this call site's error.
            $resolved = $this->worktreeJail->resolve($path);
            if ($resolved === null || !file_exists($resolved)) {
                // The worktree jail is still the first word; only
                // when it refuses does the read-only reference list get its
                // chance, and the answer must exist (the jail branch above is
                // existence-strict, so the fallback stays no looser).
                $reference = $this->resolveReferenceRead($path, true);
                if ($reference === null) {
                    return new ToolResult(
                        toolCallId: $args['id'] ?? '',
                        content: $this->missing($path) ?? FileToolConfinement::outsideWorktree($path, $this->worktreeJail, false),
                        isError: true,
                    );
                }
                $path = $reference;
            } else {
                $path = $resolved;
            }
        } elseif ($this->root !== null) {
            $resolved = PathJail::resolve($this->root, $path);
            if ($resolved === null) {
                // Reference roots extend READS only. Absence
                // stays the primary branch's shape here: resolve() accepts a
                // not-yet-existing file whose parent is under the root and
                // the missing-file handler below reports it, so the fallback
                // must not be stricter than the branch it stands behind.
                $reference = $this->resolveReferenceRead($path, false);
                if ($reference === null) {
                    return new ToolResult(
                        toolCallId: $args['id'] ?? '',
                        content: $this->missing($path) ?? FileToolConfinement::outsideRoot($path, $this->root, $this->extraRoots),
                        isError: true,
                    );
                }
                $path = $reference;
            } else {
                $path = $resolved;
            }
        }

        // A FIFO (or socket, or device) is not a source file, and opening one
        // can block forever: filesize() reports 0 for a FIFO, so the read fell
        // into file_get_contents(), whose open(2) waits for a writer that never
        // comes -- a lone Read wedged until the turn-level SIGKILL (audit
        // F-T4). is_file() is a stat(), never an open, and it follows symlinks,
        // so a link to a regular file still reads. A missing path and a
        // directory are excluded on purpose: both already fail fast through
        // the error handler below, with the messages callers know.
        if (file_exists($path) && !is_file($path) && !is_dir($path)) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: "Error: not a regular file: $path",
                isError: true,
            );
        }

        // Said here rather than by the open below, whose `Failed to open
        // stream` and `errno=21` texts name no way forward.
        if (is_dir($path)) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: "Error: $path is a directory, not a file. List it with Ls, or find files in it with Glob.",
                isError: true,
            );
        }
        if (!file_exists($path)) {
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: $this->missing($path) ?? "Error: no such file or directory: $path.",
                isError: true,
            );
        }

        // ISS-060: a binary answer is a note, not a page. Reading a PNG as
        // text returned mojibake the model quoted back, poisoned the read
        // ledger with an observation of garbage, and — for images — threw
        // away the one fact that mattered, which kind of image it is. The
        // sniff runs on a head read, so it costs nothing on the text path it
        // never fires for. This is NOT an error: the note is the answer.
        // SHL-3 T1: an image within the display cap now also RIDES the result
        // as imageBytes — the pre-existing human-visible ToolResult image
        // channel paints it (Runtime threads the fields onto the message,
        // Renderer::renderToolImage runs the mosaic ladder) — while the
        // caption tells the model what the file is and states its own
        // visibility condition. SHL-3 T2 landed the vision wire: the Anthropic
        // family admits these bytes into the model's context as a
        // vision-gated, budget-gated `image` block inside the tool_result
        // ({@see \SugarCraft\Code\Providers\Concerns\AnthropicMessagesWire::TOOL_RESULT_IMAGE_MAX_BYTES});
        // over-cap images still answer with the note alone, never with
        // truncated bytes (a cut PNG is not a PNG — the same doctrine
        // FileMentions::read() applies to @-mentions, and the same cap
        // constant, reused rather than re-invented).
        // The PDF branch gained the same two doors — when a host
        // extractor answers it comes back as numbered text, and when it does
        // not the in-budget bytes ride the result to a document-gated wire.
        if (is_file($path)) {
            $binary = $this->binaryAnswer($path, $args['id'] ?? '', $offset, $limit);
            if ($binary !== null) {
                return $binary;
            }
        }

        // A `.ipynb` that PARSES as an nbformat v4
        // notebook within the byte cap answers as numbered cell pages rather
        // than a wall of JSON, with `offset`/`limit` counting cells. The
        // ledger observes the RAW bytes the parse consumed — stat plus full
        // hash — so a later NotebookEdit's staleness check sees the very
        // bytes this answer was built from. A notebook that does not parse,
        // or that is over cap, falls through to ordinary text paging: raw
        // JSON is exactly what a model debugging a corrupt notebook needs.
        if (is_file($path) && str_ends_with(strtolower($path), '.ipynb')) {
            $notebook = $this->notebookAnswer($path, $args['id'] ?? '', $offset, $limit);
            if ($notebook !== null) {
                return $notebook;
            }
        }

        set_error_handler(static function (int $errno, string $errstr) use ($path): bool {
            throw new \RuntimeException("Error reading file {$path}: {$errstr}");
        });
        try {
            clearstatcache(true, $path);
            $observed = null;
            $content = $this->readPage($path, $offset ?? 1, $limit ?? $this->pageLines, $observed);
            restore_error_handler();

            // Roadmap 3.I-2: what the model now holds of this file — the stat
            // taken when it was opened and the hash of the bytes the counting
            // pass read — so a later Edit or Write can tell it changed since.
            if ($observed !== null) {
                $this->readLedger?->observe($path, ...$observed);
            }

            // A FILE TOO LONG FOR ONE PAGE, read with no window named, gets an
            // outline of its declarations after the first page (step 3.F,
            // Zed's `read_file` outline): the model sees where every class and
            // function starts and can ask for that window by `offset`, instead
            // of paging through the whole file to find it. Only then — a read
            // that already has the whole file, or that named its window, has
            // no use for a map.
            if ($offset === null && $limit === null && preg_match('/\[lines? 1(?:-\d+)? of (?:≥)?\d+ — call Read with offset=\d+ to continue\]$/', $content) === 1) {
                $outline = $this->outline($path);
                if ($outline !== '') {
                    $content .= "\n\n" . $outline;
                }
            }

            // Prepended, unlike Grep and Glob, and that difference is the
            // point rather than drift: there is exactly ONE file here and
            // exactly one rule set governing it, so position alone says what
            // the markdown is. In a record stream of `path:line:text` or a
            // list of paths it would not, which is why those two label it and
            // put it last.
            //
            // BOUNDED, which it was not. $maxBytes is a per-file READ bound —
            // "how much of the file the model asked for does it get" — and the
            // instruction body was outside it entirely. MEASURED at 4a4ecb98
            // against `ToolOutputBudgetTest`'s fixture: a 9,611-byte
            // `sub/CLAUDE.md` in front of a 39-byte file, read at a 200-byte
            // cap, returned 9,651 bytes — 48.3x, of which 39 were the file.
            // The body now gets its own quarter of $maxBytes with its own
            // marker; the same call now returns 141 bytes.
            //
            // Since audit 0.12 the file's share is a PAGE (at most $maxBytes,
            // and 50 KiB by default) rather than $maxBytes itself, while both
            // reserves are still figured from $maxBytes. Every multiple stated
            // here is therefore a ceiling against $maxBytes: the page can only
            // make the total smaller.
            //
            // The FILE's share is deliberately NOT reduced to pay for it. A
            // read that returns less of the file because a sibling CLAUDE.md
            // exists is a silent content loss against the thing the caller
            // actually asked for, and the whole failure being fixed here is a
            // budget spent on the wrong content. So the total is bounded at
            // $maxBytes plus the instruction reserve rather than at $maxBytes
            // — a stated 1.25x, replacing an unbounded multiple. The skill
            // nudge below takes a further eighth on the same terms, so the
            // whole result is bounded at 1.375x $maxBytes.
            //
            // max(1, ...) and not the raw quarter: 0 is clipInstructions()'s
            // "no cap" sentinel, so a $maxBytes small enough for intdiv() to
            // round the quarter to zero disabled the bound entirely. MEASURED
            // before this guard, on the same fixture: $maxBytes of 1, 2 and 3
            // returned 9,629, 9,630 and 9,631 bytes — the whole rule book —
            // where 4 returned 122. Glob had the same knife-edge one layer up.
            $nestedContent = $this->instructionLoader?->loadForPath($path);
            if ($nestedContent !== null) {
                $reserve = $this->instructionBudget($this->maxBytes);
                $content = $this->clipInstructions(
                    $nestedContent,
                    $this->maxBytes > 0 ? max(1, $reserve) : $reserve,
                ) . "\n" . $content;
            }

            // Appended, not prepended: the file the model asked for stays the
            // head of the result and the reminder trails it.
            //
            // BOUNDED, which it was not. It emitted one line per
            // matching auto-invocable skill carrying that skill's whole
            // frontmatter `description`, with no clip anywhere. MEASURED at
            // 8add627b through this tool at $maxBytes 200: five path-scoped
            // skills with 5,000-byte descriptions returned 25,216 bytes
            // (126.1x) and twenty with 20,000-byte descriptions returned
            // 400,406 (2,002.0x).
            //
            // An EIGHTH of $maxBytes, where the instruction body takes a
            // quarter, so the stated total is $maxBytes + 3/8 — 1.375x — and
            // is a multiple rather than the unbounded one it replaces. It is
            // the same share {@see Glob} and {@see Grep} give it, for the same
            // reason.
            //
            // "An eighth" was prose and nothing asserted it: MEASURED at
            // ae30fee5, changing the 8 here to a 2 survived the whole suite
            // It is now pinned as a two-sided threshold by
            // SkillPathScopingTest::testReadSpendsExactlyAnEighthOfMaxBytesOnTheSkillNudge(),
            // which asks the tracker what one entry costs rather than writing
            // a byte figure down.
            //
            // The FILE's share is again deliberately NOT reduced to pay for
            // it, on the argument set out above for the instruction body: a
            // read that returns less of the file because a skill claims its
            // directory is a silent content loss against the thing the caller
            // asked for.
            //
            // AN EIGHTH, via {@see SkillPathNudge::CALLER_BUDGET_DIVISOR} —
            // the same dial Grep and Glob turn, held in one place, as
            // rather than written out three times.
            //
            // A budget too small for one entry surfaces nothing and SPENDS
            // nothing, so the skill is announced by the next call with room
            // rather than retired unseen. $maxBytes <= 0 is unreachable here —
            // fread() is called with it above and throws first — so the null
            // branch is stated for the contract, not for a caller.
            $nudge = $this->skillNudge?->forPath(
                $path,
                $this->maxBytes > 0
                    ? intdiv($this->maxBytes, SkillPathNudge::CALLER_BUDGET_DIVISOR)
                    : null,
            );
            if ($nudge !== null) {
                $content .= "\n\n" . $nudge;
            }

            // P6.S5b: the second transient channel, for `paths:`-scoped RULES,
            // appended on the same terms as the skill nudge directly above —
            // AN EIGHTH of $maxBytes via {@see RulePathNudge::CALLER_BUDGET_DIVISOR},
            // spent inside the caller's cap rather than beside it, and spent only
            // after the read actually landed. The 1.375x total the paragraph above
            // states is the file + instruction + SKILL bound, and it stays exactly
            // that for every launch with no path-scoped rule; this channel adds a
            // further eighth of the same shape, so a launch that carries scoped
            // rules is bounded at 1.5x $maxBytes.
            // A budget too small for one entry surfaces nothing and SPENDS nothing,
            // so a rule is announced by the next call with room rather than retired
            // unseen.
            $ruleNudge = $this->ruleNudge?->forPath(
                $path,
                $this->maxBytes > 0
                    ? intdiv($this->maxBytes, RulePathNudge::CALLER_BUDGET_DIVISOR)
                    : null,
            );
            if ($ruleNudge !== null) {
                $content .= "\n\n" . $ruleNudge;
            }

            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: $content,
                isError: false,
            );
        } catch (\Throwable $e) {
            restore_error_handler();
            return new ToolResult(
                toolCallId: $args['id'] ?? '',
                content: $e->getMessage(),
                isError: true,
            );
        }
    }

    /**
     * The declarations in $path, one per line as `N: kind name` and indented by
     * nesting, under a header saying what the list is — or '' when none is
     * found. From the file's language server when one is configured
     * ({@see LspClient::outline()}), else from the source text
     * ({@see LspClient::regexOutline()}). Bounded by {@see OUTLINE_MAX_ROWS}
     * and {@see OUTLINE_MAX_BYTES}; a cut outline says how many rows it left out.
     */
    private function outline(string $path): string
    {
        try {
            $rows = $this->lsp !== null ? $this->lsp->outline($path) : LspClient::regexOutline($path);
        } catch (\Throwable) {
            return '';
        }
        if ($rows === []) {
            return '';
        }

        $lines = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $line = str_repeat('  ', $row['depth']) . $row['line'] . ': ' . $row['kind'] . ' ' . $row['name'];
            if (\count($lines) >= self::OUTLINE_MAX_ROWS || $bytes + \strlen($line) + 1 > self::OUTLINE_MAX_BYTES) {
                break;
            }
            $lines[] = $line;
            $bytes += \strlen($line) + 1;
        }
        $left = \count($rows) - \count($lines);

        return '[outline of this file — ' . \count($rows) . ' declarations; call Read with offset=N to read from line N]'
            . "\n" . implode("\n", $lines)
            . ($left > 0 ? "\n… and {$left} more" : '');
    }

    /**
     * The bytes one page may hold: the instance's page size ({@see PAGE_BYTES}
     * unless `readPageBytes` replaced it), or $maxBytes when the
     * instance was built with a smaller ceiling.
     */
    private function pageBytes(): int
    {
        return min($this->pageByteLimit, $this->maxBytes);
    }

    /**
     * `offset`/`limit` as a positive int, null when absent, or the error text to
     * return. A numeric string is accepted: tool-call JSON from a weaker model
     * routinely quotes numbers, and refusing `"40"` would cost a turn for nothing.
     *
     * @param array<string, mixed> $args
     */
    private static function lineArgument(array $args, string $name): int|string|null
    {
        $value = $args[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < 1) {
            return "Error: {$name} must be a positive integer (line numbers start at 1)";
        }

        return $value;
    }

    /**
     * ISS-060: the binary arm's answer — an image-bearing {@see ToolResult}
     * for a magic-number image that fits the display cap (SHL-3 T1), a notice
     * for a PDF document naming the document-block and pdftotext roads to its
     * text (SHL-3 T3), a plain note for every other binary (a NUL anywhere in
     * the sniff head, or an image past {@see FileMentions::IMAGE_MAX_BYTES}),
     * or null when the file should be read as text.
     *
     * The PDF leg sits BEFORE the NUL leg on purpose: PDF streams are full of
     * NUL bytes, and a file whose magic answers is known better than its
     * payload smells.
     *
     * NUL is the whole heuristic for the non-image arm, and the UTF-16
     * refusal is on purpose: nothing here claims to decode it, and the
     * alternative answer is a page of mojibake that reads like content. The
     * note names the escape hatch instead of faking one.
     *
     * The image cap decision takes the stat, not the read: over-cap images
     * are refused whole rather than slurped and then clipped, and a size the
     * stat could not answer counts as over-cap — refusing a real file beats
     * guessing at a huge one.
     *
     * A file that sniffs as PNG but is not a whole one gets the damaged-PNG
     * notice and carries no bytes: a damaged signature is refused from the
     * head at any size, and a corrupt or truncated body once the file is read
     * whole ({@see FileMentions::attachableImageMime()}), an over-cap one
     * from a stream at any size ({@see FileMentions::isDamagedOversizePng()}).
     *
     * A failed open answers null — the read below produces the real error,
     * with the message callers and their tests already know.
     */
    private function binaryAnswer(string $path, string $callId, ?int $offset, ?int $limit): ?ToolResult
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $head = (string) fread($handle, self::BINARY_SNIFF_BYTES);
            if ($head === '') {
                return null; // An empty file is legitimate text — and empty.
            }
            $stat = fstat($handle);
            $shown = $stat !== false ? number_format((int) $stat['size']) . ' bytes'
                : number_format(self::BINARY_SNIFF_BYTES) . '+ bytes';

            $image = FileMentions::sniffImage($head);
            // A damaged PNG is image bytes, not text, and carrying it as
            // imageBytes would hand a vision wire a non-PNG. A damaged
            // signature is refused from the head, at any size; a damaged body
            // once the whole file is read below.
            $damagedPng = fn (): ToolResult => new ToolResult(
                toolCallId: $callId,
                content: Lang::t('tools.read.damaged_png', [
                    'size' => $stat !== false ? number_format((int) $stat['size']) : number_format(self::BINARY_SNIFF_BYTES) . '+',
                ]),
                isError: false,
            );
            if ($image === 'image/png' && !str_starts_with($head, "\x89PNG\r\n\x1a\n")) {
                return $damagedPng();
            }
            if ($image !== null) {
                $size = $stat !== false ? (int) $stat['size'] : PHP_INT_MAX;
                if ($size > FileMentions::IMAGE_MAX_BYTES) {
                    // A damaged body is called damaged at any size, not over
                    // the cap.
                    if (FileMentions::isDamagedOversizePng($handle, $head)) {
                        return $damagedPng();
                    }

                    return new ToolResult(
                        toolCallId: $callId,
                        content: "Binary image ($image), $shown — not shown as text. Read answers with lines and a {$image} has none; the file also exceeds the "
                            . number_format(FileMentions::IMAGE_MAX_BYTES) . '-byte display cap, so its pixels were not carried either. Mention the file (@...) where the wire carries attachments, or use a tool that renders images.',
                        isError: false,
                    );
                }

                $bytes = $head . (string) stream_get_contents($handle);
                if (FileMentions::attachableImageMime($bytes) === null) {
                    // Over the verify's ceilings with its body unread is not
                    // damage, so it is not called damaged.
                    return FileMentions::isUncheckedPng($bytes)
                        ? new ToolResult(
                            toolCallId: $callId,
                            content: Lang::t('tools.read.png_too_large', ['size' => number_format(strlen($bytes))]),
                            isError: false,
                        )
                        : $damagedPng();
                }

                return new ToolResult(
                    toolCallId: $callId,
                    content: self::imageCaption($path, $image, $bytes),
                    isError: false,
                    imageBytes: $bytes,
                    imagePath: $path,
                    imageProtocol: BootProbe::mosaic()->protocol(),
                );
            }

            if (FileMentions::sniffDocument($head) !== null) {
                // A PDF is a DOCUMENT, not an image —
                // pixels would need an in-tree rasterizer, and there is none
                // (SHL-3 T3 DECLINED), so Read never carries PDF bytes as
                // imageBytes. Where SHL-3 T3 answered with a notice that
                // pointed at roads the MODEL could not walk (@-mentions are a
                // user input feature), the document now takes the two doors
                // that exist: the host extractor's text, or the bytes riding
                // this result to a document-capable wire.
                return $this->pdfAnswer($path, $head, $handle, $stat, $shown, $callId, $offset, $limit);
            }

            if (str_contains($head, "\0")) {
                return new ToolResult(
                    toolCallId: $callId,
                    content: "Binary file, $shown — not shown as text (a NUL byte appears in the first "
                        . number_format(self::BINARY_SNIFF_BYTES) . ' bytes). If this is UTF-16 or similar, convert it first, e.g. with Bash `iconv -f UTF-16 -t UTF-8 '
                        . $path . '`.',
                    isError: false,
                );
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The `.ipynb` branch of {@see self::execute()}.
     * Answers with the cell pages of a parseable nbformat v4 notebook — see
     * {@see \SugarCraft\Code\Notebook\NotebookPages()} for the page shape —
     * and returns NULL whenever the text paging must answer instead: over the
     * byte cap, not JSON, not v4, or unreadable. That fall-through is the
     * design's "unparsable falls back to today's text paging", not a silence:
     * a model facing a broken notebook sees the same raw bytes it sees for
     * any other file. When the ledger is armed, the RAW file is observed
     * (fresh stat + hash of the full bytes read) rather than the rendered
     * page, because a subsequent NotebookEdit compares against the bytes on
     * disk, and staleness that never saw them would either refuse a fresh
     * file or accept a changed one.
     */
    private function notebookAnswer(string $path, string $callId, ?int $offset, ?int $limit): ?ToolResult
    {
        $size = @filesize($path);
        if ($size === false || $size > $this->maxBytes) {
            return null;
        }

        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return null;
        }

        $notebook = Notebook::parse($bytes);
        if ($notebook === null) {
            return null;
        }

        $total = $notebook->cellCount();
        $start = $offset ?? 1;
        if ($start > $total) {
            return new ToolResult(
                toolCallId: $callId,
                content: "Error: offset {$start} is past the end of {$path}, which has {$total} " . ($total === 1 ? 'cell' : 'cells'),
                isError: true,
            );
        }

        $page = NotebookPages::render($notebook, $start, $limit ?? $total);
        if ($page === null) {
            return null;
        }

        if ($this->readLedger !== null) {
            $stat = @stat($path);
            if ($stat !== false) {
                $context = ReadLedger::hashContext();
                hash_update($context, $bytes);
                $this->readLedger->observe(
                    $path,
                    (int) $stat['mtime'],
                    (int) $stat['size'],
                    (int) $stat['ino'],
                    hash_final($context),
                );
            }
        }

        return new ToolResult(toolCallId: $callId, content: $page, isError: false);
    }

    /**
     * The model-facing caption of a carried image: what kind, how big, where
     * it is, and the honest visibility boundary — the bytes always ride the
     * human-visible ToolResult channel, and whether the MODEL also sees them
     * is decided per wire (SHL-3 T2: the Anthropic family admits them as a
     * vision-gated, budget-gated `image` block inside the tool_result; other
     * wires carry the caption alone). The tool cannot know which wire renders
     * it, so the caption states the condition rather than either polarity as
     * fact — an instruction to never describe would lie to a vision model
     * looking straight at the pixels. The dimensions come from the carried
     * bytes themselves (getimagesizefromstring parses headers, never decodes
     * pixels — the same cheap probe
     * {@see \SugarCraft\Code\Renderer::collapsedImageNotice()} uses) and are
     * simply absent when a forged header cannot answer; the caption states
     * facts it can verify, never a placeholder.
     */
    private static function imageCaption(string $path, string $image, string $bytes): string
    {
        $probe = @getimagesizefromstring($bytes);
        $shape = $probe !== false ? $probe[0] . '×' . $probe[1] . ', ' : '';

        return "Binary image ($image), {$shape}" . number_format(strlen($bytes))
            . " bytes at $path — the image itself rides this result to the human-visible tool-result channel, "
            . 'and on a vision-capable wire within the model budget its pixels enter your context too. '
            . 'If you can see the image, describe what it shows; if you cannot, reason from its path and name, '
            . 'or ask the user.';
    }

    /** Does this host answer `pdftotext`? Seam first, probe second. */
    private function pdfTextCapable(): bool
    {
        return $this->pdfTextAvailable ?? Bootstrap::capabilityPresent('pdftotext');
    }

    /**
     * The PDF branch of {@see binaryAnswer()}, run
     * while the sniffed handle is still open. Two doors, in the order that
     * costs the context least:
     *
     *   1. the host extractor: `pdftotext -layout <path> -` through the ONE
     *      bounded-capture codec the fleet already owns ({@see
     *      CapturesProcessOutput::runCaptured()} — no second spawn site,
     *      §1.10), its output capped at the 256KiB text-page contract
     *      ({@see FileMentions::TEXT_MAX_BYTES}) and paged with the call's
     *      own offset/limit like any other text; or
     *   2. the bytes themselves, riding this result as documentBytes to the
     *      document-gated, budget-gated `document` block
     *      ({@see AnthropicProvider::TOOL_RESULT_DOCUMENT_MAX_BYTES}) —
     *      carried whole or not at all, the cut-PDF doctrine the image leg
     *      above already keeps.
     *
     * ONE ROAD PER READ: a successful extraction carries NO bytes, so a PDF
     * never pays for itself twice in the same turn's history. The extractor
     * answering non-zero, timing out, or yielding nothing (a scan with no
     * text layer) falls through to door two, and the caption names which
     * door closed.
     *
     * @param array<string, int>|false $stat
     * @param resource $handle
     */
    private function pdfAnswer(string $path, string $head, $handle, array|false $stat, string $shown, string $callId, ?int $offset, ?int $limit): ToolResult
    {
        if ($this->pdfTextCapable()) {
            $run = $this->runCaptured(
                // Windows builds of pdftotext default to `-eol dos`; the page
                // is numbered on "\n", so a CR would ride every line.
                'pdftotext -layout ' . (\DIRECTORY_SEPARATOR === '\\' ? '-eol unix ' : '') . escapeshellarg($path) . ' -',
                null,
                FileMentions::TEXT_MAX_BYTES,
                self::PDF_TEXT_TIMEOUT_SECONDS,
            );

            // pdftotext closes every page with a form feed; it is a page
            // delimiter, not a line of the document, and would otherwise be
            // numbered into the answer.
            $text = str_replace("\f", '', (string) $run['stdout']);
            if ((int) $run['exitCode'] === 0 && $run['timedOut'] !== true && trim($text) !== '') {
                return $this->pageExtracted($callId, $text, $offset, $limit, $path, (int) ($run['stdoutDropped'] ?? 0) > 0 || (int) ($run['truncatedBytes'] ?? 0) > 0);
            }

            $why = $run['timedOut'] === true
                ? 'the text extractor on this host timed out on it'
                : 'the text extractor on this host answered nothing usable for it';
        } else {
            $why = 'no text extractor is available on this host';
        }

        $size = $stat !== false ? (int) $stat['size'] : PHP_INT_MAX;
        if ($size > FileMentions::DOCUMENT_MAX_BYTES || $size > AnthropicProvider::TOOL_RESULT_DOCUMENT_MAX_BYTES) {
            return new ToolResult(
                toolCallId: $callId,
                content: "Binary PDF document, $shown — not shown as text (a PDF has no lines to number), and $why. "
                    . 'The file is also over the ' . number_format(AnthropicProvider::TOOL_RESULT_DOCUMENT_MAX_BYTES)
                    . '-byte result budget, so its bytes were not carried either.',
                isError: false,
            );
        }

        $bytes = $head . (string) stream_get_contents($handle);

        return new ToolResult(
            toolCallId: $callId,
            content: self::documentCaption($path, $size, $why),
            isError: false,
            documentBytes: $bytes,
            documentName: basename($path),
        );
    }

    /**
     * The model-facing caption of a carried PDF, shaped like {@see
     * imageCaption()}: what it is, how big, where it is, and the honest
     * visibility boundary — whether the MODEL also sees the document is
     * decided per wire, so the caption states the condition rather than
     * either polarity as fact. $why names the door that closed (no
     * extractor, or one that answered nothing) — an instruction to ignore a
     * document the wire did deliver would lie to a model looking straight at
     * it, and unlike the earlier notice it promises no road the model
     * cannot walk: an @-mention is something the USER types, not the tool.
     */
    private static function documentCaption(string $path, int $size, string $why): string
    {
        return 'Binary PDF document, ' . number_format($size) . " bytes at $path — $why, so the bytes ride "
            . 'this result; on a wire that accepts document blocks within its model budget the document '
            . 'enters your context, otherwise this caption travels alone. If you can read the document, '
            . 'answer from it; if you cannot, reason from its path and name, or ask the user.';
    }

    /**
     * Page extracted text with the call's own offset/limit, in the same
     * `N: ` shape, byte budget, and continuation footer {@see readPage()}
     * gives a file. Simpler than readPage by design: the text already sits
     * in memory under the 256KiB capture cap, so no two-pass streaming is
     * needed — the line count is exact and the offset refusal can name it
     * (an error result, as readPage's throw becomes through the caller's
     * error handler). $cappedExtractor appends the honesty note when the
     * extractor's own output was cut: paging reaches every captured line
     * and no further.
     */
    private function pageExtracted(string $callId, string $text, ?int $offset, ?int $limit, string $path, bool $cappedExtractor): ToolResult
    {
        $lines = explode("\n", $text);
        if (($lines[count($lines) - 1] ?? '') === '' && $lines !== []) {
            array_pop($lines);
        }
        $total = count($lines);
        $start = $offset ?? 1;
        if ($start > $total) {
            return new ToolResult(
                toolCallId: $callId,
                content: "Error: offset {$start} is past the end of {$path}, which has {$total} " . ($total === 1 ? 'line' : 'lines'),
                isError: true,
            );
        }

        $want = $limit ?? $this->pageLines;
        $budget = $this->pageBytes();
        $page = '';
        $last = $start - 1;
        for ($i = $start; $i <= $total && $i < $start + $want; $i++) {
            $row = $i . ': ' . $lines[$i - 1] . "\n";
            if ($page !== '' && strlen($page) + strlen($row) > $budget) {
                break;
            }
            $page .= $row;
            $last = $i;
        }

        if ($last < $total) {
            $span = $last === $start ? "line {$start}" : "lines {$start}-{$last}";
            $page .= "\n\n[{$span} of {$total} — call Read with offset=" . ($last + 1) . ' to continue]';
        }
        if ($cappedExtractor) {
            $page .= "\n\n[pdftotext output reached the " . number_format(FileMentions::TEXT_MAX_BYTES)
                . '-byte extraction cap — every line of the captured text is pageable above, and no line '
                . 'past it was captured]';
        }

        return new ToolResult(toolCallId: $callId, content: $page, isError: false);
    }

    /**
     * One page of $path: lines $offset onward, each as `N: text`, stopping at
     * $limit lines or {@see pageBytes()} bytes (prefixes and newlines counted),
     * whichever comes first, with a continuation footer when lines remain.
     *
     * Two passes over the file, each a block at a time: the first counts the
     * lines, so the footer can say "of N" and an `offset` past the end can be
     * refused with the real count; the second skips to $offset and builds the
     * page. Neither holds more than one block plus one page in memory, however
     * large the file or long its lines.
     *
     * A line that cannot fit even on an otherwise empty page is the one case
     * that cannot be paged by line: it comes back cut at the page size and
     * marked with how much of it was shown, and the footer moves on to the next
     * line, so repeated calls always make progress.
     *
     * Every fread() asks for min({@see SCAN_CHUNK}, $maxBytes) bytes, so a
     * non-positive $maxBytes still throws on the first one, as it always has.
     *
     * $observed receives, when a ledger is wired, the file's stat signature
     * at open and the hash of every byte pass 1 read — the whole file, so the
     * ledger's hash costs no second read (roadmap 3.I-2). Past the scan
     * budget (ISS-060) the hash is null instead: "not hashed, rests on the
     * signature" is already the ledger's vocabulary for a prefix, and a
     * prefix hash would false-stale every later Edit against bytes the count
     * never saw.
     *
     * @param ?array{mtime: int, size: int, ino: int, hash: ?string} $observed
     */
    private function readPage(string $path, int $offset, int $limit, ?array &$observed = null): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Error reading file {$path}");
        }

        try {
            $stat = $this->readLedger !== null ? fstat($handle) : false;
            $hash = $stat !== false ? ReadLedger::hashContext() : null;

            $chunkLength = min(self::SCAN_CHUNK, $this->maxBytes);
            $read = static function () use ($handle, $chunkLength, $path): string {
                $chunk = fread($handle, $chunkLength);
                if ($chunk === false) {
                    throw new \RuntimeException("Error reading file {$path}");
                }

                return $chunk;
            };

            // Pass 1: how many lines. A final line without a newline counts.
            // ISS-060: counting stops at the scan budget; past it the count
            // is a lower bound ($capped) and the three places that treat it
            // as exact — the no-newline +1, the offset refusal, the footer —
            // say so instead of pretending the whole file was seen.
            $total = 0;
            $lastByte = '';
            $scanned = 0;
            $capped = false;
            while (($chunk = $read()) !== '') {
                $total += substr_count($chunk, "\n");
                $lastByte = $chunk[-1];
                if ($hash !== null) {
                    hash_update($hash, $chunk);
                }
                $scanned += strlen($chunk);
                if ($scanned >= self::LINE_SCAN_BUDGET) {
                    // One read PAST the budget tells "the cap landed the
                    // file's end" from "the file keeps going" — the honest
                    // answer costs one block, and a `≥` on a file that is
                    // actually exactly N lines would be a lie of its own.
                    $more = $read();
                    if ($more !== '') {
                        $capped = true;
                        $total += substr_count($more, "\n");
                        $lastByte = $more[-1];
                    }
                    break;
                }
            }
            if ($stat !== false && $hash !== null) {
                $observed = ['mtime' => (int) $stat['mtime'], 'size' => (int) $stat['size'], 'ino' => (int) $stat['ino'], 'hash' => $capped ? null : hash_final($hash)];
            }
            if (!$capped && $lastByte !== '' && $lastByte !== "\n") {
                $total++;
            }

            if ($total === 0) {
                // An empty file is a complete, empty read, not an offset error.
                if ($offset === 1) {
                    return '';
                }
            }
            if (!$capped && $offset > $total) {
                throw new \RuntimeException(
                    "Error: offset {$offset} is past the end of {$path}, which has {$total} "
                    . ($total === 1 ? 'line' : 'lines'),
                );
            }

            // Pass 2: skip to $offset, then build the page.
            rewind($handle);
            $buffer = '';
            $skip = $offset - 1;
            while ($skip > 0) {
                $chunk = $read();
                if ($chunk === '') {
                    break;
                }
                $newlines = substr_count($chunk, "\n");
                if ($newlines < $skip) {
                    $skip -= $newlines;
                    continue;
                }
                $at = -1;
                for ($i = 0; $i < $skip; $i++) {
                    $at = (int) strpos($chunk, "\n", $at + 1);
                }
                $buffer = substr($chunk, $at + 1);
                $skip = 0;
            }

            $pageBytes = $this->pageBytes();
            $lines = [];
            $used = 0;
            $lineNumber = $offset;
            $cutNote = null;
            $line = '';
            $lineLength = 0;
            $eof = false;

            while (count($lines) < $limit) {
                $newline = strpos($buffer, "\n");
                if ($newline === false) {
                    // Keep at most one page of the current line; count the rest.
                    $lineLength += strlen($buffer);
                    if (strlen($line) <= $pageBytes) {
                        $line .= substr($buffer, 0, $pageBytes + 1 - strlen($line));
                    }
                    $buffer = $read();
                    if ($buffer !== '') {
                        continue;
                    }
                    $eof = true;
                    if ($lineLength === 0) {
                        break;
                    }
                } else {
                    $piece = substr($buffer, 0, $newline);
                    $lineLength += strlen($piece);
                    if (strlen($line) <= $pageBytes) {
                        $line .= substr($piece, 0, $pageBytes + 1 - strlen($line));
                    }
                    $buffer = substr($buffer, $newline + 1);
                }

                $prefix = $lineNumber . ': ';
                $cost = strlen($prefix) + $lineLength + ($lines === [] ? 0 : 1);
                if ($used + $cost <= $pageBytes) {
                    $lines[] = $prefix . $line;
                    $used += $cost;
                } elseif ($lines === []) {
                    $marker = ' … [line ' . $lineNumber . ' truncated: %s of ' . number_format($lineLength)
                        . ' bytes shown]';
                    $room = max(0, $pageBytes - strlen($prefix) - strlen(sprintf($marker, number_format($pageBytes))));
                    $head = mb_strcut($line, 0, $room, 'UTF-8');
                    $lines[] = $prefix . $head . sprintf($marker, number_format(strlen($head)));
                    $cutNote = $lineNumber;
                } else {
                    break;
                }
                $lineNumber++;
                $line = '';
                $lineLength = 0;
                if ($eof || $cutNote !== null) {
                    break;
                }
            }

            $last = $lineNumber - 1;
            $page = implode("\n", $lines);
            if ($capped || $last < $total) {
                $span = $last === $offset ? "line {$offset}" : "lines {$offset}-{$last}";
                $page .= "\n\n[{$span} of " . ($capped ? '≥' : '') . "{$total} — call Read with offset=" . ($last + 1) . ' to continue]';
            }

            return $page;
        } finally {
            fclose($handle);
        }
    }
}
