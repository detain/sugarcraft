<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Lang;

/**
 * What `always` offers for one call, and whether a scope written in its place
 * stays inside it.
 *
 * Whoever sits at the machine may widen a suggestion with the prompt's `e`:
 * they wrote the pattern and see what it covers. An answer that comes over the
 * wire may only narrow it. The offer is what every client of the server was
 * shown, and a grant of the server answers for all of them, so a pattern
 * nobody was shown must not get in with one.
 *
 * Whether one pattern lies inside another is decided on their text and fails
 * closed: a wildcard of the written scope has to stand where the offered one
 * has its own, and what lifts one of {@see PermissionRule}'s refusals (a
 * redirection, a substitution) is not taken beside a wildcard. A scope this
 * cannot place is refused, however harmless; the offer itself always remains.
 */
final class OfferedScope
{
    /** Operators a per-part grant covers a line across. */
    private const PART_JOINERS = ['|', '&&', '||'];

    /** Stands for a wildcard of the written scope while it is held against the offer. */
    private const WILD = "\x01";

    /** @param array<string, mixed> $arguments */
    private function __construct(
        private readonly string $tool,
        private readonly array $arguments,
        private readonly ?string $projectRoot,
    ) {
    }

    /** @param array<string, mixed> $arguments the call being asked about */
    public static function of(string $tool, array $arguments, ?string $projectRoot): self
    {
        return new self($tool, $arguments, $projectRoot);
    }

    /**
     * What an editor for a narrower scope starts from, or null when the offer
     * is one exact call or one file: nothing is narrower than that.
     */
    public function narrowable(): ?string
    {
        foreach ($this->offered() as $pattern) {
            if (self::sample((string) self::argumentOf($pattern))[1]) {
                return SessionPermissionMemo::editableScopeOf($this->tool, $this->arguments, $this->projectRoot);
            }
        }

        return null;
    }

    /** Whether $scope is the offer itself, as {@see narrowable()} spells it. */
    public function isOffer(string $scope): bool
    {
        return \trim((string) \preg_replace('/\s+/', ' ', $scope)) === SessionPermissionMemo::editableScopeOf($this->tool, $this->arguments, $this->projectRoot);
    }

    /**
     * Why $scope may not be granted for this call, in words for whoever wrote
     * it, or null when it may: a well-formed pattern for this tool that covers
     * this very call and, unless $mayWiden, nothing that was not offered.
     */
    public function refusal(string $scope, bool $mayWiden = false): ?string
    {
        if (SessionPermissionMemo::patternFromScope($scope, $this->tool) === null
            && SessionPermissionMemo::scopePatterns($scope, $this->tool) === null) {
            return Lang::t('chat.permission.scope_invalid');
        }
        $granted = SessionPermissionMemo::scopeGrant($scope, $this->tool, $this->arguments, $this->projectRoot);
        if ($granted === null) {
            return Lang::t('chat.permission.scope_does_not_cover');
        }
        if ($mayWiden || $this->isOffer($scope)) {
            return null;
        }
        foreach ($granted as $pattern) {
            if (!$this->contains($pattern)) {
                return Lang::t('chat.permission.scope_wider', ['scope' => SessionPermissionMemo::scopeOf($this->tool, $this->arguments, $this->projectRoot)]);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function offered(): array
    {
        return SessionPermissionMemo::patternsFor($this->tool, $this->arguments, $this->projectRoot);
    }

    private static function argumentOf(string $pattern): ?string
    {
        return (new PermissionRule($pattern, PermissionAction::Allow, RuleSource::Session))->argumentPattern();
    }

    /** Whether every call $pattern allows is one the offer allows. */
    private function contains(string $pattern): bool
    {
        $offered = $this->offered();
        if (\in_array($pattern, $offered, true)) {
            return true;
        }
        $argument = self::argumentOf($pattern);
        // Only a command line is offered with a wildcard; a path, a host and
        // a whole tool have nothing inside them this could vouch for.
        if ($this->tool !== 'Bash' || $argument === null) {
            return false;
        }

        [$operators, $commands] = self::shape($argument);
        if ($commands === []) {
            return false;
        }
        $single = [];
        foreach ($offered as $offer) {
            [$offeredOperators, $offeredCommands] = self::shape((string) self::argumentOf($offer));
            if (\count($offeredCommands) === 1) {
                $single[] = $offeredCommands[0];
            }
            if ($offeredOperators === $operators && \count($offeredCommands) === \count($commands)
                && \array_filter($commands, static fn (string $command, int $i): bool => !self::within($command, $offeredCommands[$i]), \ARRAY_FILTER_USE_BOTH) === []) {
                return true;
            }
        }
        if ($operators === [] || \array_diff($operators, self::PART_JOINERS) !== []) {
            return false;
        }
        // One pattern over several parts, each inside the grant offered for a part.
        foreach ($commands as $command) {
            if (\array_filter($single, static fn (string $offer): bool => self::within($command, $offer)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The operators of a pattern and the commands between them; no commands
     * when it cannot be read as such a line.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function shape(string $argument): array
    {
        $parsed = ShellWords::parse($argument);
        if (!$parsed->complete || \count($parsed->sources) !== \count($parsed->operators) + 1) {
            return [[], []];
        }

        return [$parsed->operators, $parsed->operators === [] ? [$argument] : $parsed->sources];
    }

    /** Whether every command $written matches is one $offer matches. */
    private static function within(string $written, string $offer): bool
    {
        if ($written === $offer) {
            return true;
        }
        $parsed = ShellWords::parse($written);
        if ($parsed->substitutions !== [] || $parsed->parameterExpansions !== []) {
            return false;
        }
        foreach ($parsed->redirections as $redirection) {
            if (!ShellWords::isInertRedirection($redirection)) {
                return false;
            }
        }
        [$sample, $wild] = self::sample($written);
        // Beside a wildcard even a quoted one of these would let the real one through.
        if (($wild && \strpbrk($written, '<>`(){}$&|;') !== false) || \strlen($sample) > 4096 || \strlen($offer) > 4096) {
            return false;
        }

        return \fnmatch($offer, $sample) || (\str_ends_with($offer, ' *') && \fnmatch(\substr($offer, 0, -2), $sample));
    }

    /**
     * $pattern as one text it stands for, each wildcard a character no command
     * holds: only a wildcard of the offer matches that, so what matches it
     * matches whatever the written wildcard can be.
     *
     * @return array{0: string, 1: bool} the text, and whether it held a wildcard
     */
    private static function sample(string $pattern): array
    {
        $wild = false;
        $text = (string) \preg_replace_callback('/\\\\(.)|[*?\[]/s', static function (array $match) use (&$wild): string {
            if (isset($match[1])) {
                return $match[1];
            }
            $wild = true;

            return self::WILD;
        }, $pattern);

        return [$text, $wild];
    }
}
