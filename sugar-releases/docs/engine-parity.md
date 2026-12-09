# Engine parity: candy-code vs candy-top self-update (P3-8)

Dated 2026-12-09. Owner ruling C (OPENCODE-HANDOFF.md §7 row C): both phar
self-update engines consolidate onto this library; candy-code's engine was
already extracted here (its `Cli/SelfUpdate` is a thin adapter), and candy-top's
949-line engine becomes a thin consumer in its own step (`P3-8c-top`). This
document compares the two engines as they stood at base `ed808df0ec`,
feature by feature, and records which behavior WINS for every difference — the
winners are what the library now provides, so the consumer steps delete code
rather than re-litigate design.

Citations: `lib` = `sugar-releases/src/` (line numbers pre-P3-8 where marked
"engine:", i.e. the candy-code engine text before this step's extraction;
post-P3-8 the mechanic names in the "now" column are the live home).
`top` = `candy-top/src/Cli/SelfUpdate.php`.

| # | Feature | candy-code engine (lib) | candy-top engine | Winner | Now provided by |
|---|---|---|---|---|---|
| 1 | Release-list pagination | engine:296-321 walked `Link: rel="next"` up to 5 pages; hop host NOT constrained (engine:572-590) | top:381-391 single page, no walk | LIB, plus a new same-AUTHORITY containment law on every hop | `ReleaseProvider::listReleases()` + `authorityOf()`; engine list leg delegates |
| 2 | HTTP status judgment on asset legs | engine:542-564 `fetchOk`: TransferException or >=400 is a refusal naming the status; half-filled sink deleted | top:495-501 / top:787-791 read any body blind; a 404 error document reached the sidecar/signature parsers | LIB | `ReleaseProvider::fetchAsset()` (engine `fetchOk` delegates) |
| 3 | `.old` anchor refusal before a swap | engine had none: a second swap silently retired the anchor | top:373-377 refused while `.old` exists (Finding 157 — rollback-chain corruption) | TOP as an OPT-IN safety seam; the retired-anyway default stays the shipped candy-code law | `SelfUpdate::withOldAnchorRefusal()` (guard at engine :324, key `selfupdate.old_exists`); `--check` never gated; P3-8c-top enables it |
| 4 | "downloading…" notice before the big fetch | none | top:516-521 printed it (Finding 138 — users stared at a dead screen through a 119 MB pull) | TOP as an OPT-IN seam (candy-code never printed it; silence stays the shared default) | `SelfUpdate::withDownloadNotice()` (engine :448, key `selfupdate.downloading`) |
| 5 | Escape sweep on report bytes | engine:860-864 wrote `fwrite` RAW — Guzzle carries server-influenced reason text into `download_failed`/`fetch_failed` | top:936-948 swept every line through `Sanitize::untrustedForDisplay` at the stderr choke (audit M6/m33) | TOP, folded UNCONDITIONALLY (a security law is not opt-in; clean bytes pass byte-identical) | engine `stderr()` + `Installer::emit()` both sweep |
| 6 | curl-less connect ceiling | engine:797-831 set only the curl low-speed pair; without ext-curl Guzzle's StreamHandler ignores `connect_timeout` outright (S-X09) — the connect ceiling evaporated | top:906-917 added `'timeout' => connect` when ext-curl is absent (a total clock, but only in the degraded shape where nothing else bounds the connect) | TOP | `ReleaseProvider::clientOptions()` else-branch |
| 7 | Windows swap | engine:488-510/:755-777 staged `<phar>.new` and handed the rename to the detached `WindowsSwap` helper — update AND rollback work on NT | top:340-344 refused every rename verb on Windows outright (`windows_refused`) | LIB (owner direction: Windows support gets finished, P4-4 D13; a refusal is not support) | `Installer::swap()`/`rollback()` windows legs + `WindowsSwap` |
| 8 | Signature memory behavior | engine:619-662 preferred the stream-safe `.phar.sha256.sig` (signature over the sidecar body — phar never enters RAM); the legacy raw-bytes leg raised `memory_limit` to filesize+64 MiB for its duration (engine:675-688) | top:787-798 had NO stream-safe asset and read the whole temp with a bare `file_get_contents` — a ~119 MB phar under the 128 MB default FATALED mid-verify after the full download | LIB | `SelfUpdate::verifySignature()` (unchanged home) + `ReleaseSelector::assetUrls()` quartet |
| 9 | Mode handling of the swap | engine:264-265 captured `fileperms` BEFORE any write and engine:475-478 chmod'd BOTH `.old` and the temp — a faithful carry of the live install's mode (DST-3-P2) | top:581-591 re-read `fileperms` at chmod time (raced), forced `\|0o100` owner-exec on the temp only, fell back 0755, and never chmod'd `.old` | LIB (the temp is created by a sink write at umask mode; top's `\|0100` papers over the same problem at the cost of `.old` drift and a reread TOCTOU; the capture-before-write law is the root fix) | `Installer::swap()` chmod-both leg |
| 10 | Temp-file sweep after a fatal | engine:409-411 `register_shutdown_function` unlinked the temp on any exit | top had none — a fatal between temp mint and rename stranded a 119 MB litter beside the live phar | LIB | engine temp leg + `Installer::swap()` (the hook mints before any install call) |
| 11 | Composer-mode refusal wording | engine:719-727 distinguished the shape: root-package installs get `PULL_AND_INSTALL_COMMAND`, consuming installs get `composer update <pkg>` | top:839-842 one plain command form | LIB | `SelfUpdate::composerRefusal()` |
| 12 | Dev-stamp grammar | lib `Version` HEX_SHA `{4,40}` for ORDERING/the latest channel (git's own minimum abbreviation) | top:182 `LOCATABLE_COMMIT` `{7,40}` (GitHub's display minimum) | LIB for the engine grammar; PHARVERSION keeps TOP's `{7,40}` + `dev-build` as the REPORTABLE-STAMP contract (gifview/image `isStampable`, validated by `tools/build-phar.php` producers — a stamp too short to locate is not stampable) | two single-owned grammars, one job each: `Version` (ordering) / `PharVersion` (display + stamping); real CI stamps are `dev-<short7>`, passing both |
| 13 | Latest-channel indeterminate wording | engine answered generically: `uncomparable`/`check_unknown` when commit identity could not be judged (arms at engine:345-365) | top:418-437 minted two dedicated refusals (`latest_channel_unlocatable`, `latest_target_unusable`) | LIB (the generic arms are pinned by the shared suite; the fail-closed ANSWER is identical, and candy-top keeps its own keys in its own catalog if the host wants them — recorded for P3-8c-top) | `ReleaseSelector::latestDecision()` null → engine generic arms |
| 14 | argv grammar | host-parsed: candy-code feeds `ParsedArgs` into `UpdateOptions` | top:287-307 inline loop: bare flags, `--channel=` equals-form ONLY, last valid wins, FIRST invalid reported (invalid beats a later valid), stray tokens collected | MERGED as a canonical parser carrying TOP's exact rules (candy-code's ParsedArgs path is untouched) | `UpdateOptions::fromArgvList()` |
| 15 | Rollback mode re-assert | engine:789-791 re-chmod'd after the rename (a LEGACY `.old` predating the mode law still lands correctly) | top:856-871 restored bytes only — a rollback could DOWNGRADE the live mode to whatever umask the copy ran under | LIB | `Installer::rollback()` |
| 16 | Seams & translator | engine: all `with*` seams (http, releasesUrl, pharPath, publicKey, windows, errorStream, translator, swapLauncher) route every word through one translator | top: `run()` positional args, no translator, wording hardcoded English | LIB (all seams; this step adds `withRetryPolicy`, `withOldAnchorRefusal`, `withDownloadNotice`) | engine seam block |
| 17 | Version resolution source | app-side `Support\Version` (candy-code) — the archive-metadata reader + `--version` line live per app | top-side `Help::versionString()` + its own `Support\Version` (DST-1: the frozen vendor copy lies; the phar metadata is the truth) | NEITHER — stays app-side per the extraction note; the five game `Support/Version.php` copies plus both flagship engines (candy-code, candy-top, tetris, minesweeper, flappy, gifview, image) collapse onto PHARVERSION in the consumer steps | `PharVersion` (`normalizeStamp`/`fromPharMetadata`/`hostArchive`/`line()`); the archive reader itself is app-side until each `P3-8c-*` step lands |
| 18 | Channel resolution ORDER | engine:283-286 resolved current version + channel BEFORE the first network call | top:394-403 fetched the list, THEN resolved | LIB (a refusal before a byte is transferred is cheaper; and a wrong-channel walk wastes four pages) | engine run() leg before `provider()->listReleases()` |

