<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Code\Lang;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * The ONE list of raw keybindings, read by two surfaces:
 *
 * - the in-app reference screen ({@see \SugarCraft\Code\Renderer::renderKeyHelp()},
 *   opened with `?` on an empty input line or with `/keys`), and
 * - {@see \SugarCraft\Code\Tui\KeyboardHandler}, whose pane shell decides
 *   which `Ctrl+<rune>` chords it claims from {@see shellCtrlRunes()} /
 *   {@see chatCtrlRunes()} instead of from two hand-written const arrays.
 *
 * That second consumer is the point. This is the same unification
 * {@see CommandRegistry} already applied to slash commands (its docblock:
 * "a command added to one was silently missing from the other") — with the
 * stronger property that the shell's routing now DERIVES from the documented
 * list, so a chord the reference does not know about is a chord the shell
 * does not claim, and the divergence shows up as broken behaviour rather than
 * as silently stale documentation.
 *
 * What a key does still lives in the handlers. Adding a row here documents a
 * binding and (for a `Ctrl+<rune>` row) routes it; it does not implement one.
 * `tests/Commands/KeyBindingDriftTest.php` is what holds the two together: it
 * drives every live row through the real `Chat`/`KeyboardHandler` and fails
 * when a row describes an effect the handler no longer has.
 *
 * Rows carrying a `dormantReason` are excluded from the reference screen and
 * from nothing else — see {@see KeyBinding::$dormantReason}.
 *
 * A row's DESCRIPTION is user-facing text and is looked up in `lang/` under
 * `keys.<id>` (audit 15b-14); its `$keys` label and `CONTEXT_*` value are
 * routing data and stay literal. The `(or …)` convention below is read back
 * from the English catalogue, which is why the drift test pins `en`.
 *
 * Two spelling conventions the drift test enforces, because it reads both back
 * as keystrokes rather than treating them as prose:
 *
 * - a `$keys` label names literal chords — `Ctrl+P`, `↑ / ↓`, `Esc Esc`;
 * - a `(or …)` aside in a description names an ALTERNATE for the same binding,
 *   listed in the same order as the label. Hence `(or k / j)` beside `↑ / ↓`
 *   rather than the more idiomatic `j / k`: the two lists line up position by
 *   position, so `k` is the alternate for `↑`. It was `j / k` first, which read
 *   naturally and told the reader that `j` moves up.
 *
 * A key named OUTSIDE that form would be a promise nothing drives, so no
 * description may name one: every other parenthesised aside qualifies WHEN the
 * binding applies ("(empty input box)") or what it runs ("(runs /agents)").
 * `KeyBindingDriftTest::testNoDescriptionNamesAKeyOutsideTheOrForm()` is what
 * makes that a property rather than a habit — it is the test that caught
 * `chat.session-cycle`'s "(Ctrl+Shift+Tab for the previous)", which named a
 * chord the drift test could not read back and therefore never pressed. That
 * chord is now a row of its own (`chat.session-cycle-prev`).
 */
final class KeyBindingRegistry
{
    /** Keys the pane shell answers from any pane (`bin/candy-code` only). */
    public const CONTEXT_SHELL = 'Panes & windows';
    /** Keys the chat content model answers. */
    public const CONTEXT_CHAT = 'Chat';
    /** Keys the Ctrl+P command palette answers while it is open. */
    public const CONTEXT_PALETTE = 'Command palette';
    /** Keys the Ctrl+R session picker answers while it is open. */
    public const CONTEXT_PICKER = 'Session picker';
    /** Keys the `/new` folder picker answers while it is open. */
    public const CONTEXT_DIRPICKER = 'Folder picker';
    /** Keys the blocking permission prompt answers while it is up. */
    public const CONTEXT_PERMISSION = 'Permission prompt';
    /** Keys the full-pane agent dashboard answers. */
    public const CONTEXT_AGENTS = 'Agent view';
    /** Keys the live agents strip answers while it holds the keyboard (`Alt+↓`). */
    public const CONTEXT_RUN_LIST = 'Run list';
    /** Keys the read-only Agent View answers while it shows a run's transcript (P-C2). */
    public const CONTEXT_AGENT_TRANSCRIPT = 'Agent transcript';
    /** Keys the Ctrl+S skill picker answers while it is open. */
    public const CONTEXT_SKILLS = 'Skill picker';
    /** Keys the full-band settings view (`/settings`) answers while it is open. */
    public const CONTEXT_SETTINGS = 'Settings view';
    /**
     * The docked Context box (P-CTX.e). A ROUTING key like every
     * `CONTEXT_*` value — the reference heading is its lang translation.
     */
    public const CONTEXT_CONTEXT_PANE = 'Context pane';
    /** Keys of the image-generation form frame — its launch chord and its own keys. */
    public const CONTEXT_MEDIA = 'Media form';
    /**
     * Keys the checkpoint-diff review (`/diff`, C-TUI-2.e) answers while it
     * holds the band. A ROUTING key like every CONTEXT_* value.
     */
    public const CONTEXT_DIFF_REVIEW = 'Diff review';
    /**
     * Keys the message picker (idle `Esc Esc`, C-TUI-3.d) answers while it
     * holds the band. A ROUTING key like every CONTEXT_* value.
     */
    public const CONTEXT_MSG_PICKER = 'Message picker';
    /**
     * Keys the first-run provider wizard (C-TUI-5.e) answers while it holds
     * the band at launch. A ROUTING key like every CONTEXT_* value.
     */
    public const CONTEXT_WIZARD = 'First-run wizard';
    /** Keys the F10 menu bar answers while it is open. */
    public const CONTEXT_MENU = 'Menu bar';
    /** Mouse gestures, when the terminal reports them. */
    public const CONTEXT_MOUSE = 'Mouse';

    /** @var array{locale: string, rows: list<KeyBinding>, byId: array<string, KeyBinding>}|null */
    private static ?array $tableMemo = null;

    /** Test seam, see {@see observeBuildsForTesting()}. */
    private static ?\Closure $buildObserver = null;

    /**
     * Every binding, grouped by context in the order the reference screen
     * shows them.
     *
     * Kept until the locale changes or {@see resetDerived()} runs: a
     * keystroke asks about up to nine bindings, and building the table, with
     * every description looked up and translated, for each of them cost 4 ms
     * a key.
     *
     * @return list<KeyBinding>
     */
    public static function all(): array
    {
        return self::table()['rows'];
    }

    /**
     * The rows of {@see all()} and the same rows by id. The locale is part of
     * what they were built from: a description is stored translated.
     *
     * @return array{locale: string, rows: list<KeyBinding>, byId: array<string, KeyBinding>}
     */
    private static function table(): array
    {
        $locale = T::locale();
        if (self::$tableMemo !== null && self::$tableMemo['locale'] === $locale) {
            return self::$tableMemo;
        }

        if (self::$buildObserver !== null) {
            (self::$buildObserver)();
        }
        $rows = self::build();
        $byId = [];
        foreach ($rows as $binding) {
            $byId[$binding->id] ??= $binding;
        }

        return self::$tableMemo = ['locale' => $locale, 'rows' => $rows, 'byId' => $byId];
    }

    /**
     * Test seam: arm (or disarm with null) an observer fired each time the
     * table is built. Tests only.
     *
     * @param (\Closure(): void)|null $observer
     */
    public static function observeBuildsForTesting(?\Closure $observer): void
    {
        self::$buildObserver = $observer;
    }

    /** @return list<KeyBinding> */
    private static function build(): array
    {
        return [
            ...self::chat(),
            ...self::shell(),
            ...self::palette(),
            ...self::picker(),
            ...self::dirPicker(),
            ...self::permission(),
            ...self::agents(),
            ...self::runList(),
            ...self::agentTranscript(),
            ...self::skills(),
            ...self::contextPane(),
            ...self::settings(),
            ...self::media(),
            ...self::diffReview(),
            ...self::messagePicker(),
            ...self::wizard(),
            ...self::menu(),
            ...self::mouse(),
        ];
    }

    /**
     * The rows the in-app reference lists.
     *
     * @return list<KeyBinding>
     */
    public static function live(): array
    {
        return array_values(array_filter(self::all(), static fn(KeyBinding $b): bool => $b->isLive()));
    }

    /**
     * The claimed-but-not-yet-wired rows, kept so nothing about them is
     * hidden from code even though the reference does not advertise them.
     *
     * @return list<KeyBinding>
     */
    public static function dormant(): array
    {
        return array_values(array_filter(self::all(), static fn(KeyBinding $b): bool => !$b->isLive()));
    }

    /**
     * The live rows as `context heading => rows`, in declared order.
     *
     * Keyed by {@see contextLabel()}, the heading the reference screen paints,
     * rather than by the bare `CONTEXT_*` value: that value is a ROUTING key
     * ({@see ctrlRunesOf()} compares it), so it stays English in every locale,
     * while the heading is user-facing text (audit 15b-14). In `en` the two
     * are the same string.
     *
     * @return array<string, list<KeyBinding>>
     */
    public static function grouped(): array
    {
        $groups = [];
        foreach (self::live() as $binding) {
            $groups[self::contextLabel($binding->context)][] = $binding;
        }

        return $groups;
    }

    /**
     * The heading a `CONTEXT_*` group is shown under, in the active locale.
     * An unknown context is returned as given — a row declared with a context
     * this map has not learned yet still gets a heading, in English.
     */
    public static function contextLabel(string $context): string
    {
        return match ($context) {
            self::CONTEXT_SHELL => Lang::t('keys.context.shell'),
            self::CONTEXT_CHAT => Lang::t('keys.context.chat'),
            self::CONTEXT_PALETTE => Lang::t('keys.context.palette'),
            self::CONTEXT_PICKER => Lang::t('keys.context.picker'),
            self::CONTEXT_DIRPICKER => Lang::t('keys.context.dirpicker'),
            self::CONTEXT_PERMISSION => Lang::t('keys.context.permission'),
            self::CONTEXT_AGENTS => Lang::t('keys.context.agents'),
            self::CONTEXT_RUN_LIST => Lang::t('keys.context.run-list'),
            self::CONTEXT_AGENT_TRANSCRIPT => Lang::t('keys.context.agent-transcript'),
            self::CONTEXT_SKILLS => Lang::t('keys.context.skills'),
            self::CONTEXT_SETTINGS => Lang::t('keys.context.settings'),
            self::CONTEXT_CONTEXT_PANE => Lang::t('keys.context.context-pane'),
            self::CONTEXT_MEDIA => Lang::t('keys.context.media'),
            self::CONTEXT_DIFF_REVIEW => Lang::t('keys.context.diffreview'),
            self::CONTEXT_MSG_PICKER => Lang::t('keys.context.msgpicker'),
            self::CONTEXT_WIZARD => Lang::t('keys.context.wizard'),
            self::CONTEXT_MENU => Lang::t('keys.context.menu'),
            self::CONTEXT_MOUSE => Lang::t('keys.context.mouse'),
            default => $context,
        };
    }

