<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat\Handlers;

use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\RemoteFeedPumpMsg;
use SugarCraft\Code\Backend\RemoteBackend;
use SugarCraft\Code\Chat\LiveEventDrain;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Message;
use SugarCraft\Core\Cmd;

/**
 * A command typed in an attached terminal and run by the server, and the feed
 * its answer comes back on. In a trait for the reason
 * {@see HandlesPromptQueue} is.
 */
trait HandlesRemoteCommands
{
    /**
     * Send `/$name $args` to the server. Typed at rest it OCCUPIES THE TURN
     * until it lands, as a `!command` does: the answer may move the window to
     * another session or start a turn, and a line sent before that is known
     * would go to the wrong place. So it waits in the queue. Typed beside a
     * running turn, it leaves that turn alone.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function runOnServer(RemoteBackend $backend, string $name, string $args, string $typed): array
    {
        $changes = ['inputBuf' => ''];
        $cancellation = $generation = $questions = null;
        if (!$this->inFlight) {
            $cancellation = CancellationSource::new();
            $generation = $this->generation + 1;
            $questions = LiveEventDrain::questionsInto($this->liveToolEvents, $generation);
            $changes += [
                'inFlight' => true,
                'inFlightCancellation' => $cancellation,
                'generation' => $generation,
                'lastEscapeAt' => null,
            ];
        }

        return [
            $this->mutate($changes),
            // Resolved either way, so the answer is drawn the moment it is
            // here and not at the feed's next tick.
            Cmd::promise(static fn (): PromiseInterface => $backend->execute($name, $args, $typed, $cancellation, $generation, $questions)->then(
                static fn (): RemoteFeedPumpMsg => new RemoteFeedPumpMsg(),
            )),
        ];
    }

    /**
     * A provider chosen in an attached window (the palette, or `/model` before
     * the server has listed its commands) is chosen for the server's session.
     * Built here, it would take the place of the connection, and every later
     * prompt would run on this machine.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function switchProviderOnServer(RemoteBackend $backend, string $name, ?string $model): array
    {
        $args = \trim($name . ' ' . ($model ?? ''));
        [$next, $cmd] = $this->mutate(['palette' => null])->runOnServer($backend, 'model', $args, '/model ' . $args);

        return [$next->mutate(['input' => $this->input]), $cmd];
    }

    /**
     * Drain the attached window's feed: the answers of the commands it sent,
     * through the same {@see applyCommandResult()} a local command lands
     * through, then the turns other clients ran to completion, as rows.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function drainRemoteFeed(): array
    {
        $backend = $this->backend;
        if (!$backend instanceof RemoteBackend) {
            // The tick is armed only on an attached launch: a reconcile raced
            // a detach, and the feed is somebody else's to drain.
            return [$this, null];
        }

        $landed = \in_array($this->generation, $backend->takeLandedCommands(), true) && $this->inFlight;
        $model = $this;
        /** @var list<\Closure> $cmds */
        $cmds = [];
        $prompt = null;
        $follows = false;
        foreach ($backend->takeRemoteResults() as $result) {
            if ($result->effect(CommandEffectKind::OccupyTurn) !== null) {
                if (!$landed) {
                    // Cancelled in the moment its answer was on the way here.
                    $backend->abandonAdopted();

                    continue;
                }
                $follows = true;
            }
            // The turn slot is released below, by the command that holds it;
            // and what was typed since the command went out stays in the box.
            $draft = $model->input;
            $typed = $model->inputBuf !== '';
            [$model, $cmd] = $model->applyCommandResult($model->inFlight ? $result->holdingTurn() : $result);
            $model = $typed ? $model->mutate(['input' => $draft]) : $model;
            if ($cmd !== null) {
                $cmds[] = $cmd;
            }
            $prompt = $result->effect(CommandEffectKind::SubmitPrompt)?->promptText() ?? $prompt;
        }
        $rows = $backend->drainRemoteFeed();
        if ($rows !== []) {
            $model = $model->mutate(['history' => [...$model->history, ...$rows]]);
        }

        if (!$landed || $follows) {
            if ($prompt !== null) {
                // Cancelled in the moment its answer was on the way here.
                $backend->abandonAdopted();
            }

            return [$model, $cmds === [] ? null : Cmd::batch(...$cmds)];
        }

        $model = $model->mutate(['inFlight' => false, 'inFlightCancellation' => null, 'lastActivityAt' => new \DateTimeImmutable()]);
        if ($prompt === null) {
            return self::releaseQueuedPrompts([$model, $cmds === [] ? null : Cmd::batch(...$cmds)]);
        }

        // Not through submit(): the server judged this prompt already, and its
        // turn is running. Dispatching it makes the window follow that turn.
        $draft = $model->input;
        [$model, $cmd] = $model->dispatchTurn($model->history, [Message::user($prompt)], $model->contextTokenLimit(), $model->history, '', null);

        if (!$model->inFlight) {
            // Refused here after all, so nobody would follow it.
            $backend->abandonAdopted();
        }

        return [$model->mutate(['input' => $draft]), $cmd === null && $cmds === [] ? null : Cmd::batch(...[...$cmds, ...($cmd === null ? [] : [$cmd])])];
    }
}
