<?php

namespace pbFenom;

/**
 * {continue} used to skip the end-of-iteration code that advanced index= and first=
 * ($i++, $f = false): {foreach [1,2,3] as $v index=$i}{if $v==2}{continue}{/if}{$i}{/foreach}
 * printed "01", and a {for ... first=$f} kept $f true after a {continue} on the first
 * iteration (and forever with {forelse}). The loops now advance them at the start of
 * the next iteration ({foreach}) or in the for header ({for}), and {continue} ends the
 * iteration like the end of the body does.
 *
 * Values after the loop are unchanged: a completed loop leaves index = number of
 * iterations, first = false, last = true; a {break} leaves the values of the iteration
 * it left (index = its position, first/last whether it was the first/last one).
 */
class LoopContinueTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_loopcontinue_' . getmypid();
        Provider::rm($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    /**
     * Renders from a file (the compiled artifact is written and loaded), with every
     * PHP warning or notice turned into an exception.
     */
    private function render(string $code, int $options = 0, string $child = ''): string
    {
        file_put_contents($this->sandbox . '/tpl/main.tpl', $code);
        file_put_contents($this->sandbox . '/tpl/show.tpl', '({$i}{$f ? "F" : ""}{$l ? "L" : ""})');
        file_put_contents($this->sandbox . '/tpl/child.tpl', $child);
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $vars  = array(
            'list'  => array('a', 'b', 'c'),
            'pair'  => array('a', 'b'),
            'one'   => array('a'),
            'empty' => array(),
            'map'   => array('x' => 'a', 'y' => 'b', 'z' => 'c'),
            'obj'   => new \ArrayObject(array('a', 'b', 'c')),
            'gen'   => (function () {
                yield 'a';
                yield 'b';
                yield 'c';
            })(),
            'kgen'  => (function () {
                yield 'x' => 'a';
                yield 'y' => 'b';
                yield 'z' => 'c';
            })(),
        );
        set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $errno)) {
                return false;
            }
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $fenom->fetch('main.tpl', $vars);
        } finally {
            restore_error_handler();
        }
    }

    public static function providerLoops(): array
    {
        $it    = '[{$i}{$f ? "F" : ""}{$l ? "L" : ""}]';
        $after = '<{$i},{$f ? 1 : 0},{$l ? 1 : 0}>';
        $each  = '{foreach $list as $v index=$i first=$f last=$l}';
        $for   = '{for $n = 1 to=3 index=$i first=$f last=$l}';
        return array(
            // ---- {foreach}: {continue} at the start of the body ----
            'foreach, continue on the first' => array(
                $each . '{if $v == "a"}{continue}{/if}' . $it . '{/foreach}' . $after, '[1][2L]<3,0,1>'),
            'foreach, continue in the middle' => array(
                $each . '{if $v == "b"}{continue}{/if}' . $it . '{/foreach}' . $after, '[0F][2L]<3,0,1>'),
            'foreach, continue on the last' => array(
                $each . '{if $v == "c"}{continue}{/if}' . $it . '{/foreach}' . $after, '[0F][1]<3,0,1>'),
            'foreach, continue on the first two' => array(
                $each . '{if $v != "c"}{continue}{/if}' . $it . '{/foreach}' . $after, '[2L]<3,0,1>'),
            'foreach, continue always' => array(
                $each . '{continue}' . $it . '{/foreach}' . $after, '<3,0,1>'),
            'foreach, one element, continue' => array(
                '{foreach $one as $v index=$i first=$f last=$l}{continue}{/foreach}' . $after, '<1,0,1>'),
            // ---- {continue} in the middle and at the end of the body ----
            'foreach, continue mid-body' => array(
                $each . '[{$i}{if $v == "b"}{continue}{/if}{$f ? "F" : ""}{$l ? "L" : ""}]{/foreach}' . $after,
                '[0F][1[2L]<3,0,1>'),
            'foreach, continue at the end' => array(
                $each . $it . '{continue}{/foreach}' . $after, '[0F][1][2L]<3,0,1>'),
            'foreach, continue in a nested if' => array(
                $each . '{if $v != "a"}{if $v == "b"}{continue}{/if}{/if}' . $it . '{/foreach}' . $after,
                '[0F][2L]<3,0,1>'),
            'foreach, continue inside a switch' => array(
                $each . '{switch $v}{case "a"}{continue}{/switch}' . $it . '{/foreach}' . $after, '[1][2L]<3,0,1>'),
            // ---- {break}: the values of the iteration it left, as before ----
            'foreach, break on the first' => array(
                $each . '{if $v == "a"}{break}{/if}' . $it . '{/foreach}' . $after, '<0,1,0>'),
            'foreach, break in the middle' => array(
                $each . '{if $v == "b"}{break}{/if}' . $it . '{/foreach}' . $after, '[0F]<1,0,0>'),
            'foreach, break on the last' => array(
                $each . '{if $v == "c"}{break}{/if}' . $it . '{/foreach}' . $after, '[0F][1]<2,0,1>'),
            'foreach, break after the body' => array(
                $each . $it . '{if $v == "b"}{break}{/if}{/foreach}' . $after, '[0F][1]<1,0,0>'),
            'foreach, continue then break' => array(
                $each . '{if $v == "a"}{continue}{/if}{if $v == "b"}{break}{/if}' . $it . '{/foreach}' . $after,
                '<1,0,0>'),
            'foreach, continue, break on the last' => array(
                $each . '{if $v == "b"}{continue}{/if}{if $v == "c"}{break}{/if}' . $it . '{/foreach}' . $after,
                '[0F]<2,0,1>'),
            'foreach, break inside a switch' => array(
                $each . '{switch $v}{case "b"}{break}{/switch}' . $it . '{/foreach}' . $after, '[0F]<1,0,0>'),
            'foreach, no continue, no break' => array(
                $each . $it . '{/foreach}' . $after, '[0F][1][2L]<3,0,1>'),
            // ---- one property at a time ----
            'foreach, index only' => array(
                '{foreach [1, 2, 3] as $v index=$i}{if $v == 2}{continue}{/if}{$i}{/foreach}', '02'),
            'foreach, first only' => array(
                '{foreach $list as $v first=$f}{if $v == "a"}{continue}{/if}{$v}{$f ? "F" : ""}{/foreach}', 'bc'),
            'foreach, last only' => array(
                '{foreach $list as $v last=$l}{if $v == "c"}{continue}{/if}{$v}{$l ? "L" : ""}{/foreach}', 'ab'),
            'foreach, the parent writes the counter' => array(
                $each . '{if $v == "a"}{continue}{/if}{set $i = $i + 10}' . $it . '{/foreach}' . $after,
                '[11][22L]<23,0,1>'),
            // ---- @index, @first, @last ----
            'foreach, @props' => array(
                '{foreach $list as $v}{if $v == "a"}{continue}{/if}[{$v@index}{$v@first ? "F" : ""}{$v@last ? "L" : ""}]'
                . '{/foreach}', '[1][2L]'),
            'foreach, @index first read after the continue' => array(
                '{foreach $list as $v}{if $v == "b"}{continue}{/if}{$v@index}{/foreach}', '02'),
            'foreach, @first, break' => array(
                '{foreach $list as $v}{if $v == "a"}{continue}{/if}{if $v == "c"}{break}{/if}{$v@first ? "F" : "-"}'
                . '{/foreach}', '-'),
            // ---- keys and sources ----
            'foreach, string keys' => array(
                '{foreach $map as $k => $v index=$i first=$f last=$l}{if $k == "x"}{continue}{/if}[{$k}{$i}'
                . '{$f ? "F" : ""}{$l ? "L" : ""}]{/foreach}' . $after, '[y1][z2L]<3,0,1>'),
            'foreach, ArrayObject' => array(
                '{foreach $obj as $v index=$i first=$f last=$l}{if $v == "b"}{continue}{/if}' . $it . '{/foreach}'
                . $after, '[0F][2L]<3,0,1>'),
            'foreach, generator' => array(
                '{foreach $gen as $v index=$i first=$f last=$l}{if $v == "a"}{continue}{/if}' . $it . '{/foreach}'
                . $after, '[1][2L]<3,0,1>'),
            'foreach, generator with keys, no last' => array(
                '{foreach $kgen as $k => $v index=$i first=$f}{if $k == "y"}{continue}{/if}[{$k}{$i}{$f ? "F" : ""}]'
                . '{/foreach}<{$i},{$f ? 1 : 0}>', '[x0F][z2]<3,0>'),
            'foreach, generator, break' => array(
                '{foreach $gen as $v index=$i first=$f}{if $v == "b"}{break}{/if}[{$i}{$f ? "F" : ""}]{/foreach}'
                . '<{$i},{$f ? 1 : 0}>', '[0F]<1,0>'),
            'foreach, array literal' => array(
                '{foreach ["p", "q", "r"] as $v index=$i first=$f last=$l}{if $v == "p"}{continue}{/if}' . $it
                . '{/foreach}' . $after, '[1][2L]<3,0,1>'),
            'foreach, array element as the index' => array(
                '{foreach $list as $v index=$m.i first=$m.f}{if $v == "a"}{continue}{/if}[{$m.i}{$m.f ? "F" : ""}]'
                . '{/foreach}<{$m.i},{$m.f ? 1 : 0}>', '[1][2]<3,0>'),
            // ---- {foreachelse} ----
            'foreachelse, the loop ran' => array(
                $each . '{if $v == "a"}{continue}{/if}' . $it . '{foreachelse}E{/foreach}' . $after, '[1][2L]<3,0,1>'),
            'foreachelse, the loop broke' => array(
                $each . '{if $v == "a"}{continue}{/if}{if $v == "b"}{break}{/if}' . $it . '{foreachelse}E{/foreach}'
                . $after, '<1,0,0>'),
            'foreachelse branch' => array(
                '{foreach $empty as $v index=$i first=$f last=$l}{continue}{foreachelse}E{/foreach}'
                . '<{$i is set ? $i : "-"}{$f is set ? $f : "-"}{$l is set ? $l : "-"}>', 'E<--->'),
            // ---- nested loops ----
            'nested, continue in the inner loop' => array(
                '{foreach $pair as $r index=$i first=$f}{foreach $list as $c index=$j first=$g last=$l}'
                . '{if $c == "b"}{continue}{/if}[{$i}{$j}{$f ? "F" : ""}{$g ? "G" : ""}{$l ? "L" : ""}]{/foreach}'
                . '<{$i}{$j}{$f ? "F" : ""}>{/foreach}({$i},{$j})',
                '[00FG][02FL]<03F>[10G][12L]<13>(2,3)'),
            'nested, continue in both' => array(
                '{foreach $pair as $r index=$i first=$f}{foreach $list as $c index=$j first=$g}'
                . '{if $c == "a"}{continue}{/if}[{$i}{$j}{$g ? "G" : ""}]{/foreach}'
                . '{if $r == "a"}{continue}{/if}<{$i}{$f ? "F" : ""}>{/foreach}({$i},{$f ? 1 : 0})',
                '[01][02][11][12]<1>(2,0)'),
            'nested, same names' => array(
                '{foreach $pair as $r index=$i}{foreach $list as $c index=$i}{if $c == "a"}{continue}{/if}[{$i}]'
                . '{/foreach}<{$i}>{/foreach}({$i})',
                '[1][2]<0>[1][2]<1>(2)'),
            'nested, break in the inner loop' => array(
                '{foreach $pair as $r index=$i}{foreach $list as $c index=$j}{if $c == "b"}{break}{/if}[{$i}{$j}]'
                . '{/foreach}<{$i}{$j}>{/foreach}({$i},{$j})',
                '[00]<01>[10]<11>(2,1)'),
            'nested, for in foreach' => array(
                '{foreach $pair as $r index=$i}{for $n = 1 to=3 index=$j first=$g}{if $n == 1}{continue}{/if}'
                . '[{$i}{$j}{$g ? "G" : ""}]{/for}{if $r == "a"}{continue}{/if}<{$i}>{/foreach}({$i})',
                '[01][02][11][12]<1>(2)'),
            // ---- {for} ----
            'for, continue on the first' => array(
                $for . '{if $n == 1}{continue}{/if}' . $it . '{/for}' . $after, '[1][2L]<3,0,1>'),
            'for, continue in the middle' => array(
                $for . '{if $n == 2}{continue}{/if}' . $it . '{/for}' . $after, '[0F][2L]<3,0,1>'),
            'for, continue on the last' => array(
                $for . '{if $n == 3}{continue}{/if}' . $it . '{/for}' . $after, '[0F][1]<3,0,1>'),
            'for, continue mid-body' => array(
                $for . '[{$i}{if $n == 1}{continue}{/if}{$f ? "F" : ""}{$l ? "L" : ""}]{/for}' . $after,
                '[0[1][2L]<3,0,1>'),
            'for, continue at the end' => array(
                $for . $it . '{continue}{/for}' . $after, '[0F][1][2L]<3,0,1>'),
            'for, continue always' => array(
                $for . '{continue}{/for}' . $after, '<3,0,1>'),
            'for, first only' => array(
                '{for $n = 1 to=3 first=$f}{if $n == 1}{continue}{/if}{$n}{$f ? "F" : ""},{/for}', '2,3,'),
            'for, break on the first' => array(
                $for . '{if $n == 1}{break}{/if}' . $it . '{/for}' . $after, '<0,1,0>'),
            'for, break in the middle' => array(
                $for . '{if $n == 2}{break}{/if}' . $it . '{/for}' . $after, '[0F]<1,0,0>'),
            'for, continue then break' => array(
                $for . '{if $n == 1}{continue}{/if}{if $n == 2}{break}{/if}' . $it . '{/for}' . $after, '<1,0,0>'),
            'for, step' => array(
                '{for $n = 1 to=7 step=3 index=$i first=$f last=$l}{if $n == 1}{continue}{/if}' . $it . '{/for}' . $after,
                '[1][2L]<3,0,1>'),
            'for, run-time step' => array(
                '{set $s = -1}{for $n = 3 to=1 step=$s index=$i first=$f last=$l}{if $n == 3}{continue}{/if}' . $it
                . '{/for}' . $after, '[1][2L]<3,0,1>'),
            'for, nested, continue in the inner loop' => array(
                '{for $a = 1 to=2 index=$i first=$f}{for $b = 1 to=3 index=$j first=$g}{if $b == 1}{continue}{/if}'
                . '[{$i}{$j}{$f ? "F" : ""}{$g ? "G" : ""}]{/for}{/for}({$i},{$j})',
                '[01F][02F][11][12](2,3)'),
            'for, foreach in for' => array(
                '{for $a = 1 to=2 first=$f}{foreach $list as $c index=$j}{if $c == "a"}{continue}{/if}'
                . '[{$j}{$f ? "F" : ""}]{/foreach}{/for}', '[1F][2F][1][2]'),
            'for, forelse, the loop ran' => array(
                '{for $n = 1 to=5 step=2 first=$f}{$f ? "F" : "-"}{forelse}E{/for}<{$f ? 1 : 0}>', 'F--<0>'),
            'for, forelse, continue' => array(
                '{for $n = 1 to=3 index=$i first=$f}{if $n == 1}{continue}{/if}[{$i}{$f ? "F" : ""}]{forelse}E{/for}'
                . '<{$i},{$f ? 1 : 0}>', '[1][2]<3,0>'),
            'for, forelse branch' => array(
                '{for $n = 3 to=1 index=$i first=$f}x{forelse}E{/for}', 'E'),
        );
    }

    /**
     * @dataProvider providerLoops
     */
    public function testLoop(string $code, string $expected)
    {
        $this->assertSame($expected, $this->render($code));
    }

    /**
     * @dataProvider providerLoops
     */
    public function testLoopUnderForceVerify(string $code, string $expected)
    {
        $this->assertSame($expected, $this->render($code, \pbFenom::FORCE_VERIFY));
    }

    /**
     * {include} inside the loop, also inlined by FORCE_INCLUDE: the nested template
     * reads the current values and its writes do not reach the parent (T07).
     */
    public static function providerInclude(): array
    {
        $leak = '{set $i = 99}{set $f = true}{set $l = true}';
        $out  = '[{$i}{$f ? "F" : ""}{$l ? "L" : ""}]';
        return array(
            'foreach, include reads' => array(
                '{foreach $list as $v index=$i first=$f last=$l}{if $v == "a"}{continue}{/if}{include "show.tpl"}'
                . '{/foreach}', '', '(1)(2L)'),
            'foreach, include writes' => array(
                '{foreach $list as $v index=$i first=$f last=$l}{include "child.tpl"}{if $v == "b"}{continue}{/if}'
                . $out . '{/foreach}{include "child.tpl"}<{$i},{$f ? 1 : 0},{$l ? 1 : 0}>',
                $leak, '[0F][2L]<3,0,1>'),
            'foreach, include writes, break' => array(
                '{foreach $list as $v index=$i first=$f last=$l}{if $v == "a"}{continue}{/if}{include "child.tpl"}'
                . '{if $v == "b"}{break}{/if}' . $out . '{/foreach}{include "child.tpl"}<{$i},{$f ? 1 : 0},{$l ? 1 : 0}>',
                $leak, '<1,0,0>'),
            'foreach, nested, include in the inner loop' => array(
                '{foreach $pair as $r index=$i first=$f}{foreach $list as $c index=$j last=$l}{if $c == "a"}{continue}{/if}'
                . '{include "child.tpl"}[{$i}{$j}{$f ? "F" : ""}{$l ? "L" : ""}]{/foreach}{/foreach}',
                $leak . '{set $j = 77}', '[01F][02FL][11][12L]'),
            'foreach, foreachelse' => array(
                '{foreach $list as $v index=$i first=$f last=$l}{if $v == "a"}{continue}{/if}{include "child.tpl"}'
                . $out . '{foreachelse}E{/foreach}{include "child.tpl"}<{$i}>', $leak, '[1][2L]<3>'),
            'for, include reads' => array(
                '{for $n = 1 to=3 index=$i first=$f last=$l}{if $n == 1}{continue}{/if}{include "show.tpl"}{/for}',
                '', '(1)(2L)'),
        );
    }

    /**
     * @dataProvider providerInclude
     */
    public function testInclude(string $code, string $child, string $expected)
    {
        $this->assertSame($expected, $this->render($code, 0, $child));
        $this->assertSame($expected, $this->render($code, \pbFenom::FORCE_INCLUDE, $child));
        $this->assertSame($expected, $this->render($code, \pbFenom::FORCE_INCLUDE | \pbFenom::FORCE_VERIFY, $child));
    }

    /**
     * The same template inlined twice (FORCE_INCLUDE) or a loop in a macro called
     * twice must still compile: the generated code has no labels or other names that
     * may be declared only once.
     */
    public function testInlinedTwice()
    {
        $loop = '{foreach $list as $v index=$i first=$f}{if $v == "a"}{continue}{/if}{if $v == "c"}{break}{/if}'
            . '[{$i}{$f ? "F" : ""}]{/foreach}';
        file_put_contents($this->sandbox . '/tpl/loop.tpl', $loop);
        $code = '{include "loop.tpl"}{include "loop.tpl"}';
        $this->assertSame('[1][1]', $this->render($code, \pbFenom::FORCE_INCLUDE));
        $this->assertSame('[1][1]', $this->render($code));
        $macro = '{macro m($list)}' . $loop . '{/macro}{macro.m list=$list}{macro.m list=$list}';
        $this->assertSame('[1][1]', $this->render($macro));
    }

    /**
     * index= and first= are advanced at the start of the next iteration and once
     * after a loop that was not left by {break}; {continue} stays a plain continue.
     * A loop without index/first (last= alone, or no properties) compiles as before.
     */
    public function testCode()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');

        $body = $fenom->compileCode('{foreach $list as $v index=$i first=$f}{continue}{break}{/foreach}')->getBody();
        $this->assertMatchesRegularExpression(
            '/(\$t\w+) = false; foreach\(\$var\["list"\] as \$t\w+\) \{ if\(\1\) \{ (\$t\w+_index)\+\+; '
            . '(\$t\w+_first) && \(\3 = false \); \} else \{ \1 = true; \}/',
            $body
        );
        $this->assertMatchesRegularExpression('/ continue; /', $body);
        $this->assertMatchesRegularExpression('/ \$t\w+ = false; break; /', $body);
        $this->assertMatchesRegularExpression(
            '/\} if\(\$t\w+\) \{ \$t\w+_index\+\+; \$t\w+_first && \(\$t\w+_first = false \); \} unset\(/',
            $body
        );

        foreach (array(
            '{foreach $list as $v last=$l}{continue}{break}{/foreach}',
            '{foreach $list as $v}{continue}{break}{/foreach}',
        ) as $code) {
            $body = $fenom->compileCode($code)->getBody();
            $this->assertStringNotContainsString('= true; }', $body, $code);
            $this->assertMatchesRegularExpression('/ continue; .* break; /s', $body, $code);
            $this->assertDoesNotMatchRegularExpression('/= false; break;/', $body, $code);
        }

        $body = $fenom->compileCode('{for $n = 1 to=3 index=$i first=$f}{continue}{/for}')->getBody();
        $this->assertStringContainsString(
            'for($var["i"] = 0, $var["n"]=1; $var["n"] <= 3;$var["i"]++, $var["f"] = false, $var["n"]+=1)',
            $body
        );
    }
}
