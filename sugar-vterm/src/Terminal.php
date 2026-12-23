<?php

declare(strict_types=1);

namespace SugarCraft\Vterm;

/*
 * Backwards-compatible shim (dated 2026-12-23).
 *
 * The renderer facade moved to the role-namespaced canonical class
 * {@see \SugarCraft\Vterm\Renderer}: the root `Terminal` and the emulator's
 * `Terminal\Terminal` shared one short name, forcing aliased imports on
 * every consumer. Every caller that wrote `use SugarCraft\Vterm\Terminal;`
 * keeps resolving to the same class through this alias — the two names are
 * literally the same FQN after autoload, per AGENTS.md's facade rule
 * (alias smoke-test only; the real behaviour is exercised by the canonical
 * class's tests). Removal bar: 2.0.0, mirroring the deprecated create()
 * schedule on the emulator side.
 *
 * The alias target is spelled with its fully-qualified name (not relative
 * to this namespace) because a class called `SugarCraft\Vterm\Terminal` and
 * the namespace `SugarCraft\Vterm\Terminal\` share a name prefix — the
 * absolute spelling keeps the registration unambiguous.
 */
class_alias(\SugarCraft\Vterm\Renderer::class, 'SugarCraft\\Vterm\\Terminal');