    /** The row with this id, or null. */
    public static function byId(string $id): ?KeyBinding
    {
        return self::table()['byId'][$id] ?? null;
    }

    /** Every declared binding id, in declaration order — the ids the `keybindings` setting may name. */
    public static function ids(): array
    {
        return array_map(static fn(KeyBinding $binding): string => $binding->id, self::all());
    }

    /**
     * Chord overrides registered from the `keybindings` setting (ISS-047),
     * keyed by binding id. Empty means "nothing overridden" — the shipped
     * rows answer for every id.
     *
     * @var array<string, string>
     */
    private static array $overrides = [];

    /**
     * Chords the `keybindings` setting UNBOUND (`"<id>": null`,
     * plan_comparison TUI-4b) — binding id => true.
     *
     * @var array<string, true>
     */
    private static array $suppressed = [];

    /**
     * The rune a suppressed chord is rewritten to at the funnel. Two bytes of
     * U+001C with ctrl held: no decoder reports a multi-character rune for a
     * control press, no handler arm names this rune, `Chat`'s generic
     * `Char && ctrl` arm makes it inert, and the pane shell's `default` arm
     * drops it — the press exists only to SUPPRESS, never to do.
     */
    public const UNBOUND_SENTINEL = "\x1c\x1c";

    /**
     * The id prefix that turns a `keybindings` entry into a key-bindable
     * slash command (plan_comparison C-EXT-5): `"command:<name>": "<chord>"`
     * binds the chord to running `/<name>` through the chat's own command
     * dispatch, alongside the shipped bindings rather than replacing one.
     */
    public const COMMAND_BINDING_PREFIX = 'command:';

    /**
     * Register the `keybindings` overrides for this process.
     *
     * Called once at launch ({@see \SugarCraft\Code\Cli\Bootstrap::chat()}),
     * after {@see \SugarCraft\Code\Cli\Bootstrap::keybindingsSetting()} has
     * validated the value — an unusable present key stops the launch rather
     * than registering half a map. Passing `[]` clears everything, the same
     * clear-what-you-set convention as every other `use*()` registrar.
     *
     * A null value UNBINDS the binding (plan_comparison TUI-4b): the row
     * contributes no alias pair, its shipped chord is dropped from the
     * derived claim sets — which is how a dual claim like `Ctrl+G` returns
     * to the pane shell once the chat side is unbound — and a press of the
     * vacated chord only reaches a handler when some still-live row ships
     * that same chord.
     *
     * A plain (string) override must NOT move a claim: the alias is honoured
     * at the one keystroke funnel — {@see aliasPress()}, read by
     * {@see \SugarCraft\Code\App\App::handleKey()} — BEFORE any claim
     * decision, so the alias arrives at the handlers already translated to
     * the binding's shipped chord. Moving a claim to the override chord
     * instead would translate twice and abandon the shipped chord the
     * reference still lists: the override ADDS a chord, it does not move
     * one. A suppression is different in kind — it removes an effect, so it
     * removes the claim with it, deliberately and with the memo clears
     * below to prove it.
     *
     * @param array<string, string|null> $overrides binding id => replacement chord, or null to unbind
     */
    public static function useOverrides(array $overrides): void
    {
        self::$overrides = [];
        self::$suppressed = [];
        foreach ($overrides as $id => $chord) {
            if ($chord === null) {
                self::$suppressed[$id] = true;
                continue;
            }
            self::$overrides[$id] = $chord;
        }

        // The alias pairs and the derived sets are functions of these maps;
        // re-registering (which includes the `[]` clear) must never serve a
        // stale derivation — suppression feeds the claim sets BY DESIGN.
        self::resetDerived();
    }

    /**
     * Drop every process-global derivation, in the ONE place that owns them.
     *
     * TUI-4a (plan_comparison 6.14) made this a named operation because the
     * `/keys reload` path re-registers the map mid-session: the memo cleared
     * here are derived from `$overrides`/`$suppressed`, so the clear and the
     * maps are ONE transaction, and a second hand listing the memos is a
     * second place a future memo can be forgotten. The census pin
     * `KeysReloadTest::testTheResetClearsEveryMemoTheClassDeclares` derives
     * the memo names FROM THE CLASS, so adding a memo without a line here
     * goes red rather than shipping stale.
     */
    public static function resetDerived(): void
    {
        self::$tableMemo = null;
        self::$aliasMemo = null;
        self::$chordAliasMemo = null;
        self::$inertChordMemo = null;
        self::$ctrlRuneMemo = [];
        self::$yieldedRuneMemo = null;
        self::$commandMemo = null;
        self::$boundMemo = [];
    }

    /** The binding ids the setting unbound, in registration order. */
    public static function suppressed(): array
    {
        return array_keys(self::$suppressed);
    }

    /** The overrides currently registered, by binding id. */
    public static function overrides(): array
    {
        return self::$overrides;
    }

    /**
     * The command bindings split out of the registered overrides, in
     * registration order: binding id (`command:` + name) => chord label.
     *
     * The entries stay inside {@see overrides()} on purpose — the launch
     * collision row is derived from that one map
     * ({@see \SugarCraft\Code\Cli\Bootstrap::reportKeybindingCollisions()}),
     * so a `command:` chord that steps on a shipped binding announces itself
     * at launch exactly like a plain override does.
     *
     * @return array<string, string>
     */
    public static function commandBindings(): array
    {
        $bound = [];
        foreach (self::$overrides as $id => $chord) {
            if (str_starts_with($id, self::COMMAND_BINDING_PREFIX)) {
                $bound[$id] = $chord;
            }
        }

        return $bound;
    }

    /**
     * Press-level consult for the command bindings: the slash-command name
     * the keypress is bound to, or null when no `command:` entry claims it.
     *
     * Read at the top of {@see \SugarCraft\Code\App\App::handleKey()} BEFORE
     * the alias funnel, because a command binding is not an alias for a
     * shipped row — it is its own dispatch, and translating it through
     * `aliasPress()` would hand the press to the chat input like any other
     * rune. The press matches on the canonical chord id
     * ({@see KeyBinding::pressId()}), so the setting spells the chord the
     * same way it spells any override chord.
     */
    public static function commandFor(KeyMsg $msg): ?string
    {
        // Hot path: every keystroke in the App shell passes through here,
        // and an empty override map — the default install — must answer
        // without building (or touching) the memo.
        if (self::$overrides === []) {
            return null;
        }

        return self::commandMap()[KeyBinding::pressId($msg)] ?? null;
    }

    /**
     * Derivation for {@see commandFor()}: canonical pressed-chord id =>
     * command name. Entries with no name after the prefix, or a chord the
     * canonical press id cannot be rebuilt from, are skipped — the validator
     * refuses those shapes at the setting boundary
     * ({@see \SugarCraft\Code\Config\Settings\Validator\KeyBindingsValidator}),
     * and a reload path that somehow carried one must not crash a keystroke.
     *
     * Two bindings claiming the same chord resolve to the FIRST registered
     * (the map is built with `??=`): the collision notice covers
     * command-vs-shipped claims, and a self-inflicted double claim needs no
     * second winner rule beyond "spelling order decides", the same way two
     * shipped rows sharing a rune would.
     */
    private static ?array $commandMemo = null;

    /**
     * @return array<string, string>
     */
    private static function commandMap(): array
    {
        if (self::$commandMemo !== null) {
            return self::$commandMemo;
        }

        $map = [];
        foreach (self::commandBindings() as $id => $chord) {
            $name = substr($id, strlen(self::COMMAND_BINDING_PREFIX));
            if ($name === '') {
                continue;
            }

            $pressId = KeyBinding::parseChord($chord);
            if ($pressId !== null) {
                $map[$pressId] ??= $name;
            }
        }

        return self::$commandMemo = $map;
    }

    /**
     * The chord a live row bound to slash command $name shows, as the table
     * currently answers it (a `keybindings` override wins, an unbound row
     * answers null). Read by `/help` and the `/` popup, so the shortcut column
     * can never disagree with `/keys`.
     */
    public static function commandShortcut(string $name): ?string
    {
        return self::boundChords()['commands'][$name] ?? null;
    }

    /**
     * What every live row answers to now, by binding id and by the slash
     * command it runs (a command's first row decides); a row the user unbound
     * is null. Kept per locale because the palette asks once per command on
     * every key press, and a table build translates every row.
     *
     * @var array<string, array{ids: array<string, ?string>, commands: array<string, ?string>}>
     */
    private static array $boundMemo = [];

    /** @return array{ids: array<string, ?string>, commands: array<string, ?string>} */
    private static function boundChords(): array
    {
        $locale = T::locale();
        if (isset(self::$boundMemo[$locale])) {
            return self::$boundMemo[$locale];
        }

        $bound = ['ids' => [], 'commands' => []];
        foreach (self::live() as $row) {
            $chord = isset(self::$suppressed[$row->id]) ? null : self::$overrides[$row->id] ?? $row->keys;
            $bound['ids'][$row->id] = $chord;
            if ($row->command !== null && !\array_key_exists($row->command, $bound['commands'])) {
                $bound['commands'][$row->command] = $chord;
            }
        }

        return self::$boundMemo[$locale] = $bound;
    }

