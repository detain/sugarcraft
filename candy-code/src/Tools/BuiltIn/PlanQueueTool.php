<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\BuiltIn;

use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Tools\AcceptsWorktreeJail;
use SugarCraft\Code\Tools\Catalog\BuildsFromCatalog;
use SugarCraft\Code\Tools\Catalog\BuiltInTool;
use SugarCraft\Code\Tools\Catalog\ToolBuildContext;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\Concerns\RebindsWorktreeJail;
use SugarCraft\Code\Tools\FileToolConfinement;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\Queue\PlanQueue;
use SugarCraft\Code\Workflows\Queue\PlanQueueRow;

/**
 * The dependency-aware plan queue as a tool: which rows of a plan board
 * (TSV or JSONL, with `id`, `prereqs`, `locks` and `status` columns) are
 * ready to dispatch, and the compare-and-swap writes that claim and settle
 * them.
 *
 * WHY: model-driven orchestration otherwise writes ad-hoc selector scripts
 * and awk writers for "what is next", and those race the human orchestrator
 * editing the same board. Every write here goes through
 * {@see PlanQueue}'s sidecar lock and refuses a row changed underneath.
 *
 * Write-class as a whole: `claim` and `settle` rewrite the board, and the gate
 * classifies a tool, not an action. The reads (`next`, `show`, `lint`) never
 * write.
 */
