<?php

declare(strict_types=1);

/**
 * ignore — tour the three doors of the engine: a ruleset, one pattern, one walk.
 *
 * Run from the lib root: php examples/ignore.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use SugarCraft\Ignore\Glob;
use SugarCraft\Ignore\IgnoreRules;
use SugarCraft\Ignore\IgnoreWalker;

$rules = IgnoreRules::fromPaths([
    '.gitignore'     => "*.log\nbuild/\n/secret.env\n!keep.log\n",
    'pkg/.gitignore' => "!debug.log\n",
]);

echo "== rules: one path, the rule that decides it\n";
foreach ([
    ['app/debug.log', false],
    ['secret.env', false],
    ['a/secret.env', false],              // anchored at the root only
    ['pkg/debug.log', false],             // deeper ignore file wins
    ['keep.log', false],                  // re-included by the later ! rule
    ['build', true],
    ['build/output/app.log', false],      // under a hidden directory: still hidden
] as [$path, $isDir]) {
    $verdict = $rules->ignores($path, $isDir);
    printf("  %-24s %s\n", $path, $verdict ?? 'visible');
}

echo "\n== glob: one pattern, one path — the question under the ruleset\n";
foreach ([
    ['*.log', 'deep/nested/app.log', false],
    ['build/', 'build', false],           // a file is not a directory
    ['build/', 'build', true],
    ['!keep.log', 'keep.log', false],     // '!' is rule polarity; the BODY accepts
    ['{a,b}', 'a', false],                // braces are literal in gitignore
] as [$pattern, $path, $isDir]) {
    $answer = Glob::matches($pattern, $path, $isDir);
    printf("  %-10s ~ %-22s %s\n", $pattern, $path, match (true) {
        $answer === true  => 'accepts',
        $answer === false => 'rejects',
        default           => 'undecidable',
    });
}

echo "\n== walker: a directory stream; hidden subtrees are never re-asked\n";
$walker = IgnoreWalker::over($rules);
$entries = [
    ['build', true],
    ['build/output', true],        // answered from the recorded lattice
    ['build/output/app.log', false],
    ['pkg', true],
    ['pkg/debug.log', false],
    ['pkg/keep.log', false],
    ['src', true],
    ['src/main.php', false],
    ['keep.log', false],
];
foreach ($walker->visible($entries) as [$path, $isDir]) {
    printf("  visible  %s%s\n", $path, $isDir ? '/' : '');
}
printf("  %d engine verdicts paid for, %d paths answered from the lattice\n",
    $walker->verdicts(), $walker->prunedHits());
