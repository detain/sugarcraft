<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Host\SessionRuns;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;

/**
 * `session.children`, and what `session.list` says about them: the runs a
 * session started, for a sidebar that shows sessions as a tree.
 *
 * Neither opens the session ({@see SessionRuns}): it may be open in a terminal
 * or belong to another directory's process, and looking at what it started must
 * not depend on that. So nothing here goes through
 * {@see \SugarCraft\Code\Protocol\ServerContext::host()}.
 */
final class SessionTreeMethods
{
    /** Runs one page names by default, and at most. */
    public const DEFAULT_LIMIT = 50;

    public const MAX_LIMIT = 200;

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('session.children', Scope::Read, 'The sub-agents, background runs and workflows a session started, or one of those runs did, paged; the session is not opened.', self::children(...)));
    }

    /** @return array<string, mixed> */
    private static function children(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $hub = $call->server->hub();
        if ($hub->get($sessionId) === null && $hub->workspace()->sessionStore?->session($sessionId) === null) {
            throw RpcError::notFound(\sprintf('no session %s', $sessionId), 'session_not_found');
        }

        $runs = SessionRuns::of($hub->workspace());
        $runId = $params->optionalString('runId', 128);

        return $runId !== null ? $runs->one($sessionId, $runId) : $runs->page(
            $sessionId,
            $params->optionalString('parentRunId', 128),
            $params->int('limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT),
            $params->optionalString('cursor', 256),
        );
    }

    /**
     * The summaries of one `session.list` page, a sub-agent's row with the name
     * of the session it ran for and, where the client asked ($counted), each
     * with how many runs it has: counting looks at every run on disk. $sight
     * may be of the sub-agent's session alone, and is then not told that name.
     *
     * @param list<array<string, mixed>> $summaries
     *
     * @return list<array<string, mixed>>
     */
    public static function withRuns(CallContext $call, array $summaries, bool $counted, ClientSight $sight): array
    {
        $workspace = $call->server->hub()->workspace();
        $counts = $counted ? SessionRuns::of($workspace)->counts(\array_map(static fn (array $summary): string => (string) $summary['id'], $summaries)) : [];

        return \array_map(static function (array $summary) use ($counts, $workspace, $sight): array {
            if (isset($counts[$summary['id']])) {
                $summary['children'] = $counts[$summary['id']];
            }
            if ($summary['kind'] === 'subagent' && \is_string($summary['parentId']) && $sight->covers($summary['parentId'])) {
                $summary['parentName'] = $workspace->sessionStore?->session($summary['parentId'])['name'] ?? null;
            }

            return $summary;
        }, $summaries);
    }
}
