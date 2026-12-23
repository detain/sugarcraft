<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\LoopNames;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Permissions\ShellAssignments;
use SugarCraft\Code\Permissions\ShellWords;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * Every construct of bash that sets a variable, run in the shell of the Bash
 * tool with a name nothing obeys and with `PATH`: a line on which bash really
 * sets a name that something obeys is never one that runs unasked.
 *
 * Only builtins run after the name is set, so what `PATH` holds starts nothing.
 */
final class ShellAssignmentsTest extends TestCase
{
    private const MARKER = 'zz_mark';
    private const STEERS = 'PATH';

    /** What bash changes on its own from one command to the next. */
    private const NOISE = '/^(?:_|BASH.*|COMP_WORDBREAKS|EPOCH.*|LINENO|PIPESTATUS|S?RANDOM|SECONDS|zz_(?:before|arr|val))$/D';

    private string $root = '';

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/shas-' . bin2hex(random_bytes(4));
        mkdir($root, 0o700, true);
        $this->root = (string) realpath($root);
        file_put_contents($this->root . '/f', "7\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/f');
        @rmdir($this->root);
    }

    /**
     * The construct with `{N}` for the name; whether a line with it and a name
     * nothing obeys runs unasked; and a grant that covers the construct, for
     * the lines that need one.
     *
     * @return iterable<string, array{0: string, 1: bool, 2?: string}>
     */
    public static function constructs(): iterable
    {
        yield 'descriptor in a name, <' => ['echo x {{N}}<f', true];
        yield 'descriptor in a name, >' => ['echo x {{N}}>/dev/null', true];
        yield 'descriptor in a name, >>' => ['echo x {{N}}>>/dev/null', true];
        yield 'descriptor in a name, >|' => ['echo x {{N}}>|/dev/null', true];
        yield 'descriptor in a name, <>' => ['echo x {{N}}<>f', false];
        yield 'descriptor in a name, >&' => ['echo x {{N}}>&1', true];
        yield 'descriptor in a name, <&' => ['echo x {{N}}<&0', true];
        yield 'descriptor in a name, <<<' => ['echo x {{N}}<<<a', true];
        yield 'descriptor in a name, <<' => ["echo x {{N}}<<X\na\nX", false];
        yield 'descriptor in a name, in front' => ['{{N}}<f echo x', true];
        yield 'descriptor in a name, over two lines' => ["echo x {\\\n{N}}<f", true];
        yield 'descriptor in a name, on a loop' => ['for zz_i in 1; do echo x; done {{N}}<f', true];
        yield 'descriptor in a name, in a loop' => ['for zz_i in 1; do echo x {{N}}<f; done', true];
        yield 'descriptor in a name, on an if' => ['if true; then echo x; fi {{N}}<f', true];
        yield 'descriptor in a name, exec' => ['exec {{N}}<f', false];
        yield 'descriptor in a name, a group' => ['{ echo x; } {{N}}<f', false];
        yield 'descriptor in an element' => ['echo x {zz_arr[{N}=1]}<f', false];
        yield 'descriptor in a quoted element' => ['echo x {zz_arr["{N}=1"]}<f', false];
        yield 'no name: closed' => ['echo x {{N}}<&-', true];
        yield 'no name: &>' => ['echo x {{N}}&>/dev/null', true];
        yield 'no name: quoted' => ['echo x "{{N}}"<f', true];
        yield 'no name: escaped' => ['echo x {\\{N}}<f', true];
        yield 'no name: a longer word' => ['echo x a{{N}}<f', true];
        yield 'no name: a space' => ['echo x {{N}} <f', true];
        yield '${name:=word}' => ['echo "${{N}:=1}"', false];
        yield '${name=word}' => ['echo "${{N}=1}"', false];
        yield '${name:=word} in <<<' => ['echo x <<<"${{N}:=1}"', false];
        yield '${name:=word} in a here-document' => ["echo x <<X\n\${{N}:=1}\nX", false];
        yield '${name[subscript]}' => ['echo "${zz_arr[{N}=1]}"', false];
        yield '${name:offset}' => ['echo "${zz_arr:{N}=0}"', false];
        yield '$((…))' => ['echo $(({N}=1))', false];
        yield '$((…)) in a target' => ['echo x <f$(({N}=1))', false];
        yield '$[…]' => ['echo $[{N}=1]', false];
        yield '((…))' => ['(({N}=1))', false];
        yield '((…++))' => ['(({N}++))', false];
        yield '((…)) that begins like a command' => ['(( ls , {N}=1 ))', false];
        yield '((…)) with spaces' => ['(( ls , {N} = 1 ))', false];
        yield '((…)) with a choice' => ['(( wc ? 2 : ({N}=1) ))', false];
        yield '((…)) over two lines' => ["(\\\n( ls , {N}=1 ))", false];
        yield '((…)) that evaluates a value' => ["zz_val='{N}=1'; ((zz_val))", false];
        yield '((…)) as a condition' => ['if (( ls , {N}=1 )); then echo x; fi', false];
        yield 'two subshells, no arithmetic' => ['((echo a); echo {N}=1)', true];
        yield 'two subshells with a space' => ['( ( echo , {N}=1 ) )', true];
        yield 'for name in' => ['for {N} in 1; do echo x; done', true];
        yield 'for name' => ['set -- 1; for {N}; do echo x; done', false];
        yield 'for ((…))' => ['for (({N}=1; {N}<2; {N}++)); do echo x; done', false];
        yield 'select' => ['select {N} in a; do break; done <<<1', false];
        // Bash unsets the name once the process has ended, so this one lives as long as the shell.
        yield 'coproc' => ['coproc {N} { cat; }', false];
        yield 'case' => ['case x in x) {N}=1;; esac', false];
        yield '[[ -v ]]' => ['[[ -v zz_arr[{N}=1] ]]', false];
        yield '[[ -eq ]]' => ['[[ {N}=1 -eq 1 ]]', false];
        yield 'a function' => ['zz_f() { {N}=1; }; zz_f', false];
        yield 'a group' => ['{ {N}=1; }', false];
        yield 'while read' => ['while read -r {N}; do echo x; done <f', true];
        yield 'while IFS= read' => ['while IFS=/ read -r {N}; do echo x; done <f', true];
        yield 'while read -a' => ['while read -r -a {N}; do echo x; done <f', false];
        yield 'name=value' => ['{N}=1', false, 'Bash({N}=*)'];
        yield 'name+=value' => ['{N}+=1', false, 'Bash({N}*)'];
        yield 'name=value in front of a builtin that sets it' => ['zz_i=1 printf -v {N} 1', false, 'Bash(zz_i=*)'];
        yield 'read' => ['read -r {N} <f', false, 'Bash(read *)'];
        yield 'read, the second name' => ['read -r -t 5 zz_i {N} <f', false, 'Bash(read *)'];
        yield 'read -a' => ['read -ra {N} <f', false, 'Bash(read *)'];
        yield 'mapfile' => ['mapfile -t {N} <f', false, 'Bash(mapfile *)'];
        yield 'readarray' => ['readarray -t -n 1 {N} <f', false, 'Bash(readarray *)'];
        yield 'getopts' => ['getopts a {N} -a', false, 'Bash(getopts *)'];
        yield 'printf -v' => ['printf -v {N} 1', false, 'Bash(printf *)'];
        yield 'printf -vname' => ['printf -v{N} 1', false, 'Bash(printf *)'];
        yield 'builtin printf -v' => ['builtin printf -v {N} 1', false, 'Bash(builtin *)'];
        yield 'printf %n' => ['printf %n {N}', true, 'Bash(printf *)'];
        yield 'printf %n after text' => ['printf "0123456789%n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n after an argument' => ['printf %s%n a {N}', true, 'Bash(printf *)'];
        yield 'printf %n on the second round' => ['printf "%n%s" zz_i a {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a size' => ['printf %ln {N}', true, 'Bash(printf *)'];
        yield 'printf %n with two sizes' => ['printf %hhn {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a width' => ['printf %5n {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a precision' => ['printf %.2n {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a flag' => ['printf %-n {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a space' => ['printf "% n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a quote' => ['printf "%\'n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n with a width from an argument' => ['printf "%*n" 5 {N}', true, 'Bash(printf *)'];
        yield 'printf %n behind %%' => ['printf "%%%n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n behind an escaped %' => ['printf "\\\\%n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n beside a date' => ['printf "%(%Y)T%n" 0 {N}', true, 'Bash(printf *)'];
        yield 'printf %n in an unfinished date' => ['printf "%(%n" {N}', true, 'Bash(printf *)'];
        yield 'printf %n in $\'…\'' => ["printf \$'\\x25n' {N}", true, 'Bash(printf *)'];
        yield 'printf -- %n' => ['printf -- %n {N}', true, 'Bash(printf *)'];
        yield 'printf %n over two lines' => ["printf %\\\nn {N}", true, 'Bash(printf *)'];
        yield 'printf %n out of a loop' => ['for zz_i in n; do printf "%$zz_i" {N}; done', true];
        yield 'printf %n, the name out of a loop' => ['for zz_i in {N}; do printf %n "$zz_i"; done', true];
        yield 'printf %n in an if' => ['if true; then printf %n {N}; fi', true];
        yield 'no name: printf %n on an element' => ['printf %n "zz_arr[{N}=1]"', false];
        yield 'no name: printf %%n' => ['printf "%%n" {N}', true];
        yield 'no name: printf %s' => ['printf "%s\n" {N}', true];
        yield 'no name: an escape after the %' => ["printf '%\\156' {N}", true];
        yield 'no name: a % made by an escape' => ["printf '\\x25n' {N}", true];
        yield 'wait -p' => ['wait -n -p {N}', false, 'Bash(wait *)'];
        yield 'let' => ['let {N}=1', false, 'Bash(let *)'];
        yield 'export' => ['export {N}=1', false, 'Bash(export *)'];
        yield 'export with a value' => ['export {N}=$HOME/x', false, 'Bash(export *)'];
        yield 'readonly' => ['readonly {N}=1', false, 'Bash(readonly *)'];
        yield 'declare' => ['declare {N}=1', false, 'Bash(declare *)'];
        yield 'typeset -x' => ['typeset -x {N}=1', false, 'Bash(typeset *)'];
        yield 'unset' => ['unset {N}', false, 'Bash(unset *)'];
        yield 'eval' => ['eval {N}=1', false];
        yield 'source' => ['source /dev/stdin <<<"{N}=1"', false];
        yield '$(…)' => ['echo $({N}=1; echo x)', false];
        yield '<(…)' => ['echo x <(echo x {{N}}<f)', false];
    }

    #[DataProvider('constructs')]
    public function testWhatBashSetsIsWhatTheCheckSees(string $construct, bool $runsUnasked, ?string $grant = null): void
    {
        foreach ([self::MARKER, self::STEERS] as $name) {
            $command = str_replace('{N}', $name, $construct);
            $set = $this->namesSetBy($command);
            if (self::setsTheName((string) $this->dataName(), $construct, $name)) {
                self::assertContains($name, $set, 'the row does what it says');
            }
            $obeyed = array_values(array_filter($set, static fn (string $n): bool => !LoopNames::isPlain($n)));
            foreach (["$command\nls", "ls\n$command", "( $command\nls )"] as $line) {
                $unasked = ReadOnlyCommands::autoAllows($line, $this->root);
                self::assertSame($unasked, ReadOnlyCommands::planAllows($line), $line);
                self::assertFalse($unasked && $obeyed !== [], 'bash sets ' . implode(', ', $obeyed) . ": $line");
                if ($name === self::MARKER && $line !== "( $command\nls )") { // a loop in a subshell asks anyway
                    self::assertSame($runsUnasked, $unasked, $line);
                }
            }
            if ($grant !== null) {
                $rules = [new PermissionRule(str_replace('{N}', $name, $grant), PermissionAction::Allow)];
                $covers = fn (string $line): bool => SessionPermissionMemo::coversBySegments($rules, new ToolCall('Bash', ['command' => $line]), $this->root, true);
                self::assertTrue($covers("ls && $command"), 'the grant itself still admits it');
                self::assertSame($name === self::MARKER, $covers("$command && ls"), "$command && ls");
                self::assertSame($name === self::MARKER, $covers("for zz_i in 1 2; do ls; $command; done"), "$command in a loop");
            }
        }
    }

    /** Does bash set $name in the shell itself? Some rows show where it does not. */
    private static function setsTheName(string $label, string $construct, string $name): bool
    {
        // In a process of its own, away, or for a job there is none of.
        if (\in_array($label, ['$(…)', '<(…)', 'unset', 'wait -p'], true) || str_starts_with($label, 'no name') || str_starts_with($label, 'two subshells')) {
            return false;
        }

        // `${PATH:=1}` finds a value there, and `PATH++` one that is no number.
        return $name === self::MARKER || (!str_contains($construct, '${{N}') && $label !== '((…++))');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function commandsUnderAGrant(): iterable
    {
        yield 'an attribute that makes values arithmetic' => ['declare -i zz=1', true];
        yield 'a name for another name' => ['declare -n zz=PATH', true];
        yield 'a value cut into more assignments' => ['export "zz"=$HOME', true];
        yield 'a value left in one piece' => ['export zz="$HOME/x"', false];
        yield 'an element' => ['printf -v "a[PATH=1]" 1', true];
        yield 'a format that can be -v' => ['printf "$HOME" 1', true];
        yield 'a variable after the format' => ['printf "%s\n" $HOME', false];
        yield 'a format with a variable' => ['printf "in $HOME\n"', true];
        yield 'a name nobody can read for %n' => ['printf %n "$HOME"', true];
        yield 'a format after -v' => ['printf -v zz %n PATH', true];
        yield 'a plain name after -v' => ['printf -vzz %n zz', false];
        yield 'a callback' => ['mapfile -C ls zz', true];
        yield 'no name for read' => ['read -r', false];
        yield 'arithmetic of what a name holds' => ['let zz+=1', true];
        yield 'test of an element' => ['test -v "a[PATH=1]"', true];
        yield 'test of a name' => ['test -v zz', false];
        yield 'test of a file' => ['[ -f "$HOME" ]', false];
        yield 'test of two unknown words' => ['test "$HOME" "$HOME"', true];
        yield 'another directory' => ['pushd src', true];
        yield 'a name for one command' => ['PATH=1 make', false];
        yield 'a program' => ['make test', false];
    }

    #[DataProvider('commandsUnderAGrant')]
    public function testWhatAGrantedCommandDoesToTheReadsAfterIt(string $command, bool $reaches): void
    {
        $parsed = ShellWords::parse($command);

        self::assertSame($reaches, ShellAssignments::reachesLaterCommands(
            $parsed->commands[0],
            $parsed->expandable[0],
            $parsed->dollars[0],
            $parsed->sources[0],
        ));
    }

    public function testAGrantOnEveryCommandStillCoversArithmeticAndOneOnLsDoesNot(): void
    {
        $line = new ToolCall('Bash', ['command' => '(( ls , zz=1 )); ls']);

        self::assertTrue((new PermissionRule('Bash(*)', PermissionAction::Allow))->matches($line));
        self::assertFalse((new PermissionRule('Bash(ls*)', PermissionAction::Allow))->matches($line));
    }

    /**
     * The variables that are not the same after $command as before it.
     *
     * @return list<string>
     */
    private function namesSetBy(string $command): array
    {
        $script = <<<SH
            exec </dev/null
            zz_arr=(1)
            zz_before=\$(declare -p)
            $command
            zz_after=\$(declare -p)
            zz_lacks() { while IFS= read -r zz_line; do [[ \$'\\n'\$2\$'\\n' == *\$'\\n'"\$zz_line"\$'\\n'* ]] || printf '@@%s\\n' "\$zz_line"; done <<<"\$1"; }
            zz_lacks "\$zz_after" "\$zz_before"
            zz_lacks "\$zz_before" "\$zz_after"
            echo @@end
            SH;
        $result = (new Bash($this->root))->execute(['command' => $script, 'timeout' => 20]);
        self::assertStringContainsString('@@end', $result->content(), $command);
        preg_match_all('/^@@declare \S+ (\w+)/m', $result->content(), $found);

        return array_values(array_filter(array_unique($found[1]), static fn (string $name): bool => preg_match(self::NOISE, $name) !== 1));
    }
}
