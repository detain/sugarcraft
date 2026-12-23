<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Cli;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use SugarCraft\Plugins\Authorization\AccessDecision;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerException;
use SugarCraft\Plugins\Authorization\AuthorizerInterface;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\Lang;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\PolicyWarning;
use SugarCraft\Plugins\Authorization\Principal;
use SugarCraft\Plugins\Authorization\PrivateFile;
use SugarCraft\Plugins\Authorization\PrivateFileException;
use SugarCraft\Plugins\Authorization\StrictReader;
use SugarCraft\Plugins\Support\ChannelsStore;
use SugarCraft\Plugins\Trust\PrivateBytes;

/**
 * `authorizer-check`: asks the authorizer a channel is configured with about one
 * person and shows what the bot would let them do, in a direct message and in a
 * room. With `--forget` it removes a person's account pin instead.
 *
 * It reads the same settings, pins and tenant id as the bot, runs the authorizer
 * the same way, and changes nothing unless it is told to forget.
 *
 * Exit status: 0 the person is allowed somewhere (or a pin was removed), 1 they are
 * refused (or there was no pin), 2 it could not be found out.
 */
final class AuthorizerCheckProgram
{
    private const VALUES = ['channel', 'email', 'user-id', 'tenant', 'account', 'upn', 'settings', 'forget'];
    private const FLAGS = ['guest', 'help'];

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(private $out, private $err)
    {
    }

    /** @param list<string> $arguments without the program's name */
    public function run(array $arguments): int
    {
        try {
            $options = self::options($arguments);
            if (isset($options['help'])) {
                $this->help();

                return 0;
            }

            return isset($options['forget']) ? $this->forget($options) : $this->check($options);
        } catch (AuthorizerCheckException $e) {
            \fwrite($this->err, "authorizer-check: {$e->getMessage()}\n");

            return 2;
        } catch (\Throwable $e) {
            // Unforeseen, so nothing is known about what its message contains.
            \fwrite($this->err, 'authorizer-check: ' . Lang::t('check.internal_error', ['type' => FatalReport::describe($e)]) . "\n");

            return 2;
        }
    }

    /** @param array<string, string> $options */
    private function check(array $options): int
    {
        $channel = self::channel($options);
        $settings = self::settingsFile($options);
        [$config, $enabled] = self::configuration($settings, $channel);
        $person = self::person($options, $channel, $settings);
        if (!$enabled) {
            $this->line(Lang::t('check.disabled'));
        }

        $refusal = $config->identityRefusal($person);
        if ($refusal !== null) {
            $this->line(Lang::t('check.refused_before', ['reason' => Lang::t("check.reason.{$refusal->value}")]));
            $this->line(Lang::t('check.result.refused'));

            return 1;
        }

        try {
            $pins = AccountPins::openExisting(AccountPins::pathIn(\dirname($settings), $channel));
            $pinned = $pins?->accountOf($channel, $person->tenantId, $person->userId);
        } catch (\RuntimeException $e) {
            throw new AuthorizerCheckException(Lang::t('check.pins_unusable', ['problem' => $e->getMessage()]));
        }

        $answer = self::ask($config, $person, $pinned);
        if (!$answer->allowed) {
            $this->line(Lang::t('check.not_in_directory'));
            $this->line(Lang::t('check.result.refused'));

            return 1;
        }
        $this->line(Lang::t('check.account', ['id' => $answer->account, 'label' => $answer->label]));
        $this->line(Lang::t('check.grants', ['grants' => self::names($answer->grants)]));

        $access = AuthorizationGate::accessFor(
            $config->profiles,
            new Principal($channel, $person->userId, $answer->account, $answer->label),
            $answer->grants,
        );

        $owner = $pins?->userOf($channel, $person->tenantId, $answer->account);
        $pinFits = \in_array($pinned, [null, $answer->account], true) && \in_array($owner, [null, $person->userId], true);
        if (!$pinFits) {
            $this->line($pinned !== null && $pinned !== $answer->account
                ? Lang::t('check.pin.other_account', ['id' => $pinned])
                : Lang::t('check.pin.other_user', ['user' => (string) $owner]));
        } elseif ($pinned !== null) {
            $this->line(Lang::t('check.pin.fits'));
        } elseif ($access->isAllowedAnywhere()) {
            // Somebody who is let in nowhere is not tied to an account either.
            $this->line(Lang::t('check.pin.none'));
        }

        foreach (Place::cases() as $place) {
            $this->place($place, $access->in($place));
        }
        $this->warnings($access->dm, $config->roomCeiling, $settings);

        $allowed = $pinFits && $access->isAllowedAnywhere();
        $this->line('');
        $this->line(Lang::t($allowed ? 'check.result.allowed' : 'check.result.refused'));

        return $allowed ? 0 : 1;
    }

