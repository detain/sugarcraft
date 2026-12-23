<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Schema;

use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Hooks\BuiltIn\AuditLogReader;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\SessionRuns;
use SugarCraft\Code\Host\SessionSnapshot;
use SugarCraft\Code\Memory\MemoryHistory;
use SugarCraft\Code\Protocol\Methods\AuthorizationMethods;
use SugarCraft\Code\Protocol\Methods\FsMethods;
use SugarCraft\Code\Protocol\Methods\PermissionMethods;
use SugarCraft\Code\Protocol\Methods\SessionMethods;
use SugarCraft\Code\Protocol\Methods\SessionTreeMethods;
use SugarCraft\Code\Protocol\Methods\TurnMethods;
use SugarCraft\Code\Protocol\Schema\Definitions as D;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\RecentDirectories;
use SugarCraft\Code\Session\Import\ImportFormat;
use SugarCraft\Code\Share\ShareSession;
use SugarCraft\Code\Share\ShareStore;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;

/**
 * The params and result of every `candy-code.v1` method (roadmap O-3c).
 *
 * Load-bearing, not documentation only: the {@see \SugarCraft\Code\Protocol\Dispatcher}
 * checks every request's params against {@see params()} before the method
 * runs, and `ProtocolSchemaDriftTest` checks the answers and events a real
 * session produces against {@see result()} and the event schemas. A method
 * registered without a row here, or a row without a method, reds that test.
 */
final class MethodSchemas
{
    /** @var array<string, array{0: Schema, 1: Schema}>|null built once: pure data */
    private static ?array $all = null;

    private function __construct()
    {
    }

