<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\McpPromptCommands;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;

/**
 * Slash commands over the wire (Appendix O §6.3 "command").
 *
 * `command.list` names every command a session knows — the built-ins and the
 * session's command ROWS: the workspace's command FILES plus the launch-frozen
 * MCP prompt rows (C-MCP-2.b), each listed under its own `source` — and says
 * where each runs. A command file or prompt row is a prompt template, so
 * `command.exec` runs it exactly as typing `/name args` would: expanded by the
 * session's host (whose map is the one listing answer), then admitted like
 * `session.send`. A built-in with a host body (roadmap O-2h, `Host\Commands`) runs on the
 * server through {@see \SugarCraft\Code\Host\SessionHost::runCommand()}
 * and answers its `CommandResult` rows and effects; it is listed
 * `runsIn: "server"`. The rest need a screen (`/theme`, the pickers): listed
 * `runsIn: "client"` and refused `-32030` (`ui_only`) rather than half-run.
 * The row, and the refusal, say what a web client does about one: the
 * {@see \SugarCraft\Code\Commands\Specs\WebAction} it performs itself, or what
 * the reader can do instead. This catalogue is the page's only list of commands.
 */
final class CommandMethods
{
    public const RUNS_IN_SERVER = 'server';
    public const RUNS_IN_CLIENT = 'client';

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('command.list', Scope::Read, 'The slash commands a session knows, and where each runs.', self::list(...)));
        $registry->add(MethodSpec::new('command.exec', Scope::Write, 'Run a slash command in a session (command files, and the built-ins that run headless).', self::exec(...), true));
    }

    /** @return array<string, mixed> */
    private static function list(CallContext $call, Params $params): array
    {
        // C-MCP-2.b: the listing reads the session host's command map — the
        // very table submit() resolves — so served MCP prompt rows appear
        // (source `mcp`) and a row can never be listed that exec would refuse.
        $host = $call->host(SessionMethods::sessionId($params));
        $items = [];
        foreach (BuiltInCommands::all() as $command) {
            // A row the "/" menu does not list is here only for a palette, and
            // only when a client can do it.
            if ($command->spec->slashVisible || $command->webAction !== null) {
                $items[$command->name()] = self::describeBuiltIn($command);
            }
        }
        foreach ($host->customCommands() as $name => $spec) {
            $source = McpPromptCommands::isMcpPrompt($spec) ? 'mcp' : 'file';
            $items[(string) $name] = self::describe($spec, $source, self::RUNS_IN_SERVER);
        }
        // C-WEB-2.d (GAP-SKL-06, menu half): the session's user-invocable
        // skills join the roster as `source: "skill"` rows. A skill is not a
        // command — `command.exec` never runs one — and selecting its row is
        // the client sending the typed `/name args` over `session.send`,
        // which the host rewrites through the SAME gate the TUI's slash door
        // passes ({@see SkillSlashInvocation::draft()}, C-WEB-2.b). So the
        // listing rule is "list exactly what admission would dispatch": a
        // name a built-in or a command file already claims is skipped (the
        // draft veto below is what makes that claim the admission's own,
        // including the gate's case-insensitive built-in re-check), and a
        // disabled or non-user-invocable skill never reaches the loop at all
        // (`getUserInvocable()`). An item the user cannot run is not shown,
        // and an advertised row can never be spoofed into an action its
        // spelling would not take when typed.
        $skills = $host->workspace()->skills;
        foreach ($skills?->getUserInvocable() ?? [] as $skill) {
            if (isset($items[$skill->name]) || \SugarCraft\Code\Skills\SkillSlashInvocation::draft('/' . $skill->name, $skills) === null) {
                continue;
            }
            $items[$skill->name] = [
                'name' => $skill->name,
                'description' => $skill->description,
                'argumentHint' => null,
                'source' => 'skill',
                'runsIn' => self::RUNS_IN_SERVER,
            ];
        }
        \ksort($items);

        return ['items' => \array_values($items)];
    }

    /** @return array<string, mixed> */
    private static function exec(CallContext $call, Params $params): array
    {
        if ($call->server->isDraining()) {
            throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
        }
        $host = $call->host(SessionMethods::sessionId($params));
        $authorizationId = AuthorizationMethods::check($call, $host, $params);
        $name = \ltrim($params->string('name', 128), '/');
        $args = \trim((string) ($params->optionalString('args', 65_536) ?? ''));

        $approval = AuthorizationMethods::approval($call, $host, $params, $authorizationId);

        $row = $host->customCommands()[$name] ?? null;
        if ($row === null) {
            $command = BuiltInCommands::forSpelling($name);
            if ($command !== null) {
                return self::runBuiltIn($call, $host, $command, $name, $args, $approval, $authorizationId);
            }

            throw RpcError::notFound(\sprintf('no command /%s', $name), 'command_not_found');
        }

        $ticket = TurnMethods::admit($call, $host, '/' . $name . ($args === '' ? '' : ' ' . $args), QueueMode::Followup, $params->optionalString('idempotencyKey', 64), approval: $approval, authorizationId: $authorizationId);

        return ['rows' => [], 'effects' => [], ...$ticket];
    }

    /**
     * A built-in, run by the session's host: its rows and effects, or the
     * reason it did not run — `-32030` (`ui_only`) for one that needs a screen,
     * with what a web client does about it, `-32009` (`command_refused`) when a
     * turn holds the session and the command's mid-turn policy refuses, and
     * `-32009` (`not_a_command`) for a line that begins like one but that the
     * command does not take (`/exit now`), which a client sends as a prompt. A queue-policy command (`/compact`)
     * sent mid-turn answers as a queued admission with its `queueId`, and
     * `turn.queued` announces it like any queued prompt; it runs at the settle.
     *
     * @return array<string, mixed>
     */
    private static function runBuiltIn(CallContext $call, SessionHost $host, BuiltInCommand $command, string $name, string $args, ?ChatApproval $approval, ?string $authorizationId): array
    {
        if (TurnController::isSlashProse(\trim('/' . $name . ' ' . $args))) {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('/%s does not take these words; send the line as a prompt', $name), 'not_a_command', ['command' => $command->name()]);
        }
        if ($command->hostCommand === null) {
            // Nothing of the session is touched, so a running turn is no reason to refuse.
            throw self::uiOnly($command);
        }
        $result = $host->runCommand($name, $args, $approval, $authorizationId);
        if ($result->isQueued()) {
            // The host held the command, minted its queue id and announced
            // `turn.queued` with it; the answer carries that id, so this door
            // announces nothing of its own (ccweb-parity-002).
            return $result->toArray();
        }
        if ($result->isClientOnly()) {
            throw self::uiOnly($command);
        }
        if ($result->refusedMode !== null) {
            throw SessionMethods::modeRefused($result->refusedMode, (string) $result->error);
        }
        if ($result->isRefused()) {
            throw RpcError::of(ErrorCode::Conflict, (string) $result->error, 'command_refused', ['command' => $command->name()]);
        }

        $answer = $result->toArray();
        if (isset($answer['effectData']['sessionId'])) {
            // `/branch` forked in the store; every client's list hears of it,
            // as it does of a `session.fork`.
            SessionMethods::announce($call, $answer['effectData']['sessionId'], EventType::SESSION_CREATED);
        }

        return $answer;
    }

    /** The refusal of a command that needs a screen: `action` or `instead` is what a web client does about it. */
    private static function uiOnly(BuiltInCommand $command): RpcError
    {
        return RpcError::of(
            ErrorCode::UnsupportedInServer,
            \sprintf('/%s runs in the terminal UI only', $command->name()),
            'ui_only',
            ['command' => $command->name(), ...self::onTheWeb($command)],
        );
    }

    /**
     * What a web client does with $command, in the words `command.list` and a
     * `ui_only` refusal share.
     *
     * @return array<string, string>
     */
    private static function onTheWeb(BuiltInCommand $command): array
    {
        return \array_filter(
            ['action' => $command->webAction?->value, 'instead' => $command->webInstead],
            static fn (?string $value): bool => $value !== null,
        );
    }

    /**
     * A built-in's row: {@see describe()} plus what a menu needs to offer it.
     *
     * @return array<string, mixed>
     */
    private static function describeBuiltIn(BuiltInCommand $command): array
    {
        $server = $command->hostCommand !== null;

        return [
            ...self::describe($command->spec, 'builtin', $server ? self::RUNS_IN_SERVER : self::RUNS_IN_CLIENT),
            'label' => $command->spec->label(),
            ...($command->aliases === [] ? [] : ['aliases' => $command->aliases]),
            ...self::onTheWeb($command),
            // The bare command's own need, which is the action's where a client does it.
            'scope' => ($command->webAction?->scope() ?? ($server ? Scope::Write : Scope::Read))->value,
            ...($command->spec->slashVisible ? [] : ['slash' => false]),
        ];
    }

    /**
     * One `command.list` row. C-MCP-2.b retired the loader-side listing seam
     * (`files()`) that lived above this: both list and exec answer through the
     * session host's merged command map now, so rows and admission agree.
     *
     * @return array<string, mixed>
     */
    private static function describe(CommandSpec $spec, string $source, string $runsIn): array
    {
        return [
            'name' => $spec->name,
            'description' => $spec->description,
            'argumentHint' => $spec->argumentHint,
            'source' => $source,
            'runsIn' => $runsIn,
        ];
    }
}
