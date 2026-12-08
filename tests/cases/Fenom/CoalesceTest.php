<?php

namespace pbFenom;

/**
 * The null coalescing operators `??` and `??=` follow PHP: the left operand may be
 * a missing variable or a missing key at any depth without a PHP notice, `??` is
 * right-associative, and its precedence against the other binary operators is the
 * one PHP gives it, because the expression is generated flat.
 *
 * Every case also asserts that rendering raised no PHP error at all.
 */
class CoalesceTest extends TestCase
{
    /**
     * Compiles and renders $code, collecting PHP errors raised while rendering.
     *
     * @return array{0: string, 1: array<int, array{0: int, 1: string}>}
     */
    private function render(string $code, array $vars, int $options = 0): array
    {
        $this->fenom->setOptions($options);
        $tpl = $this->fenom->compileCode($code, "coalesce.tpl");
        $errors = [];
        set_error_handler(function ($errno, $message) use (&$errors) {
            $errors[] = [$errno, $message];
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

    /**
     * The harness itself must see a notice, or the "no errors" assertions prove nothing.
     */
    public function testHarnessSeesWarnings()
    {
        [$out, $errors] = $this->render('[{$a.b}]', []);
        $this->assertSame('[]', $out);
        $this->assertNotSame([], $errors);
    }

    public static function providerCoalesce(): array
    {
        $deep = ['a' => ['b' => ['c' => 'deep']]];
        return [
            'missing variable'        => ['{$a ?? "x"}', [], 'x'],
            'null variable'           => ['{$a ?? "x"}', ['a' => null], 'x'],
            'set variable'            => ['{$a ?? "x"}', ['a' => 'val'], 'val'],
            'zero is not null'        => ['{$a ?? "x"}', ['a' => 0], '0'],
            'empty string not null'   => ['{$a ?? "x"}', ['a' => ''], ''],
            'false is not null'       => ['[{$a ?? "x"}]', ['a' => false], '[]'],
            'nested, all missing'     => ['{$a.b.c ?? "x"}', [], 'x'],
            'nested, first level'     => ['{$a.b.c ?? "x"}', ['a' => []], 'x'],
            'nested, second level'    => ['{$a.b.c ?? "x"}', ['a' => ['b' => []]], 'x'],
            'nested, null leaf'       => ['{$a.b.c ?? "x"}', ['a' => ['b' => ['c' => null]]], 'x'],
            'nested, set'             => ['{$a.b.c ?? "x"}', $deep, 'deep'],
            'nested, scalar in path'  => ['{$a.b.c ?? "x"}', ['a' => 'str'], 'x'],
            'brackets'                => ['{$a["b"]["c"] ?? "x"}', $deep, 'deep'],
            'variable on the right'   => ['{$a ?? $b}', ['b' => 'B'], 'B'],
            'expression on the right' => ['{$a ?? 2 + 3}', [], '5'],
            'object property'         => ['{$o->p ?? "x"}', ['o' => new \stdClass()], 'x'],
            'inside {if}'             => ['{if $a.b ?? false}yes{else}no{/if}', [], 'no'],
            'inside {if}, set'        => ['{if $a.b ?? false}yes{else}no{/if}', ['a' => ['b' => 1]], 'yes'],
            'parenthesised'           => ['{($a ?? 1) + 1}', [], '2'],
            // PHP ranks > above ??, so this is $n ?? (1 > 5)
            'php precedence'          => ['{var $r = $n ?? 1 > 5}{$r === false ? "false" : $r}', [], 'false'],
            // and + above ?? as well: ($a + 1) ?? 7 is never null
            'php precedence, left'    => ['{$n + 1 ?? 7}', ['n' => 1], '2'],
        ];
    }

    /**
     * @dataProvider providerCoalesce
     */
    public function testCoalesce(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
    }

    /**
     * @dataProvider providerCoalesce
     */
    public function testCoalesceForceVerify(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected, \pbFenom::FORCE_VERIFY);
    }

    public function testChainIsRightAssociative()
    {
        $code = '{$a ?? $b ?? "c"}';
        $this->assertClean($code, [], 'c');
        $this->assertClean($code, ['a' => null, 'b' => null], 'c');
        $this->assertClean($code, ['b' => 'B'], 'B');
        $this->assertClean($code, ['a' => 'A', 'b' => 'B'], 'A');
        $this->assertClean('{$a.x ?? $b.y.z ?? "c"}', ['b' => ['y' => []]], 'c');
        $this->assertClean('{$a.x ?? $b.y.z ?? "c"}', ['b' => ['y' => ['z' => 'Z']]], 'Z');
        $this->assertClean($code, ['b' => 'B'], 'B', \pbFenom::FORCE_VERIFY);
    }

    /**
     * A modifier binds to the term it follows, here the right operand "x", exactly
     * as in {$a ~ "x"|upper}. The found value is output untouched; parentheses
     * apply the modifier to the result of ??.
     */
    public function testModifierAppliesToRightOperand()
    {
        $this->assertClean('{$a ?? "x"|upper}', [], 'X');
        $this->assertClean('{$a ?? "x"|upper}', ['a' => 'abc'], 'abc');
        $this->assertClean('{($a ?? "x")|upper}', [], 'X');
        $this->assertClean('{($a ?? "x")|upper}', ['a' => 'abc'], 'ABC');
        $this->assertClean('{$a ?? "x"|upper}', ['a' => 'abc'], 'abc', \pbFenom::FORCE_VERIFY);
        $this->assertClean('{($a ?? "x")|upper}', ['a' => 'abc'], 'ABC', \pbFenom::FORCE_VERIFY);
    }

    /**
     * A ternary after ?? tests the whole ?? expression, as in PHP, where ?? binds
     * tighter than ?: — not only the last operand.
     */
    public static function providerTernary(): array
    {
        return [
            ['{$a ?? $b ?: "c"}', [], 'c'],
            ['{$a ?? $b ?: "c"}', ['b' => 'B'], 'B'],
            ['{$a ?? $b ?: "c"}', ['a' => 'A', 'b' => 'B'], 'A'],
            ['{$a ?? $b ?: "c"}', ['a' => 0, 'b' => 'B'], 'c'],
            ['{$a ?? "x" ?: "y"}', ['a' => ''], 'y'],
            ['{$a ?? $b !: "c"}', [], 'c'],
            ['{$a ?? $b !: "c"}', ['a' => 0, 'b' => 'B'], '0'],
            ['{$a ?? $b ? "yes" : "no"}', ['a' => 'A'], 'yes'],
            ['{$a ?? $b ? "yes" : "no"}', ['a' => 0, 'b' => 1], 'no'],
            ['{$a ?? $b ? "yes" : "no"}', ['b' => 1], 'yes'],
            ['{$a ?? $b ! "yes" : "no"}', [], 'no'],
            ['{$a ?? $b ! "yes" : "no"}', ['b' => 0], 'yes'],
            ['{if $a ?? $b?}yes{else}no{/if}', ['b' => 1], 'yes'],
            ['{if $a ?? $b?}yes{else}no{/if}', ['a' => 0, 'b' => 1], 'no'],
            ['{if $a ?? $b!}yes{else}no{/if}', [], 'no'],
            ['{if $a ?? $b!}yes{else}no{/if}', ['b' => 0], 'yes'],
            // the right side of a fenom ternary is a whole expression already
            ['{$a ?: $b ?? "c"}', [], 'c'],
            ['{$a ?: $b ?? "c"}', ['a' => 0, 'b' => 'B'], 'B'],
            ['{$a ?: $b ?? "c"}', ['a' => 'A'], 'A'],
            ['{$a !: $b ?? "c"}', ['a' => 0], '0'],
            ['{$a !: $b ?? "c"}', ['a' => null], 'c'],
            ['{$a ? $b ?? "y" : $c ?? "n"}', ['a' => 1], 'y'],
            ['{$a ? $b ?? "y" : $c ?? "n"}', ['a' => 0], 'n'],
            ['{$a ?? $b ?: $c ?? "d"}', [], 'd'],
        ];
    }

    /**
     * @dataProvider providerTernary
     */
    public function testWithTernaryOperators(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
        $this->assertClean($code, $vars, $expected, \pbFenom::FORCE_VERIFY);
    }

    /**
     * The operand a ternary takes after ?? starts after the last operator PHP ranks
     * below a ternary: an assignment, ~=, and, or, xor. (Inline assignment does not
     * compile under force_verify at all, so these run without it.)
     */
    public function testTernaryOperandStopsAtLowerOperators()
    {
        $this->assertClean('{var $r = 1}{$r = $a ?? $b ?: "c"}|{$r}', [], 'c|c');
        $this->assertClean('{var $s = "x"}{$s ~= $a ?? $b ?: "c"}|{$s}', [], 'xc|xc');
        // 0 and (($a ?? $b) ?: 1), not (0 and $a ?? $b) ?: 1
        $this->assertClean('{if 0 and $a ?? $b ?: 1}yes{else}no{/if}', [], 'no');
        $this->assertClean('{if 1 xor $a ?? $b ?: 1}yes{else}no{/if}', [], 'no');
    }

    public static function providerCoalesceAssign(): array
    {
        return [
            'missing'                => ['{set $a ??= 5}{$a}', [], '5'],
            'null'                   => ['{set $a ??= 5}{$a}', ['a' => null], '5'],
            'set'                    => ['{set $a ??= 5}{$a}', ['a' => 3], '3'],
            'set to zero'            => ['{set $a ??= 5}{$a}', ['a' => 0], '0'],
            'var tag'                => ['{var $a ??= 5}{$a}', [], '5'],
            'add tag'                => ['{add $a ??= 5}{$a}', [], '5'],
            'expression'             => ['{set $a ??= $b ?? 2 * 3}{$a}', [], '6'],
            'array literal'          => ['{set $a ??= [1, 2]}{$a|join:","}', [], '1,2'],
            'nested key, missing'    => ['{set $a.b.c ??= 5}{$a.b.c}', [], '5'],
            'nested key, set'        => ['{set $a.b.c ??= 5}{$a.b.c}', ['a' => ['b' => ['c' => 1]]], '1'],
            'nested key, sibling'    => ['{set $a.b ??= 5}{$a.b}-{$a.c}', ['a' => ['c' => 2]], '5-2'],
            'inline'                 => ['{$a ??= 5}|{$a ??= 6}|{$a}', [], '5|5|5'],
            'runs twice'             => ['{set $a ??= 5}{set $a ??= 6}{$a}', [], '5'],
        ];
    }

    /**
     * @dataProvider providerCoalesceAssign
     */
    public function testCoalesceAssign(string $code, array $vars, string $expected)
    {
        $this->assertClean($code, $vars, $expected);
    }

    public function testCoalesceAssignForceVerify()
    {
        $this->assertClean('{set $a ??= 5}{$a}', [], '5', \pbFenom::FORCE_VERIFY);
        $this->assertClean('{set $a ??= 5}{$a}', ['a' => 3], '3', \pbFenom::FORCE_VERIFY);
        $this->assertClean('{set $a.b ??= 5}{$a.b}', [], '5', \pbFenom::FORCE_VERIFY);
    }

    /**
     * Inside {foreach} the loop variables are read through local PHP references,
     * not $var[...]; ?? must work on them and on their keys all the same.
     */
    public function testLoopVariable()
    {
        $vars = ['list' => [
            ['name' => 'one'],
            [],
            ['name' => null],
            ['name' => 'four', 'tags' => ['x' => 'X']],
            null,
        ]];
        $this->assertClean(
            '{foreach $list as $i => $item}{$i}:{$item.name ?? "-"}/{$item.tags.x ?? "-"}/{($item ?? "null")|length},{/foreach}',
            $vars,
            '0:one/-/1,1:-/-/0,2:-/-/1,3:four/X/2,4:-/-/4,'
        );
        $this->assertClean(
            '{foreach $list as $item}{$item.name ?? $item.tags.x ?? "-"},{/foreach}',
            $vars,
            'one,-,-,four,-,'
        );
        $this->assertClean(
            '{foreach $list as $item}{set $item.name ??= "new"}{$item.name},{/foreach}',
            $vars,
            'one,new,new,four,new,'
        );
        $this->assertClean(
            '{foreach $list as $item}{$item.name ?? "-"},{/foreach}',
            $vars,
            'one,-,-,four,-,',
            \pbFenom::FORCE_VERIFY
        );
        // a loop over a missing list, and the loop variable after the loop
        $this->assertClean('{foreach $missing ?? [] as $x}{$x}{foreachelse}empty{/foreach}', [], 'empty');
        $this->assertClean('{foreach $list as $item}{/foreach}{$item.name ?? "-"}', $vars, '-');
    }

    /**
     * Existing compile errors stay compile errors.
     */
    public function testErrors()
    {
        $this->execError('{$a ??}', 'pbFenom\Error\CompileException', "Unexpected end of expression");
        $this->execError('{?? $a}', 'pbFenom\Error\CompileException', "Unexpected token '??'");
        $this->execError('{"x" ??= 5}', 'pbFenom\Error\CompileException', "Unexpected token '??='");
        $this->execError('{set $a ??=}', 'pbFenom\Error\CompileException', "Unexpected end of expression");
    }
}
