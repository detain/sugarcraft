<?php

declare(strict_types=1);
// codacy ignore tainted-filename

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Support\EnumSpelling;
use SugarCraft\Code\Support\Frontmatter;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Markdown\Frontmatter as MarkdownFrontmatter;

/**
 * Discovers agent definitions written for OTHER coding CLIs -- Claude Code's
 * `.claude/agents/*.md` and opencode's `.opencode/agents/*.md` -- and maps them
 * onto candy-code's own {@see AgentPreset}, tagged with the originating
 * {@see SkillSource} so the palette can badge imported presets.
 *
 * Claude Code's subagent frontmatter and AgentPreset's field set are already
 * the same vocabulary (name/description/tools/disallowedTools/model/
 * permissionMode/maxTurns/skills/mcpServers/memory/background/effort/
 * isolation/color/initialPrompt), so that direction is a near-identity map.
 *
 * opencode's dialect is NOT: it spells tools as a `name: bool` map and carries
 * a `permission:` block whose bash entry may hold per-command glob rules
 * ("git push": deny). AgentPreset has no per-command granularity, so those
 * rules are collapsed to a single allow/ask/deny decision per tool and the
 * loss is reported through {@see warnings()} and error_log rather than being
 * discarded silently.
 *
 * WIRED INTO THE RUNTIME as of Phase 1 item 3:
 * {@see \SugarCraft\Code\Cli\Bootstrap::foreignAgentPresets()} constructs this
 * class and {@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()} inserts the
 * result BENEATH the six built-in definitions and the native presets, so an
 * import can add a name but never re-point one — the same direction
 * {@see \SugarCraft\Code\Skills\SkillManager::loadAll()} merges foreign skills
 * in. Before that, nothing in `src/` or `bin/` constructed this class at all: an
 * agent authored for either tool was read by the tests below and by nothing else.
 *
 * {@see AgentPreset::$source} NOW HAS A CARRIER, which closes the remaining half
 * of Phase 1 item 3 on the value-object side: {@see \SugarCraft\Code\Agents\Agent}
 * has a `$source` field and {@see \SugarCraft\Code\Agents\Agent::fromPreset()}
 * copies it, so the tag survives the trip onto the roster. NO READER STILL: the
 * palette does not badge an imported row, and that is a call site rather than a
 * field.
 *
 * WHAT REACHES THE ROSTER IS STILL NARROWER THAN WHAT THIS CLASS PARSES, but
 * for a different reason than it used to be — read this before relying on
 * either sentence it replaced. `Agent::fromPreset()` used to read six of the
 * preset's fields and drop the rest, so the `permissionMode:` this class
 * maps could not travel that path at all. It reads every field except one
 * now — `mode`, the presenting filter, stops at the preset because
 * a running Agent has no use for the question it answers — and a bridge that
 * silently keeps six makes the dropped ones look broken rather than unwired.
 *
 * FOR ONE ROUND THE REPLACEMENT BOUND WAS WEAKER, and it was not enough: the
 * value landed on the `Agent` and what made it "harmless" was only that
 * nothing outside `Agent` read it back. Measured end-to-end through
 * {@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()}, a `.claude/agents`
 * preset produced a rostered `Agent` carrying `BypassPermissions` — an
 * unread-field guarantee, one line from becoming a permission decision made by
 * a file that arrived with a clone.
 *
 * THE BOUND IS UNREPRESENTABLE AGAIN, and narrowly: `Agent::fromPreset()`
 * gates that ONE field on {@see AgentPreset::$source}, which this class already
 * sets. A `SkillSource::Native` preset keeps the mode its author wrote; every
 * preset this class produces is forced to
 * {@see \SugarCraft\Code\Permissions\PermissionMode::Default}. The
 * `bypass-permissions` in the measurement below is still parsed, still visible
 * on the `AgentPreset`, and cannot reach a rostered `Agent`. Asserted on the
 * VALUE through the real roster by
 * {@see \SugarCraft\Code\Tests\Integration\ForeignAgentPresetWiringTest::testAnImportedPresetsPermissionModeIsForcedToDefaultOnTheRoster()},
 * with the native half asserted beside it so a gate that broke `.candy-code/agents`
 * could not pass.
 *
 * The census
 * {@see \SugarCraft\Code\Tests\Integration\ForeignAgentPresetWiringTest::testNoSourceFileOutsideAgentReadsAnAgentsPermissionMode()}
 * survives as DEFENCE IN DEPTH — it scrapes `src/` for a second file
 * containing `->permissionMode` and catches a reader arriving, which is the
 * moment to decide whether the native tier's mode should drive that path
 * either. (That scrape strips comments before matching, and THIS doc-block is
 * why: the sentence you are reading quotes the needle while the code below
 * never does, so a raw-byte scrape reported this file as a second reader. The
 * census pins that, so deleting this parenthesis reds it.) The other FIFTEEN fields are still carried ungated and unread; that
 * is a weaker bound and it is deliberate, because none of the fifteen is a
 * privilege decision.
 *
 * Either way the narrowing was only ever a bound: the load-bearing protection on
 * this path is the containment gating below, since these two directories are read
 * with no `trustedProject*` opt-in at all.
 *
 * DORMANT IS NOT UNGATED, and for one round it was. This class reads TWO
 * repository-chosen directories — `{projectRoot}/.claude/agents` and
 * `{projectRoot}/.opencode/agents` — and the body of every `*.md` in them
 * becomes a sub-agent's `initialPrompt`, under whatever `permissionMode:` the
 * file declares. Until the gates below existed it did that with no containment
 * of any kind, while the NATIVE tier refused the byte-identical shape. MEASURED
 * on this host with `{projectRoot}/.claude/agents -> <a directory outside the
 * checkout>`, one committed line:
 *
 *     FOREIGN discoverClaude:   presets=["leak"] permissionMode=bypass-permissions
 *                               initialPrompt='SIXTH-ESCAPE-BODY sk-live-CAFEBABE'
 *     NATIVE  agentPresets():   presets=[]       refusals={…"outside the checkout"…}
 *
 * Gated NOW rather than at wiring time, for the reason
 * {@see \SugarCraft\Code\Commands\CommandLoader::loadFromDirectory()} states
 * for its own anchor: a containment rule added when the consumer lands is one
 * written after the consumer already trusts the loader. The refusals are pulled
 * through {@see refusedDirectories()}, the same pull-based seam
 * {@see AgentPresetRegistry::refusedDirectories()} exposes, so the wiring step
 * had a collector to drain instead of a reason to add one — and it drained it, in
 * {@see \SugarCraft\Code\Cli\Bootstrap::foreignAgentPresets()}. Gating a round
 * before the consumer landed is what made that a one-line addition.
 */