    /**
     * The chord a binding answers to — the consult order the `keybindings`
     * setting exists for: a registered override WINS over the shipped row,
     * and a suppression replaces it with the reference's own "unbound" word
     * (plan_comparison TUI-4b — the /keys column reads this method, so an
     * unbound row shows what it IS there without the reference editing).
     *
     * Null answers for an id the registry does not declare, overridden or
     * not; validation rejects unknown ids before they could be registered.
     */
    public static function chordFor(string $id): ?string
    {
        $override = self::$overrides[$id] ?? null;
        if ($override !== null) {
            return $override;
        }

        if (isset(self::$suppressed[$id])) {
            return Lang::t('keys.unbound');
        }

        return self::byId($id)?->keys;
    }

    /**
     * The chord that reaches binding $id now, or null when nothing does: an
     * unknown id, a dormant row, or one the user unbound.
     */
    public static function boundChord(string $id): ?string
    {
        return self::boundChords()['ids'][$id] ?? null;
    }

    /**
     * Every row with its effective chord: rows a registered override touches
     * come back relabelled, every other row passes through unchanged.
     *
     * Dispatch resolves through it ({@see aliasMap()} derives the alias pairs
     * from this table), and the /keys chord display honours the setting too —
     * {@see \SugarCraft\Code\Renderer::renderKeyHelp()} consults
     * {@see chordFor()} per row, the override-aware view of the same rows
     * {@see all()} declares (ISS-047 display leg).
     *
     * @return list<KeyBinding>
     */
    public static function effective(): array
    {
        if (self::$overrides === []) {
            return self::all();
        }

        $rows = [];
        foreach (self::all() as $binding) {
            $chord = self::$overrides[$binding->id] ?? null;
            $rows[] = $chord === null || $chord === $binding->keys
                ? $binding
                : KeyBinding::new(
                    $binding->id,
                    $chord,
                    $binding->description,
                    $binding->context,
                    $binding->dormantReason,
                    $binding->yieldsToShellReason,
                );
        }

        return $rows;
    }

    /**
     * Memo of {@see aliasMap()} — the pressed-rune => shipped-rune pairs the
     * registered overrides derive. Null means "not yet derived";
     * {@see useOverrides()} clears it, so it cannot outlive the map it was
     * built from.
     *
     * @var array<string, string>|null
     */
    private static ?array $aliasMemo = null;

    /**
     * The shipped rune a pressed `Ctrl+<rune>` chord dispatches AS when the
     * `keybindings` setting aliased it to that binding — the RUNE lane of the
     * keystroke funnel ({@see aliasPress()}, read by
     * {@see \SugarCraft\Code\App\App::handleKey()}; ISS-047, rv5b).
     *
     * Null for any press that is no override's rune. A row whose SHIPPED
     * chord is not a bare `Ctrl+<key>` has no rune to alias onto HERE — such
     * pairs ride the chord lane instead ({@see chordAliasMap()},
     * plan_comparison TUI-4c); the validator still refuses labels that name
     * no single pressable chord at all. When two registered overrides share
     * a chord, the earlier-declared row wins — the derivation follows
     * {@see all()}'s declaration order.
     */
    public static function shippedRuneFor(string $pressedRune): ?string
    {
        if (self::$overrides === []) {
            return null;
        }

        return self::aliasMap()[mb_strtolower($pressedRune)] ?? null;
    }

    /**
     * Pressed => shipped for the RUNE lane: every row whose effective chord
     * differs from the declared one and both are bare `Ctrl+<key>` tails —
     * the only shape pre-4c handlers could claim and dispatch
     * ({@see KeyBinding::ctrlRune()}). Chords outside this alphabet ride
     * {@see chordAliasMap()}; consult order lives in {@see aliasPress()}.
     *
     * @return array<string, string>
     */
    private static function aliasMap(): array
    {
        if (self::$aliasMemo !== null) {
            return self::$aliasMemo;
        }

        $pairs = [];
        foreach (self::effective() as $row) {
            if (isset(self::$suppressed[$row->id])) {
                continue;
            }
            $pressed = $row->ctrlRune();
            $shipped = self::byId($row->id)?->ctrlRune();
            if ($pressed === null || $shipped === null || $pressed === $shipped) {
                continue;
            }
            $pairs[$pressed] ??= $shipped;
        }

        return self::$aliasMemo = $pairs;
    }

    /**
     * Memo of {@see chordAliasMap()} — the pressed-key-id => shipped-key-id
     * pairs the registered overrides derive over EVERY aliasable chord
     * shape, not just the bare-rune lane. Cleared by {@see useOverrides()}.
     *
     * @var array<string, string>|null
     */
    private static ?array $chordAliasMemo = null;

    /**
     * Pressed id => shipped id, over the canonical chord alphabet
     * ({@see KeyBinding::parseChord()}).
     *
     * This is the TUI-4c widening of the alias lane: a row shipped as
     * `Alt+Enter`, `Ctrl+Tab`, `Ctrl+Space`, `F10`, `?`, or a lone arrow now
     * accepts an override to any other parseable shape, where pre-4c the rune
     * map above silently dropped every pair that was not `Ctrl+<letter>` on
     * BOTH ends. Labels that do not describe ONE press (duals like
     * `Home / End`, sequences, ranges, mouse gestures, prose) have no id to
     * alias from or onto and are skipped here as well as refused at launch by
     * the validator.
     *
     * The derivation mirrors {@see aliasMap()}'s laws: earlier-declared rows
     * win a shared pressed id, and an override equal to the shipped label
     * pairs nothing. Pairs the rune lane already carries appear here too —
     * {@see aliasPress()} consults the rune lane first, so the shipped
     * byte-compat of `Ctrl+<rune>` aliases is untouched.
     *
     * @return array<string, string>
     */
    private static function chordAliasMap(): array
    {
        if (self::$chordAliasMemo !== null) {
            return self::$chordAliasMemo;
        }

        $pairs = [];
        foreach (self::effective() as $row) {
            if (!isset(self::$overrides[$row->id])) {
                continue;
            }
            $pressed = $row->chord();
            $shipped = self::byId($row->id)?->chord();
            if ($pressed === null || $shipped === null || $pressed === $shipped) {
                continue;
            }
            $pairs[$pressed] ??= $shipped;
        }

        return self::$chordAliasMemo = $pairs;
    }

    /**
     * Memo of the INERT chord set — the shipped chords a suppression has
     * vacated with nobody left to answer them. Null means "not yet derived";
     * {@see useOverrides()} clears it.
     *
     * @var array<string, true>|null
     */
    private static ?array $inertChordMemo = null;

    /**
     * Chord ids that dispatch to NOTHING because every row shipping one has
     * been unbound by the setting (plan_comparison TUI-4b). Derived from the
     * RAW rows in both directions: a chord still shipped by a live row is NOT
     * inert — pressing it dispatches that row, which is precisely how
     * unbinding `chat.history-search` hands the dual claim `Ctrl+G` back to
     * the pane shell's Broadcast instead of silencing the key.
     *
     * @return array<string, true>
     */
    private static function inertChords(): array
    {
        if (self::$inertChordMemo !== null) {
            return self::$inertChordMemo;
        }

        $inert = [];
        if (self::$suppressed !== []) {
            $live = [];
            $vacated = [];
            foreach (self::all() as $binding) {
                $id = $binding->chord();
                if ($id === null) {
                    continue;
                }
                if (isset(self::$suppressed[$binding->id])) {
                    $vacated[$id] = true;
                    continue;
                }
                $live[$id] = true;
            }
            foreach (array_keys($vacated) as $id) {
                if (!isset($live[$id])) {
                    $inert[$id] = true;
                }
            }
        }

        return self::$inertChordMemo = $inert;
    }

    /**
     * The keystroke funnel the `keybindings` setting rides — the ONE place a
     * pressed chord is translated to the chord it dispatches AS
     * ({@see \SugarCraft\Code\App\App::handleKey()}; ISS-047, rv5b, and
     * plan_comparison TUI-4c for the chord-shape widening).
     *
     * Three consults, in order:
     *
     * 1. the RUNE lane — a `Ctrl+<char>` press whose lowercased rune an
     *    override borrowed for another binding's bare `Ctrl+<rune>` row;
     *    the press is rebuilt keeping its own modifier flags, byte-identical
     *    to the pre-4c funnel ({@see shippedRuneFor()});
     * 2. the CHORD lane — any press whose canonical id
     *    ({@see KeyBinding::pressId()}) an override points at a binding
     *    shipped with a different parseable chord; the press is rebuilt as
     *    the SHIPPED chord, `Alt+Enter` and `Ctrl+Tab` and `F10` included;
     * 3. SUPPRESSION ({@see inertChords()}, TUI-4b) — a press whose chord
     *    every shipping row has unbound is rewritten to
     *    {@see UNBOUND_SENTINEL}, a rune no handler can name, so the key
     *    does nothing anywhere rather than falling through to ordinary
     *    typing.
     *
     * Null answers an unaliased, un-suppressed press: dispatch continues
     * unchanged.
     */
    public static function aliasPress(KeyMsg $msg): ?KeyMsg
    {
        if (self::$overrides === [] && self::$suppressed === []) {
            return null;
        }

        if ($msg->type === KeyType::Char && $msg->ctrl) {
            $shipped = self::shippedRuneFor($msg->rune);
            if ($shipped !== null) {
                return new KeyMsg(KeyType::Char, $shipped, $msg->alt, $msg->ctrl, $msg->shift);
            }
        }

        $pressed = KeyBinding::pressId($msg);
        $target = self::chordAliasMap()[$pressed] ?? null;
        if ($target !== null) {
            return KeyBinding::keyMsgFromId($target);
        }

        return isset(self::inertChords()[$pressed])
            ? new KeyMsg(KeyType::Char, self::UNBOUND_SENTINEL, ctrl: true)
            : null;
    }

    /**
     * `Ctrl+<rune>` chords the pane SHELL answers.
     *
     * Includes dormant rows on purpose: an unclaimed chord does not become
     * inert, it falls through to `Chat`'s generic `KeyType::Char` arm and
     * types its own letter into the input box.
     *
     * @return list<string>
     */
    public static function shellCtrlRunes(): array
    {
        return self::ctrlRunesOf(self::CONTEXT_SHELL);
    }

    /**
     * `Ctrl+<rune>` chords the CHAT content model owns while the pane shell is
     * not itself driving the keyboard.
     *
     * In an ordinary pane that is "always": the shell claims none of these. The
     * exception is {@see chatCtrlRunesYieldedToShell()}, which is a strict
     * subset of this list rather than a hole in it.
     *
     * @return list<string>
     */
    public static function chatCtrlRunes(): array
    {
        return self::ctrlRunesOf(self::CONTEXT_CHAT);
    }