    /**
     * method => [params, result]
     *
     * @return array<string, array{0: Schema, 1: Schema}>
     */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    /** @return array<string, array{0: Schema, 1: Schema}> */
    private static function build(): array
    {
        $sid = ['sessionId' => Schema::ref(D::SESSION_ID)];
        $sessionOnly = Schema::object($sid, ['sessionId']);
        $empty = Schema::object();
        $sessions = Schema::arrayOf(Schema::ref(D::SESSION_ID))->describe('Answer about these sessions only. A gateway sends it for a client whose token is pinned to them, being the owner itself to the host it asks.');
        $withheld = Schema::boolean()->describe('Leave out the arguments of calls that have not run and the words of refusals, as for a client without the approve scope. A gateway sends it for such a client, being the owner itself to the host it asks.');
        $items = static fn (Schema $item): Schema => Schema::object(['items' => Schema::arrayOf($item)], ['items']);
        $page = static fn (Schema $item): Schema => Schema::object(['items' => Schema::arrayOf($item), 'nextCursor' => Schema::string()->nullable()], ['items', 'nextCursor']);
        $summary = Schema::ref(D::SESSION_SUMMARY);
        $memoryScope = Schema::enum(['user', 'project', 'agent']);
        $root = Schema::string(4096)->describe('Another project root: the serve gateway routes the call to that root\'s workspace host.');
        $workspace = Schema::object([
            'root' => Schema::string(),
            'primary' => Schema::boolean(),
            'running' => Schema::boolean(),
            'pid' => Schema::integer()->nullable(),
        ], ['root', 'primary', 'running']);

        $agentId = Schema::string(128)->describe('A delegated run\'s id, as its `subagent.*` events name it.');
        $sent = [
            'agentId' => Schema::string(),
            'msgId' => Schema::string(),
            'from' => Schema::enum([AgentMessage::FROM_USER, AgentMessage::FROM_PARENT])->describe('Whose word the run takes it for, on a queued one: user, or parent when the run cannot verify the user (another launch started it). Then it directs the work as the main agent\'s would and approves nothing; show it as that.'),
        ];
        $queued = 'queued: in the running run\'s mailbox, read at its next step; resuming: a finished run is being continued';
        $agentSent = Schema::object([...$sent, 'status' => Schema::enum(['queued', 'resuming'])->describe($queued . '.')], ['agentId', 'status']);
        $agentControlled = Schema::object([...$sent, 'status' => Schema::enum(['queued', 'resuming', 'stopping'])->describe($queued . '; stopping: a background run is being stopped.')], ['agentId', 'status']);
        $runId = Schema::string(256)->describe('A workflow run\'s id: a row\'s `workflowRunId` in agents.subtree, or the id its report names.');
        $stepId = Schema::string(256)->describe('A step\'s id, from workflow.steps.');
        $messageMode = Schema::enum(\SugarCraft\Code\Protocol\Methods\AgentsMethods::MESSAGE_MODES)->describe('steer (the default): delivered at the run\'s next step boundary, the current step\'s tool calls all running first; interrupt: delivered there too, but the step\'s sequential calls that have not started are skipped, so the run reads the message before doing more work on a plan it may change. Omitted on a FINISHED run — its follow-up conversation carries no step to steer.');
        $transcript = Schema::object([
            'agentId' => Schema::string()->describe('The run, or for workflow.transcript the step, as asked for.'),
            'offset' => Schema::integer(0)->describe('Where the next page starts: just past the last whole line read.'),
            'items' => Schema::arrayOf(Schema::object([
                't' => Schema::enum(\SugarCraft\Code\Agents\Live\SubAgentTranscriptLog::TYPES),
                'ts' => Schema::integer(0),
                'text' => Schema::string(),
                'callId' => Schema::string(),
                'tool' => Schema::string(),
                'args' => Schema::map(Schema::any()),
                'ok' => Schema::boolean(),
                'content' => Schema::string(),
                'truncated' => Schema::boolean(),
                'status' => Schema::string(),
                'outcome' => Schema::string(),
                'error' => Schema::string(),
                'from' => Schema::string(),
                'mode' => Schema::string(),
                'msgId' => Schema::string(),
                'step' => Schema::integer(0),
            ], ['t'])),
            'more' => Schema::boolean(),
            'finished' => Schema::boolean(),
        ], ['agentId', 'offset', 'items', 'more', 'finished']);
        $commandRun = Schema::object([
            'rows' => Schema::arrayOf(Schema::object([
                'role' => Schema::string(),
                'content' => Schema::string(),
                'uiOnly' => Schema::boolean(),
            ], ['role', 'content', 'uiOnly'])),
            'effects' => Schema::arrayOf(Schema::string()),
        ], ['rows', 'effects'], open: false);
        $schedules = [
            'items' => Schema::arrayOf(Schema::ref(D::SCHEDULE)),
            'elsewhere' => Schema::integer(0)->describe('Schedules of other projects, which only `/schedules` spells out.'),
            'problems' => Schema::integer(0)->describe('Notes about rows of schedules.json that were refused, changed or cannot fire; `/schedules` spells them out.'),
        ];
        $workflowStatus = Schema::object(['workflowId' => Schema::string(), 'status' => Schema::enum(\array_map(static fn (\SugarCraft\Code\Workflows\WorkflowStatus $s): string => $s->value, \SugarCraft\Code\Workflows\WorkflowStatus::cases()))], ['workflowId', 'status']);

        $schemas = [
            'server.hello' => [
                Schema::object([
                    'minProtocol' => Schema::integer(0),
                    'maxProtocol' => Schema::integer(0),
                    'client' => Schema::object(['name' => Schema::string(), 'version' => Schema::string(), 'instanceId' => Schema::string()]),
                    'caps' => Schema::arrayOf(Schema::string(), 64),
                    'resume' => Schema::map(Schema::integer(0))->describe('sessionId => the last seq the client holds'),
                    'snapshotLimit' => Schema::integer(1, SessionSnapshot::MAX_PAGE_ROWS)->describe('Page a resumed session\'s reset snapshot to this many newest rows.'),
                ]),
                Schema::object([
                    'protocol' => Schema::integer(1),
                    'server' => Schema::object([
                        'version' => Schema::string(),
                        'boot' => Schema::string()->describe('Random, and another one after every start of the server: a request sent to another boot is not recognized when it is repeated.'),
                        'connectionId' => Schema::string(),
                        'root' => Schema::string()->nullable(),
                        'pid' => Schema::integer()->nullable(),
                    ], ['version', 'connectionId']),
                    'features' => Schema::object([
                        'methods' => Schema::arrayOf(Schema::string()),
                        'events' => Schema::arrayOf(Schema::string()),
                        'dirBrowse' => Schema::object([
                            'enabled' => Schema::boolean(),
                            'root' => Schema::string()->nullable(),
                            'reason' => Schema::string()->nullable()->describe('Why it is off for the way this client connected, and the setting that turns it on; null otherwise.'),
                        ], ['enabled', 'root'])->describe('Whether `fs.listDirs` and a browse-rooted `workspace.open` answer (serve --allow-dir-browse), and the directory they are confined to.'),
                        'media' => Schema::object([
                            'image' => Schema::boolean(),
                            'video' => Schema::boolean(),
                            'transcribe' => Schema::boolean(),
                            'baseUrlHostOnly' => Schema::string()->nullable(),
                        ], ['image', 'video', 'baseUrlHostOnly'])->describe('Whether this server may offer image/video generation, derived at boot from config intersected with probed capability without dialing the server; `transcribe` is optional (old clients and servers interoperate either way) and says whether `voice.baseUrl` names an endpoint — while it is off, the `audio.*` pair answers `voice_unconfigured`; `baseUrlHostOnly` is a sha256 prefix of the SD host — never the URL or hostname in the clear, null when none is configured.'),
                    ], ['methods', 'events']),
                    'limits' => Schema::map(Schema::number(0)),
                    'principal' => Schema::object([
                        'kind' => Schema::string()->describe('`owner` for the full-rights connection; `viewer` when a cv1_ viewer grant narrowed this principal to its read-only allowlist. Clients feature-detect viewer support on this field; the kind set may widen without a schema break.'),
                        'via' => Schema::string(),
                        'scopes' => Schema::arrayOf(Schema::enum(['read', 'write', 'approve', 'admin'])),
                    ], ['kind', 'scopes']),
                    'defaults' => Schema::object([
                        'permissionMode' => Schema::ref(D::PERMISSION_MODE),
                        'delivery' => Schema::enum(['queue', 'steer', 'interrupt'])->describe('The delivery a client should offer first for a prompt sent while a turn runs: the `queueMode` setting, `steer` unless set. A `session.send` that names none still queues.'),
                    ]),
                    'resumed' => Schema::map(Schema::oneOf(
                        Schema::ref(D::SUBSCRIPTION),
                        Schema::object(['error' => Schema::string()], ['error'], false),
                    )),
                ], ['protocol', 'server', 'features', 'limits', 'principal', 'defaults', 'resumed']),
            ],
            'server.health' => [$empty, Schema::object([
                'ok' => Schema::boolean(),
                'version' => Schema::string(),
                'uptimeS' => Schema::integer(0),
                'sessionsOpen' => Schema::integer(0),
                'turnsRunning' => Schema::integer(0),
                'backgroundRunning' => Schema::integer(0)->describe('Background agents, workflows and background shells still running, and the /loop schedules of open sessions.'),
                'draining' => Schema::boolean(),
            ], ['ok', 'version', 'uptimeS', 'sessionsOpen', 'turnsRunning', 'draining'])],
            'server.info' => [$empty, Schema::object([
                'version' => Schema::string(),
                'protocol' => Schema::integer(1),
                'root' => Schema::string()->nullable()->describe('The project served; left out for a viewer token.'),
                'providers' => Schema::arrayOf(Schema::string()),
                'agents' => Schema::arrayOf(Schema::object(['name' => Schema::string(), 'description' => Schema::string()], ['name'])),
                'tools' => Schema::arrayOf(Schema::string()),
                'commands' => Schema::arrayOf(Schema::string()),
                'permissionModes' => Schema::arrayOf(Schema::ref(D::PERMISSION_MODE)),
                'defaultPermissionMode' => Schema::ref(D::PERMISSION_MODE),
                'effortLevels' => Schema::arrayOf(Schema::string())->describe('What `/effort` takes, least first after `auto`.'),
                'limits' => Schema::map(Schema::number(0)),
            ], ['version', 'protocol', 'permissionModes', 'defaultPermissionMode'])],
            'server.strings' => [
                Schema::object(['locale' => Schema::string(35)->describe('BCP-47-ish tag to serve; the ladder answers exact, then base-before-dash, then English.')]),
                Schema::object([
                    'locale' => Schema::string(35)->describe('The catalogue actually served.'),
                    'strings' => Schema::map(Schema::string())->describe('The web UI chrome strings (web.-prefixed keys only); placeholders ride {braces} for the client to fill.'),
                ], ['locale', 'strings']),
            ],
            'server.shutdown' => [
                Schema::object(['drainSeconds' => Schema::number(0)]),
                Schema::object(['accepted' => Schema::boolean()], ['accepted']),
            ],
            'server.logs' => [
                Schema::object(['lines' => Schema::integer(1, 200)->describe('How many trailing lines to answer with; the newest survive the line and byte caps. Default 100.')]),
                Schema::object([
                    'lines' => Schema::arrayOf(Schema::string(), 200)->describe('Flattened server.log lines, oldest first (control bytes collapsed, each line clipped); the newest survive the byte cap.'),
                    'reason' => Schema::string(35)->nullable()->describe('`no_log` when this server has no regular server.log to read — a foreground launch never wrote one; null otherwise. Machine token: server text stays untranslated, the browser maps it to chrome.'),
                ], ['lines']),
            ],
            'client.viewing' => [
                Schema::object([
                    'sessionIds' => Schema::arrayOf(Schema::ref(D::SESSION_ID), 50),
                    'foreground' => Schema::ref(D::SESSION_ID)->nullable(),
                    'narrate' => Schema::boolean()->describe('Narrate every followed session that is not in front, instead of streaming it.'),
                ]),
                Schema::object([
                    'narrated' => Schema::arrayOf(Schema::ref(D::SESSION_ID))->describe('The followed sessions this client now hears as narration.'),
                ], ['narrated']),
            ],

            'session.list' => [
                Schema::object([
                    'limit' => Schema::integer(1, 200),
                    'cursor' => Schema::ref(D::SESSION_ID),
                    'query' => Schema::string(256),
                    'search' => Schema::string(256)->describe('LIKE prefilter over name, last preview and id — the pre-full-text search shape; an attach resolving a session by id or name sends this, never `query`.'),
                    'find' => Schema::string(256)->describe('What a person types to find a session: those with it in their name, last preview or id first, then those with it in their messages. Without query and search.'),
                    'archived' => Schema::boolean()->describe('true lists ONLY archived sessions; omitted or false lists the unarchived ones (the historical law).'),
                    'nested' => Schema::boolean()->describe('With query, search or find: also find sub-agent sessions, which name their parent.'),
                    'pinnedFirst' => Schema::boolean()->describe('Every pinned session before the others, on the first page however old it is; else the order says nothing of pins.'),
                    'runs' => Schema::boolean()->describe('Also count the runs of each session (`children`), for a client that shows them.'),
                    'root' => $root,
                    'sessions' => $sessions,
                ]),
                $page($summary),
            ],
            'session.children' => [
                Schema::object([
                    ...$sid,
                    'parentRunId' => Schema::string(128)->describe('A run of the session: what it started. Omitted = what the session itself did.'),
                    'runId' => Schema::string(128)->describe('Only this run, whoever started it; the other parameters are then unused.'),
                    'limit' => Schema::integer(1, SessionTreeMethods::MAX_LIMIT)->describe(SessionTreeMethods::DEFAULT_LIMIT.' when omitted.'),
                    'cursor' => Schema::string(256),
                ], ['sessionId']),
                Schema::object([
                    'items' => Schema::arrayOf(Schema::object([
                        'runId' => Schema::string(),
                        'kind' => Schema::enum([SessionRuns::KIND_SUBAGENT, SessionRuns::KIND_BACKGROUND, SessionRuns::KIND_WORKFLOW]),
                        'agent' => Schema::string(),
                        'description' => Schema::string(),
                        'status' => Schema::string()->describe('`running`, how it ended (`complete`, `failed`, `cancelled`, ...), `lost` when its process is gone, or `unknown`.'),
                        'startedAt' => Schema::integer(0)->nullable()->describe('Milliseconds since the epoch.'),
                        'finishedAt' => Schema::integer(0)->nullable(),
                        'childSessionId' => Schema::string()->nullable()->describe('The session the finished run was stored as.'),
                        'children' => Schema::integer(0)->describe('Runs this one started.'),
                        'transcript' => Schema::enum([SessionRuns::TRANSCRIPT_AVAILABLE, SessionRuns::TRANSCRIPT_EXPIRED, SessionRuns::TRANSCRIPT_NONE])->describe('Whether `agents.transcript` has it; `expired` when it is no longer on disk, `none` for a workflow.'),
                    ], ['runId', 'kind', 'agent', 'description', 'status', 'startedAt', 'finishedAt', 'childSessionId', 'children', 'transcript'], false))->describe('Running ones first, then the newest.'),
                    'nextCursor' => Schema::string()->nullable(),
                    'total' => Schema::integer(0),
                    'running' => Schema::integer(0),
                ], ['items', 'nextCursor', 'total', 'running'], false),
            ],
            'session.create' => [
                Schema::object([
                    'name' => Schema::string(256),
                    'permissionMode' => Schema::ref(D::PERMISSION_MODE),
                    'ephemeral' => Schema::boolean()->describe('Incognito: a live session that persists nothing — no store row, no transcript saves, no usage records, no title or memory passes — and is dropped by the hub on close.'),
                    'root' => $root,
                ]),
                $summary,
            ],
            'session.get' => [Schema::object([...$sid, 'limit' => Schema::integer(1, SessionSnapshot::MAX_PAGE_ROWS), 'beforeIndex' => Schema::integer(0)], ['sessionId']), Schema::ref(D::SNAPSHOT)],
            'session.subscribe' => [
                Schema::object([...$sid, 'afterSeq' => Schema::integer(0), 'mode' => Schema::enum(['full', 'narration']), 'snapshotLimit' => Schema::integer(1, SessionSnapshot::MAX_PAGE_ROWS)], ['sessionId']),
                Schema::ref(D::SUBSCRIPTION),
            ],
            'session.unsubscribe' => [$sessionOnly, Schema::object(['unsubscribed' => Schema::boolean()], ['unsubscribed'])],
            'session.rename' => [Schema::object([...$sid, 'name' => Schema::string(256)], ['sessionId', 'name']), $summary],
            'session.fork' => [$sessionOnly, $summary],
            'session.close' => [
                Schema::object([...$sid, 'force' => Schema::boolean()], ['sessionId']),
                Schema::object(['closed' => Schema::boolean()], ['closed']),
            ],
            'session.delete' => [
                Schema::object([...$sid, 'force' => Schema::boolean()], ['sessionId']),
                Schema::object(['deleted' => Schema::arrayOf(Schema::ref(D::SESSION_ID))], ['deleted']),
            ],
            'session.export' => [
                Schema::object([
                    ...$sid,
                    'format' => Schema::enum(['markdown', 'json', 'text']),
                    'offset' => Schema::integer(0)->describe('Byte offset into the rendered transcript; the page backs up to a UTF-8 lead byte. Only read with limit.'),
                    'limit' => Schema::integer(SessionMethods::EXPORT_MIN_PAGE_BYTES, SessionMethods::EXPORT_MAX_PAGE_BYTES)->describe('Ask for a page instead of the whole transcript; the answer shrinks further if the page would not fit the frame. Omitted: one unpaged answer.'),
                    'revision' => Schema::string(64)->describe('The revision a previous page reported; a page 2+ whose session re-rendered is refused export_changed so pages from two renders can never splice.'),
                    'withheld' => $withheld,
                ], ['sessionId']),
                Schema::object([
                    'format' => Schema::enum(['markdown', 'json', 'text']),
                    'content' => Schema::string(),
                    'offset' => Schema::integer(0)->describe('The lead-byte-aligned byte this page starts at.'),
                    'nextOffset' => Schema::integer(0)->describe('Where the next page begins; the offset to send back (computed by the server, never by re-encoding the text).'),
                    'total' => Schema::integer(0)->describe('Total bytes of the rendered transcript this revision covers.'),
                    'more' => Schema::boolean()->describe('False on the last page; join the contents seen so far.'),
                    'revision' => Schema::string(64)->describe('xxh128 of the whole rendered transcript; echo it on the next page.'),
                ], ['format', 'content']),
            ],
            'session.import' => [
                Schema::object([
                    'content' => Schema::string(SessionMethods::IMPORT_MAX_CONTENT_BYTES)->describe('The transcript body to import, up to the verified inbound WS frame ceiling (ServerConfig::MAX_CLIENT_FRAME_BYTES less envelope headroom); a longer body is refused as an invalid param before dispatch, a malformed one as import_refused.'),
                    'format' => Schema::enum(\array_map(static fn (ImportFormat $case): string => $case->value, ImportFormat::cases()))->describe('How to read the body; omitted, the importer detects it from the leading structure.'),
                    'name' => Schema::string(256),
                    'root' => $root,
                ], ['content']),
                $summary,
            ],
            'session.archive' => [$sessionOnly, $summary],
            'session.unarchive' => [$sessionOnly, $summary],
            'session.pin' => [Schema::object([...$sid, 'pinned' => Schema::boolean()], ['sessionId', 'pinned']), $summary],
            'session.share' => [
                Schema::object([...$sid, 'days' => Schema::integer(1, ShareStore::MAX_EXPIRY_DAYS)], ['sessionId']),
                Schema::object([
                    'token' => Schema::string(ShareStore::TOKEN_BYTES * 2),
                    'path' => Schema::string(),
                    'format' => Schema::enum([ShareSession::FORMAT_HTML]),
                    'expiresAt' => Schema::integer(0),
                ], ['token', 'path', 'format', 'expiresAt']),
            ],
            'session.unshare' => [
                Schema::object(['token' => Schema::string(ShareStore::TOKEN_BYTES * 2)], ['token']),
                Schema::object(['revoked' => Schema::boolean()], ['revoked']),
            ],
            'session.shares' => [
                Schema::object(['sessionId' => Schema::ref(D::SESSION_ID)]),
                $items(Schema::object([
                    'sessionId' => Schema::ref(D::SESSION_ID),
                    'sessionName' => Schema::string()->nullable(),
                    'token' => Schema::string(ShareStore::TOKEN_BYTES * 2),
                    'tokenPrefix' => Schema::string(SessionMethods::SHARE_TOKEN_PREFIX_CHARS),
                    'path' => Schema::string(),
                    'format' => Schema::enum([ShareSession::FORMAT_HTML]),
                    'expiresAt' => Schema::integer(0),
                ], ['sessionId', 'sessionName', 'token', 'tokenPrefix', 'path', 'format', 'expiresAt'])),
            ],
            'session.setMode' => [
                Schema::object([...$sid, 'permissionMode' => Schema::ref(D::PERMISSION_MODE)], ['sessionId', 'permissionMode']),
                Schema::object(['permissionMode' => Schema::ref(D::PERMISSION_MODE)], ['permissionMode']),
            ],

            AuthorizationMethods::METHOD => [
                Schema::object([
                    ...$sid,
                    'principal' => Schema::object([
                        'platform' => Schema::string()->describe('The chat platform, in the plugin\'s own word.'),
                        'id' => Schema::string()->describe('The person\'s user id on the platform.'),
                        'account' => Schema::string()->describe('The account the site knows the person by.'),
                        'label' => Schema::string()->describe('The name others see; cut to one line of 64 characters.'),
                    ], ['platform', 'id', 'account', 'label'], false),
                    'policy' => Schema::object([
                        'tools' => Schema::arrayOf(Schema::string())->describe('The only tool calls the person\'s work may make, as permission rules; an empty list allows none.'),
                        'deny' => Schema::arrayOf(Schema::string())->describe('Tool calls it may not make, whatever `tools` says.'),
                        'modeCeiling' => Schema::enum(\array_column(ModeCeiling::cases(), 'value'))->describe('The most permissive mode it runs in.'),
                        'commands' => Schema::arrayOf(Schema::string())->describe('The slash commands the person may use, in lower case and without the slash.'),
                        'approve' => Schema::enum(\array_column(ApproveLevel::cases(), 'value'))->describe('Whose permission questions the person may answer: nobody\'s, their own, or everybody\'s.'),
                    ], ['tools', 'deny', 'modeCeiling', 'commands', 'approve'], false),
                ], ['sessionId', 'principal', 'policy']),
                Schema::object([AuthorizationMethods::PARAM => Schema::string(64)], [AuthorizationMethods::PARAM]),
            ],
            'session.send' => [
                Schema::object([
                    ...$sid,
                    'text' => Schema::string(ServerConfig::MAX_CLIENT_MESSAGE_BYTES),
                    'delivery' => Schema::enum(['queue', 'steer', 'interrupt']),
                    'notice' => Schema::boolean()->describe('True when the client\'s harness wrote the text (a background result, a goal follow-up): it is recorded as a notice, not as the user\'s words, and its `@` mentions attach nothing.'),
                    ChatApproval::PARAM => self::chatApproval(),
                    AuthorizationMethods::PARAM => self::authorizationId(),
                    // WEB-5b: pasted images, base64. `data` is strict base64 and
                    // `mime` a claim — the handler sniffs the bytes and refuses
                    // any mismatch; the caps here bound the frame, the handler
                    // bounds the decoded budget.
                    'images' => Schema::arrayOf(Schema::object([
                        'name' => Schema::string(256),
                        'mime' => Schema::enum(TurnMethods::PASTED_IMAGE_MIMES),
                        'data' => Schema::string(TurnMethods::MAX_IMAGE_B64_CHARS),
                    ], ['mime', 'data']), TurnMethods::MAX_IMAGES),
                    // C-WEB-4.e: uploaded documents, base64 — same law, PDF
                    // bytes only, and the `data` cap is the exact base64
                    // length of the images' and documents' SHARED decoded
                    // budget, the largest lone upload that still rides a
                    // frame. The handler sums both legs into it.
                    'documents' => Schema::arrayOf(Schema::object([
                        'name' => Schema::string(256),
                        'mime' => Schema::enum(TurnMethods::PASTED_DOCUMENT_MIMES),
                        'data' => Schema::string(TurnMethods::MAX_DOCUMENT_B64_CHARS),
                    ], ['mime', 'data']), TurnMethods::MAX_DOCUMENTS),
                ], ['sessionId', 'text']),
                Schema::ref(D::ADMISSION),
            ],
            'session.cancel' => [
                Schema::object([...$sid, 'turnId' => Schema::string(64), 'mode' => Schema::enum(['hard', 'soft']), 'clearQueue' => Schema::boolean(), AuthorizationMethods::PARAM => self::authorizationId()], ['sessionId']),
                Schema::object(['cancelled' => Schema::boolean(), 'mode' => Schema::enum(['hard', 'soft']), 'cleared' => Schema::integer(0)], ['cancelled', 'mode', 'cleared']),
            ],
            'session.received' => [
                Schema::object([...$sid, 'keys' => Schema::arrayOf(Schema::string(64), TurnMethods::MAX_ASKED_KEYS)], ['sessionId', 'keys']),
                Schema::object([
                    'stored' => Schema::arrayOf(Schema::string())->describe('In the transcript: these are never sent again, also when their turn was cut off.'),
                    'held' => Schema::arrayOf(Schema::string())->describe('Waiting in the running session, which will take them in.'),
                    'interrupted' => Schema::boolean()->describe('What the session did last was cut off when its process went away: a turn, a message no turn had begun for, or a `!` command.'),
                ], ['stored', 'held', 'interrupted']),
            ],
            'session.queue' => [$sessionOnly, $items(Schema::ref(D::QUEUE_ENTRY))],
            'session.dequeue' => [
                Schema::object([...$sid, 'queueId' => Schema::string(32)], ['sessionId', 'queueId']),
                Schema::object(['dequeued' => Schema::boolean()], ['dequeued']),
            ],

            'permission.respond' => [
                Schema::object([
                    ...$sid,
                    'askId' => Schema::string(64),
                    'reply' => Schema::enum(['once', 'always', 'reject']),
                    'note' => Schema::string(2048),
                    'cascade' => Schema::boolean(),
                    'remember' => Schema::enum(['session', 'project', 'user']),
                    'scope' => Schema::enum(['file', 'dir'])->describe('on an always to a protect-files policy question: file answers for that file alone, dir for everything under the matched protected directory; both are session grants, never saved; ignored by every other question'),
                    'pattern' => Schema::string(PermissionMethods::PATTERN_BYTES)->describe('on an always to a question whose `alwaysScope` has `edit`: the scope to remember in place of the offered one, written as `edit` is (`git push origin main`). It must cover this very call and allow nothing the offer does not; otherwise the answer is refused `scope_refused` with the reason, nothing is granted and the question stays open. `remember: "user"` then saves this scope'),
                    'byUser' => Schema::boolean()->describe('on a reject: true when a person refused. The model is then told that the user rejected the call, and the note is passed on as the user\'s words; without it the note is passed on as a plain reason; the same holds for a question relayed from a background run'),
                    'askToken' => Schema::string(64)->describe('required on an answer to a question relayed from a background run: the `askToken` its `permission.asked` carried (missing: `ask_token_required`; an earlier asking\'s: `ask_reissued`); ignored by every other question'),
                    AuthorizationMethods::PARAM => self::authorizationId(),
                ], ['sessionId', 'askId', 'reply']),
                Schema::object([
                    'applied' => Schema::boolean(),
                    'askId' => Schema::string(),
                    'reply' => Schema::enum(['once', 'always', 'reject'])->nullable(),
                    'cascaded' => Schema::arrayOf(Schema::string()),
                    'saved' => Schema::string(2048)->nullable()->describe('With remember "user": the notice naming where the answer\'s rule was saved, or why it was not; null when nobody asked to save.'),
                    'granted' => Schema::string()->nullable()->describe('What the session allows from now on because of this answer, in the words of the question\'s `alwaysScope`, or the paths of a protect-files question; null when nothing is remembered.'),
                ], ['applied', 'askId', 'cascaded']),
            ],
            'permission.pending' => [
                Schema::object($sid),
                $items(Schema::ref(D::PENDING_ASK)->describe('Each also carries its sessionId.')),
            ],
            'permission.rules' => [
                Schema::object($sid),
                Schema::object([
                    'mode' => Schema::ref(D::PERMISSION_MODE)->nullable(),
                    'modeSource' => Schema::string()->nullable(),
                    'rules' => Schema::arrayOf(Schema::object([
                        'pattern' => Schema::string(),
                        'action' => Schema::string(),
                        'tier' => Schema::enum(['user', 'config'])->describe('`user` for a rule the user saved through `p` / `remember: "user"` (numbered by savedIndex, the same count permission.forget and `/permissions saved` address by); `config` for every other configured row.'),
                        'savedIndex' => Schema::integer(1)->nullable(),
                    ], ['pattern', 'action', 'tier'])),
                    'sessionGrants' => Schema::arrayOf(Schema::string()),
                ], ['mode', 'rules', 'sessionGrants']),
            ],
            'permission.forget' => [
                Schema::object([
                    'pattern' => Schema::string(512),
                    'index' => Schema::integer(1)->describe('The 1-based number the saved list shows; exactly one of pattern or index.'),
                ]),
                Schema::object([
                    'removed' => Schema::arrayOf(Schema::object(['pattern' => Schema::string(), 'action' => Schema::string()], ['pattern', 'action'])),
                    'path' => Schema::string(),
                ], ['removed', 'path']),
            ],
            'permission.audit' => [
                Schema::object([...$sid, 'limit' => Schema::integer(1, AuditLogReader::MAX_ROWS)->describe('Rows wanted, newest last; the server caps the read at ' . AuditLogReader::MAX_ROWS . '.')]),
                Schema::object([
                    'rows' => Schema::arrayOf(Schema::object([
                        'time' => Schema::string(19),
                        'session' => Schema::string(),
                        'tool' => Schema::string(),
                        'account' => Schema::string()->describe('In a session people of a chat are authorized in: the account of the person whose call it was.'),
                        'principalId' => Schema::string()->describe('The id of that person on their platform.'),
                        'verdict' => Schema::enum(AuditLogReader::verdicts()),
                        'kind' => Schema::string(512)->nullable(),
                        'reason' => Schema::string()->nullable(),
                    ], ['time', 'session', 'tool', 'verdict']), AuditLogReader::MAX_ROWS),
                    'unreadable' => Schema::boolean(),
                ], ['rows', 'unreadable']),
            ],

            'checkpoints.list' => [$sessionOnly, $items(Schema::object([
                'index' => Schema::integer(0),
                'messageId' => Schema::string()->describe('The prompt the checkpoint was taken for; `/rewind --to <messageId>` goes back to just before it.'),
                'prompt' => Schema::string()->describe('The start of that prompt.'),
                'createdAt' => Schema::string(),
                'files' => Schema::boolean()->describe('Whether the checkpoint holds a snapshot of this project\'s files, so `--files` and `--both` have something to restore.'),
            ], ['index', 'messageId', 'prompt', 'createdAt', 'files']))],
            'checkpoints.changes' => [Schema::object($sid + ['messageId' => Schema::string()], ['sessionId', 'messageId']), Schema::object([
                'overwritten' => Schema::integer(0)->nullable()->describe('Files that would be written over or brought back; null, like `deleted`, when it cannot be known.'),
                'deleted' => Schema::integer(0)->nullable()->describe('Files created since that would be deleted.'),
            ], ['overwritten', 'deleted'])],

            'command.list' => [$sessionOnly, $items(Schema::object([
                'name' => Schema::string(),
                'description' => Schema::string(),
                'argumentHint' => Schema::string()->nullable(),
                'source' => Schema::enum(['builtin', 'file', 'mcp', 'skill']),
                'runsIn' => Schema::enum(['server', 'client']),
                'label' => Schema::string()->describe('A menu\'s words for the command.'),
                'aliases' => Schema::arrayOf(Schema::string())->describe('Other spellings `command.exec` takes.'),
                'action' => Schema::enum(\array_column(WebAction::cases(), 'value'))->describe('What a web client does itself for the bare `/name`. With arguments the command goes to `command.exec`, whose `ui_only` refusal repeats it when the server cannot do it.'),
                'instead' => Schema::string()->describe('What to do where the command can do nothing: on the web, for one that only a terminal has.'),
                'scope' => Schema::enum(['read', 'write'])->describe('What a principal needs for the bare command.'),
                'slash' => Schema::boolean()->describe('False for a row that has no `/name`: a palette lists it, a slash menu does not.'),
            ], ['name', 'source', 'runsIn']))],
            'command.exec' => [
                Schema::object([...$sid, 'name' => Schema::string(128), 'args' => Schema::string(65_536), ChatApproval::PARAM => self::chatApproval(), AuthorizationMethods::PARAM => self::authorizationId()], ['sessionId', 'name']),
                Schema::oneOf(
                    Schema::ref(D::ADMISSION)->describe('A command file, or a built-in queued behind the running turn: admitted like session.send, plus empty `rows` and `effects`.'),
                    Schema::object([
                        'rows' => Schema::arrayOf(Schema::object([
                            'role' => Schema::string(),
                            'content' => Schema::string(),
                            'uiOnly' => Schema::boolean(),
                        ], ['role', 'content', 'uiOnly'])),
                        'effects' => Schema::arrayOf(Schema::string()),
                        'effectData' => Schema::object([
                            'sessionId' => Schema::ref(D::SESSION_ID)->describe('With `switch-session`: the session the command created and moves to.'),
                            'draft' => Schema::string()->describe('With `restore-checkpoint`: the prompt the rewind took back, for the composer.'),
                            'prompt' => Schema::string()->describe('With `submit-prompt`: what the command sent to the model.'),
                        ])->describe('What a client needs to follow the effects; absent when none of them needs any.'),
                        'turn' => Schema::ref(D::ADMISSION)->describe('With `submit-prompt`: the turn that prompt started. Absent when it was refused; the last row then says why.'),
                    ], ['rows', 'effects'], open: false)->describe('A built-in run on the server: the rows it appended and the kinds of the effects it applied.'),
                ),
            ],

            'models.list' => [$sessionOnly, Schema::object([
                'items' => Schema::arrayOf(Schema::object([
                    'provider' => Schema::string(),
                    'model' => Schema::string()->describe('What `/model <provider> <model>` takes; empty for a provider that names no model, where `/model <provider>` alone switches to it.'),
                    'current' => Schema::boolean(),
                    'aliases' => Schema::arrayOf(Schema::string())->describe('Names of yours for it (`modelAliases`).'),
                ], ['provider', 'model', 'current']))->describe('By provider; within one, the running, saved and configured models first.'),
            ], ['items'])],

            'mcp.resources' => [
                $sessionOnly,
                Schema::object([
                    'status' => Schema::enum(['started', 'not-started']),
                    'servers' => Schema::arrayOf(Schema::object([
                        'server' => Schema::string(200),
                        'resources' => Schema::arrayOf(Schema::object([
                            'uri' => Schema::string(512),
                            'name' => Schema::string(200),
                            'mimeType' => Schema::string(128)->nullable(),
                            'description' => Schema::string(400)->nullable(),
                        ], ['uri', 'name'])),
                    ], ['server', 'resources'])),
                ], ['status', 'servers']),
            ],

            'settings.schema' => [$empty, Schema::object([
                'items' => Schema::arrayOf(Schema::object([
                    'key' => Schema::string(),
                    'type' => Schema::string(),
                    'default' => Schema::any()->describe('The raw fallback inside the schema — the value a reader falls back to when no tier sets the key. It is NOT necessarily the shipped effective default: when one raw value cannot say it (permissionMode depends on the entry point), the floored truth rides `defaultText`, and that is what docs and the settings view print.'),
                    'defaultText' => Schema::string()->describe('The human spelling of the effective default, present when the raw `default` cannot say it alone; absent when the raw default is the answer.'),
                    'group' => Schema::string(),
                    'label' => Schema::string(),
                    'help' => Schema::string(),
                    'enum' => Schema::arrayOf(Schema::any()),
                    'options' => Schema::arrayOf(Schema::string())->describe('The choices a pick-one field offers (the enum, or the launch\'s list: themes, providers…).'),
                    'min' => Schema::number(),
                    'max' => Schema::number(),
                    'riskClass' => Schema::string(),
                    'applies' => Schema::enum(['live', 'next-turn', 'reload', 'restart', 'frozen']),
                    'appliesLabel' => Schema::string(),
                    'ui' => Schema::enum(['easy', 'list', 'complex', 'read-only', 'hidden']),
                    'layered' => Schema::boolean(),
                    'projectSettable' => Schema::boolean(),
                    'envVar' => Schema::string()->describe('The environment variable that, when set, locks the key.'),
                    'cliFlag' => Schema::string(),
                    'sensitive' => Schema::boolean(),
                    'writableRemotely' => Schema::boolean(),
                    'remoteRefusal' => Schema::string()->describe('Why a client may not write the key; absent when it may.'),
                ], ['key', 'type', 'group', 'label', 'riskClass', 'applies', 'sensitive', 'writableRemotely'])),
                'tiers' => Schema::arrayOf(Schema::object([
                    'scope' => Schema::enum(['user', 'project', 'project-shared']),
                    'label' => Schema::string(),
                    'path' => Schema::string(),
                    'writable' => Schema::boolean(),
                    'refusal' => Schema::string(),
                ], ['scope', 'label', 'writable']))->describe('The tiers a save can target, and whether each can be written now.'),
            ], ['items'])],
            'settings.get' => [
                Schema::object(['scope' => Schema::enum(['effective', 'user', 'project', 'project-shared'])]),
                Schema::object([
                    'scope' => Schema::enum(['effective', 'user', 'project', 'project-shared']),
                    'values' => Schema::map(Schema::any())->describe('Effective: key => {value, source, sourceLabel, sourcePath, shadowed, locked, lockReason}. A tier: the file\'s own object.'),
                    'files' => Schema::arrayOf(Schema::object([
                        'role' => Schema::string(),
                        'path' => Schema::string(),
                        'status' => Schema::string(),
                        'note' => Schema::string(),
                    ], ['role', 'path', 'status', 'note']))->describe('Effective only: the files behind the layers, and whether each was read.'),
                ], ['scope', 'values']),
            ],
            'settings.preview' => [
                Schema::object([
                    'scope' => Schema::enum(['user', 'project', 'project-shared']),
                    'set' => Schema::map(Schema::any()),
                    'unset' => Schema::arrayOf(Schema::string(128), 200),
                    'key' => Schema::string(128),
                    'value' => Schema::any(),
                    'reset' => Schema::boolean(),
                ]),
                Schema::object([
                    'scope' => Schema::string(),
                    'path' => Schema::string()->nullable(),
                    'canSave' => Schema::boolean(),
                    'refusals' => Schema::map(Schema::string())->describe('key (`*` for the tier) => why the save is refused'),
                    'changes' => Schema::arrayOf(Schema::object([
                        'key' => Schema::string(),
                        'action' => Schema::enum(['set', 'reset']),
                        'value' => Schema::any(),
                        'applies' => Schema::string(),
                        'appliesLabel' => Schema::string(),
                    ], ['key', 'action', 'applies', 'appliesLabel'])),
                    'applySummary' => Schema::string(),
                    'notes' => Schema::arrayOf(Schema::string()),
                    'diff' => Schema::string()->describe('The target file\'s JSON, before and after, as unified-diff hunks; secrets masked.'),
                ], ['scope', 'path', 'canSave', 'refusals', 'changes', 'applySummary', 'notes', 'diff']),
            ],
            'settings.set' => [
                Schema::object([
                    'key' => Schema::string(128),
                    'value' => Schema::any(),
                    'reset' => Schema::boolean(),
                    'set' => Schema::map(Schema::any()),
                    'unset' => Schema::arrayOf(Schema::string(128), 200),
                    'scope' => Schema::enum(['user', 'project', 'project-shared']),
                ]),
                Schema::object([
                    'key' => Schema::string(),
                    'scope' => Schema::string(),
                    'written' => Schema::string(),
                    'applies' => Schema::string(),
                    'changed' => Schema::arrayOf(Schema::string()),
                    'appliesByKey' => Schema::map(Schema::string()),
                ], ['scope', 'written', 'changed']),
            ],

            // `sessionId` picks the project whose notes are meant; none is the server's own.
            'memory.list' => [Schema::object([...$sid, 'scope' => $memoryScope]), $items(Schema::ref(D::MEMORY_ENTRY))],
            'memory.search' => [Schema::object([...$sid, 'query' => Schema::string(1024), 'limit' => Schema::integer(1, 500)], ['query']), $items(Schema::ref(D::MEMORY_ENTRY))],
            'memory.add' => [
                Schema::object([...$sid, 'content' => Schema::string(65_536)->describe('Empty text and project notes over the store bound (ProjectMemoryWriter::MAX_CONTENT_BYTES, setting memory.projectNoteMaxBytes) are refused as invalid_params.'), 'scope' => $memoryScope, 'tags' => Schema::arrayOf(Schema::string(), 32)], ['content']),
                Schema::object([
                    'id' => Schema::string(),
                    'source' => Schema::enum(['home', 'repo']),
                    'fellBackToHome' => Schema::boolean()->describe('True when a project note could not land in the repository store and went to the home directory instead (never silent).'),
                ], ['id', 'source']),
            ],
            'memory.edit' => [
                Schema::object([...$sid, 'id' => Schema::string(128), 'content' => Schema::string(65_536)], ['id', 'content']),
                Schema::object(['id' => Schema::string()], ['id']),
            ],
            'memory.delete' => [Schema::object([...$sid, 'id' => Schema::string(128)], ['id']), Schema::object(['deleted' => Schema::boolean()], ['deleted'])],
            'memory.log' => [
                Schema::object([...$sid, 'limit' => Schema::integer(1, MemoryHistory::MAX_LOG_ENTRIES)->describe('Newest revisions to list (default memory.log\'s own default). Like /memory log, this commits pending changes first so the list ends at what is on disk now.')]),
                $items(Schema::object([
                    'sha' => Schema::string(),
                    'shortSha' => Schema::string(),
                    'committedAt' => Schema::string()->describe('ISO-8601 (DATE_ATOM) commit time.'),
                    'subject' => Schema::string(),
                ], ['sha', 'shortSha', 'committedAt', 'subject'])),
            ],
            'memory.undo' => [
                Schema::object([...$sid, 'revision' => Schema::string(64)->describe('Hex commit id as memory.log lists; omitted means the state before the newest commit.')]),
                Schema::object([
                    'restored' => Schema::string()->describe('The revision the store was restored to.'),
                    'commit' => Schema::string()->nullable()->describe('New commit id, or null when the restored tree equalled the current one.'),
                ], ['restored']),
            ],

            'token.grant' => [
                Schema::object([
                    'label' => Schema::string(64),
                    'scopes' => Schema::arrayOf(Schema::enum(['read']))->describe('v1 read-only allowlist; any other scope is refused.'),
                    'days' => Schema::integer(1, 365)->describe('Grant lifetime in days; absent means 30.'),
                    'sessionIds' => Schema::arrayOf(Schema::ref(D::SESSION_ID))->describe('Pin the grant to these sessions; absent means unpinned.'),
                ], ['label', 'scopes']),
                Schema::object([
                    'id' => Schema::string(),
                    'token' => Schema::string()->describe('The full cv1_ token — presented ONCE at mint, never again on any surface.'),
                    'label' => Schema::string(64),
                    'scopes' => Schema::arrayOf(Schema::enum(['read'])),
                    'createdAt' => Schema::string(),
                    'expiresAt' => Schema::string(),
                ], ['id', 'token', 'label', 'scopes', 'createdAt', 'expiresAt']),
            ],

            'token.list' => [
                $empty,
                Schema::object([
                    'tokens' => Schema::arrayOf(Schema::object([
                        'id' => Schema::string(),
                        'label' => Schema::string(64),
                        'scopes' => Schema::arrayOf(Schema::enum(['read'])),
                        'sessionIds' => Schema::arrayOf(Schema::ref(D::SESSION_ID)),
                        'createdAt' => Schema::string(),
                        'expiresAt' => Schema::string(),
                    ], ['id', 'label', 'scopes', 'createdAt', 'expiresAt'])->describe('The hash and the token are NEVER present on this surface.')),
                ], ['tokens']),
            ],

            'token.revoke' => [
                Schema::object(['id' => Schema::string()], ['id']),
                Schema::object(['revoked' => Schema::enum([true])], ['revoked'])->describe('Unknown or already-revoked ids answer through the existing uniform error shape — no existence oracle.'),
            ],

            'context.sources' => [
                $sessionOnly,
                Schema::ref(D::CONTEXT_SOURCES),
            ],

            'context.trust' => [
                Schema::object([
                    ...$sid,
                    'askId' => Schema::string(16)->describe('The trust prompt\'s id, as permission.asked (kind "trust") carried it — one answer settles that prompt\'s target only; the root\'s other prompts stay open.'),
                    'decision' => Schema::enum(['grant', 'reject']),
                    'remember' => Schema::enum(['session', 'user', 'project'])->describe('`user` writes the root into your own config under the answered prompt\'s target list — `trustedProjectMcp` for an `mcp` or `mcp-pin` row, the matching `trustedProject*` key for the others (effective next launch, like the TUI grant) — and refuses `trust_write_failed`, leaving the prompt open, when that write does not land; `session` — or omitted — settles for this server only; `project` is refused: a project cannot grant itself trust (the permission.respond posture).'),
                ], ['sessionId', 'askId', 'decision']),
                Schema::object([
                    'askId' => Schema::string(16),
                    'status' => Schema::enum(['granted', 'rejected']),
                    'persisted' => Schema::boolean()->describe('True only when the user-tier write landed.'),
                ], ['askId', 'status', 'persisted']),
            ],

            'context.instructionRead' => [
                Schema::object([
                    ...$sid,
                    'entry' => Schema::string(64)->describe('The `entry` of a context.sources instructionFiles row.'),
                ], ['sessionId', 'entry']),
                Schema::object([
                    'entry' => Schema::string(64),
                    'bytes' => Schema::integer(0)->describe('The size of the file itself; the listing\'s figure counts its imports as well.'),
                    'revision' => Schema::string(64)->describe('Digest of these bytes, for context.instructionWrite\'s `expectRevision`.'),
                    'content' => Schema::string()->describe('The whole text, never a part of it.'),
                ], ['entry', 'bytes', 'revision', 'content']),
            ],

            'context.instructionWrite' => [
                Schema::object([
                    ...$sid,
                    'entry' => Schema::string(64)->describe('The `entry` of a context.sources instructionFiles row. Exactly one of `entry` / `path` must be spelled.'),
                    'path' => Schema::string(4096)->describe('Only the word `personal`: your own ~/.candy-code/AGENTS.md, which resolves server-side so a first quick-add works before the file exists. Any real path is refused `instruction_path_retired`; a listed file is named by its `entry`.'),
                    'content' => Schema::string(InstructionFileLoader::MAX_DOCUMENT_BYTES)->describe('The full replacement text (the loader\'s per-document size cap; an instruction document larger than the prompt would ever read back is refused `instruction_too_large`). An empty text needs `expectRevision` beside it. Exactly one of `content` / `append` must be spelled (`instruction_mode`).'),
                    'append' => Schema::string(InstructionFileLoader::MAX_DOCUMENT_BYTES)->describe('Raw bytes appended under a lock instead of replacing — the web Composer spells the TUI quick-add line (`- note\\n`) through this. The result must still fit the cap.'),
                    'expectBytes' => Schema::integer(0)->describe('Conflict latch: the byte count the editor measured. A different count on disk now refuses `instruction_changed` — the same law the memory note save follows — so two surfaces cannot silently overwrite each other.'),
                    'expectRevision' => Schema::string(64)->describe('Conflict latch: the `revision` context.instructionRead answered with. Any other content on disk now refuses `instruction_changed`, one of the same length as well.'),
                ], ['sessionId']),
                Schema::object([
                    'path' => Schema::string(4096)->describe('The resolved file actually written.'),
                    'bytes' => Schema::integer(0)->describe('The file\'s byte count after the write.'),
                    'mode' => Schema::enum(['replace', 'append']),
                ], ['path', 'bytes', 'mode']),
            ],

            // In `agents.list`, `bg.*`, `schedules.*` and `workflow.list`/`pause`/`status` a
            // `sessionId` picks the project meant; none is the server's own.
            'agents.list' => [Schema::object($sid), $items(Schema::object([
                'name' => Schema::string(),
                'description' => Schema::string(),
                'model' => Schema::string(),
                'provider' => Schema::string(),
                'permissionMode' => Schema::ref(D::PERMISSION_MODE),
                'active' => Schema::boolean(),
                // C-AGT-4.c: the preset's declaring `mode:` frontmatter,
                // through the same leniency law the TUI's primary cycle
                // follows (PrimaryAgentRoster::presented): a preset naming no mode
                // — or naming one the enum does not hold — answers `all`.
                // `subagent` presets are what a web primary-agent picker must
                // not offer; `all`/`primary` rows may be.
                'mode' => Schema::enum(['primary', 'subagent', 'all'])->describe('The preset\'s declaring frontmatter `mode:`; absent or unreadable answers `all`.'),
                'color' => Schema::string(7)->describe('The preset\'s `color:` vocabulary resolved through the same AgentColor law the TUI strip follows, as a `#rrggbb` hex against the server\'s default theme; omitted when the preset names no color or names one that does not resolve legibly.'),
            ], ['name']))],
            'agents.subtree' => [Schema::object([...$sid, 'background' => Schema::boolean()->describe('Only the runs outside the session\'s turns, which no `subagent.*` event tells of: cheap to ask again while one works.')], ['sessionId']), Schema::object([
                'items' => Schema::arrayOf(Schema::map(Schema::any())->describe('A run of the session: a delegated one\'s latest `subagent.*` event data, from the session\'s log and the live feed, or a background agent, /bg or /fork session or workflow run in the same shape. Each also has `kind` (`agent`, `workflow` or `session`), `acceptsMessages`, `refusal` (null, or a `MessageRefusal`), `messagesAs` (`user`, `parent`: the run cannot verify the user and takes a message as the main agent\'s, or null: it goes to no mailbox), `controls` (the `agents.control` verbs it takes now) and `workflowRunId` (null, or what workflow.steps takes).')),
                'open' => Schema::boolean()->describe('Whether this server has the session open. When not (a terminal has, or nobody), its runs can be read but not messaged or controlled.'),
            ], ['items', 'open'])],
            'agents.transcript' => [
                Schema::object([...$sid, 'agentId' => $agentId, 'offset' => Schema::integer(0), 'limit' => Schema::integer(1024, 65_536)], ['sessionId', 'agentId']),
                $transcript,
            ],
            'agents.message' => [
                Schema::object([...$sid, 'agentId' => $agentId, 'text' => Schema::string(65_536), 'mode' => $messageMode], ['sessionId', 'agentId', 'text']),
                $agentSent,
            ],
            'agents.control' => [
                Schema::object([
                    ...$sid,
                    'agentId' => $agentId,
                    'verb' => Schema::enum(\SugarCraft\Code\Protocol\Methods\AgentsMethods::CONTROL_VERBS),
                    'text' => Schema::string(65_536)->describe('What a resumed FINISHED run is told; the default asks it to continue.'),
                ], ['sessionId', 'agentId', 'verb']),
                $agentControlled,
            ],

            'bg.list' => [Schema::object($sid), $items(Schema::ref(D::BACKGROUND_SESSION))],
            'bg.spawn' => [
                Schema::object([...$sid, 'task' => Schema::string(ServerConfig::MAX_CLIENT_MESSAGE_BYTES), 'agent' => Schema::string(128), 'name' => Schema::string(256), 'timeoutSeconds' => Schema::integer(1)->describe('Wall-clock seconds before the session is stopped; omitted, it runs until it settles or is stopped.')], ['task']),
                Schema::ref(D::BACKGROUND_SESSION),
            ],
            'bg.inject' => [
                Schema::object([...$sid, 'bgId' => Schema::string(128), 'delivery' => Schema::enum(['queue', 'steer', 'interrupt'])], ['bgId', 'sessionId']),
                Schema::object([
                    'bgId' => Schema::string(),
                    'sessionId' => Schema::ref(D::SESSION_ID),
                    'admitted' => Schema::enum(['started', 'queued', 'steered', 'pending', 'handled']),
                    'turnId' => Schema::string(),
                    'messageId' => Schema::string(),
                    'steerId' => Schema::string(),
                    'queuePosition' => Schema::integer(1),
                    'queueId' => Schema::string(32),
                ], ['bgId', 'sessionId', 'admitted']),
            ],
            'bg.autoDeliver' => [
                Schema::object([...$sid, 'enabled' => Schema::boolean()->describe('Turns the automatic delivery on or off; omitted, the setting is only read. On unless turned off, for as long as the server runs.')], ['sessionId']),
                Schema::object(['sessionId' => Schema::ref(D::SESSION_ID), 'enabled' => Schema::boolean()], ['sessionId', 'enabled']),
            ],
            'bg.output' => [
                Schema::object([...$sid, 'bgId' => Schema::string(128), 'offset' => Schema::integer(0), 'limit' => Schema::integer(1)], ['bgId']),
                Schema::object(['bgId' => Schema::string(), 'offset' => Schema::integer(0), 'text' => Schema::string(), 'total' => Schema::integer(0), 'status' => Schema::string()], ['bgId', 'offset', 'text', 'total', 'status']),
            ],
            'bg.stop' => [
                Schema::object([...$sid, 'bgId' => Schema::string(128)], ['bgId']),
                Schema::object(['bgId' => Schema::string(), 'outcome' => Schema::string()], ['bgId', 'outcome']),
            ],

            'schedules.list' => [Schema::object($sid), Schema::object($schedules, ['items', 'elsewhere', 'problems'])],
            'schedules.set' => [
                Schema::object([
                    ...$sid,
                    'action' => Schema::enum(['enable', 'disable', 'delete', 'add']),
                    'name' => Schema::string(64),
                    'interval' => Schema::string(32)->describe('For `add`: seconds, or 90s, 15m, 2h, 1d.'),
                    'prompt' => Schema::string(65_536)->describe('For `add`.'),
                    'heartbeat' => Schema::boolean()->describe('For `add`: a run that finds nothing to report says nothing.'),
                    'permissionMode' => Schema::string(32)->describe('For `add`: never looser than the session\'s mode, and never one that answers questions without a human.'),
                    'provider' => Schema::string(128)->describe('For `add`.'),
                ], ['action', 'name']),
                Schema::object(['message' => Schema::string(), ...$schedules], ['message', 'items', 'elsewhere', 'problems']),
            ],

            'shells.list' => [$sessionOnly, $items(Schema::ref(D::BACKGROUND_SHELL))],
            'shells.output' => [
                Schema::object([
                    ...$sid,
                    'shellId' => Schema::string(128),
                    'cursor' => Schema::oneOf(Schema::integer(0), Schema::string(64))->describe('The "out.err" token a previous read answered, or a byte count; omitted (or 0) reads fresh — a fresh window tail-wins, and skippedBytes says how much fell off the head.'),
                ], ['sessionId', 'shellId']),
                Schema::object([
                    'shellId' => Schema::string(),
                    'stdout' => Schema::string(),
                    'stderr' => Schema::string(),
                    'cursor' => Schema::string(),
                    'skippedBytes' => Schema::integer(0),
                    'bytesAvailable' => Schema::integer(0),
                    'state' => Schema::enum(['running', 'finished', 'unknown']),
                    'exitCode' => Schema::integer()->nullable(),
                    'exitNote' => Schema::string()->nullable(),
                    'expired' => Schema::boolean(),
                ], ['shellId', 'stdout', 'stderr', 'cursor', 'skippedBytes', 'bytesAvailable', 'state', 'expired']),
            ],
            'shells.input' => [
                Schema::object([
                    ...$sid,
                    'shellId' => Schema::string(128),
                    'text' => Schema::string(4096)->describe('Literal UTF-8 bytes to type — at most 4096, never a NUL. The call needs text or key (or both; text goes first).'),
                    'key' => Schema::enum(['Enter', 'Esc', 'Tab', 'Backspace', 'Up', 'Down', 'Left', 'Right', 'C-c', 'C-d', 'C-z'])->describe('One named key from the PtyRun token grammar, appended after text; "Enter" is "\\r" and completes a line.'),
                ], ['sessionId', 'shellId']),
                Schema::object([
                    'accepted' => Schema::boolean(),
                    'cursor' => Schema::integer(0)->describe('The stdout byte offset recorded before the keystroke — exactly what a following shells.output read threads from, so the typed answer cannot be missed.'),
                ], ['accepted', 'cursor']),
            ],
            'shells.stop' => [
                Schema::object([...$sid, 'shellId' => Schema::string(128)], ['sessionId', 'shellId']),
                Schema::object([
                    'shellId' => Schema::string(),
                    'found' => Schema::boolean()->describe('False for an unknown id AND for another session\'s shell — the two answers are identical by design.'),
                    'wasRunning' => Schema::boolean(),
                    'confirmed' => Schema::boolean(),
                    'grouped' => Schema::boolean(),
                    'exitCode' => Schema::integer()->nullable(),
                    'expired' => Schema::boolean(),
                ], ['shellId', 'found', 'wasRunning', 'confirmed', 'grouped', 'expired']),
            ],

            'workflow.list' => [Schema::object($sid), Schema::object([
                'available' => Schema::boolean(),
                'items' => Schema::arrayOf(Schema::object(['name' => Schema::string()], ['name'])),
            ], ['available', 'items'])],
            'workflow.run' => [
                Schema::object([...$sid, 'name' => Schema::string(128), 'vars' => Schema::map(Schema::any())->describe('Context values for the run; each a string, number or boolean with no whitespace.')], ['sessionId', 'name']),
                $commandRun,
            ],
            'workflow.pause' => [Schema::object([...$sid, 'workflowId' => Schema::string(256)], ['workflowId']), $workflowStatus],
            'workflow.resume' => [Schema::object([...$sid, 'workflowId' => Schema::string(256)], ['sessionId', 'workflowId']), $commandRun],
            'workflow.status' => [Schema::object([...$sid, 'workflowId' => Schema::string(256)], ['workflowId']), $workflowStatus],
            'workflow.steps' => [
                Schema::object([...$sid, 'runId' => $runId, 'cursor' => Schema::integer(0)->describe('How many steps to skip: the last answer\'s cursor.')], ['sessionId', 'runId']),
                Schema::object([
                    'run' => Schema::ref(D::WORKFLOW_RUN),
                    'items' => Schema::arrayOf(Schema::ref(D::WORKFLOW_STEP), HostRuns::STEPS_PER_PAGE)->describe('In the order they started.'),
                    'cursor' => Schema::integer(0),
                    'more' => Schema::boolean(),
                    'messagesAs' => Schema::enum([AgentMessage::FROM_USER, AgentMessage::FROM_PARENT])->describe('Whose word a message to one of its steps counts as; a `parent`\'s approves nothing.'),
                ], ['run', 'items', 'cursor', 'more', 'messagesAs']),
            ],
            'workflow.transcript' => [
                Schema::object([...$sid, 'runId' => $runId, 'stepId' => $stepId, 'offset' => Schema::integer(0), 'limit' => Schema::integer(1024, 65_536)], ['sessionId', 'runId', 'stepId']),
                $transcript,
            ],
            'workflow.message' => [
                Schema::object([...$sid, 'runId' => $runId, 'stepId' => $stepId, 'text' => Schema::string(65_536), 'mode' => $messageMode], ['sessionId', 'runId', 'stepId', 'text']),
                $agentSent,
            ],
            'workflow.runs' => [Schema::object([...$sid, 'withheld' => $withheld], ['sessionId']), $items(Schema::object([
                'source' => Schema::enum(['command', 'tool']),
                'name' => Schema::string(),
                'status' => Schema::string(),
                'running' => Schema::boolean(),
                'workflowId' => Schema::string()->describe('The run id `workflow.steps`, `workflow.status` and `workflow.pause` take.'),
                'toolCallId' => Schema::string(),
                'bgId' => Schema::string()->describe('The background session working on it, or that last did.'),
                'pausable' => Schema::boolean()->describe('Whether `workflow.pause` can reach it now.'),
                'resumable' => Schema::boolean()->describe('Whether `workflow.resume` can go on with it: it was stopped or failed, and left a record; absent otherwise.'),
                'optionalFailed' => Schema::integer(1)->describe('How many optional stages a completed run went on without; absent when none failed.'),
                'report' => Schema::string(),
            ], ['source', 'name', 'status', 'running']))],

            'workspace.list' => [$empty, $items($workspace)],
            'workspace.recent' => [
                Schema::object(['limit' => Schema::integer(1, RecentDirectories::MAX_LIMIT)->describe('Directories to name; '.RecentDirectories::DEFAULT_LIMIT.' when omitted.')]),
                $items(Schema::object([
                    'root' => Schema::string(),
                    'name' => Schema::string()->describe('The last part of the path.'),
                    'lastUsedAt' => Schema::string()->describe('When a session there was last active, UTC.'),
                    'sessions' => Schema::integer(0),
                    'exists' => Schema::boolean()->nullable()->describe('False when the directory is gone; null when its disk or network share does not answer.'),
                    'primary' => Schema::boolean()->describe('The server\'s own root.'),
                    'running' => Schema::boolean()->describe('This server serves it now.'),
                ], ['root', 'name', 'lastUsedAt', 'sessions', 'exists', 'primary', 'running'], false)),
            ],
            'workspace.open' => [Schema::object([
                'root' => Schema::string(4096),
                'browse' => Schema::boolean()->describe('The root was picked with `fs.listDirs`: refused unless directory browsing is on and the root is inside the browse root.'),
            ], ['root']), $workspace],
            'workspace.close' => [
                Schema::object(['root' => Schema::string(4096), 'force' => Schema::boolean()], ['root']),
                Schema::object(['closed' => Schema::boolean()], ['closed']),
            ],

            'fs.listDirs' => [
                Schema::object([
                    'path' => Schema::string(4096)->describe('Absolute, `~`-relative, or relative to the browse root; omitted = the browse root.'),
                    'showHidden' => Schema::boolean()->describe('Also list dot-directories.'),
                    'filter' => Schema::string(DirectoryBrowser::MAX_FILTER_LENGTH)->describe('Only names containing this, in any case; reaches further into a huge directory than a plain listing.'),
                ]),
                Schema::object([
                    'root' => Schema::string()->describe('The browse root.'),
                    'path' => Schema::string()->describe('The listed directory, resolved.'),
                    'parent' => Schema::string()->nullable()->describe('Its parent; null at the browse root.'),
                    'entries' => Schema::arrayOf(Schema::object([
                        'name' => Schema::string(),
                        'path' => Schema::string(),
                        'project' => Schema::boolean()->describe('Holds .git, composer.json, package.json or .candy-code.'),
                        'readable' => Schema::boolean(),
                    ], ['name', 'path', 'project', 'readable'], false)),
                    'truncated' => Schema::boolean(),
                    'readable' => Schema::boolean()->describe('False when the directory itself could not be read (entries is then empty).'),
                    'project' => Schema::boolean(),
                ], ['root', 'path', 'parent', 'entries', 'truncated', 'readable', 'project'], false),
            ],
            'fs.search' => [
                Schema::object([
                    ...$sid,
                    'query' => Schema::string(4096)->describe('The partial typed after `@`; empty lists the front of the project.'),
                    'limit' => Schema::integer(1, FsMethods::SEARCH_MAX_LIMIT)->describe('Rows to return, best-ranked first; capped at '.FsMethods::SEARCH_MAX_LIMIT.'.'),
                    'showHidden' => Schema::boolean()->describe('Consider dot-files in the non-git fallback walk (a git listing is whatever git tracks, hidden included).'),
                ]),
                Schema::object([
                    'root' => Schema::string()->describe('The workspace root the listing is jailed to; left out for a viewer token.'),
                    'matches' => Schema::arrayOf(Schema::string())->describe('Workspace-relative file paths, ranked; insert one after `@`.'),
                    'truncated' => Schema::boolean()->describe('False when the whole ranked list fit in `limit`.'),
                ], ['matches', 'truncated'], false),
            ],
            'files.diff' => [
                Schema::object([
                    ...$sid,
                    'ref' => Schema::string(128)->describe('Git revision to diff against; defaults to HEAD. Rejected together with `checkpoint`.'),
                    'checkpoint' => Schema::integer(1)->describe('Which checkpoint base to diff against, counted the way `/diff n` counts: 1 is the most recent captured base. Needs `sessionId`; values beyond the last base settle on the oldest.'),
                    'turnOnly' => Schema::boolean()->describe('With `checkpoint`: what the one turn that ended at that base changed, instead of everything since it. Needs two bases.'),
                ]),
                Schema::object([
                    'ref' => Schema::string()->describe('The base actually used: a git revision, `checkpoint:<index>` for a checkpoint diff, or `checkpoint:<index>..<index>` for a single turn\'s.'),
                    'diff' => Schema::string(),
                    'truncated' => Schema::boolean(),
                    'checkpoints' => Schema::integer(0)->describe('How many checkpoint bases exist for the session; 0 when no `sessionId` was named or the server has no session store.'),
                    'omittedLines' => Schema::integer(0)->describe('Patch lines dropped by the checkpoint diff bound; always 0 on the git path.'),
                ], ['ref', 'diff', 'truncated', 'checkpoints', 'omittedLines']),
            ],
            'files.changed' => [Schema::object($sid), Schema::object([
                'items' => Schema::arrayOf(Schema::object([
                    'path' => Schema::string()->describe('From the top of the repository, as in `files.diff`.'),
                    'rootPath' => Schema::string()->describe('From the project root, as `files.read` takes it; absent when that is `path`.'),
                    'status' => Schema::string(),
                    'from' => Schema::string()->nullable(),
                ], ['path', 'status'])),
                'truncated' => Schema::boolean(),
            ], ['items', 'truncated'])],
            'files.read' => [
                Schema::object([...$sid, 'path' => Schema::string(4096), 'offset' => Schema::integer(0), 'limit' => Schema::integer(1)], ['path']),
                Schema::object([
                    'path' => Schema::string(),
                    'size' => Schema::integer(0),
                    'offset' => Schema::integer(0),
                    'binary' => Schema::boolean(),
                    'content' => Schema::string(),
                    'truncated' => Schema::boolean(),
                ], ['path', 'size', 'offset', 'binary', 'content', 'truncated']),
            ],

            'tool.output' => [
                Schema::object([...$sid, 'toolCallId' => Schema::string(256), 'offset' => Schema::integer(0), 'limit' => Schema::integer(1)], ['sessionId', 'toolCallId']),
                Schema::object([
                    'toolCallId' => Schema::string(),
                    'offset' => Schema::integer(0),
                    'content' => Schema::string(),
                    'total' => Schema::integer(0),
                    'isError' => Schema::boolean(),
                    'more' => Schema::boolean(),
                    'denial' => Schema::string()->describe('Why the call never ran, when it was refused: Refused, Unanswered or Hook.'),
                ], ['toolCallId', 'offset', 'content', 'total', 'isError', 'more']),
            ],
            // Client-hosted tools. `tools.client.register` replaces
            // the calling connection's whole set (an empty list withdraws it);
            // the per-entry shape mirrors the host-side ClientToolSpec, whose
            // validation is the authority — this schema admits the field shapes
            // only. `tools.client.result` answers a `tool.client.call` event.
            'tools.client.register' => [
                Schema::object([
                    ...$sid,
                    'tools' => Schema::arrayOf(
                        Schema::object([
                            'name' => Schema::string(48),
                            'description' => Schema::string(\SugarCraft\Code\Host\ClientTools\ClientToolSpec::MAX_DESCRIPTION_CHARS),
                            'inputSchema' => Schema::map(Schema::any())->describe('A JSON Schema object for the arguments, at most 16 KiB encoded; must declare `"type": "object"`.'),
                            'timeoutSeconds' => Schema::integer(
                                \SugarCraft\Code\Host\ClientTools\ClientToolSpec::MIN_TIMEOUT_SECONDS,
                                \SugarCraft\Code\Host\ClientTools\ClientToolSpec::MAX_TIMEOUT_SECONDS,
                            ),
                        ], ['name', 'description', 'inputSchema']),
                        \SugarCraft\Code\Protocol\Methods\ClientToolMethods::MAX_TOOLS_PER_REGISTRATION,
                    ),
                ], ['sessionId', 'tools']),
                Schema::object([
                    'registrationId' => Schema::string(),
                    'names' => Schema::arrayOf(Schema::string()),
                    'effective' => Schema::enum(['next_turn']),
                ], ['registrationId', 'names', 'effective']),
            ],
            'tools.client.result' => [
                Schema::object([
                    ...$sid,
                    'callId' => Schema::string(64),
                    'registrationId' => Schema::string(64),
                    'content' => Schema::string(\SugarCraft\Code\Protocol\Methods\ClientToolMethods::MAX_RESULT_BYTES),
                    'isError' => Schema::boolean(),
                ], ['sessionId', 'callId', 'registrationId', 'content']),
                Schema::object(['accepted' => Schema::boolean()], ['accepted']),
            ],
            'todo.get' => [$sessionOnly, Schema::object(['items' => Schema::arrayOf(Schema::object(['content' => Schema::string(), 'status' => Schema::enum(\SugarCraft\Code\Todo\TodoStatus::values())], ['content', 'status']))], ['items'])],

            // Plan W6.2, widened by C-WEB-3.f: the submit params embed
            // MediaRequest's own v1 vocabulary map — the same static the
            // GenerateImage tool schema renders — plus the seven keys only
            // the GenerateVideo tool names, selected by `kind`. The model
            // doors and the RPC door cannot drift; MediaMethodsTest pins
            // both equalities.
            'generate.submit' => [
                Schema::object([
                    ...$sid,
                    'kind' => Schema::enum(['image', 'video']),
                    ...\SugarCraft\Code\Media\MediaRequest::paramSchema(),
                    'num_frames' => Schema::integer(1),
                    'duration_seconds' => Schema::number(0),
                    'fps' => Schema::integer(1),
                    'cfg' => Schema::number(0),
                    'cfg2' => Schema::number(0),
                    'motion' => Schema::number(0),
                    'first_frame_image' => Schema::string(4096),
                    'idempotencyKey' => Schema::string(64),
                ], ['sessionId', 'prompt']),
                Schema::object(['jobId' => Schema::string(64)], ['jobId']),
            ],
            'generate.status' => [
                Schema::object([...$sid, 'jobId' => Schema::string(64)], ['sessionId', 'jobId']),
                Schema::object([
                    'state' => Schema::enum(\array_map(
                        static fn (\SugarCraft\Code\Media\MediaJobStatus $status): string => $status->value,
                        \SugarCraft\Code\Media\MediaJobStatus::cases(),
                    )),
                    'progress01' => Schema::number(0),
                    'etaSeconds' => Schema::number(0),
                    'error' => Schema::string(2048),
                    'artifacts' => Schema::arrayOf(Schema::ref(D::MEDIA_REF), 32),
                ], ['state', 'progress01']),
            ],
            'media.fetch' => [
                Schema::object([
                    ...$sid,
                    'artifactId' => Schema::string(128),
                    'path' => Schema::string(4096),
                    'offset' => Schema::integer(0),
                    'limit' => Schema::integer(1, \SugarCraft\Code\Protocol\Methods\MediaMethods::FETCH_MAX_BYTES),
                ], ['sessionId']),
                Schema::object([
                    'artifactId' => Schema::string(128),
                    'offset' => Schema::integer(0),
                    'bytes' => Schema::string(),
                    'totalBytes' => Schema::integer(0),
                    'eof' => Schema::boolean(),
                    'mime' => Schema::string(128),
                ], ['artifactId', 'offset', 'bytes', 'totalBytes', 'eof']),
            ],

            // C-TUI-6.n: the audio pair. The ceilings are MediaMethods' own
            // constants and the mime enum is its allowlist keys, so schema
            // bound and handler refusal cannot drift — AudioTranscribeMethodTest
            // re-derives those equalities, the 5.d roster discipline.
            'audio.transcribe' => [
                Schema::object([
                    ...$sid,
                    'audioBase64' => Schema::string(\SugarCraft\Code\Protocol\Methods\MediaMethods::TRANSCRIBE_MAX_BASE64_BYTES)
                        ->describe('Base64 of the recorded take; the decode is capped at 8 MiB of audio bytes, and the inbound WS frame ceiling (ServerConfig::MAX_CLIENT_FRAME_BYTES) already refuses a larger body before dispatch.'),
                    'mime' => Schema::enum(\array_keys(\SugarCraft\Code\Protocol\Methods\MediaMethods::TRANSCRIBE_MIME_EXTENSIONS)),
                    'language' => Schema::string(64),
                    'idempotencyKey' => Schema::string(64),
                ], ['sessionId', 'audioBase64', 'mime']),
                Schema::object(['jobId' => Schema::string(64)], ['jobId']),
            ],
            'audio.status' => [
                Schema::object([...$sid, 'jobId' => Schema::string(64)], ['sessionId', 'jobId']),
                Schema::object([
                    'state' => Schema::enum(\SugarCraft\Code\Protocol\Methods\MediaMethods::AUDIO_STATES),
                    'text' => Schema::string(),
                    'error' => Schema::string(2048),
                ], ['state']),
            ],

            // C-SES-8.a: one snapshot of the same fold `/usage` prints; the
            // rows are the store's own folds, totals derive from the per-model
            // fold inside the method, and `reason` states why the folds are
            // empty when the ledger could not be read at all.
            'usage.rollup' => [
                Schema::object([
                    'sessionId' => Schema::ref(D::SESSION_ID)->describe('Required when scope is "session" (the ledger half of the answer is that session\'s rows); ignored for scope "all".'),
                    'scope' => Schema::enum(['session', 'all'])->describe('"session" folds one session\'s rows; "all" spans every session the durable ledger holds — the same pair `/usage` and `/usage all` answer — or, for a viewer pinned to sessions, those.'),
                    'sessions' => $sessions,
                    'days' => Schema::enum([7, 30])->describe('Trim to the last N whole UTC days inclusive of today; omitted spans the whole ledger. Anything but 7 or 30 is refused, never folded into the whole history.'),
                ], ['scope']),
                Schema::object([
                    'days' => Schema::arrayOf(Schema::object([
                        'day' => Schema::string(16)->describe('UTC day, "YYYY-MM-DD" — the store\'s own date() fold.'),
                        'model' => Schema::string(256)->nullable()->describe('Null for rows written before the model was recorded, exactly as the ledger holds them.'),
                        'calls' => Schema::integer(0),
                        'totalTokens' => Schema::integer(0),
                        'costUsd' => Schema::number(0),
                        'unpriced' => Schema::boolean()->describe('The group\'s rows include an unpriced call — its costUsd is a lower bound (the `≥` law).'),
                    ], ['day', 'model', 'calls', 'totalTokens', 'costUsd', 'unpriced'], open: false)),
                    'models' => Schema::arrayOf(Schema::object([
                        'model' => Schema::string(256)->nullable(),
                        'calls' => Schema::integer(0),
                        'totalTokens' => Schema::integer(0),
                        'costUsd' => Schema::number(0),
                        'unpriced' => Schema::boolean(),
                    ], ['model', 'calls', 'totalTokens', 'costUsd', 'unpriced'], open: false)),
                    'totals' => Schema::object([
                        'calls' => Schema::integer(0),
                        'totalTokens' => Schema::integer(0),
                        'costUsd' => Schema::number(0),
                    ], ['calls', 'totalTokens', 'costUsd'], open: false)->describe('Derived from the per-model fold — one source, so totals and rows cannot disagree.'),
                    'unpriced' => Schema::boolean()->describe('True when ANY folded row was unpriced: every dollar figure in the answer is then a LOWER BOUND and a surface must say so (the `≥` law).'),
                    'retentionDays' => Schema::integer(0)->describe('This launch\'s effective sessionRetentionDays setting, read-only — the panel links to Settings, it never writes (no write path opens here).'),
                    'reason' => Schema::string()->describe('Empty when the folds were read; otherwise the stated cause of the empty folds — "nothing was spent" and "nothing can be seen" are different answers.'),
                ], ['days', 'models', 'totals', 'unpriced', 'retentionDays', 'reason']),
            ],

            // C-WEB-5.d: Web Push registration. The store refuses an endpoint
            // the sender would refuse anyway — the schema says what a browser
            // sends, the method says what gets stored (known push services
            // only), and the row survives under sha256(endpoint) at 0600.
            'push.vapidKey' => [
                $empty,
                Schema::object([
                    'publicKey' => Schema::string(256)->describe('RFC 8292 VAPID public key: base64url of the 65-octet uncompressed P-256 point, minted once into the serve state dir. The private half never appears on the wire.'),
                ], ['publicKey']),
            ],
            'push.subscribe' => [
                Schema::object([
                    'endpoint' => Schema::string(4096)->describe('The PushManager endpoint URL. https, default port, no credentials, host on the push-service allowlist (FCM, Mozilla, Apple, Microsoft) — an endpoint outside it is refused before anything is stored.'),
                    'keys' => Schema::object([
                        'p256dh' => Schema::string(256)->describe('base64url of the browser\'s uncompressed P-256 subscription public point (65 octets).'),
                        'auth' => Schema::string(64)->describe('base64url of the 16-octet subscription auth secret.'),
                    ], ['p256dh', 'auth']),
                    'name' => Schema::boolean()->describe('Opt this row into carrying the session title in the payload. Omitted or false: every notification stays redacted generic text (the default).'),
                ], ['endpoint', 'keys']),
                Schema::object([
                    'subscribed' => Schema::boolean()->describe('True only once the row is on disk.'),
                    'keyHash' => Schema::string(64)->describe('sha256(endpoint), hex — the store\'s row key, so the raw endpoint never travels back as an identifier.'),
                ], ['subscribed', 'keyHash']),
            ],
            'push.unsubscribe' => [
                Schema::object([
                    'endpoint' => Schema::string(4096)->describe('The endpoint to drop. Only a row owned by this client\'s principal class is removed.'),
                ], ['endpoint']),
                Schema::object([
                    'unsubscribed' => Schema::boolean()->describe('True when a row was removed; false for an unknown endpoint or one another principal owns — the answer does not distinguish which, so the store cannot be probed.'),
                ], ['unsubscribed']),
            ],
        ];
        \ksort($schemas);

        return $schemas;
    }

    public static function params(string $method): ?Schema
    {
        return self::all()[$method][0] ?? null;
    }

    public static function result(string $method): ?Schema
    {
        return self::all()[$method][1] ?? null;
    }

    /** Whom a chat plugin's call is made for. */
    private static function authorizationId(): Schema
    {
        return Schema::string(64)
            ->describe('The person the call is made for, as `session.authorize` named them. A guarded session refuses the call without one (`authorization_required`) and with one it does not know (`authorization_unknown`). Read only from a plugin that runs in the server.');
    }

    /** The parameter only a chat plugin's text carries. */
    private static function chatApproval(): Schema
    {
        return Schema::enum(\array_column(ChatApproval::cases(), 'value'))
            ->describe('What the person who wrote the text in a chat may answer: `none` no approval, `open` one question when no approver is named, `named` every question and changes of permissions and settings. Read only from a plugin that runs in the server, where it is `none` when absent; from every other client it changes nothing.');
    }
}
