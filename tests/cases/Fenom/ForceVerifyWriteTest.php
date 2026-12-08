<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * Writes under FORCE_VERIFY.
 *
 * FORCE_VERIFY reads a variable through `(isset($a) ? $a : null)`. Before 1.3.0 the target
 * of a write was read the same way, so it stopped being a variable:
 *
 * - `{for $i = 1 to=3}` was a CompileException ("Unexpected token '='") with any parameters;
 * - every inline assignment, `{$a = 1}`, `{$a += 1}`, `{$a ~= "x"}`, `{$a ??= 1}`,
 *   `{$a[] = 1}`, `{if $a = 1}`, was "Unexpected token".
 *
 * The target of a write is a plain variable now, in every mode; what is read (the right
 * side, the bounds of {for}) keeps the FORCE_VERIFY wrapper and stays quiet on a missing
 * variable. A write through ?-> and after a unary operator is still a CompileException.
 */
class ForceVerifyWriteTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_fvwrite_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fenomWith(int $options): pbFenom
    {
        $fenom = pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $fenom->addAccessorSmart('av', '$var["w"]', pbFenom::ACCESSOR_VAR);
        return $fenom;
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function render(pbFenom $fenom, string $code, array $vars): array
    {
        $tpl    = $fenom->compileCode($code, 'write.tpl');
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

    public static function providerWrites(): array
    {
        $list = ['x' => 'a', 'y' => 'b', 'z' => 'c'];
        return [
            // {for}
            'for'                   => ['{for $i = 1 to=3}{$i},{/for}', [], '1,2,3,'],
            'for step'              => ['{for $i = 1 to=9 step=3}{$i},{/for}', [], '1,4,7,'],
            'for negative step'     => ['{for $i = 3 to=1 step=-1}{$i}{/for}', [], '321'],
            'for variable step'     => ['{for $i = $from to=$to step=$s}{$i}{/for}', ['from' => 5, 'to' => 1, 's' => -2], '531'],
            'for all parameters'    => ['{for $i = 1 to=9 step=3 index=$n first=$f last=$l}{$n}:{$i}:{$f}:{$l},{/for}', [], '0:1:1:,1:4::,2:7::1,'],
            'for forelse, empty'    => ['{for $i = 5 to=1}{$i}{forelse}E{/for}', [], 'E'],
            'for forelse, not'      => ['{for $i = 1 to=2}{$i}{forelse}E{/for}', [], '12'],
            'for break, continue'   => ['{for $i = 1 to=5 index=$n}{if $i == 2}{continue}{/if}{if $i == 4}{break}{/if}{$i}.{$n},{/for}', [], '1.0,3.2,'],
            'for key path'          => ['{for $c.k = 1 to=2}{$c.k}{/for}|{$c.k}', [], '12|3'],
            'for brackets'          => ['{for $c["k"] = 1 to=2}{$c.k}{/for}', [], '12'],
            'for accessor'          => ['{for $.av.u = 1 to=2}{$w.u}{/for}', [], '12'],
            'for nested'            => ['{for $i = 1 to=2}{for $j = 1 to=$i}{$i}{$j} {/for}{/for}', [], '11 21 22 '],
            'for counter is set'    => ['{set $i = 9}{for $i = 1 to=2}{/for}{$i}', [], '3'],
            'for missing to'        => ['{for $i = 1 to=$n}{$i}{forelse}E{/for}', [], 'E'],
            'for missing step'      => ['{for $i = 1 to=3 step=$s.x ?: 2}{$i}{/for}', [], '13'],
            // {foreach}
            'foreach key value'     => ['{foreach $list as $k => $v index=$n first=$f last=$l}{$k}{$v}{$n}{$f}{$l},{/foreach}', ['list' => $list], 'xa01,yb1,zc21,'],
            'foreach path targets'  => ['{foreach $list as $r.k => $r.v index=$r.n}{$r.k}{$r.v}{$r.n}{/foreach}', ['list' => $list], 'xa0yb1zc2'],
            'foreach missing'       => ['{foreach $list as $v}{$v}{foreachelse}E{/foreach}', [], 'E'],
            'foreach range'         => ['{foreach 1..3 as $v index=$n}{$v}{$n}{/foreach}', [], '102132'],
            // {set}, {var}, {add}
            'set'                   => ['{set $a = 1}{$a}', [], '1'],
            'set path'              => ['{set $a.b.c = $m ?? 2}{$a.b.c}', [], '2'],
            'set path, missing rhs' => ['{set $a.b.c = $m}[{$a.b.c}]', [], '[]'],
            'set append'            => ['{set $a[] = 1}{set $a[] = 2}{$a|join:""}', [], '12'],
            'set array'             => ['{set $a = [1, $m]}{$a|length}', [], '2'],
            'set compound'          => ['{set $a = 2}{set $a *= 3}{$a}', [], '6'],
            'set capture'           => ['{set $a}x{$m}y{/set}{$a}', [], 'xy'],
            'set capture modifier'  => ['{set $a|upper}x{/set}{$a}', [], 'X'],
            'set accessor'          => ['{set $.av.u = 4}{$w.u}', [], '4'],
            'var'                   => ['{var $a = 2}{$a}', [], '2'],
            'add, missing'          => ['{add $a = 3}{$a}', [], '3'],
            'add, set'              => ['{add $a = 3}{$a}', ['a' => 1], '1'],
            'add capture'           => ['{add $a}x{/add}{$a}', [], 'x'],
            // inline assignments
            'assign'                => ['{$a = 1}|{$a}', [], '1|1'],
            'assign path'           => ['{$a.b.c = 1}|{$a.b.c}', [], '1|1'],
            'assign brackets'       => ['{$a["b"] = 1}|{$a.b}', [], '1|1'],
            'assign missing rhs'    => ['[{$a = $m}]|[{$a}]', [], '[]|[]'],
            'assign rhs path'       => ['{$a = $m.x.y ?: 5}', [], '5'],
            'assign chained'        => ['{$a = $b = 2}|{$a}{$b}', [], '2|22'],
            'assign +='             => ['{$a += 1}|{$a}', ['a' => 1], '2|2'],
            'assign -= missing rhs' => ['{$a -= $m}|{$a}', ['a' => 1], '1|1'],
            'assign *='             => ['{$a.b *= 3}|{$a.b}', ['a' => ['b' => 2]], '6|6'],
            'assign ~='             => ['{$a ~= "x"}|{$a}', ['a' => 'y'], 'yx|yx'],
            'assign ~= missing rhs' => ['{$a ~= $m}|{$a}', ['a' => 'y'], 'y|y'],
            'assign ??= missing'    => ['{$a ??= 1}|{$a}', [], '1|1'],
            'assign ??= set'        => ['{$a ??= 1}|{$a}', ['a' => 0], '0|0'],
            'assign ??= path'       => ['{$a.b ??= $m ?? 7}|{$a.b}', [], '7|7'],
            'assign []='            => ['{$a[] = 1}{$a[] = 2}|{$a|join:""}', [], '12|12'],
            'assign []= path'       => ['{$a.b[] = 1}|{$a.b|join:""}', [], '1|1'],
            'assign accessor'       => ['{$.av.u = 5}|{$w.u}', [], '5|5'],
            'assign in {if}'        => ['{if $a = $m}Y{else}N{/if}|{if $a = 1}Y{/if}', [], 'N|Y'],
            'assign in {do}'        => ['{do $a = 1}{$a}', [], '1'],
            'assign in argument'    => ['{strlen($a = "abc")}|{$a}', [], '3|abc'],
            'assign in set'         => ['{set $x = $a = 1}{$x}{$a}', [], '11'],
            'assign then ternary'   => ['{$r = $m ? "y" : "n"}|{$r}', [], 'n|n'],
            'assign in a loop'      => ['{for $i = 1 to=3}{do $s ??= 0}{$s += $i}{/for}', [], '136'],
            // ++ and --
            'postfix ++'            => ['{set $a = 1}{$a++}|{$a}', [], '1|2'],
            'prefix ++'             => ['{set $a = 1}{++$a}|{$a}', [], '2|2'],
            'postfix --, prefix --' => ['{set $a = 3}{$a--}|{--$a}|{$a}', [], '3|1|1'],
            '++ on a path'          => ['{$a.b++}|{++$a.b}|{$a.b}', ['a' => ['b' => 1]], '1|3|3'],
            '++ in {set}'           => ['{set $a = 1}{set $x = $a++}{$x}{$a}', [], '12'],
            '++ in {for}'           => ['{set $c = 0}{for $i = 1 to=3}{$c++}{/for}|{$c}', [], '012|3'],
        ];
    }

    /**
     * Every write renders the same with FORCE_VERIFY and without it, and without a PHP
     * error under FORCE_VERIFY.
     *
     * @dataProvider providerWrites
     */
    public function testWrites(string $code, array $vars, string $expected)
    {
        [$out, $errors] = $this->render($this->fenomWith(pbFenom::FORCE_VERIFY), $code, $vars);
        $this->assertSame([], $errors, "PHP errors in $code under FORCE_VERIFY");
        $this->assertSame($expected, $out, "Output of $code under FORCE_VERIFY");
        // and the same without FORCE_VERIFY (warnings there are expected on a missing variable)
        [$out] = $this->render($this->fenomWith(0), $code, $vars);
        $this->assertSame($expected, $out, "Output of $code");
    }

    /**
     * The target is a plain variable, what is read keeps the FORCE_VERIFY wrapper.
     */
    public static function providerCode(): array
    {
        $m = '(isset($var["m"]) ? $var["m"] : null)';
        return [
            'assign'         => ['{$a = $m}', 'echo $var["a"] = ' . $m . ';'],
            'assign path'    => ['{$a.b += $m}', 'echo $var["a"]["b"] += ' . $m . ';'],
            'assign ~='      => ['{$a ~= $m}', 'echo $var["a"] .= ' . $m . ';'],
            'assign ??='     => ['{$a ??= $m}', 'echo $var["a"] ??= ' . $m . ';'],
            'assign []='     => ['{$a[] = $m}', 'echo $var["a"] []= ' . $m . ';'],
            'assign chained' => ['{$a = $b = $m}', 'echo $var["a"] = $var["b"] = ' . $m . ';'],
            'set'            => ['{set $a.b = $m}', '$var["a"]["b"]=' . $m . ';'],
            'for'            => ['{for $i = $m to=3}{/for}', 'for( $var["i"]=' . $m . '; $var["i"] <= 3; $var["i"]+=1) {'],
        ];
    }

    /**
     * @dataProvider providerCode
     */
    public function testCode(string $code, string $php)
    {
        $body = $this->fenomWith(pbFenom::FORCE_VERIFY)->compileCode($code, 'write.tpl')->getBody();
        $this->assertStringContainsString($php, preg_replace('/\s+/', ' ', $body));
    }

    /**
     * {for} through a template file and the compile directory, loaded by a new instance.
     */
    public function testForInCompileDir()
    {
        $code = '{for $i = 1 to=$n step=2 index=$k last=$l}{$k}{$i}{$l},{forelse}E{/for}'
            . '|{$a = 1}{$a += 2}{$b ?? "-"}';
        file_put_contents($this->sandbox . '/tpl/for.tpl', $code);
        $this->assertSame('01,13,251,|13-', $this->fenomWith(pbFenom::FORCE_VERIFY)->fetch('for.tpl', ['n' => 5]));
        $this->assertCount(1, glob($this->sandbox . '/cache/*.php'));
        $this->assertSame('E|13-', $this->fenomWith(pbFenom::FORCE_VERIFY)->fetch('for.tpl', []));
    }

    /**
     * A write through ?-> and a write after a unary operator stay a CompileException, in
     * every mode, and so does a counter of {for} that is not a variable.
     */
    public static function providerErrors(): array
    {
        $nullsafe = "Can't use the nullsafe operator ?-> in write context";
        return [
            'nullsafe assign'     => ['{$a?->b = 1}', $nullsafe],
            'nullsafe +='         => ['{$a?->b += 1}', $nullsafe],
            'nullsafe []='        => ['{$a?->b[] = 1}', $nullsafe],
            'nullsafe ~='         => ['{$a?->b ~= "x"}', $nullsafe],
            'nullsafe ??='        => ['{$a?->b ??= 1}', $nullsafe],
            'nullsafe ++'         => ['{$a?->b++}', $nullsafe],
            'nullsafe {set}'      => ['{set $a?->b = 1}', $nullsafe],
            'nullsafe {for}'      => ['{for $a?->b = 1 to=3}{/for}', $nullsafe],
            'nullsafe for index=' => ['{for $i = 1 to=3 index=$a?->b}{/for}', $nullsafe],
            'unary assign'        => ['{-$a = 1}', 'Unexpected token'],
            'unary +='            => ['{!$a += 1}', 'Unexpected token'],
            'unary []='           => ['{-$a[] = 1}', 'Unexpected token'],
            'unary ~='            => ['{~$a ~= 1}', 'Unexpected token'],
            'unary ??='           => ['{-$a.b ??= 1}', 'Unexpected token'],
            'unary accessor'      => ['{-$.av.u = 1}', 'Unexpected token'],
            'unary {for}'         => ['{for -$i = 1 to=3}{/for}', 'Unexpected token'],
            'for scalar'          => ['{for 1 = 1 to=3}{/for}', 'Unexpected token'],
            'for call'            => ['{for $i->m() = 1 to=3}{/for}', 'Unexpected token'],
            'for modifier'        => ['{for $i|up = 1 to=3}{/for}', 'Unexpected token'],
            'for ++'              => ['{for $i++ = 1 to=3}{/for}', 'Unexpected token'],
            'for no counter'      => ['{for to=3}{/for}', 'Unexpected token'],
            'assign to a call'    => ['{strlen("a") = 1}', 'Unexpected token'],
            'assign to a sum'     => ['{($a + 1) = 1}', 'Unexpected token'],
            'assign after ++'     => ['{$a++ = 1}', 'Unexpected token'],
            'assign to a mod'     => ['{$a|upper = 1}', 'Unexpected token'],
        ];
    }

    /**
     * @dataProvider providerErrors
     */
    public function testErrors(string $code, string $message)
    {
        foreach ([0, pbFenom::FORCE_VERIFY] as $options) {
            try {
                $this->fenomWith($options)->compileCode($code, 'write.tpl');
                $this->fail("$code must be a CompileException, options $options");
            } catch (CompileException $e) {
                $this->assertStringStartsWith($message, $e->getMessage(), "$code, options $options");
            }
        }
    }
}
