<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\FirstRunWizard;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Cli\Help;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderCredentialKind;
use SugarCraft\Code\Providers\ProviderCredentials;
use SugarCraft\Code\Providers\ProviderFactory;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Theme;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Style\Style;

/**
 * The provider setup: a two-step model with no I/O. A blank first launch opens
 * it, and the palette's "Set up a provider" row opens it again.
 *
 * Step 1 lists {@see ProviderFactory::availableTypes()} with a line about each,
 * the ones this machine already has access to first. Step 2 depends on how the
 * chosen type gets its credential ({@see ProviderCredentials::kind()}): a
 * masked key field, the vendor CLI's login command, an address and model for a
 * server the user runs, or the environment variables a cloud SDK reads.
 *
 * The decision leaves as a {@see FirstRunWizardAction} for the host to execute.
 * The widget never opens a store or a process; what the machine already has is
 * handed to {@see open()}.
 *
 * Keys (also rendered in the footer hint):
 *  - Step 1: `↑`/`↓` (or `k`/`j`) move, `Enter` continues, `s` skips, `Esc`
 *    cancels.
 *  - Step 2: everything printable, and a paste, goes into the field; `Enter`
 *    goes to the next field and, on the last one, finishes. With one field
 *    `Tab` defers to `candy-code login <provider>`; with several it changes
 *    field, as in any form, and so do `↑`/`↓`. `Esc` cancels. Step 2 claims no
 *    printable key: an API key may contain any letter.
 *  - What cannot be stored is refused in the wizard as a notice, the same
 *    shape {@see \SugarCraft\Code\Config\ProviderKeyStore} refuses.
 *
 * {@see shouldOffer()} answers the launch question (no provider selected, no
 * provider configured, a real interactive TTY, and no dismissal stamp yet)
 * and the stamp seam is its only filesystem touch, reading under the owned
 * home exactly like {@see \SugarCraft\Code\Support\MacAltNotice} reads its
 * once-per-version row. Fail-soft toward OFFERING: no readable stamp is not
 * proof somebody dismissed this.
 *
 * Field `Cmd`s (cursor blink) are discarded on forwarding, same as
 * {@see \SugarCraft\Code\Tui\MediaForm\MediaForm} does with its open fields.
 */
final class FirstRunWizard
{
    /** File name of the dismissal stamp inside `~/.candy-code/cache/`. */
    public const STAMP_FILE = 'first-run-dismissed';

    /** Below this many cells a description says nothing; the row drops it. */
    private const MIN_ABOUT_COLS = 12;

    /**
     * @param list<string>              $types    the roster in list order
     * @param array<string, string>     $detected type => what this machine has for it
     * @param array<string, Input>|null $fields   step 2's fields by setting name; null on step 1
     * @param string                    $active   the focused field's name
     * @param array<string, array<string, string>> $stored type => what config.json says for step 2's fields
     */
    private function __construct(
        private readonly array $types,
        private readonly array $detected,
        private readonly int $selected,
        private readonly ?array $fields,
        private readonly string $active,
        private readonly string $notice,
        private readonly array $stored = [],
    ) {
    }

    /**
     * Open on step 1. Null asks the live {@see ProviderFactory::availableTypes()}.
     *
     * @param list<string>|null     $providerTypes
     * @param array<string, string> $detected {@see ProviderCredentials::detectedAmong()}: these types come first
     * @param array<array-key, mixed> $providers the config's `providers` map: step 2 starts from it, so that
     *                                  going through the form again changes only what is typed
     */
    public static function open(?array $providerTypes = null, array $detected = [], #[\SensitiveParameter] array $providers = []): self
    {
        $stored = [];
        foreach ($providers as $type => $block) {
            foreach (['baseUrl', 'model', 'resource'] as $name) {
                if (\is_array($block) && \is_string($block[$name] ?? null) && \trim($block[$name]) !== '') {
                    $stored[(string) $type][$name] = $block[$name];
                }
            }
            // Only that there is one: the wizard never holds a stored key.
            if (\is_array($block) && \is_string($block['apiKey'] ?? null) && $block['apiKey'] !== '') {
                $stored[(string) $type]['hasKey'] = 'yes';
            }
        }

        $types = $providerTypes ?? (new ProviderFactory())->availableTypes();
        $has = static fn (string $type): bool => isset($detected[$type]);

        return new self(
            [
                ...\array_values(\array_filter($types, $has)),
                ...\array_values(\array_filter($types, static fn (string $type): bool => !$has($type))),
            ],
            $detected,
            0,
            null,
            '',
            '',
            $stored,
        );
    }

    // ── state ───────────────────────────────────────────────────────────

    /** 1 = picking a provider, 2 = giving it access. */
    public function step(): int
    {
        return $this->fields === null ? 1 : 2;
    }

    /** The highlighted type; null only on a degenerate empty roster. */
    public function selectedProvider(): ?string
    {
        return $this->types[$this->selected] ?? null;
    }

    /** The last refusal shown in the wizard, or null. */
    public function notice(): ?string
    {
        return $this->notice === '' ? null : $this->notice;
    }

    // ── input ───────────────────────────────────────────────────────────

    /**
     * Answer a message. The first element is null once the wizard closed;
     * the second carries the action the host must execute, if any.
     *
     * @return array{0: ?self, 1: ?FirstRunWizardAction}
     */
    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Escape) {
            return [null, FirstRunWizardAction::cancel()];
        }