    /** @param array<string, string> $options */
    private function forget(array $options): int
    {
        $channel = self::channel($options);
        $settings = self::settingsFile($options);
        $tenant = self::tenant($options, $channel, $settings);
        try {
            $removed = AccountPins::openExisting(AccountPins::pathIn(\dirname($settings), $channel))
                ?->forget($channel, $tenant, $options['forget']) ?? false;
        } catch (\RuntimeException $e) {
            throw new AuthorizerCheckException(Lang::t('check.pins_unusable', ['problem' => $e->getMessage()]));
        }
        $this->line(Lang::t($removed ? 'check.forget.done' : 'check.forget.none'));

        return $removed ? 0 : 1;
    }

    private static function ask(AuthorizationConfig $config, PersonIdentity $person, ?string $pinned): AuthorizerAnswer
    {
        $loop = Loop::get();
        try {
            $authorizer = $config->authorizer?->build($loop);
        } catch (\LogicException|PrivateFileException $e) {
            throw new AuthorizerCheckException(Lang::t('check.config_broken', ['problem' => $e->getMessage()]));
        }
        \assert($authorizer instanceof AuthorizerInterface);

        $answer = null;
        $error = null;
        $release = self::closeOnSignal($loop, $authorizer);
        $authorizer->authorize($person, $pinned)->then(
            static function (AuthorizerAnswer $given) use (&$answer): void {
                $answer = $given;
            },
            static function (\Throwable $e) use (&$error): void {
                $error = $e;
            },
        )->finally($release);
        $loop->run();

        return $answer ?? throw new AuthorizerCheckException(Lang::t('check.no_answer', [
            'problem' => $error instanceof AuthorizerException ? $error->getMessage() : (string) \get_debug_type($error),
        ]));
    }

    /**
     * Ends the authorizer's program when this one is told to end: by Ctrl-C, by a
     * closed terminal, or by a plain kill. The program is in a session of its own, so
     * none of these reaches it.
     *
     * @return \Closure(): void stops listening, without which the loop would never end
     */
    private static function closeOnSignal(LoopInterface $loop, AuthorizerInterface $authorizer): \Closure
    {
        // SIGHUP, SIGINT and SIGTERM; the constants need ext-pcntl, and so does the loop.
        $signals = \function_exists('pcntl_signal') ? [1, 2, 15] : [];
        $close = static fn () => $authorizer->close();
        foreach ($signals as $signal) {
            $loop->addSignal($signal, $close);
        }

        return static function () use ($loop, $signals, $close): void {
            foreach ($signals as $signal) {
                $loop->removeSignal($signal, $close);
            }
        };
    }

    private function place(Place $place, AccessDecision $decision): void
    {
        $this->line('');
        $this->line(Lang::t("check.place.{$place->value}"));
        if ($decision->policy === null) {
            $this->line('  ' . Lang::t('check.no_profile'));

            return;
        }
        $this->line('  ' . Lang::t('check.profiles', ['profiles' => self::names($decision->profiles)]));
        foreach ($decision->policy->toArray() as $key => $value) {
            // The keys are the ones of the settings file, so they stay as they are.
            $this->line("  {$key}: " . (\is_array($value) ? self::names($value) : $value));
        }
    }

    private function warnings(AccessDecision $dm, ModeCeiling $roomCeiling, string $settings): void
    {
        $lines = [];
        foreach ($dm->policy === null ? [] : PolicyWarning::in($dm->policy, $settings) as $kind => $tools) {
            $lines[] = Lang::t("check.warn.{$kind}", ['tools' => \implode(', ', $tools)]);
        }
        if ($roomCeiling->rank() > ModeCeiling::Default->rank()) {
            $lines[] = Lang::t('check.warn.room_mode', ['mode' => $roomCeiling->value]);
        }
        if ($lines !== []) {
            $this->line('');
            $this->line(Lang::t('check.warnings'));
        }
        foreach ($lines as $line) {
            $this->line("  - {$line}");
        }
    }

