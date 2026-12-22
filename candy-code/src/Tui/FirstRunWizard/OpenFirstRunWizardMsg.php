<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\FirstRunWizard;

use SugarCraft\Code\App\Msg;

/**
 * "Open the first-run wizard" — the message a driver sends the shell when the
 * launch decided the operator needs a provider (or the operator asks for the
 * setup flow by name). Mirrors {@see \SugarCraft\Code\Tui\MediaForm\OpenMediaFormMsg}:
 * the command decides, the shell owns the slot. There is no payload to seed —
 * the wizard opens the same way every time. Sent by the launch offer
 * ({@see \SugarCraft\Code\App\App::firstRunWizardOfferCmd()}) and by the
 * palette's "Set up a provider" row.
 */
final readonly class OpenFirstRunWizardMsg implements Msg
{
}
