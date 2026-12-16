# sugar-cellbuffer-STEP-02 — MM02: Diff-op value objects enforce their docblocked shapes

## Design

The three diff-op value objects documented shapes they never checked:
RepeatRunOp/EraseRunOp required `count >= 1`, SetCellOp required a
`list<Cell>` — but invalid instances sailed through construction and were
silently dropped downstream (DiffEncoder.php:215/226 `count <= 0 → ''`;
Buffer::applyDiff()'s zero-iteration loops and `$op->count > 0` guard).
A caller could hand-build a no-op op that encoded to nothing and the
stream lost it without a word.

Fix at the boundary (parse, don't validate): named
`InvalidArgumentException` guards in each constructor —

- `src/Diff/RepeatRunOp.php`: `$count < 1` refused. The documented
  `width = 0 → treated as 1` behavior is deliberately NOT refused (0 is
  a legal "inherit" value per the property docblock, not an error).
- `src/Diff/EraseRunOp.php`: `$count < 1` refused.
- `src/Diff/SetCellOp.php`: empty list, non-list keys, and non-Cell
  elements each refused with its own message; element type checked by
  `instanceof Cell` with `get_debug_type()` in the message.

The downstream silent-drop branches become unreachable-by-construction —
stated in each class docblock, kept in code as defensive only.

Two tests that had built invalid ops to exercise the drop branches were
retargeted to pin the refusal at the same site:
`DiffEncoderTest::testEncodeRepeatRunOpZeroCount` →
`testEncodeRepeatRunOpZeroCountRefusedAtConstruction`, and
`DiffOptimiserTest::testOptimiseEmptySetCellOpMergesIntoPrevious` →
`testEmptySetCellOpRefusedAtConstruction`.

`tests/DiffOpTest.php` gained 12 pins: each refusal (zero + negative
count for both run ops; empty / non-list / wrong-element-type for
SetCellOp) plus each accepted edge (count == 1 for both run ops,
width == 0 for RepeatRunOp, single-cell SetCellOp).

## Gate figures

- Baseline: `OK (547 tests, 2942 assertions)` rc=0
- Final:    `OK (558 tests, 2959 assertions)` rc=0
  (+11 net tests: 12 new DiffOpTest pins, one DiffOptimiserTest test
  replaced 1:1, one DiffEncoderTest test replaced 1:1)

## Mutation check

Reverted the three src files to HEAD (guards removed) with the new tests
kept, ran `--filter 'DiffOp|DiffEncoder|DiffOptimiser'`:

- `Tests: 84, Assertions: 132, Failures: 9.` rc=1 — every refusal pin
  reddens without the guards (12 pins: 9 fail outright; the 3 accepted-
  edge pins still pass, as they must — they pin behavior the old code
  also had).

Guards restored (diff-verified byte-identical to the edited files); the
full suite gate above ran against the restored tree.

## Regen law

Public PHPDoc changed (constructor `@throws` + class docblocks), so ran
`tools/gen-api-reference.php sugar-cellbuffer` (rc=0) then
`tools/gen-docs.php` (rc=0); staged the dirtied pair
`docs/_data/sugar-cellbuffer.api.html` + `docs/lib/sugar-cellbuffer.html`.
