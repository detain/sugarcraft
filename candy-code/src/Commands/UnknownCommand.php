<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands;

use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSlashInvocation;

/**
 * A draft that is a slash command by its shape and that no command answers to.
 *
 * Sent on, it would cost a paid turn in which a model writes about a typing
 * slip, in the one case where the application knows that the line was not meant
 * for the model. The terminal, a served session and a headless run all ask
 * {@see in()}, so a line refused at one door cannot get through another.
 *
 * Mirrors no upstream file: charmbracelet has no command registry.
 */
final readonly class UnknownCommand
{
    private function __construct(
        /** The first word as typed, its slash included. */
        public string $token,
        /** What it names: the word without the slash, an argument glued on with a colon, or punctuation after it. */
        public string $name,
        /** The command that was most likely meant, without its slash. */
        public ?string $nearest,
    ) {
    }

    /**
     * The command $text tries to name and nothing has, or null when the draft
     * is anything else. Asked after every door that could claim the draft.
     *
     * A name is letters first: `/etc/hosts`, `/2fa` and `//text` are prose.
     * So is a real command given an argument it does not take (`/exit now`,
     * `/help me name this`), because that reads as a sentence. The real name in
     * another case, or parted from its argument by a tab, is a slip.
     *
     * @param array<array-key, CommandSpec> $rows the commands of this session, its command files included
     */
    public static function in(string $text, array $rows, ?SkillRegistry $skills = null): ?self
    {
        if (preg_match('#^/(\p{L}[\p{L}\p{M}\p{N}_:-]*)[.,;!?…]*(?=\s|$)#u', $text, $shape) !== 1) {
            return null;
        }
        foreach ($rows as $spec) {
            if ($spec->isFileBased() && ($spec->name === $shape[1] || $spec->name === explode(':', $shape[1], 2)[0])) {
                return null;
            }
        }
        if (SkillSlashInvocation::draft($text, $skills) !== null) {
            return null;
        }

        $name = explode(':', $shape[1], 2)[0];
        $folded = strtolower($name);
        $claimed = BuiltInCommands::forSpelling($folded);
        if ($claimed !== null) {
            $argument = trim(substr($text, 1 + \strlen($name)), " \t\r\n:.,;!?…");
            $meant = '/' . $folded . ($argument === '' ? '' : ' ' . $argument);

            return $meant === $text || !$claimed->accepts($meant, $folded) ? null : new self($shape[0], $name, $folded);
        }

        return new self($shape[0], $name, CommandSuggestion::for($name, $rows, array_map(
            static fn($skill): string => $skill->name,
            array_values($skills?->getUserInvocable() ?? []),
        )));
    }

    /** Why the draft, which is still in the input box, was not sent. */
    public function keptNotice(): string
    {
        return $this->notice('cmd.unknown.refused');
    }

    /** Why the message was not sent, for somebody who has no input box here. */
    public function notSentNotice(): string
    {
        return $this->notice('cmd.unknown.not_sent');
    }

    private function notice(string $key): string
    {
        return Lang::t($key, ['draft' => TurnController::quoteDraft($this->token), 'bare' => $this->name])
            . ($this->nearest === null ? '' : ' ' . Lang::t('cmd.unknown.did_you_mean', ['name' => $this->nearest]));
    }
}
