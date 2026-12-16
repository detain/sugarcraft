# candy-ssh-launcher-STEP-01 — EXEC log (PARTIAL: parser defect FALSE-TO-DISK; shipped the guard-test family; zero production changes)

- Lane: candy-ssh-launcher-STEP-01 (CRITICAL, O01, covers candy-ssh-launcher-001 + candy-ssh-launcher-011), wave-92.
- Baseline gate: `Tests: 538, Assertions: 3612, Skipped: 1.` rc=0 (`OK, but some tests were skipped!`; the skip is the root-only ownership-arm leg of the trust gate).
- Final gate: same form, `Tests: 545, Assertions: 3635, Skipped: 1.` rc=0 (+7 tests, +23 assertions — the new family).
- Bin bytes untouched: `md5 978aae2372e813cd37877dc3ee71a325` recorded pre-work, re-verified post-suite byte-identical.

## Premise audit (body governs — every claim live-probed against the shipped bin)

The step body's anchors are false-to-disk, the same era/class as the sibling honest-zeros (STEP-02/04/05/12/15 logs):

1. **Seat out of range.** `bin/candy-ssh-launcher` is 490 lines; the cited `:1572-1613` / `:1586-1613` / `:1605` / `:1572-1573` do not exist.
2. **Claim "bin parses `--flag=value` one-token-per-arg only: the space form `--flag value` is refused with exit 2" — FALSE.** The loop at bin:232-239 takes the NEXT token as the value when there is no `=` (`$next = $tokens[$i + 1] ?? null; ... $i++; $value = (string) $next;`). Live probe: `--config examples/sample-wishlist.yml --list` → rc=0, endpoints listed.
3. **Claim "glued shorts `-p<value>` refused" — FALSE IN KIND.** The CLI has no `-p` flag at all (the flag set is `--config`, `--ssh`, `--list`, `--from-ssh-config`, `-h/--help`, `-v/--version`); no port flag exists to glue. Glued SHORTS that do exist (`-h`, `-v`) are accepted in every form including `-h=junk`/`--version=x` (help/version win-before-fail exemption, pinned). Glued `--flag=value` long form is accepted (bin:173-174 splits on `=`), live-probed rc=0 for `--config=` and `--ssh=`.
4. **Claim "README:141-144 shows `--workspace <path>` / `--prompt <text>` examples" — FALSE.** README:141-144 is the exit-code table tail + "Finding your config" heading; `--workspace` and `--prompt` appear nowhere in the README (grep: only prose words "prompts" at :18/:244) and never existed in any revision of the lib (`git log -S` both flags: empty). The two findings' register seats (reviews/findings/candy-ssh-launcher.md:10, :20) describe different defects entirely (001 = missing add/edit/delete UI surface; 011 = exit-code table non-exhaustive) — the plan body's parser narrative matches neither.
5. **DoD already satisfied by the shipped parser.** Live census, every README flag example shape run against the real bin: space `--config <path> --list` rc=0; glued `--config=<path>` rc=0; glued `--ssh=/bin/echo` rc=0; `--from-ssh-config --config=<file> --list` rc=0 (import banner + row); `--help` rc=0; `-v` rc=0; unknown flag `--nope` rc=2; `--workspace`/`--prompt` rc=2 (unknown-arg refusal — correct, they are not flags of this CLI). Usage text (lang/en.php `cli.usage`) and the parser agree on the accepted grammar.

Ruling: the parser-mutation leg is skipped — there is no defect to fix and rewriting a working hand-rolled parser (with its SSHLPICKER strictness legs: duplicate-flag refusal, glued-value-on-valueless-flag refusal, help/version exemption) to "fix" a phantom would risk the shipped, pinned grammar for zero user gain. The step's MINTED DELIVERABLE — the "usage error => exit 2" guard-test family pinning space-form accepted, glued-form accepted, unknown-flag exit 2 — is real, was genuinely absent (grep: no test passes a glued `--config=`/`--ssh=` VALUE; the only glued pins are the empty-value and valueless-flag refusals), and is shipped.

## What landed

`candy-ssh-launcher/tests/BinUsageGuardTest.php` (new, 7 legs) — the guard family named by the body, as mutation-minded pins over the shipped grammar:

1. `testSpaceSeparatedConfigValueIsAccepted` — `--config <path> --list` exits 0, row lands on stdout.
2. `testSpaceSeparatedSshValueIsAccepted` — `--ssh /bin/true --config <path> --list` exits 0.
3. `testGluedLongValueIsAccepted` — `--config=<path> --ssh=/bin/true --list` exits 0, byte-exact TSV row.
4. `testGluedFromSshConfigRouteIsAccepted` — `--from-ssh-config --config=<file> --list` exits 0 with the import banner.
5. `testUnknownFlagRefusedWithExitTwo` — `--nope` exit 2, token named on stderr, stdout empty.
6. `testUnknownGluedFlagRefusedWithExitTwo` — `--nope=42` exit 2, FULL token named (glued value included).
7. `testUnknownShortOptionRefusedWithExitTwo` — `-p` exit 2 (the body's own example shape: a glued short for a flag that does not exist is refused as unknown, never half-parsed).

The test file carries a dated premise-audit docblock so a future reader knows the family pins the SHIPPED grammar, not a step-era claim.

## Mutation result

Reverted the space-form acceptance leg (bin:232-239 collapsed to `$fail(missing_value)` unconditionally when `$eq === false`), ran targeted `vendor/bin/phpunit --filter BinUsageGuardTest`: **2 legs red** — exactly the space-form acceptance pins (`testSpaceSeparatedConfigValueIsAccepted`, `testSpaceSeparatedSshValueIsAccepted`, each asserting exit 0 and dying with "--config/--ssh requires a value" exit 2), 5 green (the glued-form and unknown-flag legs ride the `=`-split and unknown-name branches the mutation does not touch — the unknown-short leg refuses at the name check before any value leg, so it is mutation-stable by design). Restored from the pre-mutation copy, md5 re-verified byte-identical (`978aae2372e813cd37877dc3ee71a325`), then full suite to final gate rc=0 — the 545-count includes the family green post-restore.

## README / docs

No README flip (the body's own line 9: examples "become truthful without a README flip" — they already are; and the locks line assigns README prose elsewhere). No public PHPDoc/signature change → gen-api-reference / gen-docs not run; `docs/_data/candy-ssh-launcher.api.html` and `docs/lib/candy-ssh-launcher.html` untouched.

## Erratum for annotation O01

The step body elaborates a parser defect (`--flag value` refused, glued shorts refused, README `--workspace`/`--prompt` examples) that matches nothing on disk or in git history; the bin's parse loop has accepted both forms since before the SSHLPICKER strictness leg (2f04d310c0), and the two findings it covers are seated on entirely different defects (missing authoring UI / non-exhaustive exit table). If candy-ssh-launcher-001 is ever pursued for its actual register content (add/edit/delete UI surface), it needs a fresh re-cut, not this anchor.
