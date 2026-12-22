<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Menu;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Host\Commands\PermissionsCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Widgets\Menu\Menu;

/**
 * The permission-mode list the status bar's mode badge opens: one row per
 * mode `/permissions mode` may switch to, the current one checked, popped
 * up just above the badge.
 *
 * A list, not a click-to-cycle: cycling puts `bypass-permissions` one stray
 * click away from `auto`, and shows nothing before the click lands. Here
 * every mode is in view, and bypass sits last, behind a rule, marked with a
 * warning sign. Choosing it asks again ({@see confirmBypass()}): the cursor
 * wraps, so Up from the first row lights it, and a slip of one key must not
 * end every permission question. Choosing a row runs `/permissions mode
 * <mode>` itself, so the launch-only `dont-ask` rule and the bypass warning
 * are the typed command's own, not a second copy of them.
 *
 * The same rows are the App menu's Permission mode submenu
 * ({@see rowsFor()}), the mouse path to a mode switch in `default` mode,
 * where the bar paints no badge to click.
 *
 * Value object; its transitions hand back new instances. The cursor is a
 * sugar-widgets {@see Menu} over a one-title {@see MenuTree}, so keys and
 * hover mean what they mean in the menu bar and the box is painted and
 * marked by the menu bar's own {@see MenuCascade} and {@see PanelZoneComposer}.
 * Fewer than seven inputs: the transitions carry them by hand (S-X06
 * exemption, 2026-12-17).
 */
final class PermissionModeMenu
{
    /** Zone-id prefix of a popup row; the suffix is the mode's value. */
    public const ROW_ZONE_PREFIX = 'permmode:';

    /** Node-id prefix of a mode row, popup and App menu alike. */
    public const ROW_ID_PREFIX = 'mode:';

    /** Ascending strictness is not the order a person reads modes in; this is. */
    private const ORDER = [
        PermissionMode::Default,
        PermissionMode::AcceptEdits,
        PermissionMode::Plan,
        PermissionMode::Auto,
        PermissionMode::DontAsk,
    ];

    /**
     * @param int $col   1-based screen column of the badge's first cell
     * @param int $floor 0-based screen line of the badge: the box ends above it
     */
    private function __construct(
        public readonly MenuTree $tree,
        public readonly Menu $menu,
        public readonly int $col,
        public readonly int $floor,
        /** Whether this is the question {@see confirmBypass()} asks. */
        public readonly bool $confirming = false,
    ) {
    }

    /**
     * The list for $chat's session anchored at the badge, landing on the
     * current mode; null without a permission gate (no badge, no list).
     */
    public static function open(Chat $chat, int $col, int $floor): ?self
    {
        $gate = self::gateOf($chat);
        if ($gate === null) {
            return null;
        }

        return self::over(self::rowsFor($gate->mode(), PermissionsCommand::switchableModes($gate), true), $col, $floor, false);
    }

    /**
     * What choosing `bypass-permissions` opens in place of the list: switch
     * or stay, with the cursor on staying. Staying is the bottom row, and
     * the caller's $floor puts it on the line the bypass row was on, so the
     * second press of a double click lands on it.
     */
    public static function confirmBypass(PermissionMode $current, int $col, int $floor): self
    {
        $bypass = PermissionMode::BypassPermissions->value;

        return self::over([
            MenuNode::warningToggle(
                self::ROW_ID_PREFIX . $bypass,
                Lang::t('tui.menu.mode.bypass_confirm', ['mode' => $bypass]),
                false,
                '⚠',
                self::ROW_ZONE_PREFIX . $bypass,
            ),
            MenuNode::separator(),
            MenuNode::toggle(
                self::ROW_ID_PREFIX . $current->value,
                Lang::t('tui.menu.mode.bypass_keep', ['mode' => $current->value]),
                true,
                zone: self::ROW_ZONE_PREFIX . $current->value,
            ),
        ], $col, $floor, true);
    }

    /** @param list<MenuNode> $rows the popup's rows; the cursor lands on the checked one */
    private static function over(array $rows, int $col, int $floor, bool $confirming): self
    {
        $tree = MenuTree::new([MenuNode::submenu('menu:permission-mode', '', $rows)]);
        $menu = MenuBar::openOn($tree, 1);

        foreach ($rows as $index => $row) {
            if ($row->checked) {
                $menu = MenuBar::hoverOn($menu, [$index]) ?? $menu;
                break;
            }
        }

        return new self($tree, $menu, max(1, $col), max(0, $floor), $confirming);
    }

