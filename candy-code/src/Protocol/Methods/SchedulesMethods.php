<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Host\Commands\ScheduleEdit;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionProject;

/**
 * `schedules.*`: the repeating prompts of the project a client is looking at,
 * as rows, and the changes `/schedules` makes to them ({@see ScheduleEdit}).
 *
 * Unlike the command, reading them adds nothing to a conversation, so a panel
 * may ask as often as it likes.
 *
 * WHOSE ROWS. schedules.json is one file for every project on the machine, and
 * a workspace host answers the gateway without knowing who asked. So the answer
 * holds only what any client that may read this project may read: the rows bound
 * to this project, and the loops of the session named. Rows of other projects
 * are only counted (`elsewhere`). A row bound to no project is listed, because
 * it never fires until somebody repairs it, but without its prompt: nobody
 * can say whose it is. The notes about broken rows quote paths and names of any
 * project, so they are counted too (`problems`); `/schedules` spells them out.
 * A viewer pinned to sessions gets the loops of its session and no file rows.
 */
final class SchedulesMethods
{
    private const ACTIONS = ['enable', 'disable', 'delete', 'add'];

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('schedules.list', Scope::Read, 'The repeating prompts of the project (of the session named, when one is) and the loops of that session.', self::list(...)));
        $registry->add(MethodSpec::new('schedules.set', Scope::Write, 'Enable, disable, delete or add a schedule, as /schedules does; answers the list as it now stands.', self::set(...), true));
    }

    /** @return array<string, mixed> */
    private static function list(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);

        return self::answer($call, $params);
    }

    /** @return array<string, mixed> */
    private static function set(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $registry = self::registry($call)
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this workspace keeps no schedules', 'schedules_unavailable');
        $registry->reloadIfChanged();
        $name = $params->string('name', 64);
        $action = $params->enum('action', self::ACTIONS);

        if ($action === 'add') {
            // What it adds is the project's, whatever session it is added from.
            ClientSight::of($call->client)->assertCovers(null);
            $edit = ScheduleEdit::add(
                $registry,
                $call->server->hub()->workspace()->root,
                self::ceiling($call, $params),
                $name,
                $params->string('interval', 32),
                \trim($params->string('prompt', 65_536)),
                $params->bool('heartbeat'),
                $params->optionalString('permissionMode', 32),
                $params->optionalString('provider', 128),
            );
        } else {
            $row = $registry->get($name);
            if ($row === null || !self::isShown($call, $row, self::session($params))) {
                throw RpcError::notFound(\sprintf('no schedule %s in this project', $name), 'schedule_not_found');
            }
            $edit = $action === 'delete' ? ScheduleEdit::delete($registry, $name) : ScheduleEdit::setEnabled($registry, $name, $action === 'enable');
        }

        return match ($edit->failure) {
            null => ['message' => $edit->message, ...self::answer($call, $params)],
            ScheduleEdit::UNKNOWN => throw RpcError::notFound($edit->message, 'schedule_not_found'),
            ScheduleEdit::REFUSED => throw RpcError::of(ErrorCode::InvalidParams, $edit->message, 'schedule_refused'),
            ScheduleEdit::UNWRITTEN => throw RpcError::of(ErrorCode::Conflict, $edit->message, 'schedule_not_written'),
        };
    }

    /** @return array{items: list<array<string, mixed>>, elsewhere: int, problems: int} */
    private static function answer(CallContext $call, Params $params): array
    {
        $registry = self::registry($call);
        $registry?->reloadIfChanged();
        $session = self::session($params);
        $pinned = ClientSight::of($call->client)->isPinned();
        $items = [];
        $elsewhere = 0;
        foreach ($registry?->all() ?? [] as $row) {
            if (self::isShown($call, $row, $session)) {
                $items[] = self::row($call, $registry, $row);
            } elseif ($row->persisted && !$pinned) {
                ++$elsewhere;
            }
        }

        return ['items' => $items, 'elsewhere' => $elsewhere, 'problems' => $pinned ? 0 : \count($registry?->loadErrors() ?? [])];
    }

    private static function isShown(CallContext $call, Schedule $row, ?string $session): bool
    {
        if (!$row->persisted) {
            return $session !== null && $row->sessionId === $session;
        }
        $root = $call->server->hub()->workspace()->root;

        // The row's own root is a real path, and so must this one be.
        return !ClientSight::of($call->client)->isPinned() && ($row->root === null || ($root !== null && $row->root === \realpath($root)));
    }

    /** @return array<string, mixed> */
    private static function row(CallContext $call, ScheduleRegistry $registry, Schedule $row): array
    {
        $bound = !$row->persisted || $row->root !== null;
        $last = $registry->lastOutcome($row->name);
        $busy = $registry->busySession($row->name);
        // The registry learns at its next pump that a run ended; a client that
        // asks because it just heard so must not be told it still goes.
        if ($busy !== null && $call->server->background()?->supervisor()->session($busy)?->isSettled() === true) {
            $busy = null;
        }

        return [
            'name' => $row->name,
            'enabled' => $row->enabled,
            'kind' => $row->persisted ? $row->kind : 'loop',
            'bound' => $bound,
            'everySeconds' => $row->everySeconds,
            'nextDue' => $row->nextDue,
            'prompt' => $bound ? $row->prompt : '',
            // Why a launch failed can name a private path; it stays in `/schedules`.
            'last' => $last === null ? null : ['action' => $last['action'], 'at' => $last['at']],
            'busy' => $busy === null ? null : ['bgId' => $busy, 'since' => $registry->busySince($row->name)],
        ];
    }

    /** The loosest mode a new row may have: that of the session it is added from, else the server's. */
    private static function ceiling(CallContext $call, Params $params): PermissionMode
    {
        $hub = $call->server->hub();
        $session = self::session($params);

        return ($session === null ? null : $hub->get($session)?->permissionMode())
            ?? $hub->workspace()->permissionGate?->mode()
            ?? $call->server->config()->permissionMode;
    }

    private static function session(Params $params): ?string
    {
        return $params->has('sessionId') ? SessionMethods::sessionId($params) : null;
    }

    private static function registry(CallContext $call): ?ScheduleRegistry
    {
        return $call->server->hub()->workspace()->service(ScheduleRegistry::class);
    }
}
