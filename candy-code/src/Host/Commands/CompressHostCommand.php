<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tools\BuiltIn\Compress;

/**
 * `/compress [focus]` on a served session: the same manual trigger the
 * terminal sends ({@see Compress::triggerPrompt()}), as the session's next
 * turn, which is the one turn the model is offered the Compress tool on. A
 * session whose pruning mode cannot compress says why and starts none.
 */
final class CompressHostCommand implements HostCommand
{
    public function run(CommandContext $context, string $text): CommandResult
    {
        if ($context->readOnly) {
            return CommandResult::refused(Lang::t('host.command.read_only', ['name' => '/compress']));
        }

        $refusal = Compress::refusalFor($context->contextLedger()->effectiveMode());
        if ($refusal !== null) {
            return CommandResult::reply($text, $refusal);
        }

        return CommandResult::new(Message::user($text)->withUiOnly())
            ->withEffect(CommandEffect::submitPrompt(Compress::triggerPrompt(CommandText::argument($text))));
    }
}
