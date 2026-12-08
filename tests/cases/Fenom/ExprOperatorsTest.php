<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * Expression parser regressions fixed in 1.3.0.
 *
 * - `>=` was not a comparison operator for the ternary (and `<<`/`>>` were), so
 *   `{$a >= 5 ? "yes" : "no"}` compiled to `$a >= (5 ? "yes" : "no")`.
 * - A ternary took only the last comparison operand with it: `{$a + 1 == 2 ? … }` compiled
 *   to `$a + (1 == 2 ? … )` and failed with "Unsupported operand types: int + string".
 *   The ternary now tests everything since the last `and`, `or`, `xor` or assignment, or
 *   the whole `??` group: arithmetic, comparison, bitwise operators, `&&` and `||` rank
 *   above it, as in PHP. A check operator without branches (`$b?`, `$b!`) still tests the
 *   operand after the last `&&` or `||`: `{if $a && $b!}` is `$a && isset($b)`.
 * - `{"a" ~= "b"}` compiled to `'a' .= 'b'`, a PHP ParseError written to the cache.
 * - `{++$a}` / `{--$a}` under FORCE_VERIFY parsed the variable before the operator and
 *   always failed with "Unexpected token '++'".
 * - `{$a 1e5}` compiled to `$a[e5]` (an undefined constant).
 *
 * Every rendering case also asserts that no PHP error was raised.
 */
class ExprOperatorsTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_expr_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function render(string $code, array $vars, int $options = 0): array
    {
        $this->fenom->setOptions($options);
        $tpl = $this->fenom->compileCode($code, "expr.tpl");
        $errors = [];
        set_error_handler(function ($errno, $message) use (&$errors) {
            $errors[] = $message;
            return true;
        });
        try {
            $out = $tpl->fetch($vars);
        } finally {
            restore_error_handler();
        }
        return [$out, $errors];
    }

    private function assertClean(string $code, array $vars, string $expected, int $options = 0): void
    {
        [$out, $errors] = $this->render($code, $vars, $options);
        $this->assertSame([], $errors, "PHP errors in $code");
        $this->assertSame($expected, $out, "Output of $code");
    }

    private function assertCompileError(string $code, int $options = 0): void
    {
        $this->fenom->setOptions($options);
        try {
            $this->fenom->compileCode($code, "expr.tpl");
        } catch (CompileException $e) {
            $this->assertStringStartsWith('Unexpected token', $e->getMessage(), $code);
            return;
        }
        $this->fail("$code must be a CompileException");
    }

    // --- >= is a comparison operator, << and >> are not ---

    public static function providerGreaterOrEqual(): array
    {
        return [
            'a=10'          => ['{$a >= 5 ? "yes" : "no"}', ['a' => 10], 'yes'],
            'a=5'           => ['{$a >= 5 ? "yes" : "no"}', ['a' => 5], 'yes'],
            'a=3'           => ['{$a >= 5 ? "yes" : "no"}', ['a' => 3], 'no'],
            'in if'         => ['{if $a >= 5}big{else}small{/if}', ['a' => 7], 'big'],
            'left shift'    => ['{$a << 2}', ['a' => 1], '4'],
            'right shift'   => ['{$a >> 1}', ['a' => 8], '4'],
            'shift in cond' => ['{$a << 1 == 2 ? "y" : "n"}', ['a' => 1], 'y'],
            'shift cond n'  => ['{$a << 1 == 2 ? "y" : "n"}', ['a' => 2], 'n'],
            'shift ternary' => ['{$a >> 1 ? "y" : "n"}', ['a' => 1], 'n'],
        ];
    }

    /**
     * @dataProvider providerGreaterOrEqual
     */
    public function testGreaterOrEqual(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
    }

    public static function providerDoubleComparison(): array
    {
        return [
            '>= then <='   => ['{$a >= 5 <= 10}'],
            '>= then =='   => ['{$a >= 5 == true}'],
            '< then >='    => ['{$a < 5 >= 1}'],
            '>= ternary'   => ['{$a >= 5 <= 10 ? 1 : 2}'],
        ];
    }

    /**
     * Two comparisons in a row are non-associative in PHP: a CompileException, not a
     * ParseError in the compiled template.
     *
     * @dataProvider providerDoubleComparison
     */
    public function testDoubleComparisonIsCompileError(string $code)
    {
        $this->assertCompileError($code);
    }

    // --- what a ternary tests ---

    public static function providerTernaryCondition(): array
    {
        return [
            // acceptance
            'arith == true'        => ['{$a + 1 == 2 ? "yes" : "no"}', ['a' => 1], 'yes'],
            'arith == false'       => ['{$a + 1 == 2 ? "yes" : "no"}', ['a' => 5], 'no'],
            'arith >= arith'       => ['{$a + 1 >= $b * 2 ? "yes" : "no"}', ['a' => 5, 'b' => 3], 'yes'],
            'arith >= arith no'    => ['{$a + 1 >= $b * 2 ? "yes" : "no"}', ['a' => 4, 'b' => 3], 'no'],
            'arith both sides'     => ['{$a * 2 - 1 > $b + 1 ? "yes" : "no"}', ['a' => 3, 'b' => 3], 'yes'],
            // arithmetic and bitwise operators without a comparison rank above a ternary too
            'arith only'           => ['{$a + 1 ? "y" : "n"}', ['a' => -1], 'n'],
            'arith only truthy'    => ['{$a - 1 ? "y" : "n"}', ['a' => 3], 'y'],
            'bitwise or'           => ['{$a | 2 ? "y" : "n"}', ['a' => 0], 'y'],
            'bitwise and'          => ['{$a & 2 ? "y" : "n"}', ['a' => 1], 'n'],
            'modulo'               => ['{$a % 2 == 0 ? "even" : "odd"}', ['a' => 4], 'even'],
            // branches keep their own operators
            'arith in branches'    => ['{$a + 1 == 2 ? $b + 1 : $b - 1}', ['a' => 1, 'b' => 3], '4'],
            'arith in else'        => ['{$a + 1 == 2 ? $b + 1 : $b - 1}', ['a' => 2, 'b' => 3], '2'],
            // a single operand keeps the empty()/isset() test
            'plain var'            => ['{$a ? "y" : "n"}', [], 'n'],
            'plain var set'        => ['{$a ! "y" : "n"}', ['a' => 0], 'y'],
            'plain comparison'     => ['{$a == 1 ? "y" : "n"}', ['a' => 1], 'y'],
            // ?: and !: take the whole operand too
            'elvis arith'          => ['{$a - 1 ?: "z"}', ['a' => 1], 'z'],
            'elvis arith value'    => ['{$a - 1 ?: "z"}', ['a' => 5], '4'],
            'isset-elvis arith'    => ['{$a - 1 !: "z"}', ['a' => 1], '0'],
            'test postfix arith'   => ['{if $a - 1?}set{else}empty{/if}', ['a' => 1], 'empty'],
            // && and || rank above a ternary too, as in PHP
            'and then cond'        => ['{$a && $b == 1 ? "y" : "n"}', ['a' => 1, 'b' => 1], 'y'],
            'and then cond, a=0'   => ['{$a && $b == 1 ? "y" : "n"}', ['a' => 0, 'b' => 1], 'n'],
            'and then cond, b=2'   => ['{$a && $b == 1 ? "y" : "n"}', ['a' => 1, 'b' => 2], 'n'],
            'and of variables'     => ['{$a && $b ? "y" : "n"}', ['a' => 1, 'b' => 0], 'n'],
            'and of variables, y'  => ['{$a && $b ? "y" : "n"}', ['a' => 1, 'b' => 2], 'y'],
            'cond then and'        => ['{$a == 1 && $b ? "y" : "n"}', ['a' => 1, 'b' => 0], 'n'],
            'cond or var'          => ['{$a > 1 || $b ? "y" : "n"}', ['a' => 0, 'b' => 1], 'y'],
            'cond or var, n'       => ['{$a > 1 || $b ? "y" : "n"}', ['a' => 0, 'b' => 0], 'n'],
            'or then arith cond'   => ['{$x || $a + 1 == 2 ? "y" : "n"}', ['x' => 0, 'a' => 1], 'y'],
            'or then arith, x=1'   => ['{$x || $a + 1 == 2 ? "y" : "n"}', ['x' => 1, 'a' => 5], 'y'],
            'or and'               => ['{$a || $b && $c ? "y" : "n"}', ['a' => 1, 'b' => 0, 'c' => 0], 'y'],
            'not then cond'        => ['{!$x && $b + 1 == 4 ? "y" : "n"}', ['x' => 0, 'b' => 3], 'y'],
            'not then cond, x=1'   => ['{!$x && $b + 1 == 4 ? "y" : "n"}', ['x' => 1, 'b' => 3], 'n'],
            'cond before and'      => ['{$a + 1 == 2 && $b ? "y" : "n"}', ['a' => 1, 'b' => 1], 'y'],
            'elvis and'            => ['{$a && $b ?: "z"}', ['a' => 1, 'b' => 0], 'z'],
            'elvis and, true'      => ['{$a && $b ?: "z"}', ['a' => 1, 'b' => 1], '1'],
            'isset-elvis or'       => ['{$a || $b !: "z"}', ['a' => 0, 'b' => 0], ''],
            'isset-ternary and'    => ['{$a && $b ! "y" : "n"}', ['a' => 0, 'b' => 0], 'y'],
            // and, or, xor rank below a ternary and end the condition, as in PHP
            'and in parentheses'   => ['{($a && $b == 1) ? "y" : "n"}', ['a' => 0, 'b' => 1], 'n'],
            'logical and keyword'  => ['{$a == 1 and $b + 1 == 4 ? "y" : "n"}', ['a' => 1, 'b' => 3], '1'],
            'if with and'          => ['{if $a > 0 && $b + 1 == 4 ? true : false}T{else}F{/if}', ['a' => 1, 'b' => 3], 'T'],
            'if arith cond'        => ['{if $a + 1 == 2 ? false : true}T{else}F{/if}', ['a' => 1], 'F'],
            // assignment ends the condition
            'set'                  => ['{set $r = $a > 1 ? 1 : 2}{$r}', ['a' => 5], '1'],
            'set and'              => ['{set $r = $a && $b ? 1 : 2}{$r}', ['a' => 1, 'b' => 0], '2'],
            'set arith'            => ['{set $r = $a + 1 == 2 ? "y" : "n"}{$r}', ['a' => 1], 'y'],
            'compound assignment'  => ['{set $r = 10}{set $r += $a * 2 > 5 ? 1 : 2}{$r}', ['a' => 3], '11'],
            // ?? groups as before
            'coalesce'             => ['{$a ?? $b ? "y" : "n"}', ['b' => 1], 'y'],
            'coalesce and'         => ['{$a ?? $b && $c ? "y" : "n"}', ['b' => 1, 'c' => 1], 'y'],
            'coalesce and, a=0'    => ['{$a ?? $b && $c ? "y" : "n"}', ['a' => 0, 'b' => 1, 'c' => 1], 'n'],
            'and coalesce'         => ['{$a && $b ?? $c ? "y" : "n"}', ['a' => 0, 'b' => 1], 'n'],
            'coalesce arith'       => ['{$a ?? 0 + 1 == 1 ? "y" : "n"}', [], 'y'],
            'arith coalesce'       => ['{$a + 1 == 2 ?? 5}', ['a' => 1], '1'],
            // nested ternaries
            'nested in parens'     => ['{($a > 0 ? 1 : 2) + 1 == 2 ? "y" : "n"}', ['a' => 1], 'y'],
            'nested in branch'     => ['{$a + 1 == 2 ? $b * 2 == 6 ? "bb" : "cc" : "dd"}', ['a' => 1, 'b' => 3], 'bb'],
            'nested in else'       => ['{$a + 1 == 2 ? "aa" : $b * 2 == 6 ? "bb" : "cc"}', ['a' => 2, 'b' => 3], 'bb'],
            // tests and containment before ?
            'is set'               => ['{$a is set ? "y" : "n"}', [], 'n'],
            'cond and is set'      => ['{$a == 1 && $b is set ? "y" : "n"}', ['a' => 1], 'n'],
            'is then arith cond'   => ['{$b is set && $a + 1 == 2 ? "y" : "n"}', ['a' => 1, 'b' => 0], 'y'],
            'is 1'                 => ['{$a is 1 ? "y" : "n"}', ['a' => 1], 'y'],
            'not in'               => ['{$b not in [3, 4] ? "y" : "n"}', ['b' => 5], 'y'],
            'arith then in'        => ['{$a + 1 == 2 && $b in [3, 4] ? "y" : "n"}', ['a' => 1, 'b' => 3], 'y'],
            'in'                   => ['{$b in [3, 4] ? "y" : "n"}', ['b' => 5], 'n'],
            // concatenation and modifiers
            'concat cond'          => ['{$a ~ "x" == "1x" ? "y" : "n"}', ['a' => 1], 'y'],
            'modifier arith'       => ['{$s|length + 1 > 3 ? "long" : "short"}', ['s' => 'abc'], 'long'],
        ];
    }

    /**
     * @dataProvider providerTernaryCondition
     */
    public function testTernaryCondition(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
    }

    /**
     * The same under FORCE_VERIFY, which wraps every variable in isset().
     *
     * @dataProvider providerTernaryCondition
     */
    public function testTernaryConditionForceVerify(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected, pbFenom::FORCE_VERIFY);
    }

    /**
     * An inline assignment ends the condition too, FORCE_VERIFY included (before 1.3.0
     * every inline assignment was "Unexpected token '='" there).
     */
    public function testTernaryAfterInlineAssignment()
    {
        foreach ([0, pbFenom::FORCE_VERIFY] as $options) {
            $this->assertClean('{$r = $a + 1 == 2 ? "y" : "n"}|{$r}', ['a' => 1], 'y|y', $options);
            $this->assertClean('{$r += $a * 2 > 5 ? 1 : 2}|{$r}', ['a' => 3, 'r' => 10], '11|11', $options);
            $this->assertClean('{$r ~= $a + 1 == 2 ? "y" : "n"}|{$r}', ['a' => 1, 'r' => 'x'], 'xy|xy', $options);
            $this->assertClean('{$r ??= $a > 1 ? "y" : "n"}|{$r}', ['a' => 2], 'y|y', $options);
        }
    }

    /**
     * The condition goes into the ternary whole: no operand is left outside it.
     */
    public function testTernaryWrapsTheWholeCondition()
    {
        $body = $this->fenom->compileCode('{$a + 1 >= $b * 2 ? "yes" : "no"}', 'expr.tpl')->getBody();
        $this->assertStringContainsString('(($var["a"] + 1 >= $var["b"] * 2) ? "yes" : "no")', $body);
        $body = $this->fenom->compileCode('{$a && $b == 1 ? "y" : "n"}', 'expr.tpl')->getBody();
        $this->assertStringContainsString('(($var["a"] && $var["b"] == 1) ? "y" : "n")', $body);
        $body = $this->fenom->compileCode('{$a == 1 and $b + 1 == 4 ? "y" : "n"}', 'expr.tpl')->getBody();
        $this->assertStringContainsString('$var["a"] == 1 and (($var["b"] + 1 == 4) ? "y" : "n")', $body);
    }

    public static function providerCheckOperator(): array
    {
        return [
            'and isset, missing' => ['{if $a && $b!}T{else}F{/if}', ['a' => 1], 'F'],
            'and isset, set'     => ['{if $a && $b!}T{else}F{/if}', ['a' => 1, 'b' => 0], 'T'],
            'and isset, a=0'     => ['{if $a && $b!}T{else}F{/if}', ['a' => 0, 'b' => 0], 'F'],
            'and empty'          => ['{if $a && $b?}T{else}F{/if}', ['a' => 1, 'b' => 0], 'F'],
            'and empty, missing' => ['{if $a && $b?}T{else}F{/if}', ['a' => 1], 'F'],
            'both checks'        => ['{if $a? && $b?}T{else}F{/if}', ['a' => 1, 'b' => 2], 'T'],
            'or empty'           => ['{if $a == 1 || $b?}T{else}F{/if}', ['a' => 2], 'F'],
            'or empty, b=1'      => ['{if $a == 1 || $b?}T{else}F{/if}', ['a' => 2, 'b' => 1], 'T'],
            'check then and'     => ['{if $b! && $a > 0}T{else}F{/if}', ['a' => 1], 'F'],
            'plain check'        => ['{if $b!}T{else}F{/if}', ['b' => null], 'F'],
        ];
    }

    /**
     * A check operator without branches tests the operand after the last && or ||:
     * {if $a && $b!} is $a && isset($b), not isset($a && $b), which is always true.
     *
     * @dataProvider providerCheckOperator
     */
    public function testCheckOperatorTestsItsOperand(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
        $this->assertClean($code, $vars, $expected, pbFenom::FORCE_VERIFY);
    }

    // --- ~= needs a variable ---

    public static function providerConcatAssignTarget(): array
    {
        return [
            'string'     => ['{"a" ~= "b"}'],
            'number'     => ['{1 ~= "b"}'],
            'expression' => ['{($a) ~= "b"}'],
            'in set'     => ['{set $x = "a" ~= "b"}'],
        ];
    }

    /**
     * @dataProvider providerConcatAssignTarget
     */
    public function testConcatAssignNeedsVariable(string $code)
    {
        $this->assertCompileError($code);
    }

    /**
     * The broken template is a CompileException from fetch() and nothing is cached.
     */
    public function testConcatAssignOnStringIsNotCached()
    {
        file_put_contents($this->sandbox . '/tpl/concat.tpl', '{"a" ~= "b"}');
        $fenom = pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', pbFenom::AUTO_RELOAD);
        try {
            $fenom->fetch('concat.tpl', []);
            $this->fail('{"a" ~= "b"} must be a CompileException');
        } catch (CompileException $e) {
            $this->assertStringContainsString('Unexpected token', $e->getMessage());
        }
        $this->assertSame([], array_values(array_diff(scandir($this->sandbox . '/cache'), ['.', '..'])));
    }

    public function testConcatAssignOnVariable()
    {
        $this->assertClean('{$a ~= "b"}', ['a' => 'a'], 'ab');
        $this->assertClean('{$a.k ~= "b"}|{$a.k}', ['a' => ['k' => 'a']], 'ab|ab');
        $this->assertClean('{$a ~= "b" ~ "c"}', ['a' => 'a'], 'abc');
    }

    // --- ++/-- under FORCE_VERIFY ---

    public static function providerIncDec(): array
    {
        return [
            'pre-inc set'       => ['{++$a}|{$a}', ['a' => 5], '6|6'],
            'pre-dec set'       => ['{--$a}|{$a}', ['a' => 5], '4|4'],
            'pre-inc missing'   => ['{++$a}|{$a}', [], '|'],
            'pre-dec missing'   => ['{--$a}|{$a}', [], '|'],
            'pre-inc key'       => ['{++$a.b}|{$a.b}', ['a' => ['b' => 1]], '2|2'],
            'pre-inc no key'    => ['{++$a.b}|{$a.b}', ['a' => []], '|'],
            'negated pre-inc'   => ['{-++$a}', ['a' => 1], '-2'],
            'in expression'     => ['{++$a + 1}', ['a' => 1], '3'],
            'post-inc set'      => ['{$a++}|{$a}', ['a' => 5], '5|6'],
            'post-dec missing'  => ['{$a--}|{$a}', [], '|'],
        ];
    }

    /**
     * @dataProvider providerIncDec
     */
    public function testIncDecForceVerify(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected, pbFenom::FORCE_VERIFY);
    }

    public function testIncDecWithoutForceVerify()
    {
        $this->assertClean('{++$a}|{$a}', ['a' => 5], '6|6');
        $this->assertClean('{--$a}|{$a}', ['a' => 5], '4|4');
    }

    // --- a float literal is not a key ---

    public static function providerFloatAfterVariable(): array
    {
        return [
            'exponent'   => ['{$a 1e5}'],
            'float'      => ['{$a 1.5}'],
            'key, float' => ['{$a.b 2.5}'],
        ];
    }

    /**
     * @dataProvider providerFloatAfterVariable
     */
    public function testFloatAfterVariableIsCompileError(string $code)
    {
        $this->assertCompileError($code);
    }

    public static function providerNumericKeys(): array
    {
        $a = [10, [20, 21, [30, 31, 32]], 'k' => [5 => 'five']];
        return [
            'a.0'     => ['{$a.0}', ['a' => $a], '10'],
            'a.1.0'   => ['{$a.1.0}', ['a' => $a], '20'],
            'a.1.2.2' => ['{$a.1.2.2}', ['a' => $a], '32'],
            'a.1.2'   => ['{$a.1.2|length}', ['a' => $a], '3'],
            'a.k.5'   => ['{$a.k.5}', ['a' => $a], 'five'],
            'a[1][1]' => ['{$a[1][1]}', ['a' => $a], '21'],
            'sum'     => ['{$a.0 + $a.1.0}', ['a' => $a], '30'],
        ];
    }

    /**
     * @dataProvider providerNumericKeys
     */
    public function testNumericKeys(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
        $this->assertClean($code, $vars, $expected, pbFenom::FORCE_VERIFY);
    }
}
