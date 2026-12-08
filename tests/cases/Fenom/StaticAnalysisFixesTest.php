<?php

namespace pbFenom;

/**
 * What PHPStan level 5 found in src/ (1.3.0)
 */
class StaticAnalysisFixesTest extends TestCase
{
    public static function providerRangeAfterIncrement(): array
    {
        $cases = [
            'prefix ++'         => ['{++$a..4}', ['a' => 1], '[2, 3, 4]'],
            'prefix --'         => ['{--$a..4}', ['a' => 3], '[2, 3, 4]'],
            'end is ++'         => ['{1..++$a}', ['a' => 2], '[1, 2, 3]'],
            'in foreach'        => ['{foreach ++$a..4 as $i}{$i},{/foreach}', ['a' => 1], '2,3,4,'],
            'with a modifier'   => ['{++$a..$b|min:5}', ['a' => 1, 'b' => 9], '[2, 3, 4, 5]'],
            'stepped by |range' => ['{++$a..8|range:3}', ['a' => 1], '[2, 5, 8]'],
        ];
        $data = [];
        foreach ($cases as $name => $case) {
            $data[$name] = [...$case, 0];
            $data[$name . ', FORCE_VERIFY'] = [...$case, \pbFenom::FORCE_VERIFY];
        }
        return $data;
    }

    /**
     * The range end was parsed into the by-ref $is_var slot through $var, which
     * the ++/-- branch under FORCE_VERIFY had just set to the variable's code:
     * a TypeError (string given for ?bool) came out as a CompileException.
     *
     * @dataProvider providerRangeAfterIncrement
     */
    public function testRangeAfterIncrement(string $code, array $vars, string $result, int $options)
    {
        $this->exec($code, $vars, $result, $options);
    }

    /**
     * next() checks the bounds before it adds the step instead of looking for the
     * float an overflow gives; the iteration stays the same at the integer limits
     */
    public function testRangeStepsToTheIntegerLimits()
    {
        $this->assertSame([0, PHP_INT_MAX], iterator_to_array(new RangeIterator(0, PHP_INT_MAX, PHP_INT_MAX), false));
        $this->assertSame([0, PHP_INT_MIN], iterator_to_array(new RangeIterator(PHP_INT_MIN, 0, PHP_INT_MIN), false));
        $this->assertSame([PHP_INT_MAX], iterator_to_array(new RangeIterator(PHP_INT_MAX, PHP_INT_MAX, 1), false));
        $this->assertSame([PHP_INT_MIN], iterator_to_array(new RangeIterator(PHP_INT_MIN, PHP_INT_MIN, -1), false));
        $this->assertSame(
            [PHP_INT_MIN, -1, PHP_INT_MAX - 1],
            iterator_to_array(new RangeIterator(PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MAX), false)
        );
        $range = new RangeIterator(PHP_INT_MAX - 2, PHP_INT_MAX, 2);
        $this->assertSame([PHP_INT_MAX - 2, PHP_INT_MAX], iterator_to_array($range, false));
        $this->assertSame(2, $range->key());
    }
}
