<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Pin the with*()->mutate() convention STEP-01 folded onto (40 hand-carried
 * setters retired; reviews/exec/candy-top-STEP-01-r1.md recorded "NO-GUARD
 * COVERAGE … the with*()->mutate() convention is unpinned" and named the
 * rider: extend candy-code/tests/Support/MutateDriftGuardTest.php
 * (SWEEP_ARITY = 7) to sweep candy-top/src). Funded as the clone-roster
 * micro by owner ruling 2026-12-16 item (7); landed INSIDE this lib so
 * split-repo clones never reach across packages.
 *
 * The "hand-list" risk that genre answers: every state carrier a class
 * owns must be machine-visible — a property, a constructor input, and a
 * name the mutate()/with*() body actually enumerates. Drift in any leg
 * (new field not carried; a wither re-folded back to a hand `new self(…)`
 * spread; a carrier dropped from a hand mutate() list) reddens here.
 * sugar-gallery-STEP-12-r1 framed the same law for its `__clone` hand
 * list ("a test asserting the assignment names == reflection ctor param
 * names") — candy-top has no __clone methods, so the roster arms below
 * apply that shape to its mutate() carriers. S-X06 (AGENTS.md): every
 * with*() setter returns a new instance via mutate().
 *
 * No brace walking: method bodies are sliced by reflection line spans
 * (see the candy-code guard's InterpolationOpenerTokenTest citation).
 */
final class MutateDriftGuardTest extends TestCase
{
    /**
     * A with*() that hand-carries at least this many constructor inputs
     * must ride a generic mutate() instead. Same ceiling as the candy-code
     * sibling (sugar-core Concerns\Mutable ships the spread).
     */
    private const SWEEP_ARITY = 7;

    /** Floor: the live fold swept 20 trait users + 26 hand-enumerating mutate()s. */
    private const MIN_TRAIT_USERS = 15;

    private const MIN_ROSTER_CLASSES = 15;

    /** @return array<string,string> src file path => FQCN */
    private static function classFiles(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $found = [];
        $root = dirname(__DIR__) . '/src';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $src = (string) file_get_contents($path);
            if (preg_match('/^namespace\s+([^;]+);/m', $src, $ns) === 1
                && preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $src, $cl) === 1
            ) {
                $found[$path] = $ns[1] . '\\' . $cl[1];
            }
        }
        $cache = $found;
        return $cache;
    }

    /** @return iterable<string,array{0:string,1:string,2:string}> class => [method, file, body] */
    private static function withMethods(): iterable
    {
        foreach (self::classFiles() as $file => $class) {
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getMethods() as $method) {
                if (!preg_match('/^with[A-Z]/', $method->getName()) || $method->isAbstract()) {
                    continue;
                }
                if ($method->getFileName() !== $file) {
                    continue;
                }
                yield $class => [$method->getName(), $file, self::methodBody($method)];
            }
        }
    }

    private static function methodBody(ReflectionMethod $method): string
    {
        $lines = file((string) $method->getFileName());
        return implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
    }

    /**
     * Count top-level commas in the argument text of one call, quote- and
     * depth-aware (nested calls, arrays, and arrows inside args don't count;
     * a trailing comma is not a 7th argument).
     */
    private static function topLevelArgCount(string $args): int
    {
        $depth = 0;
        $commas = 0;
        $seen = trim($args) !== '';
        $quote = null;
        $length = strlen($args);
        for ($i = 0; $i < $length; $i++) {
            $char = $args[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
                continue;
            }
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $commas++;
            }
        }
        return $seen ? $commas + 1 : 0;
    }

    public function testNoWitherHandCarriesSevenOrMoreConstructorInputs(): void
    {
        $offenders = [];
        foreach (self::withMethods() as $class => [$name, $file, $body]) {
            if (!preg_match_all('/\bnew\s+(?:self|static)\s*\(/', $body, $calls, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($calls[0] as $call) {
                $open = $call[1] + strlen($call[0]);
                $depth = 1;
                $quote = null;
                $end = $open;
                $length = strlen($body);
                while ($end < $length && $depth > 0) {
                    $char = $body[$end];
                    if ($quote !== null) {
                        if ($char === '\\') {
                            $end++;
                        } elseif ($char === $quote) {
                            $quote = null;
                        }
                    } elseif ($char === "'" || $char === '"') {
                        $quote = $char;
                    } elseif ($char === '(' || $char === '[') {
                        $depth++;
                    } elseif ($char === ')' || $char === ']') {
                        $depth--;
                    }
                    $end++;
                }
                $args = substr($body, $open, $end - $open - 1);
                if (self::topLevelArgCount($args) >= self::SWEEP_ARITY) {
                    $offenders[] = $class . '::' . $name . ' (' . basename($file) . ')';
                }
            }
        }
        $this->assertSame([], $offenders, sprintf(
            'with*() setters hand-carrying >=%d constructor inputs bypass mutate(): %s',
            self::SWEEP_ARITY,
            implode(', ', $offenders)
        ));
    }

    public function testNoWitherMutatesItsOwnObject(): void
    {
        $offenders = [];
        foreach (self::withMethods() as $class => [$name, $file, $body]) {
            if (preg_match('/\$this->\w+(?:\[[^\]]*\])?\s*(?:\?\?)?=(?!=)/', $body) === 1
                && preg_match('/\bclone\b|new\s+(?:self|static)|mutate\s*\(/', $body) !== 1
            ) {
                $offenders[] = $class . '::' . $name . ' (' . basename($file) . ')';
            }
        }
        $this->assertSame([], $offenders, sprintf(
            'with*() setters must derive a new instance (mutate()/clone/new self); these wrote $this in place: %s',
            implode(', ', $offenders)
        ));
    }

    public function testEveryGenericMutateClassHasPropertyConstructorParity(): void
    {
        $offenders = [];
        $checked = 0;
        foreach (self::classFiles() as $file => $class) {
            $src = (string) file_get_contents($file);
            if (preg_match('/^    use [^;]*\bMutable\b[^;]*;/m', $src) !== 1 || !class_exists($class)) {
                continue;
            }
            $checked++;
            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            $params = $constructor === null
                ? []
                : array_map(static fn ($p): string => $p->getName(), $constructor->getParameters());
            $properties = [];
            foreach ($reflection->getProperties() as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $class) {
                    $properties[] = $property->getName();
                }
            }
            sort($params);
            sort($properties);
            if ($params !== $properties) {
                $offenders[] = sprintf(
                    '%s: ctor inputs [%s] vs declared properties [%s]',
                    $class,
                    implode(', ', $params),
                    implode(', ', $properties)
                );
            }
        }
        $this->assertGreaterThan(
            self::MIN_TRAIT_USERS,
            $checked,
            'the trait sweep found too few classes — the use-line detector broke'
        );
        $this->assertSame([], $offenders, sprintf(
            "classes riding sugar-core's generic Mutable trait must keep their property list identical to their constructor's; mutate() spreads object properties, so a field that is only a parameter is silently dropped and a property that is not a parameter has no carrier (the hand-list drift the candy-code sibling guard names). %s",
            implode('; ', $offenders)
        ));
    }

    /**
     * The hand-list leg: every class that DEFINES a mutate() spreading
     * `new self(…)` must name every constructor input in that body — the
     * roster a future field must join, or the setter silently stops
     * carrying it. (ProcPanel's mutate() is an array applier over
     * `clone $this` — no enumeration to drift, so the new-self predicate
     * skips it by construction.)
     */
    public function testEveryHandCarriedMutateNamesEveryConstructorInput(): void
    {
        $offenders = [];
        $checked = 0;
        foreach (self::classFiles() as $file => $class) {
            $src = (string) file_get_contents($file);
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if (!$reflection->hasMethod('mutate')) {
                continue;
            }
            $mutate = $reflection->getMethod('mutate');
            if ($mutate->getDeclaringClass()->getName() !== $class
                || $mutate->getFileName() !== $file
            ) {
                // trait-composed or inherited — the parity arm covers trait users
                continue;
            }
            $body = self::methodBody($mutate);
            if (preg_match('/\bnew\s+(?:self|static)\s*\(/', $body) !== 1) {
                continue;
            }
            $checked++;
            $constructor = $reflection->getConstructor();
            if ($constructor === null) {
                $offenders[] = $class . '::mutate() constructs self but the class takes no constructor';
                continue;
            }
            foreach ($constructor->getParameters() as $param) {
                if (preg_match('/\b' . preg_quote($param->getName(), '/') . '\b/', $body) !== 1) {
                    $offenders[] = $class . '::mutate() never names $' . $param->getName();
                }
            }
        }
        $this->assertGreaterThan(
            self::MIN_ROSTER_CLASSES,
            $checked,
            'the hand-mutate sweep found too few classes — the mutate() detector broke'
        );
        $this->assertSame([], $offenders, sprintf(
            'a hand-carried mutate() must enumerate every constructor input (%d classes swept); a dropped name stops carrying that field the moment a with*() sets anything else: %s',
            $checked,
            implode(', ', $offenders)
        ));
    }

    public function testEveryClassThatCallsMutateDefinesOrUsesIt(): void
    {
        $offenders = [];
        foreach (self::classFiles() as $file => $class) {
            $src = (string) file_get_contents($file);
            if (str_contains($src, '$this->mutate(')
                && preg_match('/^    use [^;]*\bMutable\b[^;]*;/m', $src) !== 1
                && preg_match('/function mutate\(/', $src) !== 1
            ) {
                $offenders[] = $class . ' (' . basename($file) . ')';
            }
        }
        $this->assertSame([], $offenders, sprintf(
            '$this->mutate() call sites must reach a mutate() — via sugar-core\Concerns\Mutable or a local definition; these reach neither: %s',
            implode(', ', $offenders)
        ));
    }
}
