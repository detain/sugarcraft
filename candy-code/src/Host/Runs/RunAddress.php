<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\MessageMode;
use SugarCraft\Code\Lang;

/**
 * Where a message from the user to one run goes, or why it cannot go
 * anywhere. {@see RunMessenger} makes them, for the terminal and the server
 * alike, so what a view says before the user types is what the send does.
 *
 * One of three:
 *  - a MAILBOX the run reads at its next step, `asUser` telling whether the
 *    run will believe that the user wrote it. When it cannot (another launch
 *    started its daemon, so nobody here has its key) the message goes as the
 *    parent agent's: it directs the work and approves nothing, and whoever
 *    shows the message has to say so;
 *  - a FOLLOW-UP: the run is over and `resumeId` continues its conversation;
 *  - a refusal, `refusal` naming why ({@see reason()} says it in words).
 */
final readonly class RunAddress
{
    /** A workflow is no agent: its steps are messaged, one by one. */
    public const WORKFLOW = 'workflow';
    /** A command has nobody to read a message. */
    public const COMMAND = 'command';
    /** The daemon has not begun its run yet, or has not said which it is. */
    public const STARTING = 'starting';
    /** Over, and nothing kept that could continue it. */
    public const FINISHED = 'finished';
    /** A `/bg` session that is over: its result was reported. */
    public const SESSION_OVER = 'session_over';
    /** A `/fork` session that is over: the fork is a session to go on in. */
    public const FORK_OVER = 'fork_over';
    /** No owned home, or no session, to keep mailboxes for; or a run that keeps none. */
    public const NO_MAILBOX = 'no_mailbox';
    /** Every reason, as `refusal` and the wire have it. */
    public const REFUSALS = [self::WORKFLOW, self::COMMAND, self::STARTING, self::FINISHED, self::SESSION_OVER, self::FORK_OVER, self::NO_MAILBOX];

    private function __construct(
        public ?AgentInbox $inbox = null,
        public string $agentId = '',
        public bool $asUser = false,
        public bool $takesControls = false,
        public ?string $resumeId = null,
        public ?string $refusal = null,
        /** @var (\Closure(AgentMessage): void)|null */
        private ?\Closure $onSent = null,
    ) {
    }

    /**
     * @param bool $takesControls whether the run also reads pause and resume
     * @param (\Closure(AgentMessage): void)|null $onSent told of each message {@see send()} wrote ({@see SentMessages::follow()})
     */
    public static function mailbox(AgentInbox $inbox, string $agentId, bool $asUser, bool $takesControls, ?\Closure $onSent = null): self
    {
        return new self($inbox, $agentId, $asUser, $takesControls, onSent: $onSent);
    }

    public static function followUp(string $resumeId): self
    {
        return new self(resumeId: $resumeId);
    }

    /** @param self::WORKFLOW|self::COMMAND|self::STARTING|self::FINISHED|self::SESSION_OVER|self::FORK_OVER|self::NO_MAILBOX $why */
    public static function refused(string $why): self
    {
        return new self(refusal: $why);
    }

    /** Whether a message sent now is read by somebody: the running run, or the one that continues it. */
    public function accepts(): bool
    {
        return $this->refusal === null;
    }

    /** Whose word a message counts as there; null when it goes to no mailbox. */
    public function sender(): ?string
    {
        return match (true) {
            $this->inbox === null => null,
            $this->asUser => AgentMessage::FROM_USER,
            default => AgentMessage::FROM_PARENT,
        };
    }

    /** The refusal in the user's language, or null when there is none. */
    public function reason(): ?string
    {
        return match ($this->refusal) {
            null => null,
            self::WORKFLOW => Lang::t('host.runs.refused.workflow'),
            self::COMMAND => Lang::t('host.runs.refused.command'),
            self::STARTING => Lang::t('host.runs.refused.starting'),
            self::SESSION_OVER => Lang::t('host.runs.refused.session_over'),
            self::FORK_OVER => Lang::t('host.runs.refused.fork_over'),
            self::NO_MAILBOX => Lang::t('host.runs.refused.no_mailbox'),
            default => Lang::t('host.runs.refused.finished'),
        };
    }

    /**
     * Why a background run does not take $verb, a control verb other than a
     * cancel or stop (those end its session, whatever it is), or null when it
     * does.
     */
    public function controlRefusal(string $verb): ?string
    {
        return match (true) {
            $verb === AgentInbox::BACKGROUND_VERB => Lang::t('host.runs.in_background'),
            $verb === 'open-session' => Lang::t('host.runs.no_session'),
            $verb === 'pause' && $this->resumeId !== null => Lang::t('host.runs.over'),
            $this->refusal !== null => $this->reason(),
            \in_array($verb, ['pause', 'resume'], true) && $this->resumeId === null && !$this->takesControls => Lang::t('host.runs.no_controls'),
            default => null,
        };
    }

    /**
     * Put $text in the run's mailbox, as the user's when the run can verify that.
     *
     * @throws \LogicException            when this is no mailbox
     * @throws \InvalidArgumentException  for text no message can carry
     * @throws \RuntimeException          when the mailbox cannot be written
     */
    public function send(string $text, MessageMode $mode = MessageMode::Steer): AgentMessage
    {
        $message = $this->box()->send($this->agentId, $this->asUser ? AgentMessage::fromUser($text, $mode) : AgentMessage::fromParent($text, $mode));
        if ($this->onSent !== null) {
            ($this->onSent)($message);
        }

        return $message;
    }

    /**
     * Send the run a control verb ({@see AgentInbox::control()}).
     *
     * @throws \LogicException           when this is no mailbox, or its reader takes no controls
     * @throws \InvalidArgumentException for an unknown verb
     * @throws \RuntimeException         when the mailbox cannot be written
     */
    public function control(string $verb): AgentMessage
    {
        if (!$this->takesControls) {
            throw new \LogicException(Lang::t('host.runs.no_controls'));
        }

        return $this->box()->control($this->agentId, $verb, $this->asUser ? AgentMessage::FROM_USER : AgentMessage::FROM_PARENT);
    }

    private function box(): AgentInbox
    {
        return $this->inbox ?? throw new \LogicException($this->reason() ?? Lang::t('host.runs.refused.finished'));
    }
}