final class ForeignAgentPresetRegistry
{
    /**
     * opencode names its built-in tools in lowercase; candy-code's own tools
     * report StudlyCase names ({@see \SugarCraft\Code\Tools\BuiltIn\Bash::name()}).
     * Names absent from this map pass through untouched -- a foreign tool
     * candy-code does not implement is harmless in an allow/deny list.
     *
     * The map is by CAPABILITY, not by name: opencode splits file mutation
     * across `edit`/`write`/`patch` and listing across `glob`/`list`, while
     * candy-code performs an edit or a write through Edit, a patch through
     * ApplyPatch (roadmap 3.I-3) and both listings through Glob. Passing `write`
     * through untouched would make `write: false` an inert deny against a
     * capability the imported agent demonstrably still has, so the aliases
     * fold onto the tool that actually performs the work; recordDecision()'s
     * strictest-wins merge then resolves an `edit: true` / `write: false`
     * disagreement in favour of the deny.
     */
    private const OPENCODE_TOOL_NAMES = [
        'bash' => 'Bash',
        'edit' => 'Edit',
        'write' => 'Edit',
        'patch' => 'ApplyPatch',
        'read' => 'Read',
        'glob' => 'Glob',
        'list' => 'Glob',
        'grep' => 'Grep',
        'webfetch' => 'WebFetch',
    ];

    /** Strictest-wins ordering used when one tool picks up several decisions. */
    private const DECISION_RANK = ['allow' => 0, 'ask' => 1, 'deny' => 2];

    /**
     * YAML boolean spellings accepted for foreign scalar flags (ISS-086).
     * A nine-word superset of {@see \SugarCraft\Code\Skills\SkillFrontmatter}'s
     * six-word private twin: foreign agent files in the wild also spell the
     * booleans `1`/`0`, and an empty value counts as false there. A quoted
     * `background: "false"` is the word, not the truth — `(bool)` would have
     * made it true.
     */
    private const TRUE_WORDS = ['true', 'yes', 'on', '1'];

    /** @see TRUE_WORDS */
    private const FALSE_WORDS = ['false', 'no', 'off', '0', ''];

    /** @var list<string> Lossy-mapping notices from the most recent discover* call. */
    private array $warnings = [];

    /**
     * Foreign agent files the most recent discover* call skipped as
     * unparsable, path => why — see {@see skippedFiles()}.
     *
     * @var array<string, string>
     */
    private array $skippedFiles = [];

    /**
     * Directories the most recent discover* call declined to read, path as
     * spelled => why — see {@see refusedDirectories()}.
     *
     * @var array<string, string>
     */
    private array $refusedDirectories = [];

    /**
     * Discover every foreign agent preset reachable from $projectRoot.
     *
     * Claude Code presets win a filename collision with an opencode preset.
     *
     * THAT IS NOT THE PRECEDENCE FOREIGN SKILLS USE, and this doc-block claimed it
     * was — "the same tool precedence {@see \SugarCraft\Code\Skills\SkillLoader::loadAll()}
     * applies to foreign skills", citing a method that ranks the NATIVE tiers and
     * says nothing about tools. The cross-tool rule for skills lives in
     * {@see \SugarCraft\Code\Skills\SkillManager::loadAll()}, which registers
     * Claude and then opencode into a last-write-wins registry — so OPENCODE wins
     * there and CLAUDE wins here. Neither pair has a principled winner (that
     * method says so of its own), so what each guarantees is determinism rather
     * than a rule; the divergence is written down instead of being asserted away,
     * because a sentence claiming two subsystems agree is worse than two
     * subsystems that visibly do not.
     *
     * THE PROJECT/USER AXIS ALSO DIVERGES FROM SKILLS, and this one is not merely
     * cosmetic. {@see scan()} is ordered user-then-project, so a CLONED
     * REPOSITORY's `.claude/agents/reviewer.md` outranks the user's own
     * `~/.claude/agents/reviewer.md`, while
     * {@see \SugarCraft\Code\Skills\ForeignSkillDiscovery::discoverClaude()}
     * deliberately does the opposite and states the argument: foreign content
     * arrives with any repository you clone, and letting it displace a name the
     * user relies on is the "cloned content silently redefines the user's setup"
     * shape. The same argument applies here with a stronger conclusion, since an
     * imported preset carries a sub-agent's whole prompt. It is recorded rather
     * than changed because reversing it is a behaviour change with its own
     * pinned tests, not part of wiring the discovery up.
     *
     * The union operator (left wins) rather than a spread or array_merge:
     * PHP casts a numeric-string key to int, and both of those renumber int
     * keys. A preset file named `12.md` present in both trees would come back
     * as two entries under 0 and 1 -- losing the collision AND the
     * filename-stem key this method promises.
     *
     * @param list<\SugarCraft\Code\Bundles\Bundle> $bundles plugin bundles
     *        whose `agents/` trees join below both plain conventions
     * @return array<string, AgentPreset> keyed by preset filename stem
     */
    public function discover(string $projectRoot, array $bundles = []): array
    {
        $this->reset();

        $claude = $this->scanClaude($projectRoot);

        // UNION, left-wins (see the class doc-block for why not a spread):
        // bundle presets arrive last, so they lose a name to EVERY plain
        // foreign preset of either convention and to nothing else — the
        // PLG-1 seat "below plain foreign directories," applied to the one
        // loader whose tiers are folded by union rather than walk order.
        return $claude + $this->scanOpencode($projectRoot) + $this->scanBundles($bundles);
    }