    /**
     * The mode rows: every mode in $switchable in reading order, then a rule,
     * then `bypass-permissions` when it is switchable — set apart because it
     * is the one mode that asks nothing. $current is checked.
     *
     * $zoned gives each row the popup's own click zone; the App menu's rows
     * go without, so the menu bar's positional `menuitem:` path (hover,
     * click, keys) drives them like every other row.
     *
     * @param list<PermissionMode> $switchable
     *
     * @return list<MenuNode>
     */
    public static function rowsFor(?PermissionMode $current, array $switchable, bool $zoned): array
    {
        $rows = [];
        foreach (self::ORDER as $mode) {
            if (\in_array($mode, $switchable, true)) {
                $rows[] = self::row($mode, $current, $zoned);
            }
        }

        if (\in_array(PermissionMode::BypassPermissions, $switchable, true)) {
            $rows[] = MenuNode::separator();
            $rows[] = self::row(PermissionMode::BypassPermissions, $current, $zoned, '⚠', true);
        }

        return $rows;
    }

    /**
     * The App menu's rows for $chat: the session's switchable modes with the
     * current one checked, or — before a session has a gate — every mode a
     * switch can reach from a default launch, none checked.
     *
     * @return list<MenuNode>
     */
    public static function menuRows(?Chat $chat): array
    {
        $gate = $chat === null ? null : self::gateOf($chat);
        if ($gate === null) {
            return self::rowsFor(null, array_values(array_filter(
                PermissionMode::cases(),
                static fn (PermissionMode $m): bool => $m !== PermissionMode::DontAsk,
            )), false);
        }

        return self::rowsFor($gate->mode(), PermissionsCommand::switchableModes($gate), false);
    }

    /**
     * The session's permission gate, found where the chat itself looks for
     * it: the PreToolUse gate hook, else the engine backend's own gate.
     */
    public static function gateOf(Chat $chat): ?PermissionGate
    {
        $hook = $chat->hooks()?->hook(HookEvent::PreToolUse->value, PermissionGateHook::NAME);
        if ($hook instanceof PermissionGateHook) {
            return $hook->gate();
        }

        $backend = $chat->backend();

        return $backend instanceof EngineBackend ? $backend->permissionGate() : null;
    }

    /** The mode a row's node id or zone id names, or null. */
    public static function modeOf(string $id): ?PermissionMode
    {
        foreach ([self::ROW_ZONE_PREFIX, self::ROW_ID_PREFIX] as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return PermissionMode::tryFrom(substr($id, strlen($prefix)));
            }
        }

        return null;
    }

    /**
     * Feed one key by its lowercase name (the menu bar's vocabulary:
     * up/down/j/k move, enter/o choose, escape/q close).
     *
     * @return array{0: ?self, 1: ?PermissionMode} the list after the key
     *         (null: closed) and the mode chosen, if any
     */
    public function key(string $key): array
    {
        $step = MenuBar::keyOn($this->menu, $key);
        $chosen = MenuBar::chosen($step);
        if ($chosen !== null) {
            return [null, $chosen->action === null ? null : self::modeOf($chosen->action)];
        }

        $menu = $step->menu();
        if ($menu->isClosed() || $menu->depth() === 0) {
            return [null, null];
        }

        return [$menu === $this->menu ? $this : new self($this->tree, $menu, $this->col, $this->floor, $this->confirming), null];
    }

    /** The list with the row $zoneId names lit; this same list when nothing moved. */
    public function hover(string $zoneId): self
    {
        $mode = str_starts_with($zoneId, self::ROW_ZONE_PREFIX) ? self::modeOf($zoneId) : null;
        if ($mode === null) {
            return $this;
        }

        $path = $this->tree->pathOf(self::ROW_ID_PREFIX . $mode->value);
        if ($path === null || $path === $this->menu->cursor->path) {
            return $this;
        }

        $menu = MenuBar::hoverOn($this->menu, array_slice($path, 1));

        return $menu === null ? $this : new self($this->tree, $menu, $this->col, $this->floor, $this->confirming);
    }

    /**
     * The box, positioned for a frame $cols wide: its bottom border on the
     * line above the badge, its left border at the badge's column, pulled
     * left to stay on screen and up (then windowed) to stay above the badge.
     *
     * @return list<MenuPanel>
     */
    public function panels(Theme $theme, int $cols): array
    {
        $natural = count($this->tree->rows([0])) + 2;

        return MenuCascade::layout(
            $this->tree,
            $this->menu,
            $theme,
            $this->col,
            $this->floor - $natural,
            $cols,
            max(1, $this->floor),
        );
    }

    private static function row(PermissionMode $mode, ?PermissionMode $current, bool $zoned, string $icon = '', bool $warning = false): MenuNode
    {
        return $warning
            ? MenuNode::warningToggle(
                self::ROW_ID_PREFIX . $mode->value,
                $mode->value,
                $mode === $current,
                $icon,
                $zoned ? self::ROW_ZONE_PREFIX . $mode->value : null,
            )
            : MenuNode::toggle(
                self::ROW_ID_PREFIX . $mode->value,
                $mode->value,
                $mode === $current,
                $icon,
                true,
                $zoned ? self::ROW_ZONE_PREFIX . $mode->value : null,
            );
    }
}
