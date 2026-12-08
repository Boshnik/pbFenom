<?php

namespace pbFenom;

/**
 * Ordinary template values must not end the render with a PHP engine error
 * (ValueError, DivisionByZeroError, TypeError) thrown by a runtime helper.
 */
class RuntimeFatalsTest extends TestCase
{
    /* ------------------------------------------------- printing a range */

    public static function providerRangeString(): array
    {
        return [
            'ascending'                 => ['{1..5}', '[1, 2, 3, 4, 5]'],
            'one element'               => ['{3..3}', '[3]'],
            'negative step'             => ['{range(1..10, -3)}', '[10, 7, 4, 1]'],
            'negative step, exact'      => ['{range(1..3, -1)}', '[3, 2, 1]'],
            'step wider than the range' => ['{range(1..10, 100)}', '[1]'],
            'negative, wider'           => ['{range(1..10, -100)}', '[10]'],
            'zero step'                 => ['{range(1..5, 0)}', '[1, 5]'],
            'descending bounds'         => ['{5..1}', '[]'],
            'descending, negative step' => ['{range(5..1, -1)}', '[]'],
        ];
    }

    /**
     * range() used to build the string: it throws ValueError for a negative step on
     * an ascending range and for a step wider than the range, and it counted 5..1
     * downwards although iterating 5..1 yields nothing.
     *
     * @dataProvider providerRangeString
     */
    public function testRangeString(string $code, string $expected)
    {
        $this->exec($code, [], $expected);
    }

    public static function providerRanges(): array
    {
        return [
            [1, 10, 1], [1, 10, 3], [1, 10, -3], [1, 10, 100], [1, 10, -100],
            [1, 10, 0], [3, 3, 0], [3, 3, -2], [5, 1, 1], [5, 1, -1], [5, 1, 0],
            [-5, 5, 4], [-5, 5, -4],
        ];
    }

    /**
     * The string form lists exactly what a foreach over the same range yields.
     *
     * @dataProvider providerRanges
     */
    public function testRangeStringMatchesIteration(int $min, int $max, int $step)
    {
        $range = new RangeIterator($min, $max, $step);
        $this->assertSame(
            '[' . implode(', ', iterator_to_array($range, false)) . ']',
            (string)$range
        );
        $this->assertCount(count($range), iterator_to_array($range, false));
    }

    public function testRangeStringKeepsIterationState()
    {
        $range = new RangeIterator(1, 4);
        $seen = [];
        foreach ($range as $i) {
            $seen[] = $i;
            if ($i === 2) {
                $this->assertSame('[1, 2, 3, 4]', (string)$range);
            }
        }
        $this->assertSame([1, 2, 3, 4], $seen);
    }

    /**
     * Stepping past PHP_INT_MAX (or below PHP_INT_MIN) turned the int into a float,
     * and assigning it to the int-typed $current threw TypeError.
     */
    public function testRangeAtIntegerBounds()
    {
        $top = new RangeIterator(PHP_INT_MAX - 1, PHP_INT_MAX);
        $this->assertSame([PHP_INT_MAX - 1, PHP_INT_MAX], iterator_to_array($top, false));
        $this->assertSame('[' . (PHP_INT_MAX - 1) . ', ' . PHP_INT_MAX . ']', (string)$top);

        $bottom = new RangeIterator(PHP_INT_MIN, PHP_INT_MIN + 1, -1);
        $this->assertSame([PHP_INT_MIN + 1, PHP_INT_MIN], iterator_to_array($bottom, false));

        // rewinding after the overflow starts over
        $this->assertSame([PHP_INT_MAX - 1, PHP_INT_MAX], iterator_to_array($top, false));

        $this->exec(
            '{foreach $max|range:$max as $i}{$i},{/foreach}',
            ['max' => PHP_INT_MAX],
            PHP_INT_MAX . ','
        );
    }

    /* ------------------------------------------------- split */

    /**
     * explode() throws ValueError on an empty separator. Like esplit with an invalid
     * pattern, an empty delimiter has nothing to split on: the string comes back whole.
     */
    public function testSplitEmptyDelimiter()
    {
        $this->assertSame(['abc'], Modifier::split('abc', ''));
        $this->assertSame([''], Modifier::split('', ''));
        $this->exec('{$s|split:""|join:"-"}', ['s' => 'a,b'], 'a,b');
        $this->exec('{$s|split:$d|length}', ['s' => 'a,b', 'd' => ''], '1');
        // a non-empty delimiter is unchanged
        $this->exec('{$s|split|join:"-"}', ['s' => 'a,b'], 'a-b');
    }

    /* ------------------------------------------------- cycle */

    /**
     * An empty list divided the counter by zero: DivisionByZeroError.
     */
    public function testCycleOverEmptyList()
    {
        $this->assertNull(Compiler::cycle([], 0));
        $this->assertNull(Compiler::cycle([], 7));
        $this->exec('[{cycle []}]', [], '[]');
        $this->exec('{foreach 1..3 as $i}[{cycle []}]{/foreach}', [], '[][][]');
        $this->exec('{foreach 1..3 as $i}[{cycle $a index=$i}]{/foreach}', ['a' => []], '[][][]');
        $this->exec('[{cycle $a}]', ['a' => []], '[]', \pbFenom::AUTO_ESCAPE);
    }

    /**
     * A negative index gave a negative remainder: "Undefined array key -1" and empty
     * output. It now counts back from the end, continuing the cycle below zero.
     */
    public function testCycleNegativeIndex()
    {
        $vals = ['a', 'b', 'c'];
        $this->assertSame('c', Compiler::cycle($vals, -1));
        $this->assertSame('a', Compiler::cycle($vals, -3));
        $this->assertSame('b', Compiler::cycle($vals, -5));
        $this->assertSame('b', Compiler::cycle($vals, PHP_INT_MIN)); // PHP_INT_MIN % 3 === -2
        $this->assertSame('b', Compiler::cycle($vals, 4)); // non-negative unchanged

        $errors = [];
        set_error_handler(function ($errno, $message) use (&$errors) {
            $errors[] = $message;
            return true;
        });
        try {
            $this->exec(
                '{foreach -4..1 as $i}{cycle ["a", "b", "c"] index=$i}{/foreach}',
                [],
                'cabcab'
            );
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $errors);
    }
}