    /**
     * The `agents/` trees the given bundles contribute, badged
     * {@see SkillSource::Bundle} and anchored at each bundle's own directory.
     *
     * Pairs walk in DISCOVERY order — project tier first, then user — so a
     * user-tier bundle wins a name inside the bundle band, the rule the
     * bundle format draws on every surface ({@see scanClaude()}'s
     * project-outranks-user oddity is that convention's own, inherited from
     * upstream, and this band deliberately does not inherit it).
     *
     * @param list<\SugarCraft\Code\Bundles\Bundle> $bundles
     * @return array<string, AgentPreset>
     */
    private function scanBundles(array $bundles): array
    {
        $pairs = [];

        foreach ($bundles as $bundle) {
            foreach ($bundle->agentsPaths() as $dir) {
                $pairs[] = [$dir, $bundle->dir];
            }
        }

        return $this->scan($pairs, SkillSource::Bundle);
    }

    /**
     * Discover Claude Code agents from ~/.claude/agents and
     * {projectRoot}/.claude/agents, tagged SkillSource::Claude.
     *
     * @return array<string, AgentPreset> keyed by preset filename stem
     */
    public function discoverClaude(string $projectRoot): array
    {
        $this->reset();

        return $this->scanClaude($projectRoot);
    }

    /**
     * Discover opencode agents from ~/.config/opencode/agents and
     * {projectRoot}/.opencode/agents, tagged SkillSource::Opencode.
     *
     * @return array<string, AgentPreset> keyed by preset filename stem
     */
    public function discoverOpencode(string $projectRoot): array
    {
        $this->reset();

        return $this->scanOpencode($projectRoot);
    }

    /**
     * Human-readable notices about fine-grained foreign rules that could not
     * survive the mapping, collected during the most recent discover* call.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Which directories this registry refused to read, and why.
     *
     * The pull-based seam {@see AgentPresetRegistry::refusedDirectories()},
     * {@see \SugarCraft\Code\Skills\SkillManager::refusedDirectories()} and
     * {@see \SugarCraft\Code\Workflows\WorkflowRegistry::projectTierRefusal()}
     * each expose for their own tier, provided here for the same reason: a
     * dropped directory is otherwise indistinguishable from an empty one, and
     * "your repository's `.claude/agents` was rejected" is not something a
     * shorter roster can say.
     *
     * DRAINED BY {@see \SugarCraft\Code\Cli\Bootstrap::foreignAgentPresets()}
     * into that class's one launch-wide collector, where
     * {@see \SugarCraft\Code\Cli\Bootstrap::reportProjectTierRefusals()} puts it
     * on stderr at construction time, before the TUI owns the screen. For the
     * round between the gates landing and the wiring landing nothing drained it,
     * which is exactly why it existed before its consumer rather than after.
     *
     * Recomputed by every discover* call rather than accumulated, so a refusal
     * never outlives the condition that caused it.
     *
     * @return array<string, string> directory as spelled => why it was refused
     */
    public function refusedDirectories(): array
    {
        return $this->refusedDirectories;
    }

    /**
     * Which foreign agent files this walk parsed badly enough to skip, and
     * why (ISS-088).
     *
     * The per-file catch keeps one broken file from costing the directory —
     * the correct trade — but a dropped agent was otherwise indistinguishable
     * from one that was never written. The native sibling's
     * {@see AgentPresetRegistry::skippedFiles()} rows are drained into a
     * launch notice by {@see \SugarCraft\Code\Cli\Bootstrap::agentPresets()};
     * these warnings and skips are drained by
     * {@see \SugarCraft\Code\Cli\Bootstrap::foreignAgentPresets()} into its
     * own row pair, so a lost import says so at the launch that lost it.
     *
     * Recomputed by every discover* call rather than accumulated.
     *
     * @return array<string, string> file path => parse failure
     */
    public function skippedFiles(): array
    {
        return $this->skippedFiles;
    }

    /** One launch's notices, not one object's — see {@see refusedDirectories()}. */
    private function reset(): void
    {
        $this->warnings = [];
        $this->refusedDirectories = [];
        $this->skippedFiles = [];
    }

    /**
     * @return array<string, AgentPreset>
     */
    private function scanClaude(string $projectRoot): array
    {
        return $this->scan(
            [
                [self::userDir('/.claude/agents'), HomeDirectory::owned()],
                [rtrim($projectRoot, '/') . '/.claude/agents', $projectRoot],
            ],
            SkillSource::Claude,
        );
    }

    /**
     * @return array<string, AgentPreset>
     */
    private function scanOpencode(string $projectRoot): array
    {
        return $this->scan(
            [
                [self::userDir('/.config/opencode/agents'), HomeDirectory::owned()],
                [rtrim($projectRoot, '/') . '/.opencode/agents', $projectRoot],
            ],
            SkillSource::Opencode,
        );
    }

