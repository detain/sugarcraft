<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands\Specs;

use SugarCraft\Code\Protocol\Scope;

/**
 * What the web client does itself for a built-in command, because the answer
 * is a control of the page and not a row of the transcript: `/theme` changes
 * the theme of this browser, bare `/model` opens its model picker.
 *
 * A command's spec names its action ({@see BuiltInCommand::withWebAction()})
 * and `command.list` carries it, so the page keeps no list of commands of its
 * own: it only knows how to do each of these.
 */
enum WebAction: string
{
    case NewSession = 'new-session';
    case FindSession = 'find-session';
    case DeleteSession = 'delete-session';
    case RenameSession = 'rename-session';
    case PinSession = 'pin-session';
    case RewindSession = 'rewind-session';
    case ExportSession = 'export-session';
    case ShareSession = 'share-session';
    case CloseTab = 'close-tab';
    case CloseOtherTabs = 'close-other-tabs';
    case CopyReply = 'copy-reply';
    case PickModel = 'pick-model';
    case PickMode = 'pick-mode';
    case Generate = 'generate';
    case PlayMedia = 'play-media';
    case ChangeTheme = 'change-theme';
    case OpenSettings = 'open-settings';
    case ShowKeys = 'show-keys';
    case OpenDocs = 'open-docs';

    /** What a client needs to do it: a viewer is offered only what it may use. */
    public function scope(): Scope
    {
        return match ($this) {
            self::NewSession,
            self::DeleteSession,
            self::RenameSession,
            self::PinSession,
            self::RewindSession,
            self::ShareSession,
            self::PickModel,
            self::PickMode,
            self::Generate => Scope::Write,
            self::FindSession,
            self::ExportSession,
            self::CloseTab,
            self::CloseOtherTabs,
            self::CopyReply,
            self::PlayMedia,
            self::ChangeTheme,
            self::OpenSettings,
            self::ShowKeys,
            self::OpenDocs => Scope::Read,
        };
    }
}
