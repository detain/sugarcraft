<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Tui\Pane;

/**
 * The views that take the whole content band, so that the chat is not on
 * screen while one is in front. In the order they cover each other.
 *
 * Which one is in front is asked in one place, {@see App::viewInFront()}, by
 * the painter, the keyboard and the mouse alike: an open permission prompt or
 * question lives in the chat, and puts every one of them behind it. A view
 * added here has that without a condition of its own.
 *
 * Mirrors no upstream file: charmbracelet has no pane shell.
 */
enum CoveringView
{
    case TrustDialog;
    case FirstRunWizard;
    case Settings;
    case MediaForm;
    case DiffReview;
    case MessagePicker;
    case VideoPlayer;
    case Agents;

    /** Whether $app has this view open, in front or not. */
    public function isOpen(App $app): bool
    {
        return match ($this) {
            self::TrustDialog => $app->trustDialog !== null,
            self::FirstRunWizard => $app->firstRunWizard !== null,
            self::Settings => $app->settingsEditor !== null,
            self::MediaForm => $app->mediaForm !== null,
            self::DiffReview => $app->diffReview !== null,
            self::MessagePicker => $app->messagePicker !== null,
            self::VideoPlayer => $app->videoPlayer !== null,
            self::Agents => $app->pane === Pane::Agents,
        };
    }
}