    /**
     * The user-tier directory $suffix names, or null when this process cannot
     * establish that the home it resolved is this user's.
     *
     * {@see HomeDirectory::owned()} rather than {@see HomeDirectory::path()},
     * and the difference is the whole point: `path()`'s documented stand-in is
     * `sys_get_temp_dir()`, mode 1777 on every stock Linux, and the bodies read
     * out of these directories become sub-agent prompts. MEASURED on this host
     * with `php -d disable_functions=posix_geteuid,posix_getpwuid` and `HOME`
     * unset — the exact condition the stand-in exists for — `path()` returned
     * `/tmp` (drwxrwxrwt). A user tier that cannot be attributed to the user is
     * therefore skipped rather than read out of a directory anyone can write.
     */
    private static function userDir(string $suffix): ?string
    {
        $home = HomeDirectory::owned();

        return $home === null ? null : $home . $suffix;
    }

    /**
     * Load every `*.md` in each directory. $dirs MUST be ordered
     * lowest-priority-first: the merge is last-write-wins, so the project
     * checkout overrides the user's home directory on a shared filename.
     *
     * Presets are keyed by filename stem, not by their `name:` field, because
     * {@see AgentPresetRegistry::load()} resolves native presets by filename
     * too -- foreign and native presets have to share one key space to be
     * mergeable.
     *
     * TWO BOUNDARIES, the pair {@see \SugarCraft\Code\Skills\SkillLoader::skillFilesIn()}
     * and {@see \SugarCraft\Code\Commands\CommandLoader::loadFromDirectory()}
     * each need. The DIRECTORY a repository chose must resolve strictly inside
     * the checkout that named it ({@see \SugarCraft\Core\Util\PathJail::below()}), and each
     * `*.md` ENTRY must still resolve inside the directory it was listed from
     * ({@see \SugarCraft\Core\Util\PathJail::within()}). Without the first the second is
     * relocatable rather than binding: `realpath()` on both sides means a
     * boundary directory that is itself a symlink travels with the link.
     *
     * THE USER TIER IS ANCHORED TO `$HOME`, and this paragraph used to say the
     * opposite: "a null anchor is an UNANCHORED read, which is the right answer
     * for the user's own `~/.claude/agents` — nobody but the user chose where it
     * points". That premise is not established by anything this class checks.
     * MEASURED on the native sibling, `$HOME` mode 0700 and owned, its only
     * content `.candy-code/agents -> <outside>` delivered by `tar xzf`: the
     * roster came back with `permissionMode: bypass-permissions` and an outside
     * file's body as the sub-agent prompt, and NO `.git` was involved — the
     * symlink arrived in a tarball. See
     * {@see \SugarCraft\Code\Cli\Bootstrap::agentPresetTiers()} for the full
     * four-row measurement and for what the anchor costs. `$HOME` is the anchor
     * rather than the checkout because it is the boundary that makes "the user's
     * own directory" TRUE: a link to `~/.claude/agents` is inside it, a link to
     * `/opt/shared` is not.
     *
     * A null DIRECTORY is a user tier that could not be attributed to this user
     * at all; see {@see userDir()}. A null ANCHOR is still an unanchored read
     * and no caller passes one today — the shape is kept because the project
     * tier's anchor is `$projectRoot`, which a caller may legitimately not have.
     *
     * A LIST OF PAIRS rather than a `directory => anchor` map, for the reason
     * {@see AgentPresetRegistry::__construct()} had to grow a normaliser and a
     * throw: a map keyed by path makes a one-byte spelling difference between
     * the key and the search path silently REMOVE the anchor rather than weaken
     * it. There is no key here to mismatch.
     *
     * @param  list<array{0: string|null, 1: string|null}> $dirs [directory, checkout anchor]
     * @return array<string, AgentPreset>
     */
    private function scan(array $dirs, SkillSource $source): array
    {
        // SkillSource has five cases and only two of them name a foreign agent
        // dialect this class can read. A two-way `=== Claude ? … : …` made
        // Native and AgentSkillsSpec fall into the opencode branch, which would
        // silently mis-read their frontmatter (tools-as-map, prompt-as-
        // initialPrompt). Rejected here, before the file loop, so a wrong
        // caller surfaces as an exception instead of being swallowed by the
        // per-file catch below, which exists to tolerate malformed FILES.
        // Bundle (PLG-1) is a CONTAINER format, not a third agent dialect:
        // its `agents/*.md` files are Claude Code agent files by definition —
        // the plugin format is Claude's — so it reads through the Claude
        // branch, and the badge still says where the row was installed FROM.
        match ($source) {
            SkillSource::Claude, SkillSource::Opencode, SkillSource::Bundle => null,
            SkillSource::Native, SkillSource::AgentSkillsSpec => throw new \InvalidArgumentException(
                "ForeignAgentPresetRegistry has no agent-frontmatter dialect for SkillSource::{$source->name}.",
            ),
        };

        $presets = [];

        foreach ($dirs as [$dir, $anchor]) {
            if ($dir === null || !is_dir($dir)) {
                continue;
            }

            if ($anchor !== null && !\SugarCraft\Core\Util\PathJail::below($dir, $anchor)) {
                // NAMES THE ANCHOR, not "the checkout": the user tier is
                // anchored to `$HOME` now, where the objection is that the link
                // leaves the user's own home rather than that a repository
                // chose it. See the native sibling's identical correction in
                // {@see AgentPresetRegistry::readableSearchPaths()}.
                $this->refusedDirectories[$dir] = sprintf(
                    'resolves to %s, %s the directory it is anchored to (%s) — a link out of that directory '
                    . "would put unrelated files' bodies in a sub-agent's prompt, under whatever "
                    . 'permissionMode they declare',
                    (string) realpath($dir),
                    realpath($anchor) === realpath($dir) ? 'which is exactly' : 'outside',
                    $anchor,
                );

                continue;
            }

            foreach (glob(rtrim($dir, '/') . '/*.md') ?: [] as $file) {
                // The directory is contained; an ENTRY inside it need not be.
                // `agents/link.md -> ~/.ssh/config` is one committed line, and
                // `glob()` does not resolve it.
                if (!\SugarCraft\Core\Util\PathJail::within($file, $dir)) {
                    $this->refusedDirectories[$file] = sprintf(
                        'resolves outside %s, the directory it was listed from, so it is not an agent that '
                        . 'directory declares',
                        $dir,
                    );

                    continue;
                }

                try {
                    [$data, $body] = $this->frontmatter($file);
                    $name = basename($file, '.md');
                    $presets[$name] = match ($source) {
                        SkillSource::Claude, SkillSource::Bundle => $this->claudePreset($data, $name, $body, $source),
                        SkillSource::Opencode => $this->opencodePreset($data, $name, $body),
                    };
                } catch (\Throwable $e) {
                    // One malformed foreign file must not abort the import of
                    // every other agent in the directory. ISS-088: the price of
                    // not aborting was invisibility — the file vanished from the
                    // roster silently. Record it beside the error_log so the
                    // launch can say so; see {@see skippedFiles()}.
                    $this->skippedFiles[$file] = $e->getMessage();
                    Log::sub(Log::FOREIGN_AGENT_PRESET_REGISTRY, "skipping {$file}: {$e->getMessage()}");
                }
            }
        }

        return $presets;
    }

