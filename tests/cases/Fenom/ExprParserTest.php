<?php

namespace pbFenom;

use pbFenom\Error\CompileException;

/**
 * Expression parser: what may follow a concatenation, a test or a containment
 * operator, the precedence of ~, modifiers after a range and the binary |.
 */
class ExprParserTest extends TestCase
{
    private const VARS = ['a' => 1, 'b' => 2, 's' => '2', 'x' => 'A', 'y' => 'B', 'f' => 1, 'list' => [1, 2]];

    public static function providerAfterConcat(): array
    {
        return [
            'arithmetic'             => ['{$s ~ $s * 2}', '44'],
            'comparison'             => ['{$x ~ "x" == "Ax" ? "y" : "n"}', 'y'],
            'comparison, false'      => ['{$x ~ "x" == "x" ? "y" : "n"}', 'n'],
            'boolean'                => ['{if $x ~ $y && $a}ok{/if}', 'ok'],
            'null coalescing'        => ['{$x ~ $y ?? "z"}', 'AB'],
            'ternary'                => ['{$x ~ $y ? "t" : "f"}', 't'],
            'short ternary'          => ['{$x ~ $y ?: "f"}', 'AB'],
            'space concatenation'    => ['{$x ~~ $y == "A B" ? "y" : "n"}', 'y'],
            'containment'            => ['{$x ~ $y in ["AB"] ? "y" : "n"}', 'y'],
            'modifier on an operand' => ['{$x ~ $y|lower ~ "c"}', 'Abc'],
            'concat after ??'        => ['{$none ?? "x" ~ "y"}', 'xy'],
            'assignment'             => ['{set $r = $x ~ $y ~ 1}{$r}', 'AB1'],
            '~= with a concat'       => ['{$x ~= "z" ~ "w"}{$x}', 'AzwAzw'],
        ];
    }

    /**
     * @dataProvider providerAfterConcat
     */
    public function testOperatorAfterConcat(string $code, string $result)
    {
        $this->exec($code, self::VARS, $result);
    }

    public static function providerAfterTest(): array
    {
        return [
            'is, &&'      => ['{if $a is set && $b}ok{/if}', 'ok'],
            'is, ||'      => ['{if $none is set || $b}ok{/if}', 'ok'],
            'in, &&'      => ['{if 1 in $list && $a}ok{/if}', 'ok'],
            'not in, &&'  => ['{if 3 not in $list && $a}ok{/if}', 'ok'],
            'is, ternary' => ['{$a is set ? "y" : "n"}', 'y'],
            'is, then is' => ['{if $a is set && $b is set}ok{/if}', 'ok'],
        ];
    }

    /**
     * @dataProvider providerAfterTest
     */
    public function testOperatorAfterTest(string $code, string $result)
    {
        $this->exec($code, self::VARS, $result);
    }

    /**
     * ~ binds tighter than every binary operator on both sides; unlike . in PHP 8 it
     * also binds tighter than + - * / %. Kept for the left side as it was, so existing
     * templates render as before (docs/en/operators.md).
     */
    public function testConcatPrecedence()
    {
        $this->exec('{$a + $b ~ "0"}', self::VARS, '21');   // $a + ($b ~ "0"), PHP would give "30"
        $this->exec('{$a ~ $b * 2}', self::VARS, '24');     // ($a ~ $b) * 2, PHP would give "14"
        $this->exec('{($a + $b) ~ "0"}', self::VARS, '30');
        $this->exec('{$a ~ ($b * 2)}', self::VARS, '14');
    }

    public function testTrailingConcatIsCompileError()
    {
        $this->execError('{$x ~}', 'pbFenom\Error\CompileException', 'Unexpected end of expression');
        $this->execError('{$x ~=}', 'pbFenom\Error\CompileException', 'Unexpected end of expression');
    }

    public static function providerRangeModifier(): array
    {
        return [
            'step'                      => ['{foreach 1..10|range:3 as $i}{$i},{/foreach}', '1,4,7,10,'],
            'negative step'             => ['{foreach 1..10|range:-3 as $i}{$i},{/foreach}', '10,7,4,1,'],
            'last flag'                 => ['{foreach 1..10|range:3 as $i last=$l}{$i}{if $l}L{/if},{/foreach}', '1,4,7,10L,'],
            'assigned'                  => ['{set $r = 1..5|range:2}{foreach $r as $i}{$i},{/foreach}', '1,3,5,'],
            'end modifier, then |range' => ['{foreach 1..$b|max:5|range:2 as $i}{$i},{/foreach}', '1,3,5,'],
            'modifier after |range'     => ['{1..10|range:3|length}', '4'],
            'end modifier only'         => ['{foreach 0..$b|max:4 as $i}{$i},{/foreach}', '0,1,2,3,4,'],
            'parenthesised range'       => ['{foreach (1..10)|range:3 as $i}{$i},{/foreach}', '1,4,7,10,'],
            'range() function'          => ['{foreach range(1..10, 3) as $i}{$i},{/foreach}', '1,4,7,10,'],
        ];
    }

    /**
     * |range after a range steps the whole range; other modifiers stay on its end.
     *
     * @dataProvider providerRangeModifier
     */
    public function testRangeModifier(string $code, string $result)
    {
        $this->exec($code, self::VARS, $result);
    }

    public static function providerBitwiseOr(): array
    {
        return [
            'assignment'               => ['{set $c = 4 | $f}{$c}', '5'],
            'parentheses'              => ['{($a | $b)}', '3'],
            'without spaces'           => ['{$a|$b}', '3'],
            'numbers'                  => ['{1 | 2 | 4}', '7'],
            'php precedence'           => ['{1 | 2 + 4}', '7'],
            'negative operand'         => ['{$a | -2}', '-1'],
            'parenthesised operand'    => ['{$a | (true)}', '1'],
            'after a modifier'         => ['{"ab"|length | 4}', '6'],
            'modifier on the operand'  => ['{4 | "abc"|length}', '7'],
            'in a condition'           => ['{if $a | $b == 3}ok{/if}', 'ok'],
            'modifier with spaces'     => ['{$x | lower}', 'a'],
            'modifier argument'        => ['{$x|truncate:$a:"" | lower}', 'a'],
        ];
    }

    /**
     * A | followed by a name starts a modifier, any other | is the bitwise or.
     *
     * @dataProvider providerBitwiseOr
     */
    public function testBitwiseOr(string $code, string $result)
    {
        $this->exec($code, self::VARS, $result);
    }

    public static function providerBitwiseOrInvalid(): array
    {
        return [
            'name operand is a modifier' => ['{$a | true}', 'Modifier true not found'],
            'trailing |'                 => ['{$a|}', 'Unexpected end of expression'],
            '| in {set} block'           => ['{set $q | 4}x{/set}', "Unexpected token '|'"],
        ];
    }

    /**
     * @dataProvider providerBitwiseOrInvalid
     */
    public function testBitwiseOrInvalid(string $code, string $message)
    {
        $this->execError($code, CompileException::class, $message);
    }
}
