<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Support;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Commands\CommandLoader;
use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Host\InProcessHostServices;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Server\Support\EngineFixture;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Support\SharedLoopResidue;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * One session of a chat plugin, driven through the plugin's own door, whose
 * model does what the message says: `CALL Bash {"command":"touch a"}` makes
 * that call, several of them one after the other, and `WAIT` keeps the turn
 * going until {@see release()}.
 */
final class GuardedSession
{
    public readonly ProtocolFixture $fixture;

    public readonly InProcessHostServices $host;

    public readonly string $id;

    /** @var resource held while a turn has to go on */
    private $lock;

    private readonly string $dir;

    /**
     * @param \Closure(string, SkillRegistry): list<Tool> $tools given the project's directory and its skills
     * @param list<PermissionRule> $rules
     * @param array<string, string> $files put into the project first
     * @param array<string, mixed> $workspace more named arguments of the workspace
     * @param array<class-string, object> $services
     */
    private function __construct(PermissionMode $mode, \Closure $tools, array $rules, array $files, array $workspace, array $services, ?string $name, ?\Closure $configure)
    {
        $this->dir = sys_get_temp_dir() . '/guarded' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700);
        $path = $this->dir . '/turn';
        $lock = fopen($path, 'c');
        if ($lock === false) {
            throw new \RuntimeException('no lock');
        }
        $this->lock = $lock;