    /**
     * Read and parse a preset file's YAML frontmatter block.
     *
     * The read/regex half still duplicates {@see AgentPresetRegistry::parsePresetFile()}
     * -- that method is private and fused to arrayToPreset(), so sharing it
     * would mean adding a public frontmatter utility to a registry class that
     * has no other static API. The PARSE half no longer does: the repo-wide
     * reader this comment used to ask for landed as
     * {@see \SugarCraft\Code\Support\Frontmatter}, and every frontmatter
     * site (here, AgentPresetRegistry, SkillLoader, Skill::parse(), CommandSpec,
     * ForeignMemoryImporter, MemoryStore) now goes through it.
     *
     * Returns the parsed frontmatter AND the markdown after it, because in both
     * foreign dialects the body is where the agent's prompt is written.
     *
     * @return array{0: array<string, mixed>, 1: string} [frontmatter, body]
     */
    private function frontmatter(string $file): array
    {
        $content = file_get_contents($file);
        if ($content === false) {
            throw new \RuntimeException("Could not read agent file: {$file}");
        }

        $split = MarkdownFrontmatter::split($content);
        if ($split === null) {
            throw new \RuntimeException("No YAML frontmatter found in: {$file}");
        }

        $data = Frontmatter::parse($split->meta);
        if (!is_array($data)) {
            throw new \RuntimeException("Invalid YAML frontmatter in: {$file}");
        }

        return [$data, trim($split->body)];
    }

    /**
     * Map Claude Code subagent frontmatter onto an AgentPreset. The key names
     * already line up field-for-field; `tools`/`disallowedTools`, `skills` and
     * `mcpServers` need normalising because Claude Code accepts them as a
     * comma-separated string as well as a list, `mcpServers` additionally
     * arrives as inline server definitions (ISS-086), and `background` needs
     * a strict bool parse for the same reason.
     *
     * Claude Code writes a subagent's system prompt as the markdown BODY, so
     * $body is the prompt whenever no `initialPrompt:` key declares one; a
     * declared key wins, being the more specific statement of intent.
     *
     * PLG-1: `$source` rides through, not hardcoded — a bundle's `agents/*.md`
     * are parsed by this SAME Claude-shape reader (a container format, not a
     * third dialect) but must carry the badge the roster ranks them by.
     *
     * @param array<string, mixed> $data
     */
    private function claudePreset(array $data, string $fallbackName, string $body, SkillSource $source): AgentPreset
    {
        $agentName = isset($data['name']) ? (string) $data['name'] : $fallbackName;

        return new AgentPreset(
            name: $agentName,
            description: isset($data['description']) ? (string) $data['description'] : '',
            tools: $this->toolList($data['tools'] ?? []),
            disallowedTools: $this->toolList($data['disallowedTools'] ?? $data['disallowed-tools'] ?? []),
            model: isset($data['model']) ? (string) $data['model'] : 'inherit',
            permissionMode: $this->enum(PermissionMode::class, $data['permissionMode'] ?? null) ?? PermissionMode::Default,
            maxTurns: $this->foreignBound($data['maxTurns'] ?? null, 'claude', $agentName, 'maxTurns'),
            timeout: $this->foreignBound($data['timeout'] ?? null, 'claude', $agentName, 'timeout'),
            skills: $this->importNameList($data['skills'] ?? null, 'claude', $agentName, 'skills'),
            mcpServers: $this->importNameList($data['mcpServers'] ?? null, 'claude', $agentName, 'mcpServers'),
            // Lenient like every other foreign field: an absent or unknown
            // tier reads as null — no per-agent store — never a refusal,
            // because a foreign file is not this project's to reject.
            memory: $this->enum(MemoryScope::class, $data['memory'] ?? null),
            background: $this->strictFlag($data['background'] ?? null, 'claude', $agentName, 'background'),
            effort: $this->enum(Effort::class, $data['effort'] ?? null),
            isolation: $this->enum(Isolation::class, $data['isolation'] ?? null),
            color: isset($data['color']) ? (string) $data['color'] : null,
            // Lenient like every other foreign field: an absent or
            // unknown mode reads as All — present everywhere — never a refusal.
            mode: $this->enum(AgentMode::class, $data['mode'] ?? null) ?? AgentMode::All,
            initialPrompt: self::resolveInitialPrompt($data['initialPrompt'] ?? null, $body),
            source: $source,
        );
    }

