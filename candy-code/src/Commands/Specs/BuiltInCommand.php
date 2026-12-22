<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands\Specs;

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Host\Commands\HostCommand;

/**
 * One built-in command: its registry row plus how `Chat::dispatchCommand()`
 * reaches it.
 *
 * WHY A WRAPPER AND NOT MORE FIELDS ON {@see CommandSpec}: a `CommandSpec` is
 * also what a file-based `*.md` command parses into, and a dispatch target or an
 * alias list means nothing there — a custom command is expanded into a prompt,
 * never routed to a handler. The two things a built-in has and a custom command
 * does not live here instead.
 *
 * - {@see $handler} names the private `Chat` method the draft is routed to, or
 *   null for a palette-only row (no slash spelling dispatches it). A string
 *   rather than a closure because the handlers are private to `Chat` and a spec
 *   file is not; `BuiltInCommandsTest` reds when a name stops resolving.
 * - {@see $aliases} dispatch to the same handler but own no row, so no surface
 *   advertises them — README's slash roster prints them in parentheses.
 * - {@see $hostCommand} names the {@see HostCommand} that holds the command's
 *   LOGIC (roadmap O-2h), or null for a command that only exists where there
 *   is a screen (`/theme`, `/pane`, the pickers) or whose logic has not left
 *   `Chat` yet. The TUI still routes through {@see $handler} — a thin delegate
 *   that applies the result to the model — while a headless
 *   {@see \SugarCraft\Code\Host\SessionHost} runs the host command directly,
 *   and answers a null one with `CommandResult::clientOnly()`.
 * - {@see $midTurn} says what the command does when typed while a turn runs
 *   ({@see MidTurnPolicy}); {@see MidTurnPolicy::Refuse} unless the spec says
 *   otherwise. A command whose forms differ — one that lists AND one that
 *   changes — decides per draft through {@see $midTurnForms} instead, read by
 *   {@see midTurnFor()}.
 * - {@see $webAction} names what the web client does itself for the bare
 *   command, and {@see $webInstead} what to do instead where it can do
 *   nothing. A command without a host command has exactly one of the two, so
 *   the page never answers one with a dead end.
 */
final class BuiltInCommand
{
    /**
     * @param list<string> $aliases
     * @param class-string<HostCommand>|null $hostCommand
     * @param list<string> $subcommands
     */
    private function __construct(
        public readonly CommandSpec $spec,
        public readonly ?string $handler,
        public readonly CommandArguments $arguments,
        public readonly array $aliases,
        public readonly ?string $hostCommand,
        public readonly array $subcommands = [],
        public readonly MidTurnPolicy $midTurn = MidTurnPolicy::Refuse,
        public readonly ?\Closure $midTurnForms = null,
        public readonly ?WebAction $webAction = null,
        public readonly ?string $webInstead = null,
    ) {
    }

    /** A row with no dispatch: palette-only until {@see withHandler()} gives it one. */
    public static function new(CommandSpec $spec): self
    {
        return new self($spec, null, CommandArguments::Text, [], null, []);
    }

    /** Route `/name` to the private `Chat` method `$method`, handing it `$arguments`. */
    public function withHandler(string $method, CommandArguments $arguments = CommandArguments::Text): self
    {
        return $this->mutate(['handler' => $method, 'arguments' => $arguments]);
    }

    /** What the command does when typed while a turn is running. */
    public function withMidTurn(MidTurnPolicy $policy): self
    {
        return $this->mutate(['midTurn' => $policy]);
    }

    /**
     * Decide the mid-turn policy per draft: $resolver is handed the whole
     * trimmed draft — the text the handler itself parses — and answers the
     * policy for that form. It is the spec's own reading of its handler: a
     * form that only shows something runs beside the turn, a form that
     * changes something waits for the settle.
     *
     * A closure rather than a word table because the forms are not one shape:
     * `/pruning` judges its whole argument against the mode names, `/mcp` drops
     * an optional `auth` noun and tells `login` from `login <server>`, and the
     * background-work commands reuse the read-verb lists their read-only-window
     * gate already keeps, so the two judgements cannot drift apart.
     *
     * @param \Closure(string): MidTurnPolicy $resolver
     */
    public function withMidTurnForms(\Closure $resolver): self
    {
        return $this->mutate(['midTurnForms' => $resolver]);
    }

