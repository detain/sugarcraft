<?php

declare(strict_types=1);

/**
 * The decision arms of scripts/sync-sugarcraft-local.sh, as one pure predicate.
 *
 * usage: php scripts/sync-sugarcraft-decision.php <arm> [options]
 * exit:  0 verdict delivered on stdout, 1 fatal verdict (bail / refuse),
 *        2 usage error (unknown arm, missing option)
 *
 * WHY THIS FILE EXISTS (tooling-005). The sync runner's safety IS its bail
 * logic, and until now every arm of that logic lived inline in 630 lines of
 * bash where nothing could exercise it: the only witnesses were `bash -n` and
 * a roster row in ScriptsShellHygieneTest admitting "no CI gate". A bulk
 * publish to ~60 sugarcraft/* remotes must not rest on arms nobody table-
 * tests. The pattern is scripts/paratest-conservation.php in this very
 * directory: the decision is a standalone CLI whose every exit path is pinned
 * by tools/tests/SyncSugarcraftDecisionTest.php, and the bash runner asks it
 * instead of deciding.
 *
 * The three arms mirror the runner's three decision points byte-for-byte in
 * observable behaviour:
 *
 *   roster      --force-all <yes|no>   → stdout "all" | "affected", exit 0.
 *     Any other value — including the empty string — is FATAL (stderr reason,
 *     exit 1): the runner must never pick a push arm blind. The shell's own
 *     producer can only emit yes|no (the `|| echo "yes"` fallback), so the
 *     fatal arm guards the contract, not a reachable path.
 *
 *   conclusion  --value <ci-conclusion> → stdout "publish", exit 0 for exactly
 *     "success"; stdout "bail" + stderr reason, exit 1 for anything else.
 *     This is the OD-7 "publish only from a tested commit" gate
 *     (.github/workflows/sync-sugarcraft.yml); the local runner consults it
 *     only when SUGARCRAFT_CI_CONCLUSION is set — unset keeps the documented
 *     local contract that the owner publishes from a chosen commit with
 *     CI-green NOT required.
 *
 *   status      --tip <remote-tip> --sha <split-sha> → stdout one of
 *     "no-op" | "would-change" | "new-repo" | "remote-error", exit 0.
 *     The dry-run per-lib classification, precedence pinned exactly as the
 *     old inline case had it: the ERROR sentinel first, MISSING second, an
 *     exact sha match third, everything else would-change. The sentinels
 *     outrank a sha match because fetch_tip mints them for read outcomes,
 *     never for a real tip (a 40-hex tip can never collide with them).
 */

$usage = "usage: php scripts/sync-sugarcraft-decision.php <roster|conclusion|status> [options]\n";

$arm = $argv[1] ?? '';
if ($arm === '' || !\in_array($arm, ['roster', 'conclusion', 'status'], true)) {
    \fwrite(\STDERR, "sync-decision: unknown arm '" . $arm . "'\n" . $usage);
    exit(2);
}

$opts = [];
for ($i = 2; $i < $argc; $i++) {
    $arg = (string) $argv[$i];
    if (!str_starts_with($arg, '--')) {
        \fwrite(\STDERR, "sync-decision: unexpected argument '" . $arg . "'\n" . $usage);
        exit(2);
    }
    $key = substr($arg, 2);
    if (!\array_key_exists($key, $opts)) {
        $opts[$key] = null;
    }
    if ($i + 1 < $argc && !str_starts_with((string) $argv[$i + 1], '--')) {
        $opts[$key] = (string) $argv[$i + 1];
        $i++;
    } else {
        $opts[$key] = '';
    }
}

$require = static function (string $key) use ($arm, $opts, $usage): string {
    if (!\array_key_exists($key, $opts)) {
        \fwrite(\STDERR, "sync-decision: {$arm} needs --{$key}\n" . $usage);
        exit(2);
    }

    return (string) $opts[$key];
};

if ($arm === 'roster') {
    $forceAll = $require('force-all');
    if ($forceAll === 'yes') {
        echo "all\n";
        exit(0);
    }
    if ($forceAll === 'no') {
        echo "affected\n";
        exit(0);
    }
    \fwrite(\STDERR, "sync-decision: force_all is neither 'yes' nor 'no' ('{$forceAll}') — refusing to pick a push arm blind\n");
    exit(1);
}

if ($arm === 'conclusion') {
    $conclusion = $require('value');
    if ($conclusion === 'success') {
        echo "publish\n";
        exit(0);
    }
    \fwrite(\STDERR, "sync-decision: CI conclusion '{$conclusion}' is not 'success' — OD-7 fail-closed: publish only from a tested commit\n");
    echo "bail\n";
    exit(1);
}

$tip = $require('tip');
$sha = $require('sha');
if ($tip === 'ERROR') {
    echo "remote-error\n";
} elseif ($tip === 'MISSING') {
    echo "new-repo\n";
} elseif ($tip === $sha) {
    echo "no-op\n";
} else {
    echo "would-change\n";
}
exit(0);