        $provider = $this->selectedProvider();
        if ($this->fields === null || $provider === null) {
            return $msg instanceof KeyMsg ? $this->updateList($msg) : [$this, null];
        }

        if ($msg instanceof KeyMsg) {
            if ($msg->type === KeyType::Enter) {
                return $this->enter($provider);
            }
            if ($msg->type === KeyType::Tab) {
                return match (\count($this->fields)) {
                    0 => [$this, null],
                    1 => [null, FirstRunWizardAction::skip($provider)],
                    default => [$this->focusField($msg->shift ? -1 : 1), null],
                };
            }
            if ($msg->type === KeyType::Up || $msg->type === KeyType::Down) {
                return [$this->focusField($msg->type === KeyType::Up ? -1 : 1), null];
            }
        }

        $field = $this->fields[$this->active] ?? null;
        if ($field === null) {
            return [$this, null];
        }

        // A key copied from a web page often brings its line break along.
        $typed = $field->update($msg instanceof PasteMsg ? new PasteMsg(\trim($msg->content)) : $msg)[0];

        return [$typed instanceof Input ? $this->with(fields: [...$this->fields, $this->active => $typed]) : $this, null];
    }

    /** @return array{0: ?self, 1: ?FirstRunWizardAction} */
    private function updateList(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Enter) {
            return [$this->toSetupStep(), null];
        }

        $rune = $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt ? $msg->rune : '';
        if ($rune === 's') {
            return [null, FirstRunWizardAction::skip()];
        }

        $last = \max(0, \count($this->types) - 1);
        $to = match (true) {
            $msg->type === KeyType::Up, $rune === 'k' => $this->selected - 1,
            $msg->type === KeyType::Down, $rune === 'j' => $this->selected + 1,
            $msg->type === KeyType::Home => 0,
            $msg->type === KeyType::End => $last,
            default => $this->selected,
        };

        return [$this->with(selected: \max(0, \min($last, $to))), null];
    }

    private function toSetupStep(): self
    {
        $provider = $this->selectedProvider();
        if ($provider === null) {
            return $this;
        }

        $fields = [];
        foreach ($this->fieldSpecs($provider) as $name => [$title, $value]) {
            $fields[$name] = Input::new($name)
                ->withTitle($title)
                ->withPassword($name === 'apiKey')
                ->withValue($value);
        }

        return $this->with(fields: $fields, active: (string) \array_key_first($fields), notice: '')->focusField(0);
    }

    /**
     * What step 2 asks for: setting name => [title, prefilled value]. Empty for
     * the types that take nothing from candy-code.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function fieldSpecs(string $provider): array
    {
        $kind = ProviderCredentials::kind($provider);
        $key = [Lang::t('tui.wizard.step_key', ['provider' => $provider]), ''];

        // An Azure key opens nothing without the resource it belongs to, and
        // deployments carry whatever name their owner gave them.
        if ($provider === 'azure') {
            return [
                'resource' => [Lang::t('tui.wizard.field_resource'), $this->stored[$provider]['resource'] ?? ''],
                'model' => [Lang::t('tui.wizard.field_deployment'), $this->prefill($provider)['model']],
                'apiKey' => $key,
            ];
        }

        return match ($kind) {
            ProviderCredentialKind::ApiKey => ['apiKey' => $key],
            ProviderCredentialKind::Endpoint => [
                'baseUrl' => [Lang::t('tui.wizard.field_base_url'), $this->prefill($provider)['baseUrl']],
                'model' => [Lang::t('tui.wizard.field_model'), $this->prefill($provider)['model']],
                'apiKey' => [Lang::t(isset($this->stored[$provider]['hasKey']) ? 'tui.wizard.field_key_stored' : 'tui.wizard.field_key_optional'), ''],
            ],
            default => [],
        };
    }

    /** @return array{baseUrl: string, model: string} what is stored, else the factory's default */
    private function prefill(string $provider): array
    {
        try {
            $config = (new ProviderFactory())->defaultConfig($provider);
        } catch (\InvalidArgumentException) {
            $config = [];
        }

        $config = [...$config, ...($this->stored[$provider] ?? [])];

        return [
            'baseUrl' => \is_string($config['baseUrl'] ?? null) ? $config['baseUrl'] : '',
            'model' => \is_string($config['model'] ?? null) ? $config['model'] : '',
        ];
    }

    /** Move the focus by $step fields, staying inside the form. */
    private function focusField(int $step): self
    {
        $fields = $this->fields ?? [];
        $names = \array_keys($fields);
        if ($names === []) {
            return $this;
        }

        $at = (int) \array_search($this->active, $names, true);
        $active = $names[\max(0, \min(\count($names) - 1, $at + $step))];
        foreach ($fields as $name => $field) {
            $next = $name === $active ? $field->focus()[0] : $field->blur();
            $fields[$name] = $next instanceof Input ? $next : $field;
        }

        return $this->with(fields: $fields, active: $active, notice: '');
    }

    /**
     * Enter on step 2: the next field, or the decision once the last is good.
     *
     * @return array{0: ?self, 1: ?FirstRunWizardAction}
     */
    private function enter(string $provider): array
    {
        $names = \array_keys($this->fields ?? []);
        $upTo = \array_search($this->active, $names, true);
        $settings = [];
        foreach ($names as $index => $name) {
            $value = $this->fieldValue($name);
            $refusal = $this->refusal($provider, $name, $value);
            if ($refusal !== null && ($upTo === false || $index <= $upTo)) {
                $back = $this->with(active: $name)->focusField(0);

                return [$back->with(notice: $refusal), null];
            }
            if ($value !== '') {
                $settings[$name] = $value;
            }
        }

        if ($upTo !== false && $upTo < \count($names) - 1) {
            return [$this->focusField(1), null];
        }

        return [null, FirstRunWizardAction::finish($provider, $settings)];
    }

    private function fieldValue(string $name): string
    {
        $value = ($this->fields[$name] ?? null)?->value();

        return \is_string($value) ? ($name === 'apiKey' ? $value : \trim($value)) : '';
    }

    /** Why this value cannot be stored, or null. */
    private function refusal(string $provider, string $name, string $value): ?string
    {
        if (\preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return Lang::t('tui.wizard.key_chars');
        }

        return match ($name) {
            // A key that is already here need not be typed again.
            'apiKey' => $value === ''
                && ProviderCredentials::kind($provider) === ProviderCredentialKind::ApiKey
                && !isset($this->detected[$provider])
                && !isset($this->stored[$provider]['hasKey']) ? Lang::t('tui.wizard.key_empty') : null,
            'baseUrl' => \preg_match('~^(http|https)://[^\s/]+~i', $value) === 1 ? null : Lang::t('tui.wizard.url_invalid'),
            'resource' => \preg_match('/^[A-Za-z0-9][A-Za-z0-9-]*$/', $value) === 1 ? null : Lang::t('tui.wizard.resource_invalid'),
            default => $value === '' ? Lang::t('tui.wizard.value_empty') : null,
        };
    }

    // ── the offer question ──────────────────────────────────────────────

    /**
     * Whether THIS launch should offer the wizard: the session has no
     * provider selected yet, the config names no provider at all, and a real
     * interactive terminal is attached — and no earlier dismissal was
     * stamped. The first three answers belong to the caller because they are
     * host state; this class reads only its own stamp file, so every
     * quadrant stays pinned without a filesystem surprise inside a model.
     *
     * A missing/unowned stamp path fails soft toward OFFERING (nothing
     * demonstrably dismissed this), exactly as {@see
     * \SugarCraft\Code\Support\MacAltNotice} fails soft toward showing.
     *
     * @param string|null $stampPath stamp file to consult, null for the owned-home default
     */
    public static function shouldOffer(
        bool $hasSelectedProvider,
        bool $hasConfiguredProvider,
        bool $isInteractiveTty,
        ?string $stampPath = null,
    ): bool {
        return !$hasSelectedProvider && !$hasConfiguredProvider && $isInteractiveTty && !self::isDismissed($stampPath);
    }

    /** Whether a dismissal stamp exists and is readable (body non-empty). */
    public static function isDismissed(?string $stampPath = null): bool
    {
        return self::readStamp($stampPath ?? self::defaultStampPath()) !== null;
    }

    /**
     * Record the dismissal: the wizard will not be offered again.
     * Best-effort under the owned-home cache directory (mode 0700 on the
     * way in, same as the MacAltNotice stamp); an unwritable cache only
     * means offering again, never an error to the operator. The stamp body
     * is the candy-code version it was recorded under, for the human who
     * later wonders.
     */
    public static function markDismissed(?string $stampPath = null): void
    {
        $path = $stampPath ?? self::defaultStampPath();
        if ($path === null) {
            return;
        }

        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            return;
        }

        @\file_put_contents($path, Help::versionString());
    }

    /**
     * The production stamp location: `~/.candy-code/cache/first-run-dismissed`
     * under the single owned-home resolution, or null when no home can be
     * established as this user's.
     */
    private static function defaultStampPath(): ?string
    {
        $home = HomeDirectory::owned();
        if ($home === null) {
            return null;
        }

        return \rtrim($home, '/') . '/.candy-code/cache/' . self::STAMP_FILE;
    }

    /** The stamp body, or null when there is no readable stamp. */
    private static function readStamp(?string $path): ?string
    {
        if ($path === null || !\is_file($path)) {
            return null;
        }

        $body = @\file_get_contents($path);
        if (!\is_string($body)) {
            return null;
        }

        $body = \trim($body);

        return $body === '' ? null : $body;
    }

    // ── render ──────────────────────────────────────────────────────────

    /**
     * The wizard as lines of at most $cols cells, at most $rows of them; the
     * host draws the frame around it. A list that does not fit is windowed
     * around the highlighted row, and a form around the field being typed in.
     */
    public function view(int $cols = 80, int $rows = 24, ?Theme $theme = null): string
    {
        $cols = \max(1, $cols);
        $rows = \max(1, $rows);
        $lines = $this->fields === null ? $this->listLines($cols, $rows, $theme) : $this->setupLines($cols, $rows, $theme);

        return \implode("\n", \array_slice($lines, 0, $rows));
    }

    /** @return list<string> */
    private function listLines(int $cols, int $rows, ?Theme $theme): array
    {
        $count = \count($this->types);
        $hint = self::wrapped(Lang::t('tui.wizard.hint_provider'), $cols, $theme?->shellMuted);
        // The highlighted row outranks the lines around it on a short band.
        $chrome = $rows >= 2 + \count($hint) + 1;
        $room = \max(1, $chrome ? $rows - 2 - \count($hint) : $rows);
        $from = \max(0, \min($count - $room, $this->selected - \intdiv($room, 2)));

        $nameCols = \max([0, ...\array_map(Width::string(...), $this->types)]);
        $list = [];
        foreach (\array_slice($this->types, $from, $room, true) as $index => $type) {
            $list[] = $this->listRow($type, $index === $this->selected, $nameCols, $cols, $theme);
        }
        if (!$chrome) {
            return $list;
        }

        $where = $count > $room ? ' ' . ($this->selected + 1) . '/' . $count : '';

        return [
            self::fit(Lang::t('tui.wizard.title'), $cols),
            self::fit(Lang::t('tui.wizard.step_provider') . $where, $cols),
            ...$list,
            ...$hint,
        ];
    }

    private function listRow(string $type, bool $selected, int $nameCols, int $cols, ?Theme $theme): string
    {
        $row = ($selected ? '▸ ' : '  ') . Width::padRight($type, $nameCols);
        $found = isset($this->detected[$type]) ? Lang::t('tui.wizard.found', ['source' => $this->detected[$type]]) : '';
        $foundCols = $found === '' ? 0 : Width::string($found) + 2;

        $aboutCols = $cols - Width::string($row) - 2 - $foundCols;
        $about = $aboutCols >= self::MIN_ABOUT_COLS ? self::fit(self::about($type), $aboutCols) : '';
        if ($about !== '') {
            $row .= '  ' . $about;
        }
        if ($found !== '') {
            $row .= '  ' . $found;
        }

        $row = self::fit($row, $cols);
        if ($theme === null) {
            return $row;
        }

        return $selected
            ? Style::new()->foreground($theme->shellPrimary)->bold()->render($row)
            : Style::new()->foreground($found === '' ? $theme->shellForeground : $theme->shellSuccess)->render($row);
    }

    /** One line about a built-in type; empty for a name of the user's own. */
    private static function about(string $type): string
    {
        return match ($type) {
            'openai' => Lang::t('tui.wizard.about.openai'),
            'azure' => Lang::t('tui.wizard.about.azure'),
            'anthropic' => Lang::t('tui.wizard.about.anthropic'),
            'claude-code' => Lang::t('tui.wizard.about.claude_code'),
            'codex' => Lang::t('tui.wizard.about.codex'),
            'sglang' => Lang::t('tui.wizard.about.sglang'),
            'bedrock' => Lang::t('tui.wizard.about.bedrock'),
            'vertex' => Lang::t('tui.wizard.about.vertex'),
            'gemini' => Lang::t('tui.wizard.about.gemini'),
            'openrouter' => Lang::t('tui.wizard.about.openrouter'),
            'custom' => Lang::t('tui.wizard.about.custom'),
            default => '',
        };
    }

    /** @return list<string> */
    private function setupLines(int $cols, int $rows, ?Theme $theme): array
    {
        $provider = $this->selectedProvider() ?? '';
        $intro = [];
        foreach ($this->setupText($provider) as $text) {
            $intro = [...$intro, ...self::wrapped($text, $cols)];
        }

        $command = 'candy-code login' . ($provider === '' ? '' : ' ' . $provider);
        $hint = self::wrapped(match (\count($this->fields ?? [])) {
            0 => Lang::t('tui.wizard.hint_select', ['provider' => $provider]),
            1 => Lang::t('tui.wizard.hint_key', ['command' => $command]),
            default => Lang::t('tui.wizard.hint_fields'),
        }, $cols, $theme?->shellMuted);
        $notice = $this->notice === '' ? [] : self::wrapped($this->notice, $cols, $theme?->shellError);

        $form = [];
        $activeLines = [];
        foreach ($this->fields ?? [] as $name => $field) {
            $lines = [
                ...self::wrapped($field->getTitle(), $cols),
                Width::truncateAnsi($field->withTitle('')->withWidth(\max(1, $cols - 3))->view(), $cols),
            ];
            $form = [...$form, ...$lines];
            $activeLines = $name === $this->active ? $lines : $activeLines;
        }

        $all = [self::fit(Lang::t('tui.wizard.title'), $cols), ...$intro, ...$form, ...$notice, ...$hint];
        if (\count($all) <= $rows) {
            return $all;
        }

        $short = [...($activeLines === [] ? $intro : $activeLines), ...$notice, ...$hint];

        // On a band this short the end is what matters: the field and the keys.
        return \count($short) <= $rows || $activeLines === [] ? $short : [...\array_slice($activeLines, -1), ...$notice, ...$hint];
    }

    /** @return list<string> what step 2 says before its fields */
    private function setupText(string $provider): array
    {
        $found = $this->detected[$provider] ?? null;

        switch (ProviderCredentials::kind($provider)) {
            case ProviderCredentialKind::ApiKey:
                return $found === null ? [] : [Lang::t('tui.wizard.key_found', ['source' => $found])];

            case ProviderCredentialKind::VendorLogin:
                $program = ProviderCredentials::loginCommand($provider)[0];
                $login = Lang::t('tui.wizard.login', [
                    'program' => $program,
                    'command' => 'candy-code login ' . $provider,
                ]);

                return $found === null ? [Lang::t('tui.wizard.login_missing', ['program' => $program]), $login] : [$login];

            case ProviderCredentialKind::Ambient:
                return [
                    $provider === 'vertex' ? Lang::t('cli.sub.login.hint_vertex') : Lang::t('cli.sub.login.hint_bedrock'),
                    $found === null
                        ? Lang::t('tui.wizard.ambient_none', ['names' => \implode(', ', ProviderCredentials::environment($provider))])
                        : Lang::t('tui.wizard.found', ['source' => $found]),
                ];

            case ProviderCredentialKind::Endpoint:
                return [];
        }
    }

    private static function fit(string $text, int $cols): string
    {
        return Width::truncateEllipsis($text, $cols, '…');
    }

    /** @return list<string> */
    private static function wrapped(string $text, int $cols, ?\SugarCraft\Core\Util\Color $color = null): array
    {
        $lines = \array_values(Width::wrapWords($text, $cols));

        return $color === null
            ? $lines
            : \array_map(static fn (string $line): string => Style::new()->foreground($color)->render($line), $lines);
    }

    /**
     * Full-value rebuild with named overrides (house immutable shape).
     * `notice: ''` clears the notice; a null override keeps that slot.
     *
     * @param array<string, Input>|null $fields
     */
    private function with(
        ?int $selected = null,
        ?array $fields = null,
        ?string $active = null,
        ?string $notice = null,
    ): self {
        return new self(
            $this->types,
            $this->detected,
            $selected ?? $this->selected,
            $fields ?? $this->fields,
            $active ?? $this->active,
            $notice ?? $this->notice,
            $this->stored,
        );
    }
}