    private function help(): void
    {
        $this->line(Lang::t('check.help.summary'));
        $this->line('');
        $this->line('  authorizer-check --channel=msteams --email=jane@example.com --user-id=<id>');
        $this->line('  authorizer-check --channel=msteams --forget=<id>');
        $this->line('');
        foreach ([...self::VALUES, ...self::FLAGS] as $name) {
            $this->line(\sprintf('  --%-10s ', $name) . Lang::t('check.help.' . \strtr($name, '-', '_')));
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, string>
     */
    private static function options(array $arguments): array
    {
        $options = [];
        foreach ($arguments as $argument) {
            [$name, $value] = \explode('=', $argument, 2) + [1 => null];
            $name = \str_starts_with($name, '--') ? \substr($name, 2) : '';
            $known = $value === null ? \in_array($name, self::FLAGS, true) : \in_array($name, self::VALUES, true) && $value !== '';
            if (!$known || isset($options[$name])) {
                throw new AuthorizerCheckException(Lang::t('check.bad_option'));
            }
            $options[$name] = $value ?? '1';
        }

        return $options;
    }

    /** @param array<string, string> $options */
    private static function required(array $options, string $name): string
    {
        return $options[$name] ?? throw new AuthorizerCheckException(Lang::t('check.missing_option', ['option' => "--{$name}"]));
    }

    /** @param array<string, string> $options */
    private static function channel(array $options): string
    {
        $channel = self::required($options, 'channel');
        // It becomes part of a path.
        if (\preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $channel) !== 1) {
            throw new AuthorizerCheckException(Lang::t('check.bad_option'));
        }

        return $channel;
    }

    /** @param array<string, string> $options */
    private static function settingsFile(array $options): string
    {
        if (isset($options['settings'])) {
            return $options['settings'];
        }
        // The same three places the bot takes its home directory from.
        $home = \getenv('HOME') ?: (\getenv('USERPROFILE') ?: '');
        if ($home === '' && \function_exists('posix_getpwuid')) {
            $home = (string) (\posix_getpwuid(\posix_geteuid())['dir'] ?? '');
        }
        if ($home === '') {
            throw new AuthorizerCheckException(Lang::t('check.missing_option', ['option' => '--settings']));
        }

        return $home . '/.candy-code/config.json';
    }

    /** @return array{0: AuthorizationConfig, 1: bool} the configuration as if it were on, and whether it is */
    private static function configuration(string $file, string $channel): array
    {
        // Reading a pipe would wait for a writer that may never come.
        $json = \is_file($file) ? @\file_get_contents($file, false, null, 0, PrivateFile::MAX_BYTES) : false;
        if ($json === false) {
            throw new AuthorizerCheckException(Lang::t('check.settings_unreadable'));
        }
        if (PrivateBytes::refusal($file, PrivateFile::processUid()) !== null) {
            throw new AuthorizerCheckException(Lang::t('check.settings_unsafe'));
        }

        try {
            $section = StrictReader::decode($json, '', ["channels.{$channel}", 'authorization'])["channels.{$channel}"]['authorization'] ?? null;
            if ($section === null) {
                throw new AuthorizerCheckException(Lang::t('check.no_section', ['section' => "\"channels.{$channel}\" → \"authorization\""]));
            }
            $enabled = AuthorizationConfig::fromArray($section)->enabled;

            // A section that is still off is checked as completely as one that is on,
            // because this tool is what one runs before switching it on.
            return [AuthorizationConfig::fromArray(['enabled' => true] + $section), $enabled];
        } catch (InvalidShapeException $e) {
            throw new AuthorizerCheckException(Lang::t('check.config_broken', ['problem' => $e->getMessage()]));
        }
    }

    /** @param array<string, string> $options */
    private static function person(array $options, string $channel, string $settings): PersonIdentity
    {
        $userId = self::required($options, 'user-id');
        $email = self::required($options, 'email');
        $tenant = self::tenant($options, $channel, $settings);
        try {
            return new PersonIdentity($channel, $tenant, $userId, $email, $options['upn'] ?? null, '', isset($options['guest']));
        } catch (InvalidShapeException $e) {
            throw new AuthorizerCheckException($e->getMessage());
        }
    }

    /**
     * The tenant id the bot itself uses, unless one is given.
     *
     * @param array<string, string> $options
     */
    private static function tenant(array $options, string $channel, string $settings): string
    {
        if (isset($options['tenant'])) {
            return $options['tenant'];
        }
        try {
            $store = new ChannelsStore(ChannelsStore::pathIn(\dirname($settings)));
            $tenant = $store->account($store->read(), $channel, $options['account'] ?? 'default')['tenantId'] ?? null;
        } catch (\RuntimeException) {
            $tenant = null;
        }
        if (!\is_string($tenant) || $tenant === '') {
            throw new AuthorizerCheckException(Lang::t('check.no_tenant', ['option' => '--tenant']));
        }

        return $tenant;
    }

    /** @param list<string> $names */
    private static function names(array $names): string
    {
        return $names === [] ? Lang::t('check.none') : \implode(', ', $names);
    }

    private function line(string $text): void
    {
        \fwrite($this->out, $text . "\n");
    }
}
