# candy-tetris — Caliber learnings

## 2026-11-12 — roster unification (tetris-30)

Pre-convention undated entries were given dated sections and the duplicate
kick-table entry was folded: `[pattern:srs-kick-table-separation]` ("keep the
kick offsets in a stateless table, Piece just queries") carried no lesson the
`kick-table-sign-convention` entry below does not already cover — separation
and statelessness are both stated there. All back-to-back facts, previously
scattered and partly contradictory across three entries, are unified into
`[law:back-to-back]` below with code truth as arbiter.

## 2026-11-12 — spin detection and score arithmetic

[pattern:tspin-3-corner-rule] — T-Spin detection = last-input rule + guideline corner rule on the CENTRE DIAGONALS: the piece's LAST SUCCESSFUL INPUT before lock must have been a rotation (`Game::$lastActionWasRotation`; rotate sets it, move/soft/hard drop clear it, gravity steps leave it alone so rotate-then-settle is legal) AND the four cells at (centre.x±1, centre.y±1) — centre is the T's box (1,1) offset, i.e. (piece.x+1, piece.y+1), out-of-bounds/wall/floor = filled — gate the spin by the nub pair (front corners: rot0 [TL,TR], rot1 [TR,BR], rot2 [BL,BR], rot3 [TL,BL]): ≥3 occupied with BOTH front corners filled is a full T-Spin; ≥3 with only one front corner is the classic kick-out and scores as MINI, never the full 400 or a B2B arm (nub-pair gate); ≥2 occupied counts only when at least one is a front corner, as a mini; two back corners score nothing. A mini that clears ≥2 lines promotes to full difficulty in `Game`. Bounding-box-exterior corners are NOT the guideline corners — that misread farmed +400 from junk rotations. A rotation-delta comparison cannot express the last-input half — sync bugs made it dead for humans and phantom for AI.
Anti-pattern: Detecting spins by rotation-delta history, reading corners off the piece bounding box, or trusting a bare corner COUNT — count alone cannot tell a full spin from a kick-out.
Source: era undated (pre-convention, unified 2026-11-12) / candy-tetris-039 + nub-pair gate 2026-11-13 / candy-tetris-022

[law:back-to-back] — Back-to-back is a LINE-CLEAR-conditional flag per the guideline, and its three legs live in exactly one place (`Game` lock scoring). **Arm:** only a difficult CLEAR arms or re-arms — Tetris (count ≥ 4) or a full T-Spin that cleared at least one line (a mini clearing ≥ 2 lines promotes to full; guideline mini-double = full difficulty). **Break:** a non-difficult LINE CLEAR breaks the flag. **Preserve:** a lock that clears nothing preserves it — including a quiet nub-pair-complete spin, which pays its shape bonus but never arms, never extends, and never breaks the chain (the 1.5× rides only `b2bEligible` locks; see the arbiter expression `backToBack = b2bEligible ? true : (count > 0 ? false : backToBack)`). Lock scoring, all riding the OLD level (+1): full line-clear base delta is ALWAYS awarded (dropping it unless B2B was a bug), plus 0.5×base B2B extra when the streak continues, plus (int)(spin-base × B2B multiplier) × (oldLevel+1) so the advertised 1.5× rides the T-Spin base too, plus combo×10 × (oldLevel+1), plus perfect-clear 5000 × (oldLevel+1).
Anti-pattern: Resetting on every non-difficult LOCK (punishes rotate-then-settle); arming on a quiet spin; letting the multiplier ride the post-clear level.
Pins: `GameTest::testBackToBackAfterTetrisClear` (arm), `GameTest::testBackToBackSurvivesAQuietLock` (preserve), `GameTest::testBackToBackBreaksOnNonDifficultClear` (break), `GameTest::testTSpinBonusWithoutAClearNeverArmsBackToBack` (quiet-spin leg), `EarnedMomentsTest::testComboAndBackToBackBadgeTheScoreCard`.
Source: docs-fix-1023 MAJOR-2 + candy-tetris-110/-111, unified 2026-11-12

## 2026-05-31 — buffer-cell-grid-for-game-boards

Pattern: Canonical 10×20 Buffer cell grid is the canonical representation for a game playfield — each tetromino's background style and ghost-piece foreground style are applied per-cell. Use `Mark::zone()` for sub-cell interactive regions rather than ad-hoc string composition.
Anti-pattern: Ad-hoc string concatenation for grid assembly loses per-cell style granularity and makes snapshot testing fragile.
Source: step-32 ai/games-shared

## 2026-10-23 — kick-table-sign-convention

[pattern:kick-table-spec-verbatim-flip-at-choke] — SrsKickTable transcribes the published SRS tables VERBATIM (spec convention: +y is UP), while the board is row-major y-DOWN. The table stays stateless and separate from Piece: Piece just queries it and builds candidate positions. The single sign flip lives at `Piece::rotationsWithKicks` (`$this->y - $dy`) — never re-sign individual table rows, and never compensate in tests. Pins are split accordingly: SrsKickTableTest proves the table still matches the published transcription; SrsKickBehaviorTest proves board behavior (candidate coordinate lists, up-into-ceiling and floor-kick landings); TetrominoTest::testEveryRotationStateIsThePublishedShapeCoordinateSet pins the shape roster itself as per-kind coordinate sets. Behavior-first pins are mandatory — provider tests that re-echo table literals survive an inverted application site and certify nothing.
Anti-pattern: Flipping the sign at the apply site ad hoc, or pinning only "the table contains [dx,dy]" — the real-world bug lives in the convention crossing.
Source: docs-fix-1023 / candy-tetris MAJOR-1

## 2026-12-21 — versus-dead-keys-answer-on-the-notice-slot

[pattern:mode-inert-key-answers-not-silence] — A key a mode deliberately keeps inert must still ANSWER the press. `VsGame` now pushes a one-shot line on the candy-tetris-025 notice slot from its two dead-key gates: mid-match `h` (the -006 solo-overlay swallow) and mid-match `r` (the -083/-054 solo-only live restart). The rulings are not re-litigated — both gates still actuate nothing and return no cmd; only the silence ends. The word names the key through the live table (`keyLabel` at the human seat, the VsRenderer pause row's precedent), rides the slot's two-line cap and its press-retires law, and ships every-or-none as `vs.solo_only.{help,restart}` across the 16 catalogues. The mid-match strip keeps its `r restart (over)` row: the verb is already qualified and the post-over parity arm genuinely answers `r` — dropping the row was the removal alternative this decision rejects (finish, don't remove).
Anti-pattern: Answering a dead-key finding by deleting the teaching row (the table then hides a key that works post-over), or keeping a mode-inert key silent on the theory that the ruling covers the feedback too — the ruling covers the actuation, never the answer.
Pins: `VsGameTest::testMidMatchHelpPressAnswersOnceAndStaysInert`, `VsGameTest::testMidMatchRestartPressAnswersOnceAndStaysInert`, `VsGameTest::testDeadKeyNoticeRetiresOnTheNextPressLikeEverySlotLine`, `VsRendererTest::testDeadKeyNoticePaintsMidMatch`.
Source: candy-tetris-STEP-34 (register -038) / 2026-12-21