    /**
     * The chat chords the pane shell takes BACK while one of its own
     * keyboard-owning views is up — the F10 menu, `Pane::Agents`' full-pane
     * dashboard, an open skill picker.
     *
     * TWO conditions, both required:
     *
     * 1. the chord's only effect is a Chat overlay those views bury and whose
     *    own keys (`↑`/`↓`/`Enter`) they claim, so opening it there puts up a
     *    modal the user can neither see nor move; AND
     * 2. the shell's own `KeyboardHandler::handleCtrl()` answers the chord
     *    there either with a NO-OP, so taking it back means "nothing
     *    happens" — or with a LIVE shell feature the owning view is itself
     *    about, so taking it back means "the thing that chord did before this
     *    row existed happens", exactly as it does for a user who never
     *    learned the new binding. A rebind in the second polity must be
     *    declared at its row; it is what makes a shared chord survivable
     *    rather than silently stolen.
     *
     * `Ctrl+R` is the no-op polity's row. Condition 1, measured with the yield
     * lifted, in `Pane::Agents` with two stored sessions: the picker opens,
     * `Down` does not move its highlight, `Enter` switches the dashboard to
     * Peek mode instead of resuming, and only leaving the pane (`Esc`/`q`)
     * makes it drivable. Nothing about that is specific to the picker — the
     * claim layer decides before `Chat` sees the key, so it holds for whatever
     * overlay `Chat` has open, which the `Ctrl+P` rows below demonstrate
     * directly. Condition 2: `handleCtrl('r')` falls through to its `default`
     * arm, so the shell answers the yielded chord with `[$app, null]`.
     *
     * `Ctrl+G` (plan_comparison TUI-2) is the rebind polity's first and only
     * row: condition 1 holds of the history search the same way it holds of
     * the picker, and `handleCtrl('g')` answers the chord with `GroupInputCmd`
     * — Broadcast — which is a live feature precisely in the views that own
     * the keyboard there (the Agents dashboard IS the batch). Not yielding
     * it, measured against the same drift fixture, deletes Broadcast outright:
     * `chatOwns()` claims every chat rune in every ordinary pane, so the
     * shell arm would become unreachable everywhere. The dual claim is
     * disclosed at the row, in the README's Keys section, and pinned per
     * polity by `KeyboardHandlerTest::testEveryYieldedChordIsAnsweredByANoOp()`
     * and its rebind sibling.
     *
     * `Ctrl+P` is absent because it fails condition **2**, not condition 1.
     * Measured by driving `KeyboardHandler::handle('ctrl+p')` in all three
     * states and feeding the result to
     * {@see \SugarCraft\Code\App\App::consumeShellCmd()}: the shell answers
     * with `ProviderSelectCmd`, which `consumeShellCmd()` runs as `/model`,
     * opening the palette in `providers` mode. Yielding `p` would therefore
     * not swallow the chord — it would rebind `Ctrl+P` to the model switcher
     * in precisely the states where an overlay cannot be seen, which is worse
     * than what it does now.
     * {@see \SugarCraft\Code\Tests\Tui\KeyboardHandlerTest::testEveryYieldedChordIsAnsweredByANoOp()}
     * makes condition 2 a property of the derived set rather than a claim
     * about one row.
     *
     * ── the ghost this left open (trackers #83/#85, E12) — now stood down ──
     *
     * Condition 1 DID hold for `Ctrl+P`, which is why the chord being
     * un-yielded was never the same as nothing being wrong. Measured at
     * 100×30 with the palette opened by `Ctrl+P` — or by `Ctrl+K`, which the
     * shell translates into the same keystroke, so both doors led to the same
     * room and neither was a way out of it: `Pane::Agents` set
     * `Chat::palette()` while painting NO palette
     * (`Tui\Renderer::renderAgentDashboard()` replaces the whole content
     * band, so the hosted chat's frame — overlay and all — is not drawn) and
     * `Down` moved the dashboard selection; an open skill picker or F10 menu
     * DID paint the palette, but `Down` drove the picker's highlight or the
     * menu instead. The chord left a ghost behind — invisible AND undrivable
     * in the agent view, painted-but-undrivable behind the other two states,
     * revealed the moment the user left.
     *
     * The ghost is closed by two routes, neither a claim-set change (which
     * measures worse, as above). The STAND-DOWN route:
     * {@see \SugarCraft\Code\Tui\KeyboardHandler::paletteStandsDown()} makes
     * the chord a true no-op while the keyboard-owning shell views are up —
     * nothing opens, and nothing waits on the other side of the exit. The
     * ADOPTION route, for a palette already open when some OTHER door handed
     * the keyboard over (Tab, the agents toggle, F10, the skill picker): the
     * shared choke point {@see \SugarCraft\Code\App\App::delegateToChat()}
     * closes the abandoned palette on the next fall-through keystroke
     * ({@see \SugarCraft\Code\Tui\KeyboardHandler::paletteIsAbandoned()},
     * E666), and since E682 the composite no longer PAINTS what the keyboard
     * is not driving —
     * {@see \SugarCraft\Code\Renderer::setPaletteAbandoned()}
     * ({@see \SugarCraft\Code\App\App::view()}) drops the abandoned palette
     * from the shell frame, so the menu and picker states are no longer
     * painted-but-undrivable while the closure waits for its keystroke. The
     * full COMPOSITE route — the shell painting a hosted overlay over its
     * full-pane views so the chord becomes LIVE there — remains open as its
     * own layout item, recorded on the E12 entry in
     * docs/plans/crush_code_hardening_backlog.md.
     * {@see \SugarCraft\Code\Tests\Tui\KeyboardHandlerTest::testTheAgentViewTakesAPaletteItNeitherPaintsNorDrives()}
     * pinned the ghost; it now pins the stand-down.
     *
     * @return list<string>
     */
    public static function chatCtrlRunesYieldedToShell(): array
    {
        if (self::$yieldedRuneMemo !== null) {
            return self::$yieldedRuneMemo;
        }

        $runes = [];
        foreach (self::all() as $binding) {
            if ($binding->context !== self::CONTEXT_CHAT || !$binding->yieldsToShell()) {
                continue;
            }
            if (isset(self::$suppressed[$binding->id])) {
                continue; // an unbound chord yields nothing (TUI-4b)
            }
            $rune = $binding->ctrlRune();
            if ($rune !== null && !in_array($rune, $runes, true)) {
                $runes[] = $rune;
            }
        }

        return self::$yieldedRuneMemo = $runes;
    }

    /**
     * Memo of the derived rune sets, keyed by context.
     *
     * The rows are compile-time data ({@see all()} is nine literal arrays with
     * no external input, on an all-static `final` class that is never
     * instantiated); what moves them is the `keybindings` suppression set
     * (plan_comparison TUI-4b), and {@see useOverrides()} clears these memos
     * for exactly that reason — each derivation is a pure function of the
     * rows MINUS the registered suppressions, and within one registration it
     * cannot go stale.
     *
     * What the hot path asks for, MEASURED rather than counted off the call
     * sites. Counting off the call sites got it wrong in both directions,
     * because PHP short-circuits two of the reads away before they happen.
     *
     * Domain of every figure below: one COLD keypress each — both memos
     * cleared, one {@see \SugarCraft\Code\Tui\KeyboardHandler::handleKeyMsg()}
     * call, the populated memo slots counted afterwards. PHP 8.3.6.
     *
     * | keypress                              | derivations |
     * |---------------------------------------|-------------|
     * | any non-`Ctrl` key (`a`, `Enter`)     | 0           |
     * | `Ctrl+R` in an ordinary pane          | 1           |
     * | `Ctrl+N` in `Pane::Agents`            | 1           |
     * | `Ctrl+N`/`Ctrl+Z` in an ordinary pane | 2           |
     * | `Ctrl+R`/`Ctrl+W` in `Pane::Agents`   | 2           |
     *
     * Ordinary typing costs NOTHING, which is the half the call-site count
     * overstated: `chatOwns()` bails at `!$msg->ctrl ||` before reading
     * {@see chatCtrlRunes()}, and `claims()` bails at `$msg->ctrl &&` before
     * reading {@see shellCtrlRunes()}.
     *
     * TWO is the ceiling, and three is structurally impossible rather than
     * merely unobserved — the half the call-site count understated:
     * {@see shellCtrlRunes()} is read only when `shellOwnsKeyboard()` is FALSE
     * (`claims()` returns before reaching that read otherwise), and
     * {@see chatCtrlRunesYieldedToShell()} only when it is TRUE. The two reads
     * are mutually exclusive. Swept exhaustively over 2 menu states × 13 panes ×
     * 95 printable runes × Ctrl on/off = 4940 keypresses: 2470 derive nothing,
     * 1306 derive one set, 1164 derive two, none derive three. (The prose read
     * "10 panes … 3800" long after the eleventh case made the sweep 4180, and
     * "12 panes … 4560" after the thirteenth made it 4940; `chat.detach-agents`
     * moved the split again, and the figures are restated from the measured
     * run.)
     *
     * That sweep visits the panes at their DEFAULT sub-state, and a sub-state is
     * not neutral here: opening the skill picker in `Pane::Skills` flips
     * `KeyboardHandler::shellOwnsKeyboard()`, which is the very predicate
     * choosing which set derives (`ctrl+r` there goes `{Chat}` → `{Chat,
     * YIELDED}`). So the same rune × Ctrl sweep is run again over a CORPUS of 8
     * keyboard-owning sub-states = 1520 more keypresses: 760 derive nothing, 664
     * derive one, 96 derive two, none derive three. A corpus, not an
     * enumeration: it covers `AgentViewMode` exhaustively but the agent view's
     * selection index only at -1 and 0, two skill options, and the menu strip's
     * first menu — `KeyboardHandlerTest::keyboardOwningSubStates()` states that
     * boundary, and its `assertCount(8, …)` pins the corpus SIZE, not that 8 is
     * how many such sub-states exist. Both distributions are
     * properties of THIS row set — add a `Ctrl+<rune>` row and they move. The
     * ceiling of two is the part that belongs to the routing rule.
     *
     * So the yielded set is NOT asked for on the same keypresses as the other
     * two — it is asked for on precisely their COMPLEMENT. It still earns a
     * memo of its own ({@see $yieldedRuneMemo}) on a hot path of its own:
     * inside the shell's three keyboard-owning views every chat `Ctrl+<rune>`
     * chord derives it, and un-memoised each of those presses walks
     * {@see all()}.
     *
     * Cost on the host this lane ran on (PHP 8.3.6; 2k iterations cold, 200k
     * warm): the two derivations with the memos cleared each iteration
     * **49.6µs**, the same two lookups memoised **0.21µs**, one {@see all()}
     * walk **19.8µs**. The absolute figures are this machine's; the ratio is
     * the reason. Irrelevant at typing speed either way, but this is the hot
     * path and the const arrays this table replaced cost nothing.
     *
     * `KeyboardHandlerTest::testTheHotPathNeverDerivesMoreThanTwoRuneSets()` is
     * what keeps this accounting from drifting back into prose: it re-measures
     * the table rows and re-runs both sweeps, the 4940 and the 1520.
     *
     * @var array<string, list<string>>
     */
    private static array $ctrlRuneMemo = [];

