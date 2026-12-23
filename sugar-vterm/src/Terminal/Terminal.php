<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Terminal;

/*
 * Backwards-compatible shim (dated 2026-12-23).
 *
 * The emulator facade moved to the role-namespaced canonical class
 * {@see \SugarCraft\Vterm\Emulator} — see the sibling `src/Terminal.php`
 * shim for the same-name story. Every consumer that wrote
 * `use SugarCraft\Vterm\Terminal\Terminal;` keeps resolving to the same
 * class through this alias — the two names are literally the same FQN after
 * autoload, per AGENTS.md's facade rule (alias smoke-test only; the real
 * behaviour is exercised by the canonical class's tests). Removal bar:
 * 2.0.0, mirroring the deprecated create() schedule in the class body.
 *
 * The alias target is spelled with its fully-qualified name (not relative
 * to this namespace) so the registration cannot be misread against the
 * `SugarCraft\Vterm\Terminal\` prefix this file sits under.
 */
class_alias(\SugarCraft\Vterm\Emulator::class, 'SugarCraft\\Vterm\\Terminal\\Terminal');
