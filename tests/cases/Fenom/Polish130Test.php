<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;

/**
 * Regression tests for the final 1.3.0 audit polish:
 *  - double-quoted "$var" respects FORCE_VERIFY without an undefined-key warning
 *  - {paste} parses block names like {block} (preserving inner quotes) and checks $max_compiled_size
 *  - {cycle} accepts non-int / null index values without a TypeError or warning
 *  - leading backslash in a static modifier (`{$x|\pbFenom\Modifier::upper}`) compiles and obeys DENY_PHP_CALLS
 */
class Polish130Test extends TestCase
{
    /* ------------------------------------------- "$var" under FORCE_VERIFY */

    public function testDoubleQuotedVariableRespectsForceVerify(): void
    {
        $this->fenom->setOptions(pbFenom::FORCE_VERIFY);
        $warnings = [];
        set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
            $warnings[] = $str;
            return true;
        });
        try {
            $this->assertSame('', $this->fenom->compileCode('{"$missing"}')->fetch([]));
            $this->assertSame('hi !', $this->fenom->compileCode('{"hi $missing!"}')->fetch([]));
            $this->assertSame('hi world!', $this->fenom->compileCode('{"hi $name!"}')->fetch(['name' => 'world']));
            $this->assertSame('0', $this->fenom->compileCode('{"$z"}')->fetch(['z' => 0]));
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
    }

    /* -------------------------------------- {paste} quotes & size limit */

    public function testPasteHandlesQuotedBlockNames(): void
    {
        $this->assertSame(
            'XX',
            $this->fenom->compileCode('{block "a\'b"}X{/block}{paste "a\'b"}')->fetch([])
        );
        $this->assertSame(
            'YY',
            $this->fenom->compileCode('{block \'a"b\'}Y{/block}{paste \'a"b\'}')->fetch([])
        );
    }

    public function testPasteRejectsDynamicBlockName(): void
    {
        $this->expectException(CompileException::class);
        $this->fenom->compileCode('{paste $name}');
    }

    public function testPasteRespectsMaxCompiledSize(): void
    {
        $orig = pbFenom::$max_compiled_size;
        pbFenom::$max_compiled_size = 500;
        try {
            $this->expectException(CompileException::class);
            $this->expectExceptionMessage('maximum size');
            $this->fenom->compileCode(
                '{block "b"}' . str_repeat('X', 200) . '{/block}'
                . '{paste "b"}{paste "b"}{paste "b"}'
            );
        } finally {
            pbFenom::$max_compiled_size = $orig;
        }
    }

    /* ----------------------------------------- {cycle} non-int index values */

    public static function providerCycleNonIntIndex(): array
    {
        return [
            'null'           => [null, 'a'],
            'numeric string' => ['2', 'c'],
            'non-numeric'    => ['abc', 'a'],
            'float'          => [1.9, 'b'],
            'negative'       => [-1, 'c'],
            'array'          => [[1, 2], 'a'],
            'object'         => [new \stdClass(), 'a'],
        ];
    }

    /**
     * @dataProvider providerCycleNonIntIndex
     */
    public function testCycleAcceptsNonIntIndex(mixed $index, string $expected): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
            $warnings[] = $str;
            return true;
        });
        try {
            $result = $this->fenom->compileCode('{cycle ["a", "b", "c"] index=$i}')->fetch(['i' => $index]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame($expected, $result);
        $this->assertSame([], $warnings);
    }

    /* ---------------------------------- leading backslash in static modifier */

    public function testFullyQualifiedStaticModifierWorks(): void
    {
        $this->assertSame(
            'ABC',
            $this->fenom->compileCode('{"abc"|\pbFenom\Modifier::upper}')->fetch([])
        );
        $this->assertSame(
            'a-b',
            $this->fenom->compileCode('{"a_b"|\pbFenom\Modifier::replace:"_":"-"}')->fetch([])
        );
    }

    public function testFullyQualifiedStaticModifierRefusedUnderDenyPhpCalls(): void
    {
        $this->fenom->setOptions(pbFenom::DENY_PHP_CALLS);
        $this->expectException(SecurityException::class);
        $this->fenom->compileCode('{"abc"|\pbFenom\Modifier::upper}');
    }

    public function testFullyQualifiedStaticModifierRefusedUnderSandbox(): void
    {
        $this->fenom->setOptions(pbFenom::SANDBOX);
        $this->expectException(SecurityException::class);
        $this->fenom->compileCode('{"abc"|\pbFenom\Modifier::upper}');
    }
}
