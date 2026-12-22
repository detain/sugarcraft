<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;

/**
 * `/newrule [focus]` on a served session: the terminal's own canned prompt
 * ({@see NewRulePrompt}), as the session's next turn. The write it ends in is
 * asked about in every permission mode, here as there.
 */
final class NewRuleHostCommand implements HostCommand
{
    public function run(CommandContext $context, string $text): CommandResult
    {
        if ($context->readOnly) {
            return CommandResult::refused(Lang::t('host.command.read_only', ['name' => '/newrule']));
        }

        return CommandResult::new(Message::user($text)->withUiOnly())
            ->withEffect(CommandEffect::submitPrompt(NewRulePrompt::prompt(
                CommandText::argument($text),
                NewRulePrompt::existingRules($context->projectRoot()),
            )));
    }
}