    /**
     * Map opencode agent frontmatter onto an AgentPreset. opencode's
     * `mode` key lands on {@see AgentPreset::$mode} directly — it is the
     * dialect this project's spelling was copied from — while its
     * `temperature`/`disable` keys have no AgentPreset counterpart and are
     * left behind; its `prompt` is candy-code's `initialPrompt`, and its
     * `tools:`/`permission:` blocks collapse into `tools`/`disallowedTools`.
     *
     * opencode also accepts the prompt as the markdown BODY, so $body is used
     * when no `prompt:` key declares one; a declared `prompt:` wins.
     *
     * @param array<string, mixed> $data
     */
    private function opencodePreset(array $data, string $fallbackName, string $body = ''): AgentPreset
    {
        [$allowed, $denied] = $this->opencodeToolLists($data, $fallbackName);

        return new AgentPreset(
            name: isset($data['name']) ? (string) $data['name'] : $fallbackName,
            description: isset($data['description']) ? (string) $data['description'] : '',
            tools: $allowed,
            disallowedTools: $denied,
            model: isset($data['model']) ? (string) $data['model'] : 'inherit',
            skills: $this->importNameList($data['skills'] ?? null, 'opencode', $fallbackName, 'skills'),
            // The dialect's own `mode:` — primary | subagent | all — read
            // leniently like every other foreign key.
            mode: $this->enum(AgentMode::class, $data['mode'] ?? null) ?? AgentMode::All,
            initialPrompt: self::resolveInitialPrompt($data['prompt'] ?? null, $body),
            source: SkillSource::Opencode,
        );
    }

    /**
     * The imported preset's prompt: the dialect's declared prompt key if there
     * is one, else the markdown body.
     *
     * Both foreign conventions put a subagent's system prompt in the body, so
     * without this an imported `reviewer.md` mapped onto an AgentPreset with a
     * null prompt and (once registered) an Agent carrying nothing but its
     * environment block. Null rather than '' when neither is present, to
     * preserve AgentPreset's own "no prompt" value.
     */
    private static function resolveInitialPrompt(mixed $declared, string $body): ?string
    {
        if (is_string($declared) && $declared !== '') {
            return $declared;
        }

        return $body === '' ? null : $body;
    }

    /**
     * Reduce opencode's `tools:` map and `permission:` block to one
     * allow/ask/deny decision per tool, then split into the allow list and the
     * deny list. `ask` lands in neither: it means "prompt at call time", which
     * is exactly what an unlisted tool already does.
     *
     * Strictest decision wins when the two blocks disagree (deny > ask >
     * allow) -- an import must never widen the permissions the foreign
     * definition granted, which is also why a `tools:` value that is not a
     * literal boolean grants nothing at all.
     *
     * @param  array<string, mixed> $data
     * @return array{list<string>, list<string>}
     */
    private function opencodeToolLists(array $data, string $agentName): array
    {
        /** @var array<string, string> $decisions */
        $decisions = [];

        foreach ((array) ($data['tools'] ?? []) as $tool => $enabled) {
            // A YAML list (`tools:\n  - read`) parses to [0 => 'read'], so the
            // NAME is the value and the int key is only its index. Reading the
            // key as the name imported the indices themselves ([0, 1]) as tool
            // names. A bare list of names is an allow list, the same reading
            // Claude Code's `tools:` list and AgentPreset::$tools already have.
            if (is_int($tool) && is_string($enabled)) {
                $listed = trim($enabled);
                if ($listed !== '') {
                    $this->recordDecision($decisions, $listed, 'allow');
                }
                continue;
            }

            // ONLY a literal true/false is a decision. `$enabled ? 'allow' :
            // 'deny'` turned every truthy non-bool -- a string, a number, a
            // nested map -- into an ALLOW, so one malformed or unexpected line
            // WIDENED the permissions the author wrote. Fail closed instead:
            // report it and record nothing, leaving the tool in neither list so
            // the runtime prompts, exactly as an unrecognised `permission:`
            // value is handled below.
            if (!is_bool($enabled)) {
                $this->warn(sprintf(
                    'opencode agent "%s": tools.%s was %s, not a boolean — ignored, so the tool falls back to prompting rather than being granted.',
                    $agentName,
                    (string) $tool,
                    get_debug_type($enabled),
                ));
                continue;
            }

            $this->recordDecision($decisions, (string) $tool, $enabled ? 'allow' : 'deny');
        }

        foreach ((array) ($data['permission'] ?? []) as $tool => $rule) {
            if (is_array($rule)) {
                $this->recordDecision($decisions, (string) $tool, $this->collapseRules((string) $tool, $rule, $agentName));
                continue;
            }

            // Validate here rather than leaving it to recordDecision()'s silent
            // drop: an unreadable rule inside a fine-grained map is reported, so
            // an unreadable scalar rule must be too. The tool still lands in
            // neither list (the runtime then prompts), but the author learns the
            // rule they wrote had no effect.
            $decision = strtolower((string) $rule);
            if (!isset(self::DECISION_RANK[$decision])) {
                $this->warn(sprintf(
                    'opencode agent "%s": permission.%s had an unrecognised value "%s" — ignored, so the tool falls back to prompting.',
                    $agentName,
                    (string) $tool,
                    $decision,
                ));
                continue;
            }

            $this->recordDecision($decisions, (string) $tool, $decision);
        }

        $allowed = [];
        $denied = [];
        foreach ($decisions as $tool => $decision) {
            if ($decision === 'allow') {
                $allowed[] = $tool;
            } elseif ($decision === 'deny') {
                $denied[] = $tool;
            }
        }

        return [$allowed, $denied];
    }

