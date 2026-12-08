<?php

namespace pbFenom;

/**
 * {foreach ... index=$i first=$f last=$l} binds the template variables to the loop's
 * counters through PHP references. Unlike the key and the value (LoopScopeTest) they
 * were neither aliased nor released, so a copy of $var handed to a nested template
 * shared the counters: a {set $i = 99} there broke the parent's loop and outlived it.
 */
class LoopPropsScopeTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_looppropsscope_' . getmypid();
        Provider::rm($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function render(string $parent, string $child, int $options = 0): string
    {
        file_put_contents($this->sandbox . '/tpl/parent.tpl', $parent);
        file_put_contents($this->sandbox . '/tpl/child.tpl', $child);
        file_put_contents($this->sandbox . '/tpl/show.tpl', '{$idx},{$f ? 1 : 0},{$l ? 1 : 0}|');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $fenom->addFunction('leak_fn', __CLASS__ . '::leakFunction');
        $fenom->addAccessorCallback('leak', function ($name, $tpl, $var) {
            $var['idx'] = 99;
            $var['f'] = $var['l'] = true;
            return '';
        });
        return $fenom->fetch('parent.tpl', array(
            'list'  => array('a', 'b', 'c'),
            'pair'  => array('a', 'b'),
            'map'   => array('x' => 'a', 'y' => 'b'),
            'empty' => array(),
            'gen'   => (function () {
                yield 'a';
                yield 'b';
                yield 'c';
            })(),
        ));
    }

    /**
     * A function registered by name gets $var by value.
     */
    public static function leakFunction($params, $tpl, $var)
    {
        $var['idx'] = 99;
        $var['f'] = $var['l'] = true;
        return '';
    }

    /**
     * Nested template writes that must not reach the parent's index/first/last:
     * {include} both as a call and inlined by FORCE_INCLUDE.
     */
    public static function providerInclude(): array
    {
        $leak = '{set $idx = 99}{set $f = true}{set $l = true}';
        $out  = '[{$idx},{$f ? 1 : 0},{$l ? 1 : 0}]';
        return array(
            'index, first, last' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}' . $out . '{/foreach}',
                $leak, '[0,1,0][1,0,0][2,0,1]'),
            'include with params' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl" x=1}' . $out . '{/foreach}',
                $leak, '[0,1,0][1,0,0][2,0,1]'),
            'two includes per iteration' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}{include "child.tpl"}'
                . $out . '{/foreach}',
                $leak, '[0,1,0][1,0,0][2,0,1]'),
            'with key and value' => array(
                '{foreach $list as $k => $row index=$idx first=$f last=$l}{include "child.tpl"}'
                . '[{$k}:{$row}]' . $out . '{/foreach}',
                $leak . '{set $k = "K"}{set $row = "R"}', '[0:a][0,1,0][1:b][1,0,0][2:c][2,0,1]'),
            'after the loop' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{/foreach}{include "child.tpl"}' . $out,
                $leak, '[3,0,1]'),
            'after the loop, include inside too' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}{/foreach}'
                . '{include "child.tpl"}' . $out,
                $leak, '[3,0,1]'),
            'generator source' => array(
                '{foreach $gen as $row index=$idx first=$f last=$l}{include "child.tpl"}' . $out . '{/foreach}'
                . '{include "child.tpl"}' . $out,
                $leak, '[0,1,0][1,0,0][2,0,1][3,0,1]'),
            'nested loops' => array(
                '{foreach $pair as $r index=$idx first=$f}{foreach $pair as $c index=$j last=$l}'
                . '{include "child.tpl"}[{$idx}{$j}{$f ? "F" : ""}{$l ? "L" : ""}]{/foreach}'
                . '{include "child.tpl"}<{$idx}{$j}{$f ? "F" : ""}{$l ? "L" : ""}>{/foreach}',
                $leak . '{set $j = 77}', '[00F][01FL]<02FL>[10][11L]<12L>'),
            'nested loops, same names' => array(
                '{foreach $pair as $r index=$idx first=$f last=$l}{foreach $list as $c index=$idx first=$f last=$l}'
                . '{include "child.tpl"}[{$idx}{$f ? "F" : ""}{$l ? "L" : ""}]{/foreach}'
                . '{include "child.tpl"}<{$idx}{$f ? "F" : ""}{$l ? "L" : ""}>{/foreach}'
                . '{include "child.tpl"}({$idx}{$f ? "F" : ""}{$l ? "L" : ""})',
                $leak, '[0F][1][2L]<0F>[0F][1][2L]<1L>(2L)'),
            'nested loops, same names, include only after the inner loop' => array(
                '{foreach $pair as $r index=$idx}{foreach $list as $c index=$idx}{/foreach}'
                . '{include "child.tpl"}<{$idx}>{/foreach}({$idx})',
                $leak, '<0><1>(2)'),
            'index named like the value' => array(
                '{foreach $list as $row index=$row}{include "child.tpl"}[{$row}]{/foreach}{include "child.tpl"}<{$row}>',
                '{set $row = "L"}', '[0][1][2]<3>'),
            'index named like the key' => array(
                '{foreach $map as $k => $row index=$k}{include "child.tpl"}[{$k}:{$row}]{/foreach}'
                . '{include "child.tpl"}<{$k}:{$row}>',
                '{set $k = "K"}{set $row = "R"}', '[0:a][1:b]<2:b>'),
            'first and last under one name' => array(
                '{foreach $list as $row first=$f last=$f}{include "child.tpl"}[{$f ? 1 : 0}]{/foreach}',
                '{set $f = 99}', '[0][0][1]'),
            'inner index named like the outer value' => array(
                '{foreach $pair as $row}{foreach $pair as $c index=$row}{include "child.tpl"}[{$row}]{/foreach}'
                . '{include "child.tpl"}<{$row}>{/foreach}({$row})',
                '{set $row = "L"}', '[0][1]<a>[0][1]<b>(b)'),
            'foreachelse, loop ran' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}' . $out
                . '{foreachelse}e{/foreach}{include "child.tpl"}<{$idx}>',
                $leak, '[0,1,0][1,0,0][2,0,1]<3>'),
            'foreachelse branch' => array(
                '{foreach $empty as $row index=$idx first=$f last=$l}x{foreachelse}{include "child.tpl"}{/foreach}'
                . '[{$idx ?: "none"}]',
                $leak, '[none]'),
            'foreachelse inside an outer loop' => array(
                '{foreach $pair as $r index=$idx}{foreach $empty as $c index=$idx}x{foreachelse}'
                . '{include "child.tpl"}e{$idx}{/foreach}{include "child.tpl"}<{$idx}>{/foreach}',
                $leak, 'e0<0>e1<1>'),
            'break' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}' . $out . '{break}{/foreach}'
                . '{include "child.tpl"}' . $out,
                $leak, '[0,1,0][0,1,0]'),
            'continue' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}' . $out . '{continue}{/foreach}'
                . '{include "child.tpl"}' . $out,
                $leak, '[0,1,0][1,0,0][2,0,1][3,0,1]'),
            'continue before the output' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}{if $row == "a"}{continue}{/if}'
                . $out . '{/foreach}{include "child.tpl"}' . $out,
                $leak, '[1,0,0][2,0,1][3,0,1]'),
            'array element as the index' => array(
                '{foreach $list as $row index=$meta.idx}[{$meta.idx}]{/foreach}{include "child.tpl"}<{$meta.idx}>',
                '{set $meta.idx = 99}', '[0][1][2]<3>'),
        );
    }

    /**
     * @dataProvider providerInclude
     */
    public function testIncludeDoesNotWriteIntoTheParent(string $parent, string $child, string $expected)
    {
        $this->assertSame($expected, $this->render($parent, $child));
    }

    /**
     * @dataProvider providerInclude
     */
    public function testForcedIncludeDoesNotWriteIntoTheParent(string $parent, string $child, string $expected)
    {
        $this->assertSame($expected, $this->render($parent, $child, \pbFenom::FORCE_INCLUDE));
    }

    /**
     * Everything else that hands $var to other code by value.
     */
    public static function providerOtherConsumers(): array
    {
        $leak = '{set $idx = 99}{set $f = true}{set $l = true}';
        $out  = '[{$idx},{$f ? 1 : 0},{$l ? 1 : 0}]';
        return array(
            '$.fetch' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{$.fetch("child.tpl")}' . $out . '{/foreach}',
                $leak, '[0,1,0][1,0,0][2,0,1]'),
            '$.fetch with variables' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{$.fetch("child.tpl", ["x" => 1])}' . $out
                . '{/foreach}',
                $leak, '[0,1,0][1,0,0][2,0,1]'),
            '$.fetch after the loop' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{/foreach}{$.fetch("child.tpl")}' . $out,
                $leak, '[3,0,1]'),
            '$.fetch in nested loops, same names' => array(
                '{foreach $pair as $r index=$idx}{foreach $list as $c index=$idx}{$.fetch("child.tpl")}[{$idx}]{/foreach}'
                . '{$.fetch("child.tpl")}<{$idx}>{/foreach}',
                $leak, '[0][1][2]<0>[0][1][2]<1>'),
            'function with a string callback' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{leak_fn}' . $out . '{/foreach}',
                '', '[0,1,0][1,0,0][2,0,1]'),
            'accessor callback' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{$.leak}' . $out . '{/foreach}',
                '', '[0,1,0][1,0,0][2,0,1]'),
        );
    }

    /**
     * @dataProvider providerOtherConsumers
     */
    public function testOtherConsumersDoNotWriteIntoTheParent(string $parent, string $child, string $expected)
    {
        $this->assertSame($expected, $this->render($parent, $child));
    }

    /**
     * The parent itself still reads the current iteration, passes it on, and what it
     * writes to the variable is the loop's counter, as in upstream.
     */
    public static function providerParentSees(): array
    {
        return array(
            'body reads' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{$idx},{$f ? 1 : 0},{$l ? 1 : 0}|{/foreach}',
                '0,1,0|1,0,0|2,0,1|'),
            'include reads' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "show.tpl"}{/foreach}',
                '0,1,0|1,0,0|2,0,1|'),
            'include reads, twice' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{include "show.tpl"}{include "show.tpl"}{/foreach}',
                '0,1,0|0,1,0|1,0,0|1,0,0|2,0,1|2,0,1|'),
            'include reads after the loop' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{/foreach}{include "show.tpl"}',
                '3,0,1|'),
            'include gets them as parameters' => array(
                '{foreach $list as $row index=$i first=$a last=$z}{include "show.tpl" idx=$i f=$a l=$z}{/foreach}',
                '0,1,0|1,0,0|2,0,1|'),
            '$.fetch reads' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{$.fetch("show.tpl")}{/foreach}',
                '0,1,0|1,0,0|2,0,1|'),
            'insert shares the scope' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{insert "show.tpl"}{/foreach}',
                '0,1,0|1,0,0|2,0,1|'),
            'nested loops, outer names in the inner include' => array(
                '{foreach $pair as $r index=$idx first=$f}{foreach $pair as $c last=$l}{include "show.tpl"}{/foreach}{/foreach}',
                '0,1,0|0,1,1|1,0,0|1,0,1|'),
            'parent writes the counter' => array(
                '{foreach $list as $row index=$idx first=$f last=$l}{set $idx = $idx + 10}{include "show.tpl"}{/foreach}',
                '10,1,0|21,0,0|32,0,1|'),
        );
    }

    /**
     * @dataProvider providerParentSees
     */
    public function testParentSeesTheIteration(string $parent, string $expected)
    {
        $this->assertSame($expected, $this->render($parent, ''));
        $this->assertSame($expected, $this->render($parent, '', \pbFenom::FORCE_INCLUDE));
    }

    /**
     * The counters' references must not outlive the loop, also when the property is
     * bound to an array element.
     */
    public function testLoopReleasesItsCounters()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        foreach (array(
            '{foreach $list as $row index=$i first=$f last=$l}{$i}{/foreach}' => 3,
            '{foreach $list as $row index=$i first=$f last=$l}{$i}{foreachelse}-{/foreach}' => 3,
            '{foreach $list as $row index=$meta.i first=$meta.f last=$meta.l}{$meta.i}{/foreach}' => 3,
        ) as $code => $count) {
            $body = $fenom->compileCode($code)->getBody();
            preg_match_all('/= &(\$t\w+_(?:index|first|last))\b/', $body, $m);
            $this->assertCount($count, $m[1], $body);
            preg_match_all('/\} unset\(([^)]*)\); \}/', $body, $u);
            $this->assertNotEmpty($u[1], $code . "\n" . $body);
            $unset = array_map('trim', explode(',', end($u[1])));
            foreach ($m[1] as $local) {
                $this->assertContains($local, $unset, $code . "\n" . $body);
            }
        }
    }
}
