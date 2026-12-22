<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Code\Commands\CommandChords;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;

/**
 * The actions the Ctrl+P command palette's "root" mode can dispatch. {@see
 * \SugarCraft\Code\Chat::runSelectedPaletteAction()} dispatches on these;
 * SwitchModel/SwitchTheme transition the palette into a second-level list
 * (provider names / theme names) rather than running an action directly.
 *
 * This enum is a dispatch key only - it no longer owns an item list or any
 * display text. Both live on the matching {@see CommandSpec} row in {@see
 * CommandRegistry::all()}, the single registry the "/" popup reads too, so
 * the two surfaces cannot drift apart the way they did when each kept its
 * own hand-written list.
 */
enum PaletteAction: string
{
    case NewSession = 'new_session';
    // `/new`'s folder picker: a new session in a directory chosen first.
    case NewSessionPicker = 'new_session_picker';
    // P-TABS.f: the deck's Close tab palette row; the registry row is
    // builtin-commands/0105-close-tab.php and the dispatch lives in the two
    // Chat palette matchers (it never rides a slash command).
    case CloseTab = 'close_tab';
    // Palette-only shell rows (builtin-commands/0106 and 0805), dispatched
    // beside CloseTab through Chat::closeDeckTab() to an App message.
    case CloseOtherTabs = 'close_other_tabs';
    case DismissFinishedAgents = 'dismiss_finished_agents';
    // Palette twin of Ctrl+B (builtin-commands/0806), dispatched the same way.
    case DetachForegroundAgents = 'detach_foreground_agents';
    case SwitchSession = 'switch_session';
    case SwitchModel = 'switch_model';
    // Palette-only: reopens the provider setup wizard (builtin-commands/0305),
    // dispatched through Chat's shellPaletteAction() to an App message.
    case SetUpProvider = 'set_up_provider';
    case ShareSession = 'share_session';
    case OpenDocs = 'open_docs';
    case Exit = 'exit';
    case SwitchTheme = 'switch_theme';
    case SwitchAgent = 'switch_agent';
    case ToggleMcp = 'toggle_mcp';
    case DockPaneLeft = 'dock_pane_left';
    case DockPaneRight = 'dock_pane_right';
    case LayoutReset = 'layout_reset';
    case OpenSettings = 'open_settings';
    /** Opens the image generation form (crush-media W3.10, {@see \SugarCraft\Code\App\App::$mediaForm}). */
    case OpenMediaForm = 'open_media_form';
    // P-A4: the session row actions, reachable without opening the list.
    case RenameSession = 'rename_session';
    case PinSession = 'pin_session';
    case DeleteSession = 'delete_session';
    case BranchSession = 'branch_session';

    // VIS-4: the palette became a superset of the slash commands — every
    // registry row whose BARE '/name' form does something meaningful lists
    // here too. These cases exist to make their rows dispatch by action
    // ({@see CommandRegistry::paletteEntries()}); their dispatch is generic
    // ({@see \SugarCraft\Code\Chat::dispatchPaletteCommand()}), so no handler
    // name lives on any of them. The case VALUES are wire-stable ids like the
    // older ones' — none may be renamed.
    // C-EXT-5.b moved the VISIBILITY half of this comment: this enum is no
    // longer what bounds the palette. CC-UXD-04 (reviews-1103) restored the
    // EXECUTION half — what a row shows is what Enter runs: every bare-
    // meaningful row is an ACTION row dispatching its real verb through the
    // generic tail, and a row stays a {@see PaletteCatalog} PREFILL only when
    // its bare form needs an argument — then its '/name <hint>' label IS
    // exactly the draft Enter leaves behind, never a half-run, never a
    // dispatching lie.
    case ShowKeys = 'show_keys';
    case ShowHelp = 'show_help';
    case ShowPermissions = 'show_permissions';
    case ShowNotices = 'show_notices';
    case ShowContext = 'show_context';
    case RunSweep = 'run_sweep';
    case ShowPruning = 'show_pruning';
    case CompressNow = 'compress_now';
    case SendCompressed = 'send_compressed';
    case RestoreSummary = 'restore_summary';
    case InspectHooks = 'inspect_hooks';
    case ListRules = 'list_rules';
    case DraftRule = 'draft_rule';
    case OpenEditor = 'open_editor';
    case CompactNow = 'compact_now';
    case ClearTranscript = 'clear_transcript';
    case ShowBudget = 'show_budget';
    case ShowWorkflows = 'show_workflows';
    case BrowseMemory = 'browse_memory';
    case ListSkills = 'list_skills';
    case InitializeProject = 'initialize_project';
    case RewindSession = 'rewind_session';
    case UndoTurn = 'undo_turn';
    case RedoTurn = 'redo_turn';
    case ShowDiff = 'show_diff';
    case GoalStatus = 'goal_status';
    case GrindStatus = 'grind_status';
    case HandOffSession = 'hand_off_session';
    case ShowRenderMode = 'show_render_mode';
    // W4-B: the raw local export, `/export` — dispatched generically.
    case ExportTranscript = 'export_transcript';
    // CC-UXD-04 (reviews-1103): the fifteen rows that were prefills though
    // their bare form answers with a real read or action. Each carries its
    // spec paletteAction line; Enter runs the verb through the generic tail.
    case ShowEffort = 'show_effort';
    case ShowFast = 'show_fast';
    case ShowStatus = 'show_status';
    case RunDoctor = 'run_doctor';
    case OutputStyles = 'output_styles';
    case CopyLastReply = 'copy_last_reply';
    case ShowUsage = 'show_usage';
    case ShowInsights = 'show_insights';
    case ShowInstructions = 'show_instructions';
    case RunReview = 'run_review';
    case RunSecurityReview = 'run_security_review';
    case CreatePullRequest = 'create_pull_request';
    case ShowShells = 'show_shells';
    case ShowTasks = 'show_tasks';
    case ShowSchedules = 'show_schedules';
    case RecapSession = 'recap_session';

    /**
     * This action's registry row. Throws rather than returning null: an
     * action with no row would be listed by nothing and dispatchable by
     * nothing, which is a wiring bug, not a runtime condition.
     */
    public function spec(): CommandSpec
    {
        $spec = CommandRegistry::forPaletteAction($this);
        if ($spec === null) {
            throw new \LogicException(sprintf(
                'PaletteAction::%s has no CommandRegistry row - add one to CommandRegistry::all().',
                $this->name,
            ));
        }

        return $spec;
    }

    /** The palette row's display text. */
    public function label(): string
    {
        return $this->spec()->label();
    }

    /** The palette row's grouping label, e.g. "Session". */
    public function category(): string
    {
        return $this->spec()->category;
    }

    /** The key that does the same, as the key table binds it now, if any. */
    public function shortcut(): ?string
    {
        return CommandChords::of($this->spec()->name);
    }

    /**
     * The palette's root item list, derived from {@see CommandRegistry} in
     * its declared order - NOT from self::cases(), so adding a palette entry
     * means adding a registry row, and the "/" popup sees it too.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $actions = [];
        foreach (CommandRegistry::paletteEntries() as $spec) {
            $actions[] = $spec->paletteAction;
        }

        return $actions;
    }

    public static function byLabel(string $label): ?self
    {
        foreach (self::all() as $action) {
            if ($action->label() === $label) {
                return $action;
            }
        }

        return null;
    }
}