    /**
     * Collapse a fine-grained `permission.<tool>` glob map ("git push": deny)
     * into the single strictest decision it contains, and record what was lost
     * -- AgentPreset carries no per-command rules, and silently dropping a
     * deny rule would hand an imported agent more power than its author gave it.
     *
     * Seeding the collapse with "allow" would do exactly that whenever no rule
     * is legible to us: a typo (`"git push": block`), an empty map, or a rule
     * keyword opencode adds later all yield zero recognised decisions, and an
     * "allow" default would then promote the tool into the allow list off the
     * back of a rule the author wrote to restrict it. Nothing recognised
     * therefore collapses to "ask" -- the tool lands in neither list and the
     * runtime prompts, which is the safe reading of an unreadable rule.
     *
     * @param array<string, mixed> $rules
     */
    private function collapseRules(string $tool, array $rules, string $agentName): string
    {
        $decision = null;
        $dropped = [];
        $unrecognised = [];

        foreach ($rules as $pattern => $rule) {
            $rule = strtolower((string) $rule);
            $dropped[] = "{$pattern}: {$rule}";
            if (!isset(self::DECISION_RANK[$rule])) {
                $unrecognised[] = "{$pattern}: {$rule}";
                continue;
            }
            if ($decision === null || self::DECISION_RANK[$rule] > self::DECISION_RANK[$decision]) {
                $decision = $rule;
            }
        }

        $decision ??= 'ask';

        $warning = sprintf(
            'opencode agent "%s": permission.%s had %d fine-grained rule(s) (%s) with no AgentPreset equivalent — collapsed to "%s".',
            $agentName,
            $tool,
            count($dropped),
            implode(', ', $dropped),
            $decision,
        );

        if ($unrecognised !== []) {
            $warning .= sprintf(
                ' Unrecognised rule value(s) ignored: %s.',
                implode(', ', $unrecognised),
            );
        }
        $this->warn($warning);

        return $decision;
    }

    /**
     * Record a lossy-mapping notice for {@see warnings()} and mirror it to
     * error_log, so an import running before the palette wiring lands (see the
     * class docblock) still leaves a trace the user can find.
     */
    private function warn(string $warning): void
    {
        $this->warnings[] = $warning;
        Log::sub(Log::FOREIGN_AGENT_PRESET_REGISTRY, $warning);
    }

    /**
     * @param array<string, string> $decisions
     */
    private function recordDecision(array &$decisions, string $tool, string $decision): void
    {
        if (!isset(self::DECISION_RANK[$decision])) {
            return;
        }

        $tool = self::OPENCODE_TOOL_NAMES[strtolower($tool)] ?? $tool;
        $current = $decisions[$tool] ?? null;
        if ($current === null || self::DECISION_RANK[$decision] > self::DECISION_RANK[$current]) {
            $decisions[$tool] = $decision;
        }
    }

    /**
     * Normalise a `tools:` value that may be a YAML list or Claude Code's
     * comma-separated string form into a list of tool names, translating
     * Claude's argument-scoped prefix dialect on the way in.
     *
     * @return list<string>
     */
    private function toolList(mixed $value): array
    {
        $items = is_string($value) ? explode(',', $value) : (array) $value;
        $names = [];
        foreach ($items as $item) {
            $name = trim((string) $item);
            if ($name !== '') {
                $names[] = self::fromClaudePrefixDialect($name);
            }
        }

        return $names;
    }

    /**
     * Normalise a foreign `skills:`/`mcpServers:` value to a list of names
     * (ISS-086).
     *
     * Claude Code writes both keys as a comma-separated string as readily as
     * a YAML list, and writes `mcpServers:` inline DEFINITIONS (name =>
     * launch config) as readily as bare allow-list names. The `(array)` cast
     * this replaces handled none of that grammar: a comma string became ONE
     * name no skill can match — and AgentManager then fail-closes every Task
     * to that agent on the unknown skill, the loud failure this split turns
     * into the intended grant — while a definition map cast to a list of
     * ARRAYS, which AgentPreset cannot carry at all.
     *
     * {@see AgentPresetRegistry::nameList()} is the native twin of this
     * reader; it THROWS on junk and the whole file is skipped. Foreign
     * imports keep this class's standing rule instead — one bad line must not
     * cost the operator the agent — so every refusal here is a recorded
     * warning and a dropped element.
     *
     * @return list<string>
     */
    private function importNameList(mixed $value, string $dialect, string $agentName, string $key): array
    {
        if ($value === null) {
            return [];
        }

        $items = is_string($value) ? explode(',', $value) : $value;
        if (!is_array($items)) {
            $this->warn(sprintf(
                '%s agent "%s": %s was %s, not a list of names — ignored.',
                $dialect,
                $agentName,
                $key,
                get_debug_type($value),
            ));

            return [];
        }

        $names = [];
        foreach ($items as $name => $item) {
            if (is_string($item)) {
                $listed = trim($item);
                if ($listed !== '') {
                    $names[] = $listed;
                }

                continue;
            }

            if (is_array($item)) {
                // An inline server definition. AgentPreset carries allow-list
                // NAMES only; the launch config belongs to the server file,
                // not the agent. Keeping the name preserves what the author
                // allowed; the warning records what the import could not.
                $defined = is_string($name) && trim($name) !== ''
                    ? trim($name)
                    : (isset($item['name']) && is_string($item['name']) ? trim($item['name']) : '');
                if ($defined !== '') {
                    $names[] = $defined;
                    $this->warn(sprintf(
                        '%s agent "%s": %s.%s was an inline definition — imported as the name "%s"; AgentPreset carries the allow list only, not the server config.',
                        $dialect,
                        $agentName,
                        $key,
                        $defined,
                        $defined,
                    ));
                    continue;
                }

                $this->warn(sprintf(
                    '%s agent "%s": %s had a nested entry with no readable name — dropped.',
                    $dialect,
                    $agentName,
                    $key,
                ));
                continue;
            }

            // `mcpServers:\n  alpha: true` still names the server in its key.
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
                continue;
            }

            $this->warn(sprintf(
                '%s agent "%s": %s entry was %s, not a name — dropped.',
                $dialect,
                $agentName,
                $key,
                get_debug_type($item),
            ));
        }