#[BuiltInTool(name: 'PlanQueue', permission: ToolPermissionClass::Write, position: 49, gloss: 'ready rows of a TSV/JSONL plan board by prereqs and locks, claimed and settled by compare-and-swap')]
final readonly class PlanQueueTool implements Tool, AcceptsWorktreeJail, BuildsFromCatalog
{
    use RebindsWorktreeJail;

    public const NAME = 'PlanQueue';

    /** The actions the tool answers. */
    public const ACTIONS = ['next', 'claim', 'settle', 'show', 'lint'];

    /** The most rows one `next` may return. */
    public const MAX_ROWS = 500;

    public function __construct(
        private ?string $root = null,
        private ?AgentPathJail $worktreeJail = null,
    ) {}

    public static function fromCatalog(ToolBuildContext $context): self
    {
        return new self($context->root);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Read and update a plan board: a TSV (header row; columns id, prereqs, locks, status, optional'
            . ' est_min, priority, target) or JSONL file. `next` returns the ready rows — pending, every prereq'
            . ' done, and no lock overlapping a running row or an earlier pick — plus a blocked summary. `claim`'
            . ' moves ready rows pending→running and `settle` moves one running→done|blocked; both are compare-and-swap'
            . ' writes that refuse a row someone else changed, and `settle` takes the `runId` the row was claimed under. `show` lists every row, `lint` reports the graph'
            . ' and refuses a dependency cycle.';
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS, 'description' => 'What to do'],
                'file' => ['type' => 'string', 'description' => 'The board, relative to the project root (.tsv or .jsonl)'],
                'n' => ['type' => 'integer', 'description' => 'next: how many ready rows to return (default 1)'],
                'orderBy' => ['type' => 'string', 'enum' => ['file', 'est_min', 'priority'], 'description' => 'next: pick order (default file order)'],
                'satisfies' => ['type' => 'array', 'items' => ['type' => 'string'], \SugarCraft\Code\Tools\ArgumentCheck::COMMA_LIST => true, 'description' => 'next and claim: prereq states that count as satisfied (default ["done"])'],
                'lockRoot' => ['type' => 'string', 'enum' => ['target'], 'description' => 'next and claim: "target" prefixes each row\'s relative locks with its target column'],
                'ids' => ['type' => 'array', 'items' => ['type' => 'string'], \SugarCraft\Code\Tools\ArgumentCheck::COMMA_LIST => true, 'description' => 'claim: the row ids to claim'],
                'runId' => ['type' => 'string', 'description' => 'claim: the claim\'s owner, written into the status note (default "tool"); settle: the owner the row was claimed under (same default)'],
                'id' => ['type' => 'string', 'description' => 'settle: the running row to settle'],
                'state' => ['type' => 'string', 'enum' => [PlanQueue::DONE, PlanQueue::BLOCKED], 'description' => 'settle: the new state'],
                'note' => ['type' => 'string', 'description' => 'settle: the note kept beside the state'],
                'cascade' => ['type' => 'boolean', 'description' => 'settle: when blocking, mark pending dependents skipped'],
            ],
            'required' => ['action', 'file'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     */
    public function execute(array $args): ToolResult
    {
        $action = $args['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
            return self::error('Error: action must be one of ' . implode(', ', self::ACTIONS) . '.');
        }
        $file = $args['file'] ?? null;
        if (!is_string($file) || $file === '' || str_contains($file, "\0")) {
            return self::error('Error: file must name the plan board.');
        }
        $writes = $action === 'claim' || $action === 'settle';
        [$path, $refusal] = $this->resolve($file, $writes);
        if ($path === null) {
            return self::error((string) $refusal);
        }
        if (!is_file($path)) {
            return self::error("Error: there is no plan board at {$file}.");
        }

        try {
            return match ($action) {
                'next' => $this->next($path, $args),
                'claim' => $this->claim($path, $args),
                'settle' => $this->settle($path, $args),
                'show' => self::json(['rows' => array_map(static fn (PlanQueueRow $row): array => $row->toArray(), PlanQueue::load($path))]),
                'lint' => $this->lint($path),
            };
        } catch (\Throwable $e) {
            return self::error('Error: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    private function next(string $path, array $args): ToolResult
    {
        $n = $args['n'] ?? 1;
        if (!is_int($n) || $n < 1 || $n > self::MAX_ROWS) {
            return self::error('Error: n must be a whole number from 1 to ' . self::MAX_ROWS . '.');
        }
        $orderBy = $args['orderBy'] ?? 'file';
        if (!in_array($orderBy, ['file', 'est_min', 'priority'], true)) {
            return self::error('Error: orderBy must be file, est_min or priority.');
        }
        $satisfies = $args['satisfies'] ?? [PlanQueue::DONE];
        if (!is_array($satisfies) || $satisfies === [] || array_filter($satisfies, static fn (mixed $s): bool => !is_string($s) || $s === '') !== []) {
            return self::error('Error: satisfies must be a non-empty list of states.');
        }
        $lockRoot = $args['lockRoot'] ?? null;
        if ($lockRoot !== null && $lockRoot !== 'target') {
            return self::error('Error: lockRoot may only be "target".');
        }

        $ready = PlanQueue::ready($path, $n, $orderBy, array_values($satisfies), $lockRoot);
        $report = PlanQueue::lint($path);

        return self::json([
            'ready' => array_map(static fn (PlanQueueRow $row): array => $row->toArray(), $ready),
            'counts' => $report['counts'],
            'blockers' => array_slice($report['blockers'], 0, 20),
        ]);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function claim(string $path, array $args): ToolResult
    {
        $ids = $args['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || array_filter($ids, static fn (mixed $id): bool => !is_string($id) || $id === '') !== []) {
            return self::error('Error: claim needs ids, a non-empty list of row ids.');
        }
        $runId = self::runId($args);
        if ($runId === null) {
            return self::error('Error: runId must be one word.');
        }
        $satisfies = $args['satisfies'] ?? [PlanQueue::DONE];
        if (!is_array($satisfies) || $satisfies === [] || array_filter($satisfies, static fn (mixed $s): bool => !is_string($s) || $s === '') !== []) {
            return self::error('Error: satisfies must be a non-empty list of states.');
        }
        $lockRoot = $args['lockRoot'] ?? null;
        if ($lockRoot !== null && $lockRoot !== 'target') {
            return self::error('Error: lockRoot may only be "target".');
        }
        // The ready rule holds at claim time too, on the live board: a row
        // whose prereqs are open or whose locks are taken is refused.
        $result = PlanQueue::claim($path, array_values($ids), $runId, array_values($satisfies), $lockRoot);

        return self::json($result, $result['claimed'] === []);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function settle(string $path, array $args): ToolResult
    {
        $id = $args['id'] ?? null;
        $state = $args['state'] ?? null;
        $note = $args['note'] ?? null;
        if (!is_string($id) || $id === '') {
            return self::error('Error: settle needs id, the running row to settle.');
        }
        if ($state !== PlanQueue::DONE && $state !== PlanQueue::BLOCKED) {
            return self::error('Error: state must be done or blocked.');
        }
        if ($note !== null && (!is_string($note) || str_contains($note, "\t") || str_contains($note, "\n"))) {
            return self::error('Error: note must be one line of text.');
        }
        $runId = self::runId($args);
        if ($runId === null) {
            return self::error('Error: runId must be one word.');
        }
        if (PlanQueue::settle($path, $id, $state, $note, ($args['cascade'] ?? false) === true, $runId, orUnnamed: true)) {
            return self::json(['settled' => $id, 'state' => $state]);
        }
        foreach (PlanQueue::load($path) as $row) {
            if ($row->id === $id && $row->holder() !== null) {
                return self::error("Error: row {$id} is claimed by run \"{$row->holder()}\", not by \"{$runId}\", so it was not settled. Pass that runId only when its runner is gone or the work is yours.");
            }
        }

        return self::error("Error: row {$id} is not running on the live board, so it was not settled (another writer may have changed it).");
    }

    /**
     * The claim owner the call names, null when it is not one word.
     *
     * @param array<string, mixed> $args
     */
    private static function runId(array $args): ?string
    {
        $runId = $args['runId'] ?? 'tool';

        return is_string($runId) && $runId !== '' && preg_match('/\s/', $runId) !== 1 ? $runId : null;
    }

    private function lint(string $path): ToolResult
    {
        $report = PlanQueue::lint($path);

        return self::json(['counts' => $report['counts'], 'blockers' => $report['blockers']]);
    }

    /**
     * The board's absolute path inside this tool's confinement, or the refusal.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolve(string $file, bool $write): array
    {
        if ($this->worktreeJail !== null) {
            $resolved = $write ? $this->worktreeJail->resolveForCreate($file) : $this->worktreeJail->resolve($file);

            return [$resolved, $resolved === null ? FileToolConfinement::outsideWorktree($file, $this->worktreeJail, $write) : null];
        }
        if ($this->root !== null) {
            $resolved = PathJail::resolve($this->root, $file);

            return [$resolved, $resolved === null ? FileToolConfinement::outsideRoot($file, $this->root) : null];
        }

        return [$file, null];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload, bool $isError = false): ToolResult
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return new ToolResult('', is_string($encoded) ? $encoded : '{}', $isError);
    }

    private static function error(string $message): ToolResult
    {
        return new ToolResult('', $message, true);
    }
}
