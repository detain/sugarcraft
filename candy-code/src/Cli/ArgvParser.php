<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\ParsedArgs as SpecArgs;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\UsageError;
use SugarCraft\Cli\UsageErrorKind;
use SugarCraft\Code\Lang;

/**
 * candy-code's command line, declared once as a sugar-cli {@see CommandSpec}
 * ({@see self::commandSpec()}) and parsed by it; this class maps the
 * sugar-cli result onto candy-code's own {@see ParsedArgs} and messages.
 *
 * Supports: -p/--prompt <value>, --help/-h, --version/-v, the real
 * subcommands {@see ParsedArgs::SUBCOMMANDS} names (`mcp list`, `session
 * list|show|rename|delete|pin|unpin|archive|unarchive`, `models`, `doctor`,
 * `completion bash|zsh|fish` — executed by {@see Subcommands}, dispatched by
 * `bin/candy-code` in the same pre-flight place `--help` is) together with
 * the flags each verb owns ({@see ParsedArgs::SUBCOMMAND_FLAGS}, recognised
 * only after that verb), the `run "<prompt>"`
 * positional subcommand form (an alias for -p "<prompt>", advertised by
 * {@see Help::screen()} and {@see NonInteractive::run()}'s own usage
 * message), --output-format/--output-format=<value> (advertised by
 * {@see Help::screen()}, consumed by {@see NonInteractive::format()}), the
 * POSIX `--` end-of-options separator, --config/--config=<path> (the config
 * FILE Bootstrap would otherwise discover, validated by {@see
 * ArgvParser::configError()}), and positional root-path extraction
 * (--root/--root=<value> take precedence over a bare positional).
 *
 * Unrecognised `-`-prefixed arguments are NOT applied, but they are recorded
 * in {@see ParsedArgs::$unknownFlags} rather than dropped: dropping them made
 * every typo fall all the way through `bin/candy-code` into the blocking
 * full-screen TUI instead of failing fast — the same bug class as the
 * already-fixed "`--help` opens the TUI" (Phase 0 item 3). The
 * binary turns a non-empty `$unknownFlags` into a usage error (exit 2) before
 * it can reach `Program`. `--version` was the original reproduction for that
 * item and is now a recognised flag of its own (Phase 4 item 3),
 * dispatched by the binary exactly the way `--help` is.
 *
 * The sugar-cli parse runs with every opt-in mode candy-code's rules need
 * ({@see self::parseOptions()}): every error is collected and merged with
 * candy-code's own by argv index, so the first one in argv order wins; a
 * dash-leading token is never a value; a verb is recognised after other
 * operands; `-pv` and `-px` are unknown tokens rather than groups or attached
 * values; `-f` and `--force` stay distinct keys; `gc -f=x` names the flag that
 * takes no value; an unknown option is recorded as the whole token typed; and
 * a lone `-` is unknown unless something takes it as a value. What sugar-cli
 * does not decide stays here as checks on its result: the `run` alias, the
 * prompt rules around `-p`, the format whitelists, the --session-id grammar
 * and the flag-combination refusals.
 */
final class ArgvParser
{
    /**
     * The long flag each verb's short spelling aliases in the spec. The
     * parser keys {@see ParsedArgs::$subcommandFlags} by the spelling typed,
     * so the pairing only gives sugar-cli a declared option to hang the
     * short name on.
     */
    private const SHORT_FLAG_ALIASES = [
        'gc' => ['-n' => '--dry-run', '-f' => '--force'],
        'serve' => ['-f' => '--follow'],
    ];

    /**
     * The value options whose argv value may be empty: the format pair is
     * judged by its whitelist below, and an empty --root or --config is
     * judged by rootError()/configError(). Every other required value
     * (`--model`, `--agent`, `--permission-mode`, `--max-cost`, `--max-turns`,
     * `--json-schema`, `--append-system-prompt`, `--session-id`) refuses an
     * empty one, `--model=` and `--model ""` alike: null means "the flag was
     * absent, fall back", so letting '' collapse into null would make an
     * explicitly typed flag do nothing and say nothing — an operator writing
     * `--max-cost="$CAP"` with `$CAP` unset believed a ceiling was bolted to
     * the run and got none. Only the parser can still tell `--model ""` from
     * `--model` never given, which is why the check lives here. What a value
     * must look like is judged later, by the same check that judges the
     * matching environment variable and config key (Bootstrap).
     */
    private const EMPTY_VALUE_ALLOWED = ['output-format', 'input-format', 'root', 'config'];

    /**
     * Stands in for a verb name the parse must read as a plain word (see
     * {@see parse()}); never option-shaped, never a verb.
     */
    private const MASK = "\0candy-code-word\0";

    private static ?CommandSpec $spec = null;

    /**
     * candy-code's command line as one sugar-cli spec: the global options
     * (persistent, so a verb accepts them too) and each verb of
     * {@see ParsedArgs::SUBCOMMANDS} with the flags
     * {@see ParsedArgs::SUBCOMMAND_FLAGS} gives it. Every command takes any
     * number of operands: what an operand means is candy-code's call.
     */
    public static function commandSpec(): CommandSpec
    {
        if (self::$spec !== null) {
            return self::$spec;
        }

        $spec = CommandSpec::new('candy-code')->withMaxArguments(null);
        $globals = [
            Option::flag('help')->withShort('h'),
            Option::flag('version')->withShort('v'),
            Option::value('prompt')->withShort('p')->withOptionalValue(),
            Option::value('output-format'),
            Option::value('input-format'),
            Option::value('root'),
            Option::value('config'),
            Option::value('model'),
            Option::value('agent'),
            Option::value('permission-mode'),
            Option::value('max-cost'),
            Option::value('max-turns'),
            Option::value('json-schema'),
            Option::value('append-system-prompt'),
            Option::value('session-id'),
            Option::flag('continue')->withShort('c'),
            Option::value('resume')->withOptionalValue(),
            Option::flag('incognito'),
            Option::flag('batch'),
            Option::flag('restricted')->withSwitchValues(),
            Option::flag('safe-mode')->withSwitchValues(),
            Option::value('worktree')->withOptionalValue(),
        ];
        foreach ($globals as $option) {
            if ($option->takesValue() && !$option->optionalValue() && !\in_array($option->name(), self::EMPTY_VALUE_ALLOWED, true)) {
                $option = $option->withNonEmpty();
            }
            $spec = $spec->withOption($option->withPersistent());
        }

        foreach (ParsedArgs::SUBCOMMANDS as $verb) {
            $flags = ParsedArgs::SUBCOMMAND_FLAGS[$verb] ?? [];
            $shorts = [];
            foreach (self::SHORT_FLAG_ALIASES[$verb] ?? [] as $short => $long) {
                $shorts[$long] = \substr($short, 1);
            }
            $command = CommandSpec::new($verb)->withMaxArguments(null);
            foreach ($flags as $flag => $takesValue) {
                if (!\str_starts_with($flag, '--')) {
                    if (!isset(self::SHORT_FLAG_ALIASES[$verb][$flag])) {
                        throw new \LogicException("ParsedArgs::SUBCOMMAND_FLAGS[{$verb}] lists {$flag}, which no long flag aliases");
                    }
                    continue;
                }
                $option = $takesValue ? Option::value(\substr($flag, 2))->withNonEmpty() : Option::flag(\substr($flag, 2));
                if (isset($shorts[$flag])) {
                    $option = $option->withShort($shorts[$flag]);
                }
                if (\in_array($flag, ParsedArgs::REPEATABLE_SUBCOMMAND_FLAGS[$verb] ?? [], true)) {
                    $option = $option->withRepeatable();
                }
                $command = $command->withOption($option);
            }
            $spec = $spec->withSubcommand($command);
        }

        return self::$spec = $spec;
    }

