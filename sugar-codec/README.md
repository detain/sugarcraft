# SugarCodec

YAML codec for SugarCraft: the flat `key: value` dialect and the block-list config subset that SugarCraft tools read and write, in one tested home instead of per-tool copies.

> Original work. There is no upstream port, so no `Mirrors charmbracelet/...` citation applies.

```sh
composer require sugarcraft/sugar-codec
```

Requires PHP ≥ 8.3 with ext-mbstring, plus `sugarcraft/sugar-core` (for `Sanitize::untrusted` in the block-list reader's diagnostics). `symfony/yaml` is optional: when it is installed, `FlatYaml::build()` and `FlatYaml::parse()` route through the full YAML engine and `FlatYaml::buildFallback()` / `FlatYaml::parseFallback()` remain the engine-free dialect.

Two classes, extracted verbatim from the shipped copies so a fold step can re-point callers without changing a byte of behavior:

- `SugarCraft\Codec\FlatYaml` — the flat one-pair-per-line dialect from `candy-kv`'s `YamlDialect`: emitter and reader with strict dialect laws (single document, no merge keys, no structure indicators in plain scalars, exact-position `Syntax error on line N` messages), the full double-quote escape corpus, and `!!binary` decoding.
- `SugarCraft\Codec\BlockListYaml` — the block-list config subset from `candy-ssh-launcher`'s config reader: `- name: …` entries with indented continuations, nested `- item` lists under a cap, quote-aware comment stripping, leading-tab expansion, and sanitized line-numbered refusals.

Namespace: `SugarCraft\Codec\`. Source lives in `src/`, and tests in `tests/`. The original tools keep their own copies until the fold steps (P4-8, P4-11) re-point them at this library.
