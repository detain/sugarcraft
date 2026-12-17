<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Field;

use SugarCraft\Core\Msg;
use SugarCraft\Forms\HasThemeChrome;
use SugarCraft\Forms\HasHydration;
use SugarCraft\Forms\Theme;
use SugarCraft\Forms\Field;
use SugarCraft\Forms\FilePicker\FilePicker as PickerWidget;
use SugarCraft\Forms\CarriesNonCtorState;
use SugarCraft\Forms\HasDynamicLabels;
use SugarCraft\Forms\HasHideFunc;
use SugarCraft\Forms\HasReadonly;
use SugarCraft\Forms\Util\RenderSafe;

/**
 * File-system picker field. Wraps {@see PickerWidget}; the field's value
 * is whatever path the picker has selected (`null` until the user
 * confirms a choice).
 *
 * Enter and Backspace are forwarded to the picker (descend / ascend) so
 * the field declares itself a consumer of those keys. Validation rides
 * {@see HasValidation}: withValidator (and the validator
 * alias) attaches a rule judging the selected path — null = nothing picked
 * yet — so a browse that clears the selection re-runs it exactly like an
 * explicit pick.

 * NOTE (2026-11-13): upstream names in this class were re-spelled to canonical grammar from earlier prose and are NOT verified against a pinned charmbracelet checkout; per-symbol verification is gated on a research-lane huh/bubbles reference. Treat them as indicative, not proven.
 * ANTECEDENT: the upstream shape is charmbracelet/bubbles filepicker. Divergences shipped here: (1) no typed-directory filter navigation (entry lists are browsed by arrows/paging only, not filtered by typed path text); (2) no mouse support in the picker overlay. */
final class FilePicker implements \SugarCraft\Forms\Field, \SugarCraft\Forms\Hydratable
{
    use HasThemeChrome;
    use HasHydration;
    use HasValidation;

    use HasHideFunc;
    use HasDynamicLabels;
    use HasReadonly;
    use CarriesNonCtorState;

    private function __construct(
        public readonly string $key,
        public readonly PickerWidget $picker,
        public readonly string $title,
        public readonly string $description,
    ) {}

    public static function new(string $key, ?string $cwd = null): self
    {
        return new self($key, PickerWidget::new($cwd), '', '');
    }

    public function withTitle(string $t): self        { return $this->mutate(title: $t); }
    public function withDescription(string $d): self  { return $this->mutate(description: $d); }
    public function withShowHidden(bool $on): self    { return $this->mutate(picker: $this->picker->withShowHidden($on)); }
    /** @param list<string> $exts */
    public function withAllowedExtensions(array $exts): self
    {
        return $this->mutate(picker: $this->picker->withAllowedExtensions($exts));
    }
    public function withDirAllowed(bool $on): self  { return $this->mutate(picker: $this->picker->withDirAllowed($on)); }
    public function withFileAllowed(bool $on): self { return $this->mutate(picker: $this->picker->withFileAllowed($on)); }
    public function withHeight(int $h): self        { return $this->mutate(picker: $this->picker->withHeight($h)); }
    /**
     * Entry cap of the picker's synchronous walk: at most $limit
     * candidates are kept per refresh and the rest are counted, not
     * stat-ed, and reported as a trailing "… N more" row; 0 means
     * unbounded (the widget default is 512). A negative $limit is
     * rejected by the underlying widget with `InvalidArgumentException`
     * — the proxy forwards it unchanged, before any new instance is
     * built.
     */
    public function withMaxEntries(int $limit): self
    {
        return $this->mutate(picker: $this->picker->withMaxEntries($limit));
    }

    // Short-form aliases.
    public function title(string $t): self            { return $this->withTitle($t); }
    public function desc(string $d): self             { return $this->withDescription($d); }
    public function showHidden(bool $on): self        { return $this->withShowHidden($on); }
    /** @param list<string> $exts */
    public function exts(array $exts): self           { return $this->withAllowedExtensions($exts); }
    public function dirAllowed(bool $on): self        { return $this->withDirAllowed($on); }
    public function fileAllowed(bool $on): self       { return $this->withFileAllowed($on); }
    public function height(int $h): self              { return $this->withHeight($h); }
    public function maxEntries(int $limit): self      { return $this->withMaxEntries($limit); }