    /**
     * Memo of {@see chatCtrlRunesYieldedToShell()}, which cannot share
     * {@see $ctrlRuneMemo}: that map is keyed by context, and this set is a
     * FILTERED view of one context rather than a context of its own. Null
     * (not `[]`) means "not yet derived" — the derived set being empty is a
     * legitimate answer, so `[]` cannot double as the "not yet" marker.
     *
     * Not "rebuilt on every keypress": rebuilt on every chat `Ctrl+<rune>`
     * chord pressed inside one of the shell's keyboard-owning views, which is
     * the complement of the keypresses the other two sets serve. See
     * {@see $ctrlRuneMemo} for the measured distribution and its domain.
     *
     * @var list<string>|null
     */
    private static ?array $yieldedRuneMemo = null;

    /**
     * @return list<string>
     */
    private static function ctrlRunesOf(string $context): array
    {
        if (isset(self::$ctrlRuneMemo[$context])) {
            return self::$ctrlRuneMemo[$context];
        }

        $runes = [];
        foreach (self::all() as $binding) {
            if ($binding->context !== $context) {
                continue;
            }
            if (isset(self::$suppressed[$binding->id])) {
                continue; // TUI-4b: an unbound chord claims nothing — that is the shell-regain leg
            }
            $rune = $binding->ctrlRune();
            if ($rune !== null && !in_array($rune, $runes, true)) {
                $runes[] = $rune;
            }
        }

        return self::$ctrlRuneMemo[$context] = $runes;
    }

