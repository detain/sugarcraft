# Changelog

All notable changes to candy-mail are documented here. Dates are the day the
change landed in the monorepo.

**This is a human-readable companion, not a release record.** The release
machinery has produced exactly one published channel for this package:
`git tag -l 'candy-mail/*'` enumerates the single tag `candy-mail/latest` —
the rolling prerelease phar that `.github/workflows/phar-latest.yml`
force-moves to the last CI-green SHA it published (at this writing that is
commit `d33465f46a`, landed 2026-12-11). Packagist serves `dev-master` only,
and the versioned-release trigger — a `candy-mail/v*` tag picked up by
`.github/workflows/release-app-phar.yml` — has never fired, so no versioned
releases exist and none are recorded below; older entries are not fabricated.
Byte-level provenance for any given download stays what it always was: the
`.phar.commit` and `.phar.pins.json` sidecars beside the asset, and the
`dev-<shortsha>` stamp `--version` prints. What this file adds is the
consumer-visible summary those SHAs do not carry: when an env name, a flag,
or a method contract moved, and to what. The first `candy-mail/v*` tag gets
the next dated entry.

## 2026-12-20 — Release notes adopted; deprecation ledger opened

- The pipeline's release-notes policy decision (candy-mail-STEP-41, owner
  ruling option (a)) lands this file, matching the candy-code, candy-image
  and candy-kv siblings that keep one. The README's Install section points
  here. The release posture above is pinned to the tag read at adoption —
  the rolling anchor `candy-mail/latest` at `d33465f46a` (2026-12-11) is the
  only published artifact stream, and every dated claim in this entry
  traces to a real tag or a real monorepo commit.

### Deprecation ledger — live consumer promises

The README carried this prose in two scattered places (the CLI env notes and
the "Deprecated accessors" section); this is the home where the promises are
tracked to removal.

| Deprecated | Successor | Runtime warning | Removal |
|------------|-----------|-----------------|---------|
| `Attachment::getContent()` | `Attachment::content()` | none — silent BC forwarder | **v2.0.0** (`REMOVED-IN: 2.0.0`) |
| `POP_*` env prefix | `CANDY_MAIL_*` names | one-time warning per name the program reads | not announced |

- `Attachment::getContent()` was renamed to the bare `content()` on
  2026-10-24 (`d5afe37e27`, the bare-accessor deprecation era). The legacy
  spelling stays a byte-identical one-line forwarder marked `@deprecated` in
  `src/Attachment.php`; `tests/AccessorDeprecationTest.php` pins the
  forwarder, the property/method distinction, and the README table that
  agrees with it. It is removed in candy-mail v2.0.0 — a version the release
  machinery has not yet produced.
- Pre-rename `POP_*` exports import onto their `CANDY_MAIL_*` equivalents
  whole-prefix (2026-11-05, `29853ed26d`): an already-set `CANDY_MAIL_*`
  wins, every roster name the program reads emits a one-time deprecation
  warning, and off-roster `POP_*` names map to nothing and stay inert and
  silent. Two roster events since: the off-roster `POP_SMTP_TLS` now carries
  its value to its real successor `CANDY_MAIL_SMTP_REQUIRE_TLS` — it predates
  the REQUIRE/IMPLICIT split, so the nearest meaning is what the old switch
  enforced (2026-11-13, `71ba4b4036`) — and the Mailgun trio joined the
  import roster so `POP_MAILGUN_*` warns like every name that is read
  (2026-12-20, `0e7e4d007c`, candy-mail-STEP-14). No removal date is
  announced for the `POP_*` path; the warning is the contract until a
  versioned release schedules more.