        $engine = EngineBackend::new(new ScriptedProvider([static fn (CompleteRequest $request): CompleteResponse => self::answer($request, $path)]), 'm')
            ->withPermissionGate(new PermissionGate($mode, $rules, new SafetyClassifier()));
        $skills = new SkillRegistry();
        $this->fixture = ProtocolFixture::new(ServerConfig::new($this->dir)->withPermissionMode($mode)->withAllowBypass(true), arrange: static function ($context, string $root) use ($engine, $tools, $files, $skills, $workspace, $services, $configure) {
            foreach ($files as $file => $content) {
                if (!is_dir(\dirname($root . '/' . $file))) {
                    mkdir(\dirname($root . '/' . $file), 0o700, true);
                }
                file_put_contents($root . '/' . $file, $content);
                if (str_ends_with($file, 'SKILL.md')) {
                    $skills->register([Skill::fromFile($root . '/' . $file)]);
                }
            }
            $engine = $engine->withTools($tools($root, $skills));
            $arranged = EngineFixture::arrange($configure === null ? $engine : $configure($engine, $root), [
                'skills' => $skills,
                'commandLoader' => new CommandLoader(),
                'projectCommandsTrusted' => true,
                ...$workspace,
            ])($context, $root);

            foreach ($services as $id => $service) {
                $arranged = $arranged->withService($id, $service);
            }

            return $arranged;
        });
        $this->host = InProcessHostServices::new($this->fixture->dispatcher, Loop::get());
        $this->fixture->await($this->host->connect());
        $this->id = $this->call($this->host->createSession($name, null))['id'];
    }

    /**
     * @param \Closure(string, SkillRegistry): list<Tool> $tools given the project's directory and its skills
     * @param list<PermissionRule> $rules
     * @param array<string, string> $files
     * @param array<string, mixed> $workspace
     * @param array<class-string, object> $services
     * @param (\Closure(EngineBackend, string): EngineBackend)|null $configure
     */
    public static function open(\Closure $tools, PermissionMode $mode = PermissionMode::BypassPermissions, array $rules = [], array $files = [], array $workspace = [], array $services = [], ?string $name = null, ?\Closure $configure = null): self
    {
        return new self($mode, $tools, $rules, $files, $workspace, $services, $name, $configure);
    }

    public function close(): void
    {
        $this->release();
        foreach ($this->fixture->hub->openSessionIds() as $id) {
            $this->fixture->hub->close($id, force: true);
        }
        $this->fixture->run(0.05);
        $this->fixture->await($this->host->disconnect());
        $this->fixture->tearDown();
        self::letTurnsEnd();
        ProtocolFixture::removeTree($this->dir);
    }

    /** Run the loop until the process of a turn that was stopped is gone, which timers of the loop see to. */
    public static function letTurnsEnd(): void
    {
        for ($i = 0; $i < 250 && array_sum(SharedLoopResidue::census()) > 0; $i++) {
            $timer = Loop::addTimer(0.02, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }
    }

    /**
     * @param list<string> $tools
     * @param list<string> $deny
     * @param list<string> $commands
     */
    public static function policy(array $tools = [], array $deny = [], ModeCeiling $ceiling = ModeCeiling::Auto, array $commands = [], ApproveLevel $approve = ApproveLevel::None): AccessPolicy
    {
        return new AccessPolicy($tools, $deny, $ceiling, $commands, $approve);
    }

    public static function person(string $name, ?string $account = null): Principal
    {
        return new Principal('example', 'user-' . strtolower($name), $account ?? 'account-' . strtolower($name), $name);
    }

    /** Authorize $name and answer their authorization id. */
    public function authorize(string $name, AccessPolicy $policy, ?string $account = null): string
    {
        $id = $this->call($this->host->authorizeSession($this->id, self::person($name, $account), $policy));
        if (!\is_string($id)) {
            throw $id instanceof \Throwable ? $id : new \RuntimeException('no id');
        }

        return $id;
    }

    /** @return array<string, mixed>|RpcError */
    public function send(string $text, ?string $as, string $approval = 'none', string $delivery = 'queue'): array|RpcError
    {
        return $this->call($this->host->sendTurn($this->id, $text, $delivery, null, [], [], $approval, $as));
    }

    /** @return array<string, mixed>|RpcError {@see send()} with a file called $file */
    public function sendFile(string $text, string $file, ?string $as): array|RpcError
    {
        return $this->call($this->host->sendTurn($this->id, $text, 'queue', null, [], [['name' => $file, 'mime' => 'application/pdf', 'data' => base64_encode("%PDF-1.4\n%%EOF")]], 'none', $as));
    }

    /** @return array<string, mixed>|RpcError */
    public function exec(string $name, string $args, ?string $as, string $approval = 'none'): array|RpcError
    {
        return $this->call($this->host->execCommand($this->id, $name, $args, $approval, $as));
    }

    /** @return array<string, mixed>|RpcError */
    public function respond(string $askId, string $reply, ?string $as): array|RpcError
    {
        return $this->call($this->host->respondPermission($this->id, $askId, $reply, null, '', $as));
    }

    /** @return array<string, mixed>|RpcError */
    public function cancel(?string $as, string $mode = 'hard'): array|RpcError
    {
        return $this->call($this->host->cancelSession($this->id, $mode, $as));
    }

    /** What $promise answered, or its refusal. */
    public function call(PromiseInterface $promise): mixed
    {
        $answer = $this->fixture->await($promise);
        if ($answer instanceof \Throwable && !$answer instanceof RpcError) {
            throw $answer;
        }

        return $answer;
    }

    public function session(): SessionHost
    {
        return $this->fixture->hub->open($this->id);
    }

    /** Close the session's host, as an idle one is closed and a restart does: only what was stored comes back. */
    public function forget(): void
    {
        $this->fixture->hub->close($this->id, force: true);
    }

    /** From here on `WAIT` waits. */
    public function hold(): void
    {
        flock($this->lock, \LOCK_EX);
    }

    public function release(): void
    {
        flock($this->lock, \LOCK_UN);
    }

    /**
     * Let a cancelled turn's process be ended, which a timer of the loop does,
     * before {@see release()} would let it go on.
     */
    public function reap(): void
    {
        $this->fixture->run(0.5);
    }

    /** Let the session finish everything it has to do. */
    public function settle(): void
    {
        $this->until(fn (): bool => !$this->session()->isBusy() && $this->session()->queued() === []);
    }

    /** @param \Closure(): bool $done */
    public function until(\Closure $done): void
    {
        for ($i = 0; $i < 1_500 && !$done(); $i++) {
            $this->fixture->run(0.02);
        }
        if (!$done()) {
            throw new \RuntimeException('it never came to that');
        }
    }

    public function path(string $file): string
    {
        return $this->fixture->root . '/' . $file;
    }

    /** @return list<string> every text in a user's place that a model has read in this session, once each */
    public function read(): array
    {
        $requests = array_map(static fn (string $line): array => (array) json_decode($line, true, flags: \JSON_THROW_ON_ERROR), file($this->dir . '/turn.read', \FILE_IGNORE_NEW_LINES) ?: []);

        return array_values(array_unique(array_merge(...$requests)));
    }

    /** @return list<list<string>> the tools each request to the model named, oldest first */
    public function offered(): array
    {
        return array_map(static fn (string $line): array => (array) json_decode($line, true, flags: \JSON_THROW_ON_ERROR), file($this->dir . '/turn.offered', \FILE_IGNORE_NEW_LINES) ?: []);
    }

    public function has(string $file): bool
    {
        clearstatcache();

        return file_exists($this->path($file));
    }

    /** @return list<string> */
    public function transcript(): array
    {
        return array_map(static fn (Message $row): string => $row->content, $this->session()->history());
    }

    /**
     * @return list<array<string, mixed>> the payloads of the logged events of $type, oldest first
     */
    public function events(string $type = SessionEvent::MESSAGE_CREATED): array
    {
        return array_map(static fn (array $event): array => $event['payload'], array_values(array_filter(
            $this->session()->events()?->since($this->id, 0) ?? [],
            static fn (array $event): bool => $event['type'] === $type,
        )));
    }

    /** The next answer to $request: the calls its last prompt asks for, one per step, then a word, or for `ECHO` the prompt as it was read. */
    private static function answer(CompleteRequest $request, string $lock): CompleteResponse
    {
        $prompt = '';
        $made = 0;
        $read = [];
        foreach ($request->messages as $message) {
            if ($message instanceof UserMessage && !TurnContextBlock::isTurnContext($message)) {
                $prompt = $message->content();
                $read[] = $message->textOnly();
                $made = 0;
            } elseif ($message instanceof AssistantMessage && ($message->toolCalls() ?? []) !== []) {
                $made++;
            }
        }
        file_put_contents($lock . '.offered', json_encode(array_map(static fn (Tool $tool): string => $tool->name(), $request->tools ?? []), \JSON_THROW_ON_ERROR) . "\n", \FILE_APPEND | \LOCK_EX);
        file_put_contents($lock . '.read', json_encode($read, \JSON_THROW_ON_ERROR) . "\n", \FILE_APPEND | \LOCK_EX);
        if (str_contains($prompt, 'WAIT')) {
            $held = fopen($lock, 'c');
            if ($held === false || !flock($held, \LOCK_SH)) {
                throw new \RuntimeException('no lock to wait for');
            }
        }
        preg_match_all('/CALL (\w+) (\{.*\})$/m', $prompt, $calls, \PREG_SET_ORDER);
        $next = $calls[$made] ?? null;

        return $next === null
            ? new CompleteResponse(content: str_contains($prompt, 'ECHO') ? $prompt : 'done')
            : new CompleteResponse(content: '', toolCalls: [new ToolCall('call' . $made, $next[1], json_decode($next[2], true, flags: \JSON_THROW_ON_ERROR))]);
    }
}