    /**
     * What the trimmed draft $text does when typed while a turn runs: its
     * form's policy when the spec decides per form ({@see withMidTurnForms()}),
     * else the command's one {@see $midTurn}.
     */
    public function midTurnFor(string $text): MidTurnPolicy
    {
        if ($this->midTurnForms === null) {
            return $this->midTurn;
        }

        $policy = ($this->midTurnForms)($text);
        if (!$policy instanceof MidTurnPolicy) {
            throw new \UnexpectedValueException("/{$this->spec->name}'s mid-turn resolver must answer a " . MidTurnPolicy::class);
        }

        return $policy;
    }

    /** Extra spellings that reach the same handler without a row of their own. */
    public function withAliases(string ...$aliases): self
    {
        return $this->mutate(['aliases' => array_values($aliases)]);
    }

    /**
     * Run the command's logic through $class without a screen as well
     * (roadmap O-2h): it is what `SessionHost::runCommand()` constructs.
     *
     * @param class-string<HostCommand> $class
     */
    public function withHostCommand(string $class): self
    {
        if (!is_subclass_of($class, HostCommand::class)) {
            throw new \InvalidArgumentException("/{$this->spec->name}'s host command {$class} is not a " . HostCommand::class);
        }

        return $this->mutate(['hostCommand' => $class]);
    }

    /**
     * The web client answers the bare `/name` itself, with $action. With
     * arguments the command goes to the server first: it runs there when it has
     * a host command that can, and is handed back with the same action when not.
     */
    public function withWebAction(WebAction $action): self
    {
        return $this->mutate(['webAction' => $action, 'webInstead' => null]);
    }

    /** The web client cannot do this at all: $instead says what to do there. */
    public function withoutWeb(string $instead): self
    {
        return $this->mutate(['webAction' => null, 'webInstead' => $instead]);
    }

    /** A fresh instance of the command's {@see $hostCommand}, or null when it runs in the TUI only. */
    public function instantiateHostCommand(): ?HostCommand
    {
        if ($this->hostCommand === null) {
            return null;
        }

        $class = $this->hostCommand;

        return new $class();
    }

    public function name(): string
    {
        return $this->spec->name;
    }

    /**
     * Every spelling that dispatches here: the row's name first, then its
     * aliases. Empty for a palette-only row.
     *
     * @return list<string>
     */
    public function spellings(): array
    {
        return $this->handler === null ? [] : [$this->spec->name, ...$this->aliases];
    }

    /**
     * Whether the trimmed draft `$text`, already parsed to `$name`, reaches the
     * handler: an argument-less command only when the name is the whole draft,
     * a one-word command only when at most one word follows it.
     */
    public function accepts(string $text, string $name): bool
    {
        if ($this->handler === null) {
            return false;
        }

        // TUI-4a: the sub-argument lane. `/exit now` stays a prompt because
        // its row names no subcommand; `/keys reload` reaches its handler
        // because the keys row allows exactly that one word. The narrow half
        // is the point — a row without a list behaves precisely as before.
        if ($this->subcommands !== []) {
            return $text === '/' . $name
                || \in_array(\trim(\substr($text, 1 + \strlen($name))), $this->subcommands, true);
        }

        return match ($this->arguments) {
            CommandArguments::None => $text === '/' . $name,
            CommandArguments::Word => preg_match('/\s/', trim(substr($text, 1 + \strlen($name)))) === 0,
            default => true,
        };
    }

    /**
     * Allow the listed argument words to reach the handler beside the bare
     * name; every other trailing text stays a prompt (TUI-4a's `/keys
     * reload`). The hint painted by the slash menu is a spec concern
     * ({@see CommandSpec::$argumentHint}); this is the ROUTING concern —
     * which spellings dispatch — and it lives here so a row and its gate
     * cannot be added apart.
     */
    public function withSubcommands(string ...$subcommands): self
    {
        return $this->mutate(['subcommands' => \array_values($subcommands)]);
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        $state = array_merge(get_object_vars($this), $changes);

        return new self(
            $state['spec'],
            $state['handler'],
            $state['arguments'],
            $state['aliases'],
            $state['hostCommand'],
            $state['subcommands'],
            $state['midTurn'],
            $state['midTurnForms'],
            $state['webAction'],
            $state['webInstead'],
        );
    }
}
