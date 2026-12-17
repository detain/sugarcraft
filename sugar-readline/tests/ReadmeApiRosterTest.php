<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * S-27 (finding 029): the README API reference must cover every public
 * symbol in src/ (roster diff = 0). The scan mirrors the real surface via
 * reflection; a new public method, constant, enum case, or property without
 * a row in the `## API reference` block goes red here. Examples may only
 * use knobs that the README names.
 */
final class ReadmeApiRosterTest extends TestCase
{
    private const BLOCK_START = '<!-- api:begin -->';
    private const BLOCK_END = '<!-- api:end -->';

    /** @return list<string> public symbol names of the lib, deduped */
    private function publicSymbols(): array
    {
        $bs = chr(92);
        $root = \dirname(__DIR__);
        $files = array_merge(\glob($root . '/src/*.php') ?: [], \glob($root . '/src/*/*.php') ?: []);
        $names = [];
        foreach ($files as $f) {
            $code = (string) \file_get_contents($f);
            \preg_match('/^namespace ([^;]+);/m', $code, $m);
            $ns = $m[1] ?? '';
            \preg_match_all('/(?:class|interface|trait|enum)\s+([A-Za-z0-9_]+)/', $code, $cm, PREG_SET_ORDER);
            foreach ($cm as $c) {
                $fq = $ns . $bs . $c[1];
                if (!class_exists($fq) && !interface_exists($fq) && !trait_exists($fq) && !enum_exists($fq)) {
                    continue; // docblock false positive
                }
                $r = new ReflectionClass($fq);
                if ($r->getFileName() !== realpath($f)) {
                    continue; // alias or secondary mention
                }
                foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $mm) {
                    if ($mm->getDeclaringClass()->getName() !== $fq) {
                        continue;
                    }
                    $names[] = $mm->getName();
                }
                foreach ($r->getConstants() as $k => $v) {
                    $names[] = (string) $k;
                }
                foreach ($r->getProperties(ReflectionProperty::IS_PUBLIC) as $pp) {
                    if ($pp->getDeclaringClass()->getName() !== $fq || $pp->isStatic()) {
                        continue;
                    }
                    $names[] = $pp->getName();
                }
            }
        }
        return array_values(array_unique($names));
    }

    private function apiBlock(): string
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__) . '/README.md');
        $start = \strpos($readme, self::BLOCK_START);
        $end = \strpos($readme, self::BLOCK_END);
        self::assertIsInt($start, 'README lost its api:begin marker');
        self::assertIsInt($end, 'README lost its api:end marker');
        self::assertGreaterThan($start, $end);
        return \substr($readme, $start, $end - $start);
    }

    /** @return array<string,true> identifiers named in backticks inside a block */
    private function backtickTokens(string $block): array
    {
        \preg_match_all('/`([^`]+)`/', $block, $m);
        $set = [];
        foreach ($m[1] as $token) {
            foreach (\preg_split('/[\s,\/]+/', $token) ?: [] as $word) {
                $pos = \strrpos($word, ':');
                if ($pos !== false) {
                    $word = \substr($word, $pos + 1); // `Foo::bar()` names symbol `bar`
                }
                $word = \str_replace('()', '', $word);
                if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $word)) {
                    $set[$word] = true;
                }
            }
        }
        return $set;
    }

    public function testEveryPublicSymbolIsNamedInTheApiBlock(): void
    {
        $named = $this->backtickTokens($this->apiBlock());
        $missing = [];
        foreach ($this->publicSymbols() as $name) {
            if (!isset($named[$name])) {
                $missing[] = $name;
            }
        }
        self::assertSame([], $missing, 'README API reference lost its roster-diff-0 property');
    }

    /**
     * STEP-30 (findings sugar-readline-003/-006/-007): the roster arm above
     * pins that symbols are NAMED; this pins that the printed parameter
     * lists are not fabricated. Every API-reference row whose description
     * opens with a backticked `(…)` signature must agree with
     * ReflectionMethod truth: parameter names, required/optional status,
     * declared types, and rendered defaults. A default the code does not
     * carry (the TextPrompt `'> '` claim) or a parameter the code does not
     * have (UndoManager's phantom `cap`) goes red here.
     */
    public function testEveryApiSignatureCellMatchesReflection(): void
    {
        $classes = $this->classIndex();
        $mismatches = [];
        foreach ($this->signatureRows($classes, $mismatches) as [$fq, $method, $sig, $where]) {
            $reflector = new \ReflectionMethod($fq, $method);
            $actual = $this->reflectionParams($reflector);
            $claimed = $this->parseParams($sig);
            $label = $where . ' `' . $method . '()`';
            if (\count($claimed) !== \count($actual)) {
                $mismatches[] = $label . ': README lists ' . \count($claimed)
                    . ' parameter(s) (' . $this->renderParams($claimed) . '), reflection has '
                    . \count($actual) . ' (' . $this->renderParams($actual) . ')';
                continue;
            }
            foreach ($claimed as $i => $param) {
                $truth = $actual[$i];
                $at = $label . ' $' . $truth['name'];
                if ($param['name'] !== $truth['name']) {
                    $mismatches[] = $at . ': README names it $' . $param['name'];
                    continue;
                }
                if ($param['type'] === null || $truth['type'] === null) {
                    if ($param['type'] !== $truth['type']) {
                        $mismatches[] = $at . ': README type ' . ($param['type'] ?? '<none>')
                            . ' vs reflection ' . ($truth['type'] ?? '<none>');
                    }
                } else {
                    if ($this->normalizeType($param['type']) !== $this->normalizeType($truth['type'])) {
                        $mismatches[] = $at . ': README type `' . $param['type']
                            . '` vs reflection `' . $truth['type'] . '`';
                    }
                    if (($this->isNullable($param['type']) !== $truth['nullable'])) {
                        $mismatches[] = $at . ': README nullability `' . $param['type']
                            . '` vs reflection `' . $truth['type'] . '`';
                    }
                }
                if ($param['default'] !== null || $truth['default'] !== null) {
                    if ($param['default'] === null) {
                        $mismatches[] = $at . ': README shows a required parameter, reflection defaults it to '
                            . $truth['default'];
                    } elseif ($truth['default'] === null) {
                        $mismatches[] = $at . ': README fabricates a default `' . $param['default']
                            . '` for a required parameter';
                    } elseif (!$this->defaultsAgree($param['default'], $truth['default'], $truth['constant'])) {
                        $mismatches[] = $at . ': README default `' . $param['default']
                            . '` vs reflection ' . $truth['default'];
                    }
                }
            }
        }
        self::assertSame(
            [],
            $mismatches,
            "README API reference signature cells drifted from reflection:\n  - "
                . \implode("\n  - ", $mismatches)
        );
    }

    /** @return array<string,string> short class name => FQN for every src/ class */
    private function classIndex(): array
    {
        $bs = chr(92);
        $root = \dirname(__DIR__);
        $files = array_merge(\glob($root . '/src/*.php') ?: [], \glob($root . '/src/*/*.php') ?: []);
        $index = [];
        foreach ($files as $f) {
            $code = (string) \file_get_contents($f);
            \preg_match('/^namespace ([^;]+);/m', $code, $m);
            $ns = $m[1] ?? '';
            \preg_match_all('/(?:class|interface|trait|enum)\s+([A-Za-z0-9_]+)/', $code, $cm, PREG_SET_ORDER);
            foreach ($cm as $c) {
                $fq = $ns . $bs . $c[1];
                if (!class_exists($fq) && !interface_exists($fq) && !trait_exists($fq) && !enum_exists($fq)) {
                    continue; // docblock false positive
                }
                if ((new \ReflectionClass($fq))->getFileName() !== realpath($f)) {
                    continue; // alias or secondary mention
                }
                $index[$c[1]] = $fq;
            }
        }
        return $index;
    }

    /**
     * Rows of the API block whose description opens with a backticked
     * signature. Returns `[FQN, method, signatureBody, rowLabel]` triples;
     * unresolvable class names are appended to `$mismatches` (fail loud —
     * a signature row whose owner cannot be found is itself drift).
     *
     * @param array<string,true> $classes
     * @param list<string>       $mismatches collected by reference
     * @return list<array{string,string,string,string}>
     */
    private function signatureRows(array $classes, array &$mismatches): array
    {
        $rows = [];
        $section = null;
        foreach (\explode("\n", $this->apiBlock()) as $n => $line) {
            if (\preg_match('/^### (.*)$/', $line, $m)) {
                // Class sections are `### `Name` — prose`; plain sections
                // ("Support classes") still set the fallback owner.
                if (\preg_match('/^`([^`]+)`/', $m[1], $hm)) {
                    $section = $hm[1];
                } else {
                    $section = \trim(\explode('—', $m[1])[0]);
                }
                continue;
            }
            if (!\preg_match('/^\|(.+)\|\s*$/', $line, $m)) {
                continue;
            }
            $cells = \array_map('trim', \explode('|', $m[1]));
            if (\count($cells) < 2 || !\preg_match('/^`([^`]*)`/', $cells[1], $span)) {
                continue;
            }
            if (!\str_starts_with($span[1], '(') || !\str_ends_with($span[1], ')')) {
                continue;
            }
            $sig = [1 => \substr($span[1], 1, -1)];
            $where = 'line ' . ($n + 1) . ' [' . ($section ?? '?') . '] `' . $cells[0] . '`';
            \preg_match_all('/`([^`]+)`/', $cells[0], $tokens);
            foreach ($tokens[1] as $token) {
                $token = \str_replace('()', '', $token);
                if (\str_contains($token, '::')) {
                    [$cls, $method] = \explode('::', $token, 2);
                } else {
                    $cls = $section ?? '';
                    $method = $token;
                }
                if (!isset($classes[$cls])) {
                    $mismatches[] = $where . ': no src/ class `' . $cls . '` owns this signature row';
                    continue;
                }
                $fq = $classes[$cls];
                if (!\method_exists($fq, $method)) {
                    $mismatches[] = $where . ': ' . $fq . ' has no method `' . $method . '()`';
                    continue;
                }
                $rows[] = [$fq, $method, $sig[1], $where];
            }
        }
        return $rows;
    }

    /**
     * Split a signature body into parameters, respecting nesting inside
     * quotes, brackets and angle brackets.
     *
     * @return list<array{type:?string,name:string,default:?string}>
     */
    private function parseParams(string $body): array
    {
        $pieces = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $len = \strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\') {
                    $current .= $body[++$i] ?? '';
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $current .= $ch;
                continue;
            }
            if (\str_contains('([{<', $ch)) {
                $depth++;
            } elseif (\str_contains(')]}>', $ch)) {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $pieces[] = \trim($current);
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if (\trim($current) !== '') {
            $pieces[] = \trim($current);
        }
        $params = [];
        foreach ($pieces as $piece) {
            if (!\preg_match('/^(?:(\??[A-Za-z_][A-Za-z0-9_\\\\]*(?:<[^>]*>)?)\s+)?\$([A-Za-z_][A-Za-z0-9_]*)(?:\s*=\s*(.+))?$/', $piece, $m)) {
                self::fail('unparseable parameter cell `' . $piece . '`');
            }
            $params[] = [
                // PCRE leaves a non-participating middle group as '' rather
                // than omitting it: an untyped `$param = default` cell must
                // read as type null, not type ''.
                'type' => ($m[1] ?? '') !== '' ? $m[1] : null,
                'name' => $m[2],
                'default' => isset($m[3]) ? \trim($m[3]) : null,
            ];
        }
        return $params;
    }

    /**
     * @return list<array{type:?string,nullable:bool,name:string,default:?string,constant:bool}>
     */
    private function reflectionParams(\ReflectionMethod $method): array
    {
        $params = [];
        foreach ($method->getParameters() as $p) {
            $type = $p->getType();
            $default = null;
            $constant = false;
            if ($p->isDefaultValueAvailable()) {
                if ($p->isDefaultValueConstant()) {
                    $default = (string) $p->getDefaultValueConstantName();
                    $constant = true;
                } else {
                    $default = $this->renderLiteral($p->getDefaultValue());
                }
            }
            $params[] = [
                'type' => $type === null ? null : ((string) $type),
                'nullable' => $type !== null && $type->allowsNull(),
                'name' => $p->getName(),
                'default' => $default,
                'constant' => $constant,
            ];
        }
        return $params;
    }

    /** Render a PHP default the way the README spells defaults. @throws \RuntimeException on unsupported shapes */
    private function renderLiteral(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            $v === true => 'true',
            $v === false => 'false',
            \is_int($v) => (string) $v,
            \is_float($v) => \var_export($v, true),
            \is_string($v) => "'" . \addcslashes($v, "'\\") . "'",
            \is_array($v) => $v === [] ? '[]' : throw new \RuntimeException(
                'README signature arm cannot render a non-empty array default'
            ),
            default => throw new \RuntimeException(
                'README signature arm cannot render default of type ' . \get_debug_type($v)
            ),
        };
    }

    /** A README default agrees when it matches the literal, or the constant name whose value it is. */
    private function defaultsAgree(string $claimed, string $truth, bool $isConstant): bool
    {
        if ($claimed === $truth) {
            return true;
        }
        if (!$isConstant) {
            return false;
        }
        $parts = \explode('::', $claimed);
        $member = \end($parts);
        $resolved = \constant($truth);
        return $claimed === $member || $this->renderLiteral($resolved) === $claimed;
    }

    private function normalizeType(string $type): string
    {
        $type = \preg_replace('/<[^>]*>/', '', $type) ?? $type;
        return \strtolower(\ltrim($type, '?'));
    }

    private function isNullable(string $type): bool
    {
        return \str_starts_with($type, '?');
    }

    /** @param list<array{type:?string,name:string,default:?string}> $params */
    private function renderParams(array $params): string
    {
        return \implode(', ', \array_map(
            static fn (array $p): string => ($p['type'] ?? '<untyped>') . ' $' . $p['name']
                . ($p['default'] !== null ? ' = ' . $p['default'] : ''),
            $params
        ));
    }

    public function testExamplesOnlyUseNamedKnobs(): void
    {
        $named = $this->backtickTokens($this->apiBlock());
        $symbols = \array_flip($this->publicSymbols());
        $root = \dirname(__DIR__);
        $unlabelled = [];
        foreach (\glob($root . '/examples/*.php') ?: [] as $f) {
            $code = (string) \file_get_contents($f);
            \preg_match_all('/->([a-zA-Z_][A-Za-z0-9_]*)\s*\(/', $code, $m);
            foreach ($m[1] as $call) {
                if (isset($symbols[$call]) && !isset($named[$call])) {
                    $unlabelled[] = \basename($f) . ':' . $call;
                }
            }
        }
        self::assertSame([], $unlabelled, 'examples drive knobs the README never names');
    }
}