    /**
     * @return list<KeyBinding>
     */
    private static function chat(): array
    {
        $c = self::CONTEXT_CHAT;

        return [
            KeyBinding::new('chat.send', 'Enter', Lang::t('keys.chat.send'), $c),
            // Roadmap 1.C-3 (D6): mid-turn, Enter steers the running turn (the
            // agent reads it at its next step) and Tab queues it for after.
            KeyBinding::new('chat.steer', 'Enter', Lang::t('keys.chat.steer'), $c),
            KeyBinding::new('chat.queue', 'Tab', Lang::t('keys.chat.queue'), $c),
            KeyBinding::new('chat.newline', 'Alt+Enter', Lang::t('keys.chat.newline'), $c),
            // The one newline chord every terminal can send.
            KeyBinding::new('chat.newline-any-terminal', 'Ctrl+J', Lang::t('keys.chat.newline-any-terminal'), $c),
            KeyBinding::new('chat.slash-menu', '↑ / ↓', Lang::t('keys.chat.slash-menu'), $c),
            // Declared in the SAME round the keystroke went live (W4), unlike
            // the editing rows below: without it the reference said Tab
            // "focuses the next pane" full stop, and the completion the user
            // asked for was invisible to the only in-app key list there is.
            KeyBinding::new('chat.slash-complete', 'Tab', Lang::t('keys.chat.slash-complete'), $c),
            // Audit 15b-15: the second thing a bare Tab completes, on the same
            // shell-yield contract (Chat::mentionOwnsTab()).
            KeyBinding::new('chat.mention-complete', 'Tab', Lang::t('keys.chat.mention-complete'), $c),
            KeyBinding::new('chat.recall', '↑', Lang::t('keys.chat.recall'), $c),
            KeyBinding::new('chat.recall-next', '↓', Lang::t('keys.chat.recall-next'), $c),
            KeyBinding::new('chat.accept-suggestion', '→', Lang::t('keys.chat.accept-suggestion'), $c),
            // ── the draft's own editing keyboard ─────────────────────────
            //
            // Everything from here to `chat.space` is answered by the draft
            // editor (`sugar-forms`' TextArea, wired in Phase 3
            // item 1). Every row here except `chat.backspace` and
            // `chat.word-delete` was declared in the round AFTER the keystroke
            // it describes went live, which is the gap
            // `ChatInputCursorTest::testEveryDelegatedKeyTypeIsDisclosedInTheReference()`
            // now closes: it fails if the next one arrives the same way.
            KeyBinding::new('chat.backspace', 'Backspace', Lang::t('keys.chat.backspace'), $c),
            KeyBinding::new('chat.delete-forward', 'Delete', Lang::t('keys.chat.delete-forward'), $c),
            KeyBinding::new('chat.cursor', '← / →', Lang::t('keys.chat.cursor'), $c),
            // Labelled with the ALT spelling, and the Ctrl one carried as the
            // alternate, because of what reads this field: KeyBinding::ctrlRune()
            // takes the single-character tail of any `Ctrl+…` label as a RUNE
            // and hands it to chatCtrlRunes(), a set KeyboardHandler compares
            // against KeyMsg::$rune. An arrow never arrives as a rune, so a
            // `Ctrl+←` label would put a member in that claim set that nothing
            // can ever match. Both spellings are driven either way — the
            // `(or …)` form is what KeyBindingDriftTest presses.
            KeyBinding::new('chat.word-motion', 'Alt+← / Alt+→', Lang::t('keys.chat.word-motion'), $c),
            KeyBinding::new('chat.line-ends', 'Home / End', Lang::t('keys.chat.line-ends'), $c),
            KeyBinding::new('chat.draft-rows', '↑ / ↓', Lang::t('keys.chat.draft-rows'), $c),
            KeyBinding::new('chat.word-delete', 'Ctrl+W', Lang::t('keys.chat.word-delete'), $c),
            KeyBinding::new('chat.word-delete-back', 'Ctrl+Backspace', Lang::t('keys.chat.word-delete-back'), $c),
            KeyBinding::new('chat.word-delete-forward', 'Ctrl+Delete', Lang::t('keys.chat.word-delete-forward'), $c),
            KeyBinding::new('chat.space', 'Ctrl+Space', Lang::t('keys.chat.space'), $c),
            KeyBinding::new('chat.page', 'PgUp / PgDn', Lang::t('keys.chat.page'), $c),
            // End is a draft key (`chat.line-ends`), and any draft key pulls a
            // scrolled-back transcript down again. Its own row, because it is
            // the key the status bar's scroll readout names.
            KeyBinding::new('chat.newest', 'End', Lang::t('keys.chat.newest'), $c),
            KeyBinding::new('chat.palette', 'Ctrl+P', Lang::t('keys.chat.palette'), $c),
            KeyBinding::new('chat.tool-output', 'Ctrl+O', Lang::t('keys.chat.tool-output'), $c),
            // C-TUI-3.e: the one-key verbose dial. Same `expandToolOutput`
            // key the settings view writes, but in one keystroke, on the
            // session tier — nothing lands on disk.
            KeyBinding::new('chat.verbose-toggle', 'Alt+O', Lang::t('keys.chat.verbose-toggle'), $c),
            // v2:a11y-F1 (fix1021): the row cursor. `Ctrl+O` alone could only
            // ever NAME the newest row; a click could name any. This chord
            // moves a keyboard cursor over the transcript's collapsible rows
            // without toggling, and `Ctrl+O` (or Enter semantics aside) then
            // expands exactly the focused row. Routed by the App gate, not a
            // Chat arm — the cursor is shell state, like the walk.
            KeyBinding::new('chat.tool-row', 'Ctrl+F', Lang::t('keys.chat.tool-row'), $c),
            // rv-a11y (2026-10-14 review): the classic terminal refresh chord.
            // The diff renderer repaints only changed rows, so bytes a kernel
            // message or a child process smeared over the frame used to stick
            // until a resize forced the reset. Ctrl+L clears and repaints on
            // demand (Chat::update()'s ctrl-'l' arm).
            KeyBinding::new('chat.repaint', 'Ctrl+L', Lang::t('keys.chat.repaint'), $c),
            // Audit 15b-15: a terminal pastes text only, so the clipboard's
            // IMAGE is read through the platform tool (Support\ClipboardImage).
            KeyBinding::new('chat.paste-image', 'Ctrl+V', Lang::t('keys.chat.paste-image'), $c),
            KeyBinding::new(
                'chat.session-picker',
                'Ctrl+R',
                Lang::t('keys.chat.session-picker'),
                $c,
                yieldsToShellReason: 'The picker is painted by Chat and driven by ↑/↓/Enter, all three '
                    . 'of which the shell\'s own keyboard-owning views take — so opening it from one of '
                    . 'them puts up a modal the user can neither see nor move. The shell swallows the '
                    . 'chord there instead, which is what it did before this table derived the claim '
                    . 'sets. See chatCtrlRunesYieldedToShell() for why Ctrl+P is not treated the same.',
            ),
            // The Ctrl+G reverse history search (plan_comparison TUI-2, owner
            // ruling R10: Ctrl+R was already taken by the session picker above).
            // The chord is SHARED with shell.group-input — the Broadcast door —
            // and yields to it exactly where Ctrl+R yields, while a shell view
            // owns the keyboard. The difference, declared in
            // chatCtrlRunesYieldedToShell(): the picker's chord is swallowed
            // there because the shell answers it with nothing; this one is
            // given BACK because the shell answers it with Broadcast, the live
            // feature that state exists to drive. In every ordinary pane the
            // chord opens the search, and Broadcast keeps its dashboard, its
            // strip door and its menu states.
            KeyBinding::new(
                'chat.history-search',
                'Ctrl+G',
                Lang::t('keys.chat.history-search'),
                $c,
                yieldsToShellReason: 'While one of the shell\'s keyboard-owning views is up the shell '
                    . 'keeps this chord for shell.group-input (Broadcast), the live agent feature that '
                    . 'state is about; the search it would open is painted by the chat those views '
                    . 'cover. See chatCtrlRunesYieldedToShell() for the dual-claim rule this is the '
                    . 'first instance of.',
            ),
            KeyBinding::new('chat.agents', 'Ctrl+A', Lang::t('keys.chat.agents'), $c, command: 'agents'),
            // C-AGT-4.b: the PRIMARY-agent cycle, beside the roster command
            // it complements — Ctrl+A lists the agents, Alt+A picks one to
            // run the session as, between turns.
            KeyBinding::new('chat.agent-cycle', 'Alt+A', Lang::t('keys.chat.agent-cycle'), $c),
            KeyBinding::new('chat.session-cycle', 'Ctrl+Tab', Lang::t('keys.chat.session-cycle'), $c),
            KeyBinding::new('chat.session-cycle-prev', 'Ctrl+Shift+Tab', Lang::t('keys.chat.session-cycle-prev'), $c),
            // The way through a terminal or tmux that sends Ctrl+Tab as Tab.
            KeyBinding::new('chat.session-slot', 'Alt+1…9', Lang::t('keys.chat.session-slot'), $c),
            // The reference's OWN keys (Esc/Enter/q to close, ↑↓/PgUp/PgDn to
            // scroll, and the second "?" that closes it while typing a literal
            // "?" so a message beginning with one is still composable) are not
            // rows here: they are painted in the box's own footer by
            // Renderer::renderKeyHelp(), because they apply only while that
            // screen is up and this table describes the keyboard behind it.
            // Chat::handleKeyHelpKey() is where they live and why.
            KeyBinding::new('chat.keys', '?', Lang::t('keys.chat.keys'), $c),
            // Roadmap 1.C-4a: on an engine turn that reports its steps the
            // first Esc asks for a soft stop at the step boundary, and any
            // later Esc cancels hard; a turn with no steps keeps Esc Esc.
            // 1.C-4b: that first Esc also stops the call running right now
            // (`cancel_tool`) instead of waiting for it to finish.
            KeyBinding::new('chat.stop', 'Esc', Lang::t('keys.chat.stop'), $c),
            KeyBinding::new('chat.cancel', 'Esc Esc', Lang::t('keys.chat.cancel'), $c),
            // C-TUI-3.d: the same two-beat, answered the OTHER way — both
            // presses while idle, empty draft, opens the message picker.
            KeyBinding::new('chat.message-picker', 'Esc Esc', Lang::t('keys.chat.message-picker'), $c),
            // Mid-turn, every foreground `Task` run of the turn is asked to
            // move to a background session; each Task call returns at once
            // and the turn goes on. Answered by App::delegateToChat(), not a
            // Chat arm — the request and its status-line answer are the
            // shell's. The session picker keeps its own Ctrl+B (picker.branch):
            // the App gate yields while the picker is open.
            KeyBinding::new('chat.detach-agents', 'Ctrl+B', Lang::t('keys.chat.detach-agents'), $c),
            // The run list; its own keys are the `Run list` rows. From a blank
            // prompt the bare arrow opens it.
            KeyBinding::new('chat.runs-list', '↓', Lang::t('keys.chat.runs-list'), $c),
            KeyBinding::new('chat.agents-strip', 'Alt+↓', Lang::t('keys.chat.agents-strip'), $c),
            // Roadmap 5.7-1 (decision D8): Shift+Tab stays `shell.pane-prev`.
            KeyBinding::new('chat.plan-mode', 'Alt+M', Lang::t('keys.chat.plan-mode'), $c),
            // C-TUI-6.m: `Alt+V` toggles one voice take — record, then the
            // same chord stops it and the transcript lands at the caret,
            // never sent. Ctrl+V stays `chat.paste-image`; a Mac Option key
            // that delivers `√` instead (C-TUI-7.b) is served by re-chording
            // THIS id through the `keybindings` setting.
            KeyBinding::new('chat.voice', 'Alt+V', Lang::t('keys.chat.voice'), $c),
            // G-14: one press interrupts the turn / clears a dirty draft
            // (journaled, Up recalls it); a second press within two seconds
            // quits. E744: with a draft selection held this chord COPIES first
            // and the next press arms (Chat's Ctrl+C arm). The nuance stays out of the
            // description — renderKeyHelp() clips long text and KeyHelpTest
            // demands every row paint in full — and lives in the README table.
            KeyBinding::new('chat.quit', 'Ctrl+C', Lang::t('keys.chat.quit'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function shell(): array
    {
        $c = self::CONTEXT_SHELL;

        return [
            // The Tab pair cycles focus over the DOCKED frame — the panes
            // actually on screen, in left-to-right, stack-top-to-bottom order
            // (`App::paneCycleOrder()`), not the fixed six-pane strip these
            // rows promised before pane docking L2. The old pane-next text
            // carried the completion exception as prose ("unless a \"/\" popup
            // is open"); under L2 the exception is structural — completion is
            // answered by `chat.slash-complete` only while chat itself holds
            // focus, so the row no longer needs to say it, and a dock pane's
            // Tab cycles even with the popup open.
            KeyBinding::new('shell.pane-next', 'Tab', Lang::t('keys.shell.pane-next'), $c),
            KeyBinding::new('shell.pane-prev', 'Shift+Tab', Lang::t('keys.shell.pane-prev'), $c),
            KeyBinding::new('shell.menu', 'F10', Lang::t('keys.shell.menu'), $c),
            KeyBinding::new('shell.pane-chat', 'Esc', Lang::t('keys.shell.pane-chat'), $c),
            // Enter keeps its chat meaning (send) everywhere it had it; this
            // row is the one new door: with a dockable pane focused and the
            // draft empty, Enter opens the palette, which is how a read-only
            // list pane (Files, Tools, Skills) reaches the commands. The
            // Settings pane's door is the settings view instead (next row);
            // the Agents dashboard answers Enter itself.
            KeyBinding::new(
                'shell.pane-palette',
                'Enter',
                Lang::t('keys.shell.pane-palette'),
                $c,
            ),
            KeyBinding::new(
                'shell.settings-open',
                'Enter',
                Lang::t('keys.shell.settings-open'),
                $c,
            ),
            KeyBinding::new('shell.new-session', 'Ctrl+N', Lang::t('keys.shell.new-session'), $c),
            KeyBinding::new('shell.palette', 'Ctrl+K', Lang::t('keys.shell.palette'), $c),
            KeyBinding::new('shell.skills', 'Ctrl+S', Lang::t('keys.shell.skills'), $c),
            KeyBinding::new('shell.settings', 'Ctrl+,', Lang::t('keys.shell.settings'), $c),
            // P-D3: GroupInputCmd became the Agent View composer's broadcast.
            KeyBinding::new('shell.group-input', 'Ctrl+G', Lang::t('keys.shell.group-input'), $c),
            // P-TABS.g: the vertical Sessions pane (the window list in docked
            // form) toggles without reaching for the menu; the horizontal
            // strip and the deck itself stay mouse- and Tab-driven.
            KeyBinding::new('sessions.toggle', 'Alt+S', Lang::t('keys.sessions.toggle'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function palette(): array
    {
        $c = self::CONTEXT_PALETTE;

        return [
            KeyBinding::new('palette.move', '↑ / ↓', Lang::t('keys.palette.move'), $c),
            KeyBinding::new('palette.run', 'Enter', Lang::t('keys.palette.run'), $c),
            KeyBinding::new('palette.filter', 'any text', Lang::t('keys.palette.filter'), $c),
            // Its own row rather than "Backspace erases" tacked onto the one
            // above: a key named in a description outside the `(or …)` form is
            // a promise the drift test cannot read back and therefore never
            // presses — the whole failure mode this table exists to close.
            KeyBinding::new('palette.erase', 'Backspace', Lang::t('keys.palette.erase'), $c),
            KeyBinding::new('palette.clear', 'Ctrl+U', Lang::t('keys.palette.clear'), $c),
            KeyBinding::new('palette.close', 'Esc', Lang::t('keys.palette.close'), $c),
        ];
    }

    /**
     * The session list's keys (Appendix P §3.2).
     *
     * The row actions are bare letters, so `/` opens the filter rather than
     * typing filtering: that is what keeps `k`/`j` moving the highlight. Inside
     * the filter the letters are text, so rename, delete and pin also answer
     * to a `Ctrl+` alias there — the `(or …)` asides below, which the drift
     * test presses too. Those aliases live in this context only:
     * {@see chatCtrlRunes()} and {@see shellCtrlRunes()} never read it, so the
     * rune-sweep figures documented on {@see $ctrlRuneMemo} do not move.
     *
     * @return list<KeyBinding>
     */
    private static function picker(): array
    {
        $c = self::CONTEXT_PICKER;

        return [
            KeyBinding::new('picker.move', '↑ / ↓', Lang::t('keys.picker.move'), $c),
            KeyBinding::new('picker.resume', 'Enter', Lang::t('keys.picker.resume'), $c),
            KeyBinding::new('picker.preview', 'Space', Lang::t('keys.picker.preview'), $c),
            KeyBinding::new('picker.filter', '/', Lang::t('keys.picker.filter'), $c),
            KeyBinding::new('picker.rename', 'r', Lang::t('keys.picker.rename'), $c),
            KeyBinding::new('picker.delete', 'd', Lang::t('keys.picker.delete'), $c),
            KeyBinding::new('picker.delete-children', 'D', Lang::t('keys.picker.delete-children'), $c),
            KeyBinding::new('picker.pin', 'p', Lang::t('keys.picker.pin'), $c),
            KeyBinding::new('picker.fork', 'f', Lang::t('keys.picker.fork'), $c),
            KeyBinding::new('picker.archive', 'x', Lang::t('keys.picker.archive'), $c),
            KeyBinding::new('picker.unarchive', 'u', Lang::t('keys.picker.unarchive'), $c),
            KeyBinding::new('picker.archived', 'a', Lang::t('keys.picker.archived'), $c),
            KeyBinding::new('picker.children', 'Tab', Lang::t('keys.picker.children'), $c),
            KeyBinding::new('picker.branch', 'Ctrl+B', Lang::t('keys.picker.branch'), $c),
            KeyBinding::new('picker.close', 'Esc', Lang::t('keys.picker.close'), $c),
        ];
    }

    /**
     * The `/new` folder picker's keys ({@see \SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker}).
     * Its letters (`k`/`j`, `h`/`l`, `q`) are unadvertised aliases; the rows
     * name the keys every terminal has.
     *
     * @return list<KeyBinding>
     */
    private static function dirPicker(): array
    {
        $c = self::CONTEXT_DIRPICKER;

        return [
            KeyBinding::new('dirpicker.move', '↑ / ↓', Lang::t('keys.dirpicker.move'), $c),
            KeyBinding::new('dirpicker.enter', 'Enter', Lang::t('keys.dirpicker.enter'), $c),
            KeyBinding::new('dirpicker.open', '→', Lang::t('keys.dirpicker.open'), $c),
            KeyBinding::new('dirpicker.up', 'Backspace', Lang::t('keys.dirpicker.up'), $c),
            KeyBinding::new('dirpicker.parent', '←', Lang::t('keys.dirpicker.parent'), $c),
            KeyBinding::new('dirpicker.hidden', '.', Lang::t('keys.dirpicker.hidden'), $c),
            KeyBinding::new('dirpicker.path', '/', Lang::t('keys.dirpicker.path'), $c),
            KeyBinding::new('dirpicker.filter', 'f', Lang::t('keys.dirpicker.filter'), $c),
            KeyBinding::new('dirpicker.start', 's', Lang::t('keys.dirpicker.start'), $c),
            KeyBinding::new('dirpicker.close', 'Esc', Lang::t('keys.dirpicker.close'), $c),
        ];
    }

    /**
     * The prompt's keys.
     *
     * A permission prompt only answers to a letter while it is ARMED, and one
     * keystroke that is not an answer disarms it
     * ({@see \SugarCraft\Code\Permissions\PermissionPromptStage}), so
     * `Enter` is a live binding of its own rather than an inert key. `a`
     * answers at once — the confirm box it once raised is gone, and the modal's
     * `a` row names what it remembers before the key is pressed — and `e`
     * edits that scope first.
     *
     * @return list<KeyBinding>
     */
    private static function permission(): array
    {
        $c = self::CONTEXT_PERMISSION;

        return [
            KeyBinding::new('permission.once', 'y', Lang::t('keys.permission.once'), $c),
            // "Calls like this one", not "this call" or "every call to this
            // tool": a grant is remembered as a PATTERN on both tool paths
            // (Permissions\SessionPermissionMemo — `git status` grants
            // `Bash(git status *)`, a pipeline each segment, an edit that
            // path). It answers at once; the modal's `a` row names the scope.
            KeyBinding::new('permission.always', 'a', Lang::t('keys.permission.always'), $c),
            // A protect-files policy question answers per SUBJECT instead:
            // `a` allows that one file for the session, `d` — pressed twice —
            // allows everything under the matched protected directory. Both
            // are session grants, never written to disk
            // ({@see \SugarCraft\Code\Permissions\PolicyGrantKeys}).
            KeyBinding::new('permission.always_dir', 'd', Lang::t('keys.permission.always_dir'), $c),
            // `p` is `a` with a future: the same scope, also written to the
            // user's `permissionRules` so the next launch answers it too
            // ({@see \SugarCraft\Code\Chat::persistPermissionRules()}). It is
            // offered only where a rule reproduces the grant — a pipeline's
            // per-part scope and an exact-call grant have no rule form — so
            // like `a` on a question that cannot be remembered, `p` is just
            // another key that is not an answer there.
            KeyBinding::new('permission.persist', 'p', Lang::t('keys.permission.persist'), $c),
            // ...and `e` edits that scope before it is remembered.
            KeyBinding::new('permission.edit', 'e', Lang::t('keys.permission.edit'), $c),
            KeyBinding::new('permission.deny', 'n', Lang::t('keys.permission.deny'), $c),
            // R-KEYBIND (1.C-3 wave): refuse with words the model reads, and
            // refuse-and-stop (the turn ends at the step boundary).
            KeyBinding::new('permission.note', 'r', Lang::t('keys.permission.note'), $c),
            KeyBinding::new('permission.stop', 'x', Lang::t('keys.permission.stop'), $c),
            KeyBinding::new('permission.rearm', 'Enter', Lang::t('keys.permission.rearm'), $c),
            // A question taller than its box scrolls (PgUp/PgDn and the wheel
            // too, while it overflows); the arrows never disarm the prompt.
            // Permissions\PermissionScrollKeys holds the rule.
            KeyBinding::new('permission.scroll', '↑ / ↓', Lang::t('keys.permission.scroll'), $c),
            // Roadmap 5.7-2: a question the agent put itself (AskUser) answers
            // by its choices' numbers; the question's own footer names them.
            KeyBinding::new('permission.choice', '1…6', Lang::t('keys.permission.choice'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function agents(): array
    {
        $c = self::CONTEXT_AGENTS;

        // c/r/s went live with P-D3: each becomes an AgentControlMsg for the
        // selected row's run (every running run, for `s`), delivered through
        // the runs' mailboxes — App::consumeShellCmd() names none inert now.
        return [
            KeyBinding::new('agents.move', '↑ / ↓', Lang::t('keys.agents.move'), $c),
            KeyBinding::new('agents.peek', 'Enter', Lang::t('keys.agents.peek'), $c),
            KeyBinding::new('agents.attach', 'Enter', Lang::t('keys.agents.attach'), $c),
            KeyBinding::new('agents.slot', 'Alt+1…9', Lang::t('keys.agents.slot'), $c),
            KeyBinding::new('agents.back', 'Esc', Lang::t('keys.agents.back'), $c),
            KeyBinding::new('agents.quit', 'q', Lang::t('keys.agents.quit'), $c),
            KeyBinding::new('agents.cancel', 'c', Lang::t('keys.agents.cancel'), $c),
            KeyBinding::new('agents.resume', 'r', Lang::t('keys.agents.resume'), $c),
            KeyBinding::new('agents.stop-all', 's', Lang::t('keys.agents.stop-all'), $c),
        ];
    }

    /**
     * The open run list. {@see \SugarCraft\Code\Tui\Runs\RunListKeys} answers
     * these; any other key closes it and lands in the input box.
     *
     * @return list<KeyBinding>
     */
    private static function runList(): array
    {
        $c = self::CONTEXT_RUN_LIST;

        return [
            KeyBinding::new('runs.move', '↑ / ↓', Lang::t('keys.runs.move'), $c),
            KeyBinding::new('runs.page', 'PgUp / PgDn', Lang::t('keys.runs.page'), $c),
            KeyBinding::new('runs.open', 'Enter', Lang::t('keys.runs.open'), $c),
            KeyBinding::new('runs.cancel', 'Ctrl+X c', Lang::t('keys.runs.cancel'), $c),
            KeyBinding::new('runs.dismiss', 'Ctrl+X x', Lang::t('keys.runs.dismiss'), $c),
            KeyBinding::new('runs.back', 'Esc', Lang::t('keys.runs.back'), $c),
        ];
    }

    /**
     * The Agent View (roadmap P-C2, Appendix P §5.5): a delegated run's own
     * transcript in the main area, opened by a click on its live line,
     * `Enter` on the strip, or `Enter` in the dashboard's peek, with the
     * input box as that run's composer (P-D2).
     * {@see \SugarCraft\Code\Tui\KeyboardHandler} answers these; every other
     * key reaches the chat as before.
     *
     * @return list<KeyBinding>
     */
    private static function agentTranscript(): array
    {
        $c = self::CONTEXT_AGENT_TRANSCRIPT;

        return [
            KeyBinding::new('agentview.back', 'Esc', Lang::t('keys.agentview.back'), $c),
            // P-D2: the input box is the agent's composer while its view is
            // open — a draft goes to the run's mailbox (or continues a
            // finished run), never to the main model.
            KeyBinding::new('agentview.send', 'Enter', Lang::t('keys.agentview.send'), $c),
            // P-D3: the view's controls, behind a `Ctrl+X` leader (opencode's
            // chord) — the composer has the plain letters. Read back as
            // two-key sequences by KeyBindingDriftTest; their rune tail is
            // not one character, so they claim no Ctrl rune of their own.
            KeyBinding::new('agentview.cancel', 'Ctrl+X c', Lang::t('keys.agentview.cancel'), $c),
            KeyBinding::new('agentview.pause', 'Ctrl+X p', Lang::t('keys.agentview.pause'), $c),
            KeyBinding::new('agentview.stop-all', 'Ctrl+X s', Lang::t('keys.agentview.stop-all'), $c),
            KeyBinding::new('agentview.open-session', 'Ctrl+X o', Lang::t('keys.agentview.open-session'), $c),
            // P-E3: the run stops at its next tool or step and a background
            // session continues it; its Task call returns at once.
            KeyBinding::new('agentview.background', 'Ctrl+X b', Lang::t('keys.agentview.background'), $c),
            // P-AGENT.b: send the draft now — the mailbox line is delivered
            // as an interrupt, so the step's calls that have not started
            // yet are skipped instead of run ahead of it.
            KeyBinding::new('agentview.interrupt', 'Ctrl+X i', Lang::t('keys.agent-transcript.interrupt'), $c),
            // The steps of an open workflow run; its Alt+N and Alt+P are these with a draft in the box.
            KeyBinding::new('agentview.step', '↑ / ↓', Lang::t('keys.agentview.step'), $c),
            KeyBinding::new('agentview.next', 'Alt+N', Lang::t('keys.agentview.next'), $c),
            KeyBinding::new('agentview.prev', 'Alt+P', Lang::t('keys.agentview.prev'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function skills(): array
    {
        $c = self::CONTEXT_SKILLS;

        return [
            KeyBinding::new('skills.move', '↑ / ↓', Lang::t('keys.skills.move'), $c),
            KeyBinding::new('skills.select', 'Enter', Lang::t('keys.skills.select'), $c),
            KeyBinding::new('skills.close', 'Esc', Lang::t('keys.skills.close'), $c),
        ];
    }

    /**
     * The docked Context box (P-CTX.e). Enter and Space share one ladder
     * forward — collapsed expands, the flat list drills into Messages, a
     * drilled row undrills — and Escape and Left step back down it. The
     * ladder's state decides which beat a press is, so each row names its
     * own beat rather than one ambiguous "toggle" row.
     *
     * @return list<KeyBinding>
     */
    private static function contextPane(): array
    {
        $c = self::CONTEXT_CONTEXT_PANE;

        return [
            KeyBinding::new('contextPane.expand', 'Enter / Space', Lang::t('keys.contextPane.expand'), $c),
            KeyBinding::new('contextPane.drill', 'Enter / Space', Lang::t('keys.contextPane.drill'), $c),
            KeyBinding::new('contextPane.back', 'Esc / ←', Lang::t('keys.contextPane.back'), $c),
        ];
    }

    /**
     * The settings view (roadmap N-P1). Read-only in this phase, so there is no
     * save or reset key — and decision D7 keeps Ctrl+S / Ctrl+R off it in any
     * case, because both are shell chords already (`shell.skills`, the picker).
     * While the search box has focus every printable key types into it; the
     * `(or …)` letters below apply outside it.
     *
     * @return list<KeyBinding>
     */
    private static function settings(): array
    {
        $c = self::CONTEXT_SETTINGS;

        return [
            KeyBinding::new('settings.move', '↑ / ↓', Lang::t('keys.settings.move'), $c),
            KeyBinding::new('settings.category', '← / →', Lang::t('keys.settings.category'), $c),
            KeyBinding::new('settings.search', '/', Lang::t('keys.settings.search'), $c),
            KeyBinding::new('settings.search-keep', 'Enter', Lang::t('keys.settings.search-keep'), $c),
            KeyBinding::new('settings.erase', 'Backspace', Lang::t('keys.settings.erase'), $c),
            KeyBinding::new('settings.close', 'Esc', Lang::t('keys.settings.close'), $c),
            // The editor's own keys (W4-g built the save door; decision D7:
            // plain letters, no Ctrl+S / Ctrl+R). `s` and `y` are answered by
            // the shell (App::settingsShellKey()), which holds the writer.
            KeyBinding::new('settings.edit', 'Enter', Lang::t('keys.settings.edit'), $c),
            KeyBinding::new('settings.stage', 'Enter', Lang::t('keys.settings.stage'), $c),
            KeyBinding::new('settings.cancel-edit', 'Esc', Lang::t('keys.settings.cancel-edit'), $c),
            KeyBinding::new('settings.reset', 'r', Lang::t('keys.settings.reset'), $c),
            KeyBinding::new('settings.tier', 't', Lang::t('keys.settings.tier'), $c),
            KeyBinding::new('settings.save', 's', Lang::t('keys.settings.save'), $c),
            KeyBinding::new('settings.confirm', 'y', Lang::t('keys.settings.confirm'), $c),
            KeyBinding::new('settings.back', 'n', Lang::t('keys.settings.back'), $c),
            KeyBinding::new('settings.trust', 'y', Lang::t('keys.settings.trust'), $c),
            KeyBinding::new('settings.discard', 'd', Lang::t('keys.settings.discard'), $c),
            // N-P5: the narrow layout and the scrolling save preview.
            KeyBinding::new('settings.details', 'i', Lang::t('keys.settings.details'), $c),
            KeyBinding::new('settings.preview-scroll', '↑ / ↓', Lang::t('keys.settings.preview-scroll'), $c),
            // N-P5: the file behind a tier in $EDITOR, and settings profiles.
            // All three are the shell's (App::settingsShellKey()): each is I/O.
            KeyBinding::new('settings.open-file', 'e', Lang::t('keys.settings.open-file'), $c),
            KeyBinding::new('settings.export', 'x', Lang::t('keys.settings.export'), $c),
            KeyBinding::new('settings.import', 'p', Lang::t('keys.settings.import'), $c),
            KeyBinding::new('settings.profile-go', 'Enter', Lang::t('keys.settings.profile-go'), $c),
        ];
    }

    /**
     * The image-generation form frame (crush-media W3.10). The launch chord lives
     * HERE rather than in the chat group on purpose: `chatCtrlRunes()` is pinned
     * verbatim by ReadmeRosterDriftTest's "always belong to the chat content
     * model" sentence, so a chat-context row would force a README edit this wave
     * forbids — and Ctrl+D is not a shell claim either, so KeyboardHandler lets it
     * fall through to Chat, which answers it whenever no modal holds the keyboard.
     * While the settings editor or the palette is up the chord is dead by
     * construction: App::handleKey consumes keys at the modal branch before Chat
     * ever sees them, and Chat routes to handlePaletteKey before its ctrl arms.
     *
     * @return list<KeyBinding>
     */
    private static function media(): array
    {
        $c = self::CONTEXT_MEDIA;

        return [
            KeyBinding::new('media.open_form', 'Ctrl+D', Lang::t('keys.media.open_form'), $c),
        ];
    }

    /**
     * C-TUI-2.e: the checkpoint-diff review's own keys, answered by
     * {@see \SugarCraft\Code\Tui\DiffReview\DiffReview::update()} while the
     * review holds the band. The base keys (`-`/`+`) reload the model from
     * the store through the shell — see {@see \SugarCraft\Code\App\App::applyDiffReviewAction()}.
     */
    private static function diffReview(): array
    {
        $c = self::CONTEXT_DIFF_REVIEW;

        return [
            KeyBinding::new('diffreview.file-move', '↑ / ↓', Lang::t('keys.diffreview.file-move'), $c),
            KeyBinding::new('diffreview.body-page', 'PgDn / PgUp', Lang::t('keys.diffreview.body-page'), $c),
            KeyBinding::new('diffreview.body-ends', 'Home / End', Lang::t('keys.diffreview.body-ends'), $c),
            KeyBinding::new('diffreview.base-back', '-', Lang::t('keys.diffreview.base-back'), $c),
            KeyBinding::new('diffreview.base-forward', '+', Lang::t('keys.diffreview.base-forward'), $c),
            KeyBinding::new('diffreview.turn', 't', Lang::t('keys.diffreview.turn'), $c),
            KeyBinding::new('diffreview.close', 'Esc', Lang::t('keys.diffreview.close'), $c),
        ];
    }

    /**
     * The keys the message picker (`Esc Esc` while idle, C-TUI-3.d) answers
     * while it holds the band. Every typed character also narrows the filter
     * — plain typing is not a chord, so it earns no row here.
     */
    private static function messagePicker(): array
    {
        $c = self::CONTEXT_MSG_PICKER;

        return [
            KeyBinding::new('msgpicker.move', '↑ / ↓', Lang::t('keys.msgpicker.move'), $c),
            KeyBinding::new('msgpicker.accept', 'Enter', Lang::t('keys.msgpicker.accept'), $c),
            KeyBinding::new('msgpicker.close', 'Esc', Lang::t('keys.msgpicker.close'), $c),
            KeyBinding::new('msgpicker.erase', 'Backspace', Lang::t('keys.msgpicker.erase'), $c),
        ];
    }

    /**
     * The keys the provider setup wizard (C-TUI-5.e) answers while it
     * holds the band. The two steps share Enter and Esc, so the
     * ids name what each one decides; other typing belongs to the
     * field's own editing, and `j`/`k` move the highlight beside the
     * arrows — plain runes earn no separate rows (the picker's law).
     */
    private static function wizard(): array
    {
        $c = self::CONTEXT_WIZARD;

        return [
            KeyBinding::new('wizard.provider-move', '↑ / ↓', Lang::t('keys.wizard.provider-move'), $c),
            KeyBinding::new('wizard.provider-pick', 'Enter', Lang::t('keys.wizard.provider-pick'), $c),
            KeyBinding::new('wizard.skip', 's', Lang::t('keys.wizard.skip'), $c),
            KeyBinding::new('wizard.store-key', 'Enter', Lang::t('keys.wizard.store-key'), $c),
            KeyBinding::new('wizard.field-move', '↑ / ↓', Lang::t('keys.wizard.field-move'), $c),
            KeyBinding::new('wizard.login-later', 'Tab', Lang::t('keys.wizard.login-later'), $c),
            KeyBinding::new('wizard.cancel', 'Esc', Lang::t('keys.wizard.cancel'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function menu(): array
    {
        $c = self::CONTEXT_MENU;

        return [
            KeyBinding::new('menu.switch', '← / →', Lang::t('keys.menu.switch'), $c),
            KeyBinding::new('menu.move', '↑ / ↓', Lang::t('keys.menu.move'), $c),
            KeyBinding::new('menu.submenu', '→ / ←', Lang::t('keys.menu.submenu'), $c),
            KeyBinding::new('menu.run', 'Enter', Lang::t('keys.menu.run'), $c),
            KeyBinding::new('menu.close', 'Esc', Lang::t('keys.menu.close'), $c),
        ];
    }

    /**
     * @return list<KeyBinding>
     */
    private static function mouse(): array
    {
        $c = self::CONTEXT_MOUSE;

        return [
            KeyBinding::new('mouse.wheel', 'Wheel', Lang::t('keys.mouse.wheel'), $c),
            KeyBinding::new('mouse.tab', 'Click tab', Lang::t('keys.mouse.tab'), $c),
            KeyBinding::new('mouse.pane', 'Click pane', Lang::t('keys.mouse.pane'), $c),
            KeyBinding::new('mouse.tool-call', 'Click tool', Lang::t('keys.mouse.tool-call'), $c),
            KeyBinding::new('mouse.side-row', 'Click side row', Lang::t('keys.mouse.side-row'), $c),
            KeyBinding::new('mouse.palette-row', 'Click row', Lang::t('keys.mouse.palette-row'), $c),
            KeyBinding::new('mouse.session-action', 'Click ✎ ★ ✕', Lang::t('keys.mouse.session-action'), $c),
            KeyBinding::new('mouse.agent', 'Click agent', Lang::t('keys.mouse.agent'), $c),
            KeyBinding::new('mouse.context-meter', 'Click meter', Lang::t('keys.mouse.context-meter'), $c),
        ];
    }
}