    public function key(): string  { return $this->key; }
    public function value(): mixed { return $this->picker->selected(); }

    /** Selected path (the {@see self::value()} read under its domain name). */
    public function path(): ?string { return $this->picker->selected(); }

    public function focus(): array
    {
        [$p, $cmd] = $this->picker->focus();
        return [$this->mutate(picker: $p), $cmd];
    }

    public function blur(): Field
    {
        return $this->mutate(picker: $this->picker->blur());
    }

    public function update(Msg $msg): array
    {
        // Read-only: refuse every buffer write, not just keys (
        // family gate — see HasReadonly::isReadonlyMutatingMsg).
        if ($this->isReadonly() && self::isReadonlyMutatingMsg($msg)) {
            return [$this, null];
        }
        [$p, $cmd] = $this->picker->update($msg);
        return [$this->mutate(picker: $p), $cmd];
    }

    public function view(bool $showErrors = true, ?Theme $theme = null): string
    {
        $lines = [];
        $title = $this->resolveTitle($this->title);
        $desc  = $this->resolveDescription($this->description);
        if ($title !== '') { $lines[] = $this->themedTitle($title, $theme) . $this->readonlyTitleSuffix(); }
        if ($desc  !== '') { $lines[] = RenderSafe::clean($desc); }
        $lines[] = $this->picker->view($theme);
        if ($this->picker->selected() !== null) {
            // The selected path is attacker-influenceable display text (a
            // crafted filename carries ESC sequences straight into the
            // terminal stream otherwise): clean at the render site like the
            // inner widget's cwd/entry lines and every sibling field does
            // (lane p4, F-P4-1 — the wrapper line was the one uncleaned
            // display site). Value semantics stay raw; cleaning is view-only.
            $lines[] = '→ ' . RenderSafe::clean((string) $this->picker->selected());
        }
        foreach ($this->validationErrorLines($showErrors, $theme) as $errorLine) {
            $lines[] = $errorLine;
        }
        return implode("\n", $lines);
    }

    public function isFocused(): bool        { return $this->picker->focused; }
    /**
     * NOTE (accessor era, 2026-10-24): this getTitle() read cannot lose its
     * get* prefix — the bare title() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     */
    public function getTitle(): string       { return $this->resolveTitle($this->title); }
    /** Static description, same shape as {@see getTitle()}. */
    public function description(): string { return $this->resolveDescription($this->description); }
    /**
     * @deprecated Use the bare {@see self::description()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getDescription(): string { return $this->description(); }
    /**
     * @deprecated Use the bare {@see self::error()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getError(): ?string { return $this->error(); }
    public function skippable(): bool       { return false; }

    /**
     * Enter (descend / select) and Backspace (ascend) are owned by the
     * picker; the form must not absorb them. Up / Down move the cursor
     * between entries and must not be stolen for between-field nav.
     */
    public function consumes(Msg $msg): bool
    {
        if ($this->isReadonly()) {
            return false;
        }
        if (!$this->picker->focused || !$msg instanceof \SugarCraft\Core\Msg\KeyMsg) {
            return false;
        }
        return $msg->type === \SugarCraft\Core\KeyType::Enter
            || $msg->type === \SugarCraft\Core\KeyType::Backspace
            || $msg->type === \SugarCraft\Core\KeyType::Up
            || $msg->type === \SugarCraft\Core\KeyType::Down;
    }

    /**
     * {@inheritdoc} — accepts `string|null`: the selected path
     * restores WITHOUT moving navigation, the deliberate asymmetry of
     * saving only the value half of the picker.
     */
    public function hydrateValue(mixed $raw, array &$notes = []): static
    {
        $path = $this->snapshotNullableString($raw);
        return $this->mutate(picker: $this->picker->withSelected($path));
    }

    private function mutate(?PickerWidget $picker = null, ?string $title = null, ?string $description = null): self
    {
        return $this->validationRide($this->carryNonCtorState(new self(
            key:         $this->key,
            picker:      $picker      ?? $this->picker,
            title:       $title       ?? $this->title,
            description: $description ?? $this->description,
        )));
    }
}