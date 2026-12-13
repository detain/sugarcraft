<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Keys;

use InvalidArgumentException;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\InterruptMsg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Dashboard\Layout\FocusManager;

/**
 * The interactive input model: chords in, effects out.
 *
 * Finishes the input story the library documents but never shipped as
 * code (D6, plan :214 "keyboard and mouse input, help and key hints"):
 * before this class every worked example hand-rolled an if-chain over
 * KeyMsg runes — quit on 'q', Tab rotates the ring, arrows rotate the
 * ring, Ctrl+T flips the theme — which meant no two dashboards agreed
 * on what a key did. InputModel owns that shape as data: a named-
 * action roster on the core KeyBindings value object (chord-exact,
 * user-overridable), a FocusManager ring whose traversal the model
 * applies internally, and a help-visible flag. Consequences surface
 * as InputAction values the host executes; nothing here reaches into
 * a Program or a renderer.
 *
 * The default roster follows the dashboard-live example's conventions
 * (q quit, ? help, r/F5 refresh, Tab/arrows focus, Ctrl+P palette,
 * Ctrl+T theme) but a host may replace it wholesale with
 * withBindings() — the documented posture "a panel that needs
 * keyboard input is a host component, not a plugin" extends to the
 * chord table itself. This model deliberately does not consult the
 * dormant static key roster in this namespace: that machinery is
 * merge-then-delete-bound upstream (plan :105), and the input model
 * must not grow a dependency on code scheduled to move.
 *
 * Immutable: every with* derives a new instance; handle() returns the
 * SAME instance on idle legs so hosts can cheaply discard no-ops.
 */
final class InputModel
{
    /**
     * Display/hint order for the semantic actions. The roster, not the
     * keyboard, drives hint rendering: an action with three chords
     * (focus.next: Tab/Down/Right) still owns exactly one line.
     */
    private const ROSTER_ORDER = ['quit', 'help', 'refresh', 'focus.next', 'focus.prev', 'palette', 'toggle.theme'];

    /**
     * Which actions answer to which help category, keyed by the
     * Category backing value. Iterated in ROSTER-within-category
     * order; the category display order lives in HELP_CATEGORY_ORDER.
     */
    private const HELP_GROUP_IDS = [
        'navigation' => ['focus.next', 'focus.prev', 'palette'],
        'general' => ['quit', 'refresh'],
        'view' => ['help', 'toggle.theme'],
    ];

    /**
     * On-screen group order for help rows (Editing and Debug groups
     * exist in the vocabulary but own no default actions).
     */
    private const HELP_CATEGORY_ORDER = [Category::Navigation, Category::General, Category::View];

    private function __construct(
        private readonly ?FocusManager $focus,
        private readonly KeyBindings $bindings,
        private readonly bool $helpVisible,
        private readonly array $mouseActions,
    ) {}

    /**
     * A model carrying the default dashboard chord roster.
     */
    public static function new(): self
    {
        $bindings = KeyBindings::new()
            ->bind('quit', ['q'], 'quit the dashboard')
            ->bind('help', ['?'], 'toggle the key hints')
            ->bind('refresh', ['r', 'f5'], 'refresh the panels')
            ->bind('focus.next', ['tab', 'down', 'right'], 'focus the next panel')
            ->bind('focus.prev', ['shift+tab', 'up', 'left'], 'focus the previous panel')
            ->bind('palette', ['ctrl+p'], 'open the command palette')
            ->bind('toggle.theme', ['ctrl+t'], 'cycle the theme');

        return new self(null, $bindings, false, MouseChords::defaultActions());
    }

    /**
     * Route one message: decode, match the roster, derive state.
     *
     * Focus chords move the ring internally (the ring is model state,
     * not host plumbing) yet still surface their effect so a host can
     * repaint. Escape closes an open help layer before the roster is
     * consulted — dismissal beats whatever Escape might be bound to
     * while help is up. Unmatched input answers the SAME instance
     * with a null effect.
     *
     * @return array{0:self,1:?InputAction}
     */
    public function handle(Msg $msg): array
    {
        if ($msg instanceof InterruptMsg || $msg instanceof QuitMsg) {
            return [$this, InputAction::Quit];
        }

        if ($msg instanceof MouseMsg) {
            $token = MouseChords::tokenFor($msg);

            return $this->dispatch($token === null ? null : ($this->mouseActions[$token] ?? null));
        }

        if (! $msg instanceof KeyMsg) {
            return [$this, null];
        }

        if ($msg->type === KeyType::Escape && $this->helpVisible) {
            return [$this->withHelpVisible(false), InputAction::HideHelp];
        }

        return $this->dispatch($this->bindings->actionFor($msg));
    }

    /**
     * Apply one roster id to the model, shared by the keyboard chord table and
     * the mouse routing table so both input surfaces speak the same verbs.
     *
     * @return array{0: self, 1: ?InputAction}
     */
    private function dispatch(?string $id): array
    {
        return match ($id) {
            'quit' => [$this, InputAction::Quit],
            'help' => $this->helpVisible
                ? [$this->withHelpVisible(false), InputAction::HideHelp]
                : [$this->withHelpVisible(true), InputAction::ShowHelp],
            'refresh' => [$this, InputAction::Refresh],
            'palette' => [$this, InputAction::OpenPalette],
            'toggle.theme' => [$this, InputAction::ToggleTheme],
            'focus.next' => [new self($this->focus?->focusNext(), $this->bindings, $this->helpVisible, $this->mouseActions), InputAction::FocusNext],
            'focus.prev' => [new self($this->focus?->focusPrevious(), $this->bindings, $this->helpVisible, $this->mouseActions), InputAction::FocusPrevious],
            default => [$this, null],
        };
    }

    /**
     * Derive with a focus ring (null detaches traversal again).
     */
    public function withFocus(?FocusManager $focus): self
    {
        return new self($focus, $this->bindings, $this->helpVisible, $this->mouseActions);
    }

    /**
     * Derive with a replacement chord roster (wholesale, by design —
     * overrides belong to the host's binding table, not a patch).
     */
    public function withBindings(KeyBindings $bindings): self
    {
        return new self($this->focus, $bindings, $this->helpVisible, $this->mouseActions);
    }

    /**
     * Derive with the help layer's visibility set directly.
     */
    public function withHelpVisible(bool $visible): self
    {
        return new self($this->focus, $this->bindings, $visible, $this->mouseActions);
    }

    public function focus(): ?FocusManager
    {
        return $this->focus;
    }

    public function bindings(): KeyBindings
    {
        return $this->bindings;
    }

    public function helpVisible(): bool
    {
        return $this->helpVisible;
    }

    /**
     * The routing table mouse gestures travel through: chord token => roster
     * id, with null marking the gestures left inert.
     *
     * @return array<string, ?string>
     */
    public function mouseActions(): array
    {
        return $this->mouseActions;
    }

    /**
     * Rebind mouse gestures onto roster ids. Given overrides are merged onto
     * the current table; a null value unbinds a token (an inert gesture stays
     * inert rather than falling back to a default).
     *
     * @param array<string, ?string> $map
     */
    public function withMouseActions(array $map): self
    {
        $actions = $this->mouseActions;
        foreach ($map as $token => $id) {
            if (! MouseChords::isValidChord($token)) {
                throw new InvalidArgumentException(
                    "Unknown mouse chord token '{$token}'; expected one of " . implode(', ', MouseChords::allChords()) . '.',
                );
            }

            if ($id !== null && ! in_array($id, self::ROSTER_ORDER, true)) {
                throw new InvalidArgumentException(
                    "Mouse chord '{$token}' names action '{$id}', which is not on the roster.",
                );
            }

            $actions[$token] = $id;
        }

        return new self($this->focus, $this->bindings, $this->helpVisible, $actions);
    }

    /**
     * One "Key help" line per bound action, in roster order.
     *
     * Ready for host wiring: unbound or help-less actions simply drop
     * out, so a trimmed host roster trims the hint list.
     *
     * @return list<string>
     */
    public function keyHints(): array
    {
        $hints = [];
        foreach (self::ROSTER_ORDER as $id) {
            $tokens = $this->bindings->tokens($id);
            if ($tokens === []) {
                continue;
            }
            $help = $this->bindings->help($id);
            if ($help === '') {
                continue;
            }
            $hints[] = self::displayOf($tokens[0]) . ' ' . $help;
        }

        return $hints;
    }

    /**
     * Help overlay rows: bracketed category, first chord, help text —
     * in category display order, roster order within each group.
     *
     * @return list<string>
     */
    public function helpRows(): array
    {
        $rows = [];
        foreach (self::HELP_CATEGORY_ORDER as $category) {
            foreach (self::HELP_GROUP_IDS[$category->value] as $id) {
                $tokens = $this->bindings->tokens($id);
                if ($tokens === []) {
                    continue;
                }
                $help = $this->bindings->help($id);
                if ($help === '') {
                    continue;
                }
                $rows[] = '[' . $category->label() . '] ' . self::displayOf($tokens[0]) . ': ' . $help;
            }
        }

        return $rows;
    }

    /**
     * One-line status strip: focus cursor plus the head of the hint
     * list. The two leading hints are the quit-and-help pair on the
     * default roster — the minimum a stranded user needs.
     */
    public function statusStrip(): string
    {
        return 'Focus: ' . ($this->focus?->focusedId() ?? 'none')
            . ' (' . implode('  ', array_slice($this->keyHints(), 0, 2)) . ')';
    }

    /**
     * Render one stored chord token in the dashboard's display
     * grammar (Ctrl+P, Shift+Tab, F5), reusing Key's canonization
     * rather than the core's lower-case label glyphs.
     */
    private static function displayOf(string $chord): string
    {
        $ctrl = $alt = $shift = false;
        $parts = explode('+', $chord);
        $base = array_pop($parts);
        foreach ($parts as $modifier) {
            match (strtolower($modifier)) {
                'ctrl' => $ctrl = true,
                'alt' => $alt = true,
                'shift' => $shift = true,
                default => null,
            };
        }

        return (new Key($base, $ctrl, $alt, $shift))->toString();
    }
}