    /**
     * Parse $argv into a structured ParsedArgs value object.
     *
     * Flag precedence (same flag, different forms):
     *   -p <value>       -> prompt = <value>
     *   --prompt <value> -> prompt = <value>
     *   run <value>      -> prompt = <value> (at any operand position, i.e.
     *                       not as a flag's value and not after `--`)
     *   --help           -> help = true
     *   -h               -> help = true
     *   --version        -> version = true
     *   -v               -> version = true
     *   --output-format <value>       -> outputFormat = <value>
     *   --output-format=<value>       -> outputFormat = <value>
     *
     *   --config <value>              -> configPath = <value>
     *   --config=<value>              -> configPath = <value>
     *
     * `outputFormat` defaults to `NonInteractive::FORMAT_TEXT` ('text') when
     * the flag is absent, and an unrecognised value is a usage error carried
     * in `$usageError` — it used to fall through to text rendering in
     * {@see NonInteractive::format()}, indistinguishably from an explicit
     * `text`, so a `| jq` consumer of `--output-format jsonl` got an empty
     * pipe at exit 0. The match is case-sensitive; see the check itself.
     * A MISSING value (`--output-format` last) and a flag-shaped one are
     * usage errors too (ISS-084), in the same family as `--root`/`--config`;
     * `--output-format=<value>` remains the escape hatch.
     *
     * `configPath` is the config FILE `--config` named, whose EXISTENCE is not
     * validated here (see {@see self::configError()}), and null when the flag
     * is absent, which leaves discovery to
     * {@see \SugarCraft\Code\Cli\Bootstrap}. A `--config` with no value at
     * all, or one followed by another option, IS decided here — as a usage
     * error, because null would otherwise be indistinguishable from absence
     * and silently restore discovery.
     *
     * A bare `--` is the POSIX end-of-options separator: it is consumed, and
     * every argument after it is an operand, never a flag — so
     * `candy-code -- --version` opens the TUI rather than reporting an
     * unrecognised option. Note that operands still go through the same
     * path-shape heuristic below, so `--` guarantees "not a flag", not
     * "definitely the root". After a verb, they are the verb's operands:
     * `candy-code session delete -- -weird-id` names an id that begins with a
     * dash.
     *
     * Positional arguments (those not consumed by any flag) are collected.
     * If the FIRST positional looks like a path (starts with / or . or
     * contains a path separator), it is assigned to root. Every other
     * positional is carried in {@see ParsedArgs::$positionals}, NOT
     * discarded: {@see self::resolveOperands()} makes a first operand that is
     * an existing directory the root and turns the rest into the TUI's first
     * prompt (audit CLI-2). That half needs is_dir(), which is why it is not
     * done here.
     *
     * ONLY THE FIRST, since leftover words became a prompt (CLI-2(b)): a
     * path-shaped word further along is part of what the user is asking
     * (`candy-code explain src/Chat.php`), and claiming it as the root turned
     * that request into a "not a directory" usage error.
     *
     * `promptRequested` records whether the user asked for one-shot mode at
     * all (`-p` / `--prompt` / `--prompt=` / `run`), independently of whether
     * a prompt VALUE followed. `bin/candy-code` dispatches on that flag, not
     * on `prompt !== null`, so a bare `candy-code -p` reaches
     * {@see NonInteractive::run()}'s "no prompt given" error instead of
     * silently opening the TUI.
     *
     * A prompt VALUE that is itself flag-shaped is a usage error rather than a
     * prompt (follow-up #48): `candy-code -p --verbose` used to run a one-shot
     * turn whose prompt text was the literal string "--verbose", which is
     * never what the caller meant and is unreadable in a CI log. The offending
     * token is left unconsumed and {@see ParsedArgs::$usageError} carries the
     * message; `--prompt=--verbose` remains the escape hatch for a prompt that
     * genuinely starts with a dash, because the `=` form takes its value from
     * the same token and so cannot be ambiguous. getopt-style, options may sit
     * between -p and its text (`-p --output-format json "text"`): the next
     * bare word becomes the prompt, and only a line that never supplies one is
     * refused.
     *
     * More than one prompt VALUE in one command line keeps its long-standing
     * last-wins precedence, and since 1021 INFO-4 the parser says so: one
     * stderr line per parse, from {@see self::noticePromptOverride()} (`run`
     * cannot reach a second assignment, it is a prompt request only while no
     * other prompt was requested).
     *
     * A verb is recognised at any operand position, so a flag before it does
     * not discard it (`candy-code --output-format json doctor`), but only
     * while no prompt was requested yet: `candy-code run models` and
     * `candy-code -p x doctor` are prompts and operands, and a SECOND verb
     * after the first is data (`candy-code completion doctor` asks for a
     * shell named "doctor").
     *
     * @param array<int, string> $argv Command-line arguments, as received by
     *   a PHP CLI entry point ($argv[0] = script name is expected and
     *   skipped — parsing starts at $argv[1]).
     * @return ParsedArgs
     */
    public static function parse(array $argv): ParsedArgs
    {
        $tokens = \array_values(\array_slice($argv, 1));

        // sugar-cli selects the first word naming a verb; candy-code takes it
        // as a verb only while no prompt was requested before it. When the
        // first prompt request precedes the verb sugar-cli chose, every
        // verb-named word after that request is a plain word, so the parse
        // runs again with those words masked: options after them then belong
        // to the root, the way they always did.
        $masked = [];
        [$parsed, $errors] = self::specParse($tokens);
        $verbAt = $parsed->verbPosition();
        $requestAt = self::firstPromptRequest($tokens, $parsed);
        if ($verbAt !== null && $requestAt !== null && $requestAt < $verbAt) {
            $words = $tokens;
            foreach ($words as $index => $token) {
                if ($index > $requestAt && \in_array($token, ParsedArgs::SUBCOMMANDS, true)) {
                    $words[$index] = self::MASK . $index;
                    $masked[$words[$index]] = $token;
                }
            }
            [$parsed, $errors] = self::specParse($words);
            $verbAt = $parsed->verbPosition();
        }

        $subcommand = $verbAt === null ? null : $parsed->command()[1];
        $globals = self::commandSpec()->options();

        $help = false;
        $version = false;
        $prompt = null;
        $root = null;
        $outputFormat = ParsedArgs::DEFAULT_OUTPUT_FORMAT;
        $inputFormat = ParsedArgs::DEFAULT_INPUT_FORMAT;
        $positional = [];
        $unknownFlags = [];
        $promptRequested = false;
        $duplicateNoticed = false;
        $usageError = null;
        $usageHint = null;
        $configPath = null;
        $model = null;
        $permissionMode = null;
        $maxCost = null;
        $maxTurns = null;
        $jsonSchema = null;
        $appendSystemPrompt = null;
        // [option, rejected token] while -p/--prompt waits for a bare word past an option.
        $pendingPrompt = null;
        $subcommandArgs = [];
        $continueSession = false;
        $resumeSession = null;
        $resumeRequested = false;
        $worktreeRequested = false;
        $worktreeName = null;
        $incognito = false;
        // The two launch-narrowing switches, read as one-shot
        // decisions by Bootstrap (the tool-set drop and the trust/bundle/
        // foreign choke points). They change NO stored state, so they carry
        // no refusal family beside --continue/--resume the way --incognito
        // does: reopening a stored session under --safe-mode is exactly what
        // the flag is FOR (run the old transcript through a locked-down
        // process). The `=` form lets a wrapper carry the switch through with
        // an explicit verdict — including an OFF that outvotes an alias
        // carrying the bare flag — and a value outside the two families is
        // recorded as an unknown flag rather than guessed.
        $restricted = false;
        $safeMode = false;
        // D1 (RS-DRIVER a): --session-id — the headless driver pre-allocates
        // the id the run carries. The RAW value is stored; the shape is judged
        // by the tail gate below (the same 16 lowercase hex characters
        // Bootstrap::openSession() mints) and the store collision is
        // pre-flowed by Bootstrap::sessionLaunchError(), because parse()
        // keeps its no-filesystem law.
        $sessionId = null;
        // C3 (RS-AGENT): --agent — the agent preset whose switch the launch
        // applies. Like --model the RAW name is stored; the one primary-agent
        // switch Chat::switchPrimaryAgent() judges the name at launch.
        $agent = null;
        // BM-1 (RS-DRIVER): bare --batch switch; the stream branch of
        // NonInteractive::run() executes each event as its own turn.
        $batch = false;

        // Indexes a candy-code rule consumed: `run`'s prompt, and the token
        // right after a bare -p that it takes (`--prompt=<text>`) or swallows
        // (`--version`).
        $consumed = [];

        foreach (self::events($tokens, $parsed, $errors, $masked) as $event) {
            $index = $event['index'];
            if (isset($consumed[$index])) {
                continue;
            }

            if ($event['type'] === 'error') {
                $error = $event['error'];
                $raw = $tokens[$index];
                $name = $error->optionName();
                switch ($error->kind()) {
                    case UsageErrorKind::UnknownOption:
                        $unknownFlags[] = $error->token() ?? $raw;
                        break;
                    case UsageErrorKind::InvalidValue:
                        // A switch word outside the two families: the whole
                        // token is unknown, so the bin's usage error names it.
                        $unknownFlags[] = $raw;
                        break;
                    case UsageErrorKind::UnexpectedValue:
                        if (isset($globals[$name])) {
                            $unknownFlags[] = $raw;
                            break;
                        }
                        if ($usageError === null) {
                            $flag = (string) $error->spelling();
                            $usageError = 'candy-code: ' . Lang::t('cli.argv.verb_flag.no_value', ['verb' => $error->command()[1], 'flag' => $flag]);
                            $usageHint = Lang::t('cli.argv.hint.flag_alone', ['flag' => $flag]);
                        }
                        break;
                    case UsageErrorKind::MissingValue:
                    case UsageErrorKind::EmptyValue:
                        if ($usageError === null) {
                            $next = $error->kind() === UsageErrorKind::EmptyValue ? '' : $error->params()['next'];
                            [$usageError, $usageHint] = isset($globals[$name])
                                ? self::valueError((string) $name, $next)
                                : self::verbValueError($error->command()[1], (string) $error->spelling(), $next);
                        }
                        break;
                    default:
                        throw new \LogicException('candy-code\'s command spec raised an unexpected ' . $error->kind()->name . ' error');
                }
                continue;
            }

            if ($event['type'] === 'argument') {
                $arg = $tokens[$index];
                if ($verbAt !== null && $index > $verbAt) {
                    $subcommandArgs[] = $arg;
                } elseif ($event['afterSeparator']) {
                    $positional[] = $arg;
                } elseif ($arg === 'run' && !$promptRequested) {
                    // `run "<prompt>"` — the positional-subcommand alias for
                    // -p "<prompt>" that Help::screen() and
                    // NonInteractive::run()'s own usage message both
                    // advertise, recognised wherever a bare operand can
                    // legitimately appear: pinning it to the first position
                    // meant ANY flag before it silently discarded the
                    // subcommand and booted the TUI. `-p run` is a prompt
                    // (its value), and `candy-code run run` is a prompt of
                    // "run" rather than a subcommand that re-arms itself.
                    $next = $tokens[$index + 1] ?? null;
                    $promptRequested = true;
                    if (self::looksLikeFlag($next)) {
                        if ($usageError === null) {
                            $usageError = self::flagAsPromptError('run', (string) $next);
                            $usageHint = self::promptDashHint();
                        }
                    } else {
                        $prompt = $next;
                        $consumed[$index + 1] = true;
                    }
                } elseif ($pendingPrompt !== null) {
                    $duplicateNoticed = self::noticePromptOverride($prompt, $duplicateNoticed);
                    $prompt = $arg;
                    $pendingPrompt = null;
                } else {
                    $positional[] = $arg;
                }
                continue;
            }

            $name = $event['name'];
            $token = $event['token'];
            $value = $event['value'];
            $inline = \str_starts_with($token, '--') && \str_contains($token, '=');
            if (!isset($globals[$name])) {
                // A flag the verb owns: read from the kept spellings below.
                continue;
            }
            // Each arm reads the option by its long spelling, whatever argv
            // typed (`-p` arrives here as `--prompt`, `--model=x` as `--model`).
            $arg = '--' . $name;
            if ($arg === '--help') {
                $help = true;
            } elseif ($arg === '--version') {
                $version = true;
            } elseif ($arg === '--prompt') {
                $promptRequested = true;
                if ($inline || $value !== null) {
                    $duplicateNoticed = self::noticePromptOverride($prompt, $duplicateNoticed); // 1021 INFO-4
                    $prompt = $value;
                    if (!$inline) {
                        $pendingPrompt = null;
                    }
                    continue;
                }
                $next = $tokens[$index + 1] ?? null;
                if ($next === null || \str_starts_with($next, '--prompt=')) {
                    // `-p --prompt=<text>`: the `=` form is the documented
                    // escape for a dash-leading prompt, so it IS the value;
                    // refusing it told the user to type the very token
                    // that was just rejected.
                    $duplicateNoticed = self::noticePromptOverride($prompt, $duplicateNoticed);
                    $prompt = $next === null ? null : \substr($next, 9);
                    $pendingPrompt = null;
                    $consumed[$index + 1] = true;
                } elseif ($next === '--') {
                    // The end-of-options marker is not a prompt and not an
                    // option either; say so instead of calling it "the option --".
                    if ($usageError === null) {
                        $usageError = 'candy-code: ' . Lang::t('cli.argv.prompt_is_separator', ['option' => $token]);
                        $usageHint = Lang::t('cli.argv.hint.prompt_separator');
                    }
                } elseif ($next === '--version' || $next === '-v') {
                    // bin/candy-code prints the version before it looks at
                    // the usage error, so `-p --version` exited 0 having
                    // silently lost its prompt: refuse and swallow the token.
                    if ($usageError === null) {
                        $usageError = self::flagAsPromptError($token, $next);
                        $usageHint = self::promptDashHint();
                    }
                    $consumed[$index + 1] = true;
                } else {
                    $pendingPrompt ??= [$token, $next];
                }
            } elseif ($arg === '--output-format') {
                $outputFormat = $value;
            } elseif ($arg === '--input-format') {
                $inputFormat = $value;
            } elseif ($arg === '--root') {
                $root = $value;
            } elseif ($arg === '--config') {
                $configPath = $value;
            } elseif ($arg === '--model') {
                $model = $value;
            } elseif ($arg === '--agent') {
                $agent = $value;
            } elseif ($arg === '--permission-mode') {
                $permissionMode = $value;
            } elseif ($arg === '--max-cost') {
                $maxCost = $value;
            } elseif ($arg === '--max-turns') {
                $maxTurns = $value;
            } elseif ($arg === '--json-schema') {
                $jsonSchema = $value;
            } elseif ($arg === '--append-system-prompt') {
                $appendSystemPrompt = $value;
            } elseif ($arg === '--session-id') {
                $sessionId = $value;
            } elseif ($arg === '--continue') {
                $continueSession = true;
            } elseif ($arg === '--resume') {
                // The value is OPTIONAL: bare, or before another option, it
                // opens the session picker at launch. `--resume=` is bare;
                // a bare `--resume` keeps a session an earlier one named.
                $resumeRequested = true;
                if ($inline || ($value !== null && $value !== '')) {
                    $resumeSession = $value === '' ? null : $value;
                }
            } elseif ($arg === '--worktree') {
                // C-AGT-6.c: --resume's optional-value shape; which name
                // is LEGAL is judged by MainWorktree::enter().
                $worktreeRequested = true;
                if ($inline || ($value !== null && $value !== '')) {
                    $worktreeName = $value === '' ? null : $value;
                }
            } elseif ($arg === '--incognito') {
                $incognito = true;
            } elseif ($arg === '--batch') {
                $batch = true;
            } elseif ($arg === '--restricted') {
                $restricted = $value;
            } elseif ($arg === '--safe-mode') {
                $safeMode = $value;
            }
        }

        // The flags the OPEN verb owns (ParsedArgs::SUBCOMMAND_FLAGS), keyed by
        // the spelling typed (`-f` and `--force` stay distinct): `true` for a
        // switch, the value for a value flag, and a repeatable one
        // (ParsedArgs::REPEATABLE_SUBCOMMAND_FLAGS) comma-joined.
        $subcommandFlags = [];
        if ($subcommand !== null) {
            $owned = ParsedArgs::SUBCOMMAND_FLAGS[$subcommand] ?? [];
            foreach ($parsed->spellings() as $spelling => $values) {
                $spelling = (string) $spelling;
                if (!isset($owned[$spelling])) {
                    continue;
                }
                $subcommandFlags[$spelling] = $owned[$spelling]
                    ? (\in_array($spelling, ParsedArgs::REPEATABLE_SUBCOMMAND_FLAGS[$subcommand] ?? [], true)
                        ? \implode(',', $values)
                        : $values[\count($values) - 1])
                    : true;
            }
        }

        if ($pendingPrompt !== null && $usageError === null) {
            $usageError = self::flagAsPromptError($pendingPrompt[0], $pendingPrompt[1]);
            $usageHint = self::promptDashHint();
        }

        // An --output-format nobody implements is a usage error, decided HERE
        // rather than at the consumers, because at the consumers it cannot be
        // decided at all: every one of them tests `=== NonInteractive::FORMAT_JSON`
        // and renders text otherwise, so `--output-format xml` was byte-for-byte
        // indistinguishable from `--output-format text` and exited 0. A caller
        // piping to `jq` got a silent empty pipe with a success status, which is
        // the exact failure the JSON contract in README.md promises never happens.
        //
        // In the PARSER, so the one-shot path and the TUI path reject it
        // identically -- the TUI ignores $outputFormat entirely, so a check
        // living in NonInteractive would let `candy-code --output-format xml`
        // open the alt-screen while `candy-code -p x --output-format xml` failed.
        //
        // CASE-SENSITIVE, deliberately: the consumers compare with `===`, so
        // accepting `JSON` here without also rewriting the stored value would
        // re-open the very hole this closes -- a validated format that still
        // prints text. Rewriting it instead would silently change what
        // `--output-format JSON` has always done. Rejecting it is the only
        // reading under which every ACCEPTED value behaves exactly as
        // documented, and the message below names the valid spellings.
        if (!\in_array($outputFormat, ParsedArgs::OUTPUT_FORMATS, true)) {
            if ($usageError === null) {
                $usageError = 'candy-code: ' . Lang::t('cli.argv.output_format.unsupported', ['format' => $outputFormat]);
                $usageHint = Lang::t('cli.argv.hint.output_formats', ['formats' => \implode(', ', ParsedArgs::OUTPUT_FORMATS)]);
            }
        }

        // D2 (RS-DRIVER b): --input-format's whitelist, decided HERE under the
        // identical CASE-SENSITIVE law as --output-format's above — every one
        // of that check's reasons is shared: consumers compare with `===`, the
        // TUI path and the one-shot path must reject alike, and an accepted-
        // but-ignored spelling is the silent fallback this guard family exists
        // to forbid. `text` names the legacy behavior, so an explicit `text`
        // is exactly as admissible as an absent flag.
        if (!\in_array($inputFormat, ParsedArgs::INPUT_FORMATS, true)) {
            if ($usageError === null) {
                $usageError = 'candy-code: --input-format ' . $inputFormat . ': unsupported input format';
                $usageHint = self::inputFormatValueHint();
            }
        }

        // --continue and --resume both choose the session to open, so they
        // cannot both win - on a TUI launch or a one-shot run alike.
        if ($usageError === null && $continueSession && $resumeRequested) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.continue_with_resume');
            $usageHint = Lang::t('cli.argv.hint.continue_or_resume');
        }
        // C-SES-7.c: --incognito promises no session row is written, and
        // --continue/--resume both open a stored row — the pair contradicts
        // itself, so the launch is refused before either reading wins.
        if ($usageError === null && $incognito && ($continueSession || $resumeRequested)) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.incognito_with_session');
            $usageHint = Lang::t('cli.argv.hint.incognito_no_session');
        }
        // AUT-2: a session flag beside -p is no longer refused wholesale.
        // --continue and a TARGETED --resume seed the one-shot's history from
        // the stored transcript and save the answer back to the same row -
        // NonInteractive::run() reuses the TUI's openSession funnel. What
        // cannot work is a BARE --resume: it asks for the interactive session
        // picker, and a one-shot run has no surface to show it on. The hint
        // carries the remedy (name a target, or drop -p and pick) because
        // both readings of the user's intent remain open here.
        if ($usageError === null && $promptRequested && $resumeRequested && $resumeSession === null) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.resume_picker_with_prompt');
            $usageHint = Lang::t('cli.argv.hint.resume_needs_target');
        }

        // D1 (RS-DRIVER a): the grammar of a pre-allocated id, judged on the
        // RAW token like --output-format's whitelist below — the shape IS the
        // minting grammar of Bootstrap::openSession() (bin2hex of 8 random
        // bytes), so a valid preset can never collide with a format the
        // store itself would refuse. Rejected LOUD, case-sensitive, for the
        // same reason the format check is: an accepted-but-ignored spelling
        // would hand the driver a lineage address that silently is not the
        // one the run carries.
        if ($usageError === null && $sessionId !== null && !\preg_match('/^[0-9a-f]{16}$/', $sessionId)) {
            $usageError = 'candy-code: --session-id ' . $sessionId . ': not a 16-character lowercase hexadecimal session id';
            $usageHint = self::sessionIdValueHint();
        }

        // D1: --session-id picks the id of a NEW row; --continue and
        // --resume reopen a STORED one whose id is already decided. Both
        // cannot win, so the pair is refused exactly the way
        // --continue+--resume is above.
        if ($usageError === null && $sessionId !== null && ($continueSession || $resumeRequested)) {
            $usageError = 'candy-code: --session-id mints a new session under a chosen id, but --continue and --resume reopen a stored row whose id is already decided; use one of them';
            $usageHint = 'Drop --session-id to reopen a stored session, or give --session-id alone to pre-allocate the id of a new one.';
        }

        // D1 + C-SES-7.c: --incognito mints an id that dies with the
        // process — pre-allocating one would promise an address that never
        // exists in the store, the same self-contradiction the --continue/
        // --resume refusal above carries for the pair.
        if ($usageError === null && $incognito && $sessionId !== null) {
            $usageError = 'candy-code: --incognito keeps nothing, so an id pre-allocated with --session-id would address a row that is never stored; the two cannot be combined';
            $usageHint = 'Drop --incognito to pre-allocate a stored id, or drop --session-id to launch a throwaway session.';
        }

        // D1: same verb-refusal as --worktree's — bin exits at a subcommand
        // verb's own dispatch before any session funnel, so beside any verb
        // the flag is carried and ignored. The verb-first spelling
        // (`session list --session-id …`) is caught earlier by the
        // unknown-flag recorder. Judged BEFORE the prompt gate: a verb
        // launch misses both conditions at once, and its verb is the first
        // thing wrong with it.
        if ($usageError === null && $sessionId !== null && $subcommand !== null) {
            $usageError = 'candy-code: --session-id pre-allocates an id for one main run; subcommand verbs run their own flow and could only ignore it';
            $usageHint = 'Run the subcommand without --session-id, or start `candy-code --session-id <id> -p …` for a main run with a preset id.';
        }

        // D1: the flag keeps --json-schema's prompt-only gate, for the same
        // AUT-4-P1 reason. The preset is read at exactly one production
        // place — Bootstrap::openSession()'s new-session leg, reached through
        // NonInteractive::run()'s funnel — and without -p (or `run
        // "<prompt>"`) it would be parsed, carried, and silently dropped at
        // the TUI boundary, which is the lie that guard was minted to forbid.
        if ($usageError === null && $sessionId !== null && !$promptRequested) {
            $usageError = 'candy-code: --session-id pre-allocates the id of a one-shot session, but this launch has no prompt to run';
            $usageHint = 'Use --session-id with -p "<prompt>" or `candy-code run "<prompt>"`; the interactive TUI takes no preset id.';
        }

        // D2 (RS-DRIVER b): `stream-json` stdin is read in exactly ONE place
        // in production — the one-shot funnel in NonInteractive::run() — so on
        // a subcommand verb or a TUI launch the value would be parsed, carried
        // and silently dropped, the AUT-4-P1 lie the --json-schema and
        // --session-id gates beside this family were minted to forbid. Unlike
        // them the gate is on the VALUE, not the flag: plain `text` changes
        // nothing any path consumes, so, like --output-format's admitted
        // default, it stays admissible everywhere.
        if ($usageError === null && $inputFormat === 'stream-json' && $subcommand !== null) {
            $usageError = 'candy-code: --input-format stream-json reads stdin as input events for one main run; subcommand verbs run their own flow and could only ignore it';
            $usageHint = 'Run the subcommand without --input-format, or start `candy-code --input-format stream-json -p …` for a main run fed by events.';
        }
        // BM-1: --batch is itself a prompt request — the feed IS the work.
        if ($usageError === null && $inputFormat === 'stream-json' && !$promptRequested && !$batch) {
            $usageError = 'candy-code: --input-format stream-json feeds a one-shot run, but this launch has no prompt to run';
            $usageHint = 'Use --input-format stream-json with -p "<prompt>" or `candy-code run "<prompt>"`, and pipe NDJSON events on stdin.';
        }

        // C-AGT-7.b: --json-schema with nothing to constrain is not a launch
        // that forgot the flag, it is a launch that will ignore it. The schema
        // is read in exactly ONE place in production — NonInteractive::run()
        // hands it to the engine — and bin/candy-code reaches that method only
        // when $promptRequested. Without -p (or `run "<prompt>"`) the value was
        // parsed, carried, and silently dropped at the TUI boundary, so a CI
        // line that lost its -p through a refactor kept "asking" for structured
        // output forever while free-form prose came back.
        //
        // THE SIBLING FLAG KEEPS ITS ASYMMETRY, DELIBERATELY. --output-format
        // is NOT prompt-only: `serve`, `self-update`, the ACP route and bin's
        // own usage-failure path all read $args->outputFormat on launches with
        // no prompt, so a guard there would break working commands to police a
        // flag that is doing real work. Both branches of the sibling question
        // were checked; only this one is inert without a prompt.
        if ($usageError === null && $jsonSchema !== null && !$promptRequested) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.json_schema.requires_prompt');
            $usageHint = Lang::t('cli.argv.hint.json_schema_needs_prompt');
        }

        // C-CTX-4.g: the append flag keeps --json-schema's prompt-only gate,
        // for the same AUT-4-P1 reason. The splice arm that consumes the
        // value lives in NonInteractive's headless path ONLY — a TUI launch
        // parses, carries, and silently drops it, so a launch that lost its
        // -p to a refactor would believe the operator's rules were appended
        // while the interactive prompt shipped without them. Refused at the
        // parser so both spellings of the clash fail identically on stdout
        // and in the JSON error document.
        if ($usageError === null && $appendSystemPrompt !== null && !$promptRequested) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.append_system_prompt.requires_prompt');
            $usageHint = Lang::t('cli.argv.hint.append_system_prompt_needs_prompt');
        }

        // C3 (RS-AGENT): --agent swaps the primary agent of the INTERACTIVE
        // session — it applies the one switch Chat::switchPrimaryAgent()
        // travels, whose rows the operator reads in the transcript. That
        // switch lives in a Chat, and a one-shot run never builds one (bin
        // dispatches straight into NonInteractive::run()), so beside -p the
        // name was parsed, carried, and silently dropped — the AUT-4-P1 lie
        // family the jsonSchema door above was minted to forbid. Refused at
        // the parser so both spellings of the clash fail identically on
        // stdout and in the JSON error document.
        if ($usageError === null && $agent !== null && ($promptRequested || $batch)) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.agent.with_prompt');
            $usageHint = Lang::t('cli.argv.hint.agent_needs_tui');
        }
        // The same lie beside a subcommand verb: the verb runs its own flow,
        // never a Chat, so the switch could only be ignored.
        if ($usageError === null && $agent !== null && $subcommand !== null) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.agent.with_subcommand');
            $usageHint = Lang::t('cli.argv.hint.agent_subcommand');
        }
        // BM-1: --batch names an execution MODE for the event feed; without
        // --input-format stream-json there is no feed, and the switch would
        // silently do nothing — the same carried-ignored family.
        if ($usageError === null && $batch && $inputFormat !== 'stream-json') {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.batch.needs_stream_json');
            $usageHint = Lang::t('cli.argv.hint.batch_needs_stream_json');
        }

        // C-AGT-6.c, broadened at weld: --worktree is a MAIN-session flag —
        // it swaps the launch's root for a worktree before the TUI or a
        // one-shot opens there. bin exits at a subcommand verb's OWN
        // dispatch before that swap, so beside ANY verb (ParsedArgs::
        // SUBCOMMANDS) the flag is carried and silently ignored — the lie
        // the jsonSchema guard above was minted to forbid. `serve` has the
        // deeper reason too: its host opens one root per client session
        // (and --allow-dir-browse/--browse-root already own that decision).
        // Refused at the parser so both spellings of the clash fail
        // identically on stdout and in the JSON error document. The verb-
        // first order (`serve --worktree`) is caught earlier by the
        // unknown-flag recorder: serve's own flag table does not list it.
        if ($usageError === null && $worktreeRequested && $subcommand !== null) {
            $usageError = 'candy-code: ' . Lang::t('cli.argv.worktree.with_subcommand');
            $usageHint = Lang::t('cli.argv.hint.worktree_subcommand');
        }

        // The FIRST positional, when it looks like a path, is the root (see
        // the doc-block for why only the first). It leaves the list; the rest
        // stay for resolveOperands().
        $rootIsOperand = false;
        if ($root === null && $positional !== [] && self::looksLikePath($positional[0])) {
            $root = \array_shift($positional);
            $rootIsOperand = true;
        }

        return ParsedArgs::from($help, $prompt, $root, $outputFormat, $unknownFlags, $promptRequested, $version, $usageError, $usageHint, $configPath, $subcommand, $subcommandArgs, $model, $permissionMode, $continueSession, $resumeSession, $resumeRequested, $positional, $subcommandFlags, $maxCost, $maxTurns, $jsonSchema, $worktreeRequested, $worktreeName, $appendSystemPrompt, $incognito, $restricted, $safeMode, $sessionId, $inputFormat, $agent, $batch, $rootIsOperand);
    }

    /**
     * The sugar-cli modes candy-code's command line needs; see the class
     * docblock for what each one keeps.
     */
    private static function parseOptions(): ParseOptions
    {
        return ParseOptions::new()
            ->withCollectErrors()
            ->withContinueAfterMissingValue()
            ->withDashValuesAsOptions()
            ->withVerbsAnywhere()
            ->withShortGroupingOff()
            ->withAttachedShortValuesOff()
            ->withShortFlagValuesUnexpected()
            ->withKeptSpellings()
            ->withTypedErrors()
            ->withRawUnknownTokens()
            ->withLoneDashUnknown();
    }

    /**
     * One sugar-cli parse of the tokens: the result (the partial one when it
     * collected errors) and every error, each carrying its argv index.
     *
     * @param list<string> $tokens
     * @return array{0: SpecArgs, 1: list<UsageError>}
     */
    private static function specParse(array $tokens): array
    {
        $result = self::commandSpec()->parse($tokens, [], self::parseOptions());
        if ($result instanceof SpecArgs) {
            return [$result, []];
        }

        $partial = $result->partial();
        if ($partial === null) {
            throw new \LogicException('a collect-errors parse returned no partial result');
        }

        return [$partial, $result->errors()];
    }

    /**
     * Where the first prompt request stands — the first -p/--prompt, or the
     * first `run` operand before the verb and before `--` — or null when the
     * line has none.
     *
     * @param list<string> $tokens
     */
    private static function firstPromptRequest(array $tokens, SpecArgs $parsed): ?int
    {
        $first = null;
        foreach ($parsed->optionPositions() as $occurrence) {
            if ($occurrence['name'] === 'prompt') {
                $first = $occurrence['index'];
                break;
            }
        }

        $separator = \array_search('--', $tokens, true);
        $verbAt = $parsed->verbPosition();
        foreach ($parsed->argumentPositions() as $at) {
            if (($verbAt !== null && $at > $verbAt) || ($separator !== false && $at > $separator)) {
                break;
            }
            if ($tokens[$at] === 'run') {
                return $first === null ? $at : \min($first, $at);
            }
        }

        return $first;
    }

    /**
     * The parse as one argv-ordered list: each option occurrence with the
     * value it took, each operand, and each usage error, keyed by the index
     * of its token.
     *
     * @param list<string> $tokens
     * @param list<UsageError> $errors
     * @param array<string, string> $masked  mask => the verb-named word it stands for
     * @return list<array{type: string, index: int, name?: string, token?: string, value?: mixed, afterSeparator?: bool, error?: UsageError}>
     */
    private static function events(array $tokens, SpecArgs $parsed, array $errors, array $masked): array
    {
        $events = [];

        // Each spelling's values, in argv order, are its occurrences' values.
        $values = $parsed->spellings();
        foreach ($parsed->optionPositions() as $occurrence) {
            $token = $occurrence['token'];
            $spelling = \str_starts_with($token, '--') ? \explode('=', $token, 2)[0] : $token;
            $value = \array_shift($values[$spelling]);
            $events[] = [
                'type' => 'option',
                'index' => $occurrence['index'],
                'name' => $occurrence['name'],
                'token' => $token,
                'value' => \is_string($value) ? ($masked[$value] ?? $value) : $value,
            ];
        }

        $separator = \array_search('--', $tokens, true);
        foreach ($parsed->argumentPositions() as $at) {
            $events[] = ['type' => 'argument', 'index' => $at, 'afterSeparator' => $separator !== false && $at > $separator];
        }

        foreach ($errors as $error) {
            $at = $error->position();
            if ($at === null) {
                throw new \LogicException('candy-code\'s command spec raised a ' . $error->kind()->name . ' error at no argv token');
            }
            $events[] = ['type' => 'error', 'index' => $at, 'error' => $error];
        }

        \usort($events, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return $events;
    }

    /**
     * The usage error and hint for a global value option whose value is
     * missing (`$next` null), option-shaped (`$next` the option) or empty
     * (`$next` '').
     *
     * @return array{0: string, 1: string}
     */
    private static function valueError(string $name, ?string $next): array
    {
        $shape = match (true) {
            $next === null => 'missing',
            $next === '' => 'empty',
            default => 'flag',
        };

        switch ($name) {
            case 'input-format':
                return [
                    'candy-code: --input-format expects a format, but '
                        . ($next === null ? 'the argument list ended' : 'the next argument is the option ' . $next),
                    self::inputFormatValueHint(),
                ];
            case 'session-id':
                return [
                    'candy-code: --session-id expects a session id, but ' . match ($shape) {
                        'missing' => 'the argument list ended',
                        'empty' => 'the value is empty',
                        default => 'the next argument is the option ' . $next,
                    },
                    self::sessionIdValueHint(),
                ];
            case 'output-format':
                // Both shapes name the token, the missing one as ''.
                return [
                    'candy-code: ' . Lang::t($shape === 'missing' ? 'cli.argv.output_format.missing' : 'cli.argv.output_format.flag', ['option' => (string) $next]),
                    Lang::t('cli.argv.hint.output_format_value'),
                ];
        }

        // [missing, flag-shaped, empty] catalogue keys and the hint; root and
        // config take an empty value (rootError()/configError() judge it).
        [$keys, $hint] = match ($name) {
            'root' => [['cli.argv.root.missing', 'cli.argv.root.flag', null], self::rootValueHint()],
            'config' => [['cli.argv.config.missing', 'cli.argv.config.flag', null], self::configValueHint()],
            'model' => [['cli.argv.model.missing', 'cli.argv.model.flag', 'cli.argv.model.empty'], self::modelValueHint()],
            'agent' => [['cli.argv.agent.missing', 'cli.argv.agent.flag', 'cli.argv.agent.empty'], Lang::t('cli.argv.hint.agent_value')],
            'permission-mode' => [['cli.argv.mode_flag.missing', 'cli.argv.mode_flag.flag', 'cli.argv.mode_flag.empty'], self::permissionModeValueHint()],
            'max-cost' => [['cli.argv.max_cost.missing', 'cli.argv.max_cost.flag', 'cli.argv.max_cost.empty'], self::maxCostValueHint()],
            'max-turns' => [['cli.argv.max_turns.missing', 'cli.argv.max_turns.flag', 'cli.argv.max_turns.empty'], self::maxTurnsValueHint()],
            'json-schema' => [['cli.argv.json_schema.missing', 'cli.argv.json_schema.flag', 'cli.argv.json_schema.empty'], self::jsonSchemaValueHint()],
            'append-system-prompt' => [['cli.argv.append_system_prompt.missing', 'cli.argv.append_system_prompt.flag', 'cli.argv.append_system_prompt.empty'], self::appendSystemPromptValueHint()],
            default => throw new \LogicException("no value error is defined for --{$name}"),
        };
        [$missing, $flagShaped, $empty] = $keys;
        $key = match ($shape) {
            'missing' => $missing,
            'flag' => $flagShaped,
            default => $empty ?? throw new \LogicException("--{$name} takes an empty value"),
        };

        return ['candy-code: ' . Lang::t($key, $shape === 'flag' ? ['option' => $next] : []), $hint];
    }

    /**
     * The usage error and hint for a verb's value flag whose value is
     * missing, option-shaped or empty — see {@see valueError()}.
     *
     * @return array{0: string, 1: string}
     */
    private static function verbValueError(string $verb, string $flag, ?string $next): array
    {
        $message = match ($next) {
            null => Lang::t('cli.argv.verb_flag.missing', ['verb' => $verb, 'flag' => $flag]),
            '' => Lang::t('cli.argv.verb_flag.empty', ['verb' => $verb, 'flag' => $flag]),
            default => Lang::t('cli.argv.verb_flag.flag', ['verb' => $verb, 'flag' => $flag, 'option' => $next]),
        };

        return ['candy-code: ' . $message, Lang::t('cli.argv.hint.flag_value', ['flag' => $flag])];
    }

    /**
     * The filesystem half of operand handling: turn a first
     * operand that names an existing directory into the root, and the words
     * after it into the TUI's first prompt.
     *
     * Kept OUT of {@see parse()} for the reason {@see rootError()} is: parse()
     * stays a pure argv->value-object transform. `bin/candy-code` calls this
     * right after the unknown-flag check -- AFTER it, because an unknown flag
     * that was meant to take a value (`--sesion foo`) leaves that value behind
     * as a stray operand, and the flag is the real mistake -- and reports the
     * returned {@see ParsedArgs::$usageError} through
     * {@see NonInteractive::failUsage()}, so `--output-format json` still gets
     * its error document. Returned unchanged when `$args->usageError` is
     * already set: the parser's message is the earlier, sharper one.
     *
     * The rules, in order:
     *
     *  - `candy-code src` with `src/` present: `src` becomes the root, exactly
     *    as `candy-code ./src` always did. Only the FIRST operand, and only
     *    when nothing claimed the root yet -- a directory name further along
     *    is a word of the prompt. It applies to `-p`/`run` and subcommand runs
     *    too, because a path-shaped operand already did.
     *  - A single operand left beside a root that itself names a directory
     *    (`candy-code src lib`, `--root /tmp src`) is a usage error: two
     *    operands both naming the project root cannot both win, and one word
     *    that is a directory is not a plausible prompt.
     *  - On a `-p`/`run` run anything left is a usage error (the prompt was
     *    already given), and so it is before a subcommand.
     *  - Otherwise -- a TUI launch -- the words left are joined with single
     *    spaces into {@see ParsedArgs::$initialPrompt}, which the TUI submits
     *    as its first prompt (CLI-2(b), Claude Code's `claude "<prompt>"`).
     *    Before this they were a usage error pointing at `-p`.
     *  - Subcommand operands never reach here; parse() routes them to
     *    {@see ParsedArgs::$subcommandArgs}.
     */
    public static function resolveOperands(ParsedArgs $args): ParsedArgs
    {
        if ($args->usageError !== null || $args->positionals === []) {
            return $args;
        }

        $leftover = $args->positionals;
        if ($args->root === null && $leftover[0] !== '' && \is_dir($leftover[0])) {
            $root = \array_shift($leftover);
            $args = $args->withRoot($root, $leftover);
            if ($leftover === []) {
                return $args;
            }
        }

        if ($args->root !== null && \count($leftover) === 1
            && (self::looksLikePath($leftover[0]) || ($leftover[0] !== '' && \is_dir($leftover[0])))
        ) {
            return $args->withUsageError(
                'candy-code: ' . Lang::t('cli.argv.root_twice', [
                    'root' => $args->root,
                    'operand' => self::listOperands($leftover),
                ]),
                Lang::t('cli.argv.hint.root_once'),
            );
        }

        $listed = self::listOperands($leftover);
        $one = \count($leftover) === 1;

        if ($args->promptRequested) {
            return $args->withUsageError(
                'candy-code: ' . ($one
                    ? Lang::t('cli.argv.unexpected_after_prompt.one', ['operands' => $listed])
                    : Lang::t('cli.argv.unexpected_after_prompt.many', ['operands' => $listed])),
                Lang::t('cli.argv.hint.quote_prompt'),
            );
        }

        $prompt = \implode(' ', $leftover);
        if ($args->subcommand !== null || \trim($prompt) === '') {
            return $args->withUsageError(
                'candy-code: ' . ($one
                    ? Lang::t('cli.argv.unexpected.one', ['operands' => $listed])
                    : Lang::t('cli.argv.unexpected.many', ['operands' => $listed])),
                Lang::t('cli.argv.hint.words_open_tui'),
            );
        }

        return $args->withInitialPrompt($prompt);
    }

    /**
     * The usage error for a `--root` that names no directory, or null when
     * the parsed root is usable.
     *
     * Kept OUT of {@see parse()} so parsing stays a pure argv->value-object
     * transform with no filesystem access; `bin/candy-code` calls this
     * immediately after parsing, next to the unknown-flag check.
     *
     * Validated at all because the root is not merely a convenience: it
     * becomes {@see \SugarCraft\Code\App\App::$root}, then
     * {@see \SugarCraft\Code\Runtime}'s `HookContext::$projectRoot`, then
     * the `proc_open()` cwd of every {@see \SugarCraft\Code\Hooks\ScriptHook}.
     * A `--root /typo` therefore used to be far worse than a wrong directory
     * — it silently downgraded a DENYING hook into an allow. ScriptHook now
     * fails closed on its own, but a typo deserves a message at the boundary
     * rather than a run that quietly does the wrong thing everywhere
     * (Phase 0 item 6).
     */
    public static function rootError(ParsedArgs $args): ?string
    {
        if ($args->root === null || is_dir($args->root)) {
            return null;
        }

        // An existing file is "not a directory", not "no such directory"; a
        // bare operand is echoed as typed, not as a `--root` the user never wrote.
        $exists = \file_exists($args->root);
        $key = match (true) {
            $args->rootIsOperand && $exists => 'cli.argv.root.operand_not_a_directory',
            $args->rootIsOperand => 'cli.argv.root.operand_no_such_directory',
            $exists => 'cli.argv.root.not_a_directory',
            default => 'cli.argv.root.no_such_directory',
        };

        return 'candy-code: ' . Lang::t($key, ['root' => $args->root]);
    }

    /**
     * The usage error for a `--config` that names no readable file, or null
     * when the parsed config path is usable (or absent).
     *
     * Kept OUT of {@see parse()} for the same reason {@see rootError()} is:
     * parsing stays a pure argv->value-object transform with no filesystem
     * access, and `bin/candy-code` calls this immediately after that one.
     *
     * Validated at all, and in the same class as `--root /typo`, because the
     * file this names is not a preference file: {@see
     * \SugarCraft\Code\Cli\Bootstrap::permissionConfig()} reads the permission
     * MODE, the permission RULES and the `trustedProjectHooks` list out of it.
     * A `--config /typo` that fell through to discovery would therefore run the
     * DEFAULT policy while the operator believed a restrictive one was in
     * force -- the same silent downgrade `--root` validation exists to prevent,
     * and worse for being explicitly asked for on the command line.
     *
     * A directory reports "is a directory, not a file"; a dangling symlink and
     * an absent path report "no such file". Bootstrap
     * draws the finer present-but-unusable distinctions for the file it goes
     * on to read.
     */
    public static function configError(ParsedArgs $args): ?string
    {
        if ($args->configPath === null) {
            return null;
        }

        // `--config=` (the equals form with nothing after it) is the one
        // spelling that reaches here with a path that is not a path. Answered
        // BEFORE the is_file() walk, and with its own message, because that
        // walk's "--config : no such file" names the empty string as though it
        // were a filename. Answered here at all — rather than by folding '' in
        // with null above — because '' must be an ERROR: null means "the flag
        // was absent, use discovery", and treating '' the same way would set an
        // override that readUserConfig() then resolves to nothing, i.e. an
        // empty policy on a run that asked for a named one.
        if ($args->configPath === '') {
            return 'candy-code: ' . Lang::t('cli.argv.config.empty');
        }

        if (is_dir($args->configPath)) {
            return 'candy-code: ' . Lang::t('cli.argv.config.is_directory', ['path' => $args->configPath]);
        }

        if (!is_file($args->configPath)) {
            return 'candy-code: ' . Lang::t('cli.argv.config.no_such_file', ['path' => $args->configPath]);
        }

        if (!is_readable($args->configPath)) {
            return 'candy-code: ' . Lang::t('cli.argv.config.not_readable', ['path' => $args->configPath]);
        }

        return null;
    }

    /**
     * The operands as one readable list; an empty one is shown as '' so the
     * message does not end in a bare separator.
     *
     * @param list<string> $operands
     */
    private static function listOperands(array $operands): string
    {
        return \implode(', ', \array_map(
            static fn (string $operand): string => $operand === '' ? "''" : $operand,
            $operands,
        ));
    }

    /**
     * Heuristic: does this string look like a filesystem path?
     */
    private static function looksLikePath(string $s): bool
    {
        return $s !== '' && ($s[0] === '/' || $s[0] === '.' || \strpos($s, '/') !== false || (\DIRECTORY_SEPARATOR === '\\' && (\strpos($s, '\\') !== false || \SugarCraft\Core\Util\WindowsPath::isAbsolute($s))));
    }

    /**
     * Is this token flag-shaped, i.e. something no caller ever meant as a
     * prompt?
     *
     * A lone `-` is deliberately NOT flag-shaped: it is the conventional
     * stdin/stdout placeholder across the whole POSIX toolset, so treating it
     * as an error would reject a token that has a long-standing meaning as an
     * operand. `--` IS flag-shaped — swallowing the end-of-options separator
     * as prompt text is the same silent misreading as swallowing `--verbose`.
     */
    private static function looksLikeFlag(?string $token): bool
    {
        return $token !== null && \strlen($token) > 1 && $token[0] === '-';
    }

    /**
     * The hint that accompanies every {@see flagAsPromptError()}.
     *
     * Lives here rather than in `bin/candy-code` because the binary now emits
     * {@see ParsedArgs::$usageHint} verbatim for whichever usage error the
     * parser produced, and this one is only correct for the prompt errors --
     * it was being printed under an `--output-format` complaint too until the
     * hint moved next to the error that earns it.
     */
    private static function promptDashHint(): string
    {
        return Lang::t('cli.argv.hint.prompt_dash');
    }

    /**
     * Say once per parse — 1021 INFO-4 — when a second one-shot prompt value
     * overrides an earlier one (`-p a -p b`, `-p a --prompt=b`, and twins).
     * LAST-WINS IS DELIBERATELY UNCHANGED: callers that lean on it stay
     * working, and this parser's silence, not its order, was the defect.
     *
     * The line is stderr-alone (stdout is the answer/document on every
     * format), and it carries the literal `candy-code: ` label the same way
     * the rest of this file's prefixed shapes do rather than reaching into
     * NonInteractive's private ERROR_LABEL. The sentence itself is
     * catalogued as `cli.argv.prompt.duplicate`.
     */
    private static function noticePromptOverride(?string $previous, bool $alreadyNoticed): bool
    {
        if ($previous === null || $alreadyNoticed) {
            return $alreadyNoticed;
        }

        \fwrite(\STDERR, 'candy-code: ' . Lang::t('cli.argv.prompt.duplicate') . "\n");

        return true;
    }

    /**
     * The hint under the two `--config` value errors {@see parse()} raises.
     *
     * Separate from {@see promptDashHint()} for the reason that one exists at
     * all: the remedy for "the value is missing or flag-shaped" is not the
     * `--prompt=<text>` escape hatch, and printing that under this error is
     * what {@see ParsedArgs::$usageHint} was introduced to stop.
     */
    private static function configValueHint(): string
    {
        return Lang::t('cli.argv.hint.config_value');
    }

    private static function rootValueHint(): string
    {
        return Lang::t('cli.argv.hint.root_value');
    }

    private static function modelValueHint(): string
    {
        return Lang::t('cli.argv.hint.model_value');
    }

    /**
     * The remedy line under the `--max-cost` usage errors. Plain prose rather
     * than a DERIVED enumeration (compare {@see permissionModeValueHint()}):
     * the value's grammar is "a positive number of US dollars", which is not a
     * closed set of spellings anything in the code can be re-read against —
     * the numeric check itself lives in Bootstrap::maxCostUsd().
     */
    private static function maxCostValueHint(): string
    {
        return Lang::t('cli.argv.hint.max_cost');
    }

    /**
     * The remedy line under the `--json-schema` usage errors: plain prose,
     * the same reason {@see maxCostValueHint()} gives — the grammar is "a
     * JSON object, or a file containing one", not a closed set anything can
     * be re-read against; the decode itself lives in NonInteractive.
     */
    private static function jsonSchemaValueHint(): string
    {
        return Lang::t('cli.argv.hint.json_schema');
    }

    /**
     * The remedy line under the `--session-id` usage errors — plain English
     * prose rather than a lang key because this lane adds no new lang/**
     * entries; the grammar it states is the minting grammar of
     * Bootstrap::openSession() (16 lowercase hex), and the raw-string shape
     * follows the unrecognized-option precedent in bin/candy-code.
     */
    private static function sessionIdValueHint(): string
    {
        return 'Session ids are 16 lowercase hexadecimal characters — the form `candy-code session list` prints. Omit --session-id to let the run mint its own.';
    }

    /**
     * D2 (RS-DRIVER b): the hint naming the accepted `--input-format`
     * values, shaped as {@see ParsedArgs::INPUT_FORMATS} documents them.
     * Raw English: the lang catalogue is owned separately, and this is the
     * machine-surface usage-error family the flag was minted for.
     */
    private static function inputFormatValueHint(): string
    {
        return 'Valid input formats are: text (the default — piped stdin is prepended as context) or stream-json (NDJSON input events on piped stdin, one JSON object per line).';
    }

    /**
     * The remedy line under the `--append-system-prompt` usage errors:
     * plain prose like {@see jsonSchemaValueHint()}'s — the grammar is "any
     * text, or @file to read one from", not a closed set; the read, the cap
     * and the fence all live in NonInteractive.
     */
    private static function appendSystemPromptValueHint(): string
    {
        return Lang::t('cli.argv.hint.append_system_prompt');
    }

    /**
     * The remedy line under the `--max-turns` usage errors: plain prose, the
     * same reason {@see maxCostValueHint()} gives — the grammar is "a
     * positive whole number", not a closed set anything can be re-read
     * against; the number check itself lives in Bootstrap::maxTurns().
     */
    private static function maxTurnsValueHint(): string
    {
        return Lang::t('cli.argv.hint.max_turns');
    }

    /**
     * DERIVED from {@see PermissionMode::cases()} rather than written out, so
     * the hint cannot come to list a set of modes the enum no longer has —
     * the same construction {@see \SugarCraft\Code\Cli\Bootstrap::permissionModeFrom()}
     * uses for its own "expected one of" list.
     */
    private static function permissionModeValueHint(): string
    {
        $modes = \implode(', ', \array_map(
            static fn (\SugarCraft\Code\Permissions\PermissionMode $m): string => $m->value,
            \SugarCraft\Code\Permissions\PermissionMode::cases(),
        ));

        return Lang::t('cli.argv.hint.valid_modes', ['modes' => $modes]);
    }

    /**
     * The usage error for a prompt option whose value is a flag.
     *
     * Names the escape hatch inline because the alternative reading — "the
     * tool refuses to accept my prompt" — is the wrong conclusion: a prompt
     * beginning with a dash is legal, it just has to arrive in a token that
     * cannot be mistaken for an option.
     */
    private static function flagAsPromptError(string $option, string $value): string
    {
        return 'candy-code: ' . Lang::t('cli.argv.prompt_is_flag', ['option' => $option, 'value' => $value]);
    }
}