        return $names;
    }

    /**
     * A foreign `maxTurns:`/`timeout:` read strictly but leniently placed: a
     * value that is not a positive whole number is recorded and read as no
     * bound, since a foreign file is not this project's to reject.
     */
    private function foreignBound(mixed $value, string $dialect, string $agentName, string $key): ?int
    {
        [$bound, $problem] = AgentLimits::presetBound($value);
        if ($problem !== null) {
            $this->warn(sprintf('%s agent "%s": %s %s — read as no bound.', $dialect, $agentName, $key, $problem));
        }

        return $bound;
    }

    /**
     * Parse a foreign boolean strictly (ISS-086). `(bool) "false"` is TRUE,
     * and quoted booleans are a routine authoring mistake; the word rosters
     * decide instead, case-insensitively. Anything unrecognised reads FALSE —
     * the conservative direction: the agent runs where it was asked rather
     * than being parked in the background on a typo — and is recorded.
     */
    private function strictFlag(mixed $value, string $dialect, string $agentName, string $key): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_bool($value)) {
            return $value;
        }

        $word = match (true) {
            is_string($value) => strtolower(trim($value)),
            is_int($value) => (string) $value,
            default => "\0",
        };

        if (in_array($word, self::TRUE_WORDS, true)) {
            return true;
        }

        if (in_array($word, self::FALSE_WORDS, true)) {
            return false;
        }

        $this->warn(sprintf(
            '%s agent "%s": %s was %s, not a boolean — read as false.',
            $dialect,
            $agentName,
            $key,
            get_debug_type($value),
        ));

        return false;
    }

    /**
     * Translate Claude Code's `Bash(git:*)` prefix dialect into this
     * project's `Bash(git *)` subject-glob dialect, at the import boundary.
     *
     * WHY THIS IS NOT COSMETIC — the measured failure: the two shapes
     * parse as each other's worst enemy. `Bash(git:*)` is WELL-FORMED to
     * {@see \SugarCraft\Code\Permissions\PermissionRule} — name half `Bash`,
     * argument half the glob `git:*` — so it passes every check this importer
     * and `AgentManager` run, lands on the roster by name, and then matches
     * NOTHING at call time: `fnmatch('git:*', 'git status')` is false because
     * no real git invocation contains a `git:` prefix. The imported rule
     * granted the tool by name while refusing every call by argument — a
     * silently neutered preset, exactly the class of "the declaration lies and
     * nothing reddens" defect this bundle exists to end.
     *
     * TRANSLATE, NOT WARN-ALONE. A warning would leave the operator holding a
     * preset that answers "permission denied" to every call it was written to
     * allow; the two dialects state the same intent one character apart, so
     * nothing has to be lost. The rewrite is surgically anchored: only the
     * `(prefix:*)` tail form — Claude's documented prefix-match rule — is
     * touched. Every other shape passes through byte-identically, including
     * `WebFetch(domain:github.com)` (a colon with no `*` tail — and since
     * audit F-P6 a form {@see \SugarCraft\Code\Permissions\PermissionRule}
     * matches natively, against the url's host) and already-native
     * `Bash(git *)`.
     * This is a boundary translation, not a general YAML or dialect parser —
     * adding a second syntax this class cannot enforce is how the next translation defect
     * gets written.
     */
    private static function fromClaudePrefixDialect(string $declaration): string
    {
        $translated = preg_replace('/\(([^()]*):\*\)$/', '($1 *)', $declaration, 1);

        return is_string($translated) ? $translated : $declaration;
    }

    /**
     * Resolve a frontmatter scalar to a backed enum case, case-insensitively.
     * Returns null for absent or unrecognised values so each caller can apply
     * its own default.
     *
     * The camelCase retry exists because Claude Code spells its permissionMode
     * values `acceptEdits`/`bypassPermissions` while candy-code's
     * {@see PermissionMode} is kebab-case. Lowercasing alone leaves `acceptedits`
     * unmatched, and this class's whole contract is that lossy mappings are
     * reported rather than dropped -- a silent fall-back to
     * PermissionMode::Default on the one Claude field spelled differently would
     * be an unreported loss in what is otherwise a near-identity map. The plain
     * lowercase lookup is tried first so a value that is already kebab (or has
     * no case boundary, like `xhigh`) never reaches the split.
     *
     * The retry itself now lives in {@see EnumSpelling}: the NATIVE reader
     * next door, {@see AgentPresetRegistry}, was resolving the same fields
     * with a hand-written `match` that knew only the kebab spelling and
     * silently defaulted the rest, so the logic argued for here had to stop
     * being private to this class. This method stays as the name the mapping
     * code reads by.
     *
     * @template T of \BackedEnum
     * @param  class-string<T> $enum
     * @return T|null
     */
    private function enum(string $enum, mixed $value): ?\BackedEnum
    {
        return EnumSpelling::resolve($enum, $value);
    }
}