## Disclosures

- TWO STATELESS CLIENTS: the production default path may now hold two
  `GuzzleHttp\Client` instances built from the same `clientOptions()` — the
  engine's lazy `$http` for asset legs and `ReleaseProvider`'s lazy client for
  the list. They are stateless and behavior-identical; the engine overrides the
  provider's client with its own (`withHttp`) on every shared path, so a test
  or host that pins the transport sees exactly one client.
- MOVED PIN: `SelfUpdateTest::testTheProductionClientCarriesTheStallGuardsAnd
  NoBlanketClock` now asserts `'timeout'` ABSENT inside the curl-defined branch
  and `assertSame(5.0, $config['timeout'])` in the curl-less else-branch — the
  old blanket absent-assert would have fought the row-6 win. E646 holds on both
  shapes (a connect-scoped clock, never a total-request ceiling on the bulk
  transfer, which the low-speed pair keeps bounded on curl).
- SAME-AUTHORITY (row 1) rather than the `UpdateCheck::sameOriginReleaseRoute`
  exact-path law: the walk must stay on the first page's scheme+host+port, but
  GitHub's own `Link` hops carry `/repositories/<id>/releases` shapes the
  exact-route law would (correctly) refuse. Host containment is the point;
  path equality was incidental. `UpdateCheck` is untouched.
- PARITY DOC OWNERSHIP: the consumer steps (P3-8c-top/-cc5/-gifview/-image/
  -tetris/-minesweeper/-flappy, and P4-1 for scriptui's PharVersion use) delete
  the losing column's code against the "Now provided by" cell. No behavior in
  candy-code or candy-top changed in this step.
