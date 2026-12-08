<?php

namespace pbFenom;

/**
 * {foreach} binds its key and value to local PHP references. A copy of $var made
 * while such a reference is alive shares the referenced element, so a nested
 * template used to write straight into the parent's loop variable. Every case
 * here is checked against upstream Fenom 3.1.0 output.
 */
class LoopScopeTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_loopscope_' . getmypid();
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
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $fenom->addFunction('leak', function ($params, $tpl, $var) {
            $var['row'] = 'LEAK';
            return '';
        });
        $fenom->addFunction('leak_fn', __CLASS__ . '::leakFunction');
        $fenom->addBlockFunction('leak_block', __CLASS__ . '::leakBlock');
        $fenom->addAccessorCallback('leak', function ($name, $tpl, $var) {
            $var['row'] = 'LEAK';
            return '';
        });
        return $fenom->fetch('parent.tpl', array(
            'list'  => array('a', 'b'),
            'empty' => array(),
            'gen'   => (function () {
                yield 'a';
                yield 'b';
            })(),
            'nest'  => array(array('a', 'b'), array('c')),
            'rows'  => array(array('x' => 0), array('x' => 0)),
            'names' => array('child.tpl', 'child.tpl'),
        ));
    }

    /**
     * A function registered by name gets $var by value, as in upstream.
     */
    public static function leakFunction($params, $tpl, $var)
    {
        $var['row'] = 'LEAK';
        return '';
    }

    public static function leakBlock($params, $content, $tpl, $var)
    {
        $var['row'] = 'LEAK';
        return $content;
    }

    /**
     * Nested template writes that must not reach the parent: {include} both as a
     * call and inlined by FORCE_INCLUDE.
     */
    public static function providerInclude(): array
    {
        $leak = '{set $row = "LEAK"}';
        return array(
            'value' => array(
                '{foreach $list as $row}{include "child.tpl"}[{$row}]{/foreach} after={$row}',
                $leak, '[a][b] after=b'),
            'value, include with params' => array(
                '{foreach $list as $row}{include "child.tpl" x=1}[{$row}]{/foreach} after={$row}',
                $leak, '[a][b] after=b'),
            'param named like the loop variable' => array(
                '{foreach $list as $row}{include "child.tpl" row="p"}[{$row}]{/foreach}',
                '<{$row}>{set $row = "LEAK"}', '<p>[a]<p>[b]'),
            'parameter reads the loop variable' => array(
                '{foreach $list as $k => $row}{include "child.tpl" v=$row ~ $k}[{$row}]{/foreach}',
                '<{$v}>{set $row = "LEAK"}', '<a0>[a]<b1>[b]'),
            'name taken from the loop variable' => array(
                '{foreach $names as $row}{include $row}[{$row}]{/foreach}',
                $leak, '[child.tpl][child.tpl]'),
            'key and value' => array(
                '{foreach $list as $k => $row}{include "child.tpl"}[{$k}:{$row}]{/foreach} after={$k}:{$row}',
                '{set $row = "LEAK"}{set $k = "KLEAK"}', '[0:a][1:b] after=1:b'),
            'after the loop' => array(
                '{foreach $list as $row}{/foreach}{include "child.tpl"}[{$row}]',
                $leak, '[b]'),
            'key after the loop' => array(
                '{foreach $list as $k => $row}{/foreach}{include "child.tpl"}[{$k}:{$row}]',
                '{set $row = "LEAK"}{set $k = "KLEAK"}', '[1:b]'),
            'nested loops' => array(
                '{foreach $list as $row}{foreach $list as $cell}{include "child.tpl"}[{$row}{$cell}]{/foreach}'
                . '{include "child.tpl"}<{$row}{$cell}>{/foreach}',
                '{set $row = "L"}{set $cell = "C"}', '[aa][ab]<ab>[ba][bb]<bb>'),
            'nested loops, same name' => array(
                '{foreach $nest as $row}{foreach $row as $row}{include "child.tpl"}[{$row}]{/foreach}'
                . '{include "child.tpl"}<{$row}>{/foreach}',
                '{set $row = "L"}', '[a][b]<b>[c]<c>'),
            'foreachelse, loop ran' => array(
                '{foreach $list as $row}{include "child.tpl"}[{$row}]{foreachelse}e{/foreach}'
                . '{include "child.tpl"}<{$row}>',
                $leak, '[a][b]<b>'),
            'foreachelse branch' => array(
                '{foreach $empty as $row}x{foreachelse}{include "child.tpl"}{/foreach}[{$row ?: "none"}]',
                $leak, '[none]'),
            'break' => array(
                '{foreach $list as $row}{include "child.tpl"}[{$row}]{break}{/foreach}{include "child.tpl"}<{$row}>',
                $leak, '[a]<a>'),
            'continue' => array(
                '{foreach $list as $row}{include "child.tpl"}[{$row}]{continue}{/foreach}{include "child.tpl"}<{$row}>',
                $leak, '[a][b]<b>'),
            'generator source' => array(
                '{foreach $gen as $row}{include "child.tpl"}[{$row}]{/foreach}{include "child.tpl"}<{$row}>',
                $leak, '[a][b]<b>'),
            'index, first, last' => array(
                '{foreach $list as $row index=$i first=$f last=$l}{include "child.tpl"}'
                . '[{$i}{$f ? "F" : ""}{$l ? "L" : ""}{$row}]{/foreach}',
                $leak, '[0Fa][1Lb]'),
            'write to an element of the loop variable' => array(
                '{foreach $rows as $row}{include "child.tpl"}[{$row.x}]{/foreach}',
                '{set $row.x = "LEAK"}', '[0][0]'),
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
        $leak = '{set $row = "LEAK"}';
        return array(
            '$.fetch' => array(
                '{foreach $list as $row}{$.fetch("child.tpl")}[{$row}]{/foreach}', $leak, '[a][b]'),
            '$.fetch with variables' => array(
                '{foreach $list as $row}{$.fetch("child.tpl", ["x" => 1])}[{$row}]{/foreach}', $leak, '[a][b]'),
            'macro call inside the loop' => array(
                '{macro m(a)}{set $row = "LEAK"}{set $a = "A"}{/macro}'
                . '{foreach $list as $row}{macro.m a=$row}[{$row}]{/foreach}', '', '[a][b]'),
            'function with a string callback' => array(
                '{foreach $list as $row}{leak_fn}[{$row}]{/foreach}', '', '[a][b]'),
            'block function with a string callback' => array(
                '{foreach $list as $row}{leak_block}z{/leak_block}[{$row}]{/foreach}', '', 'z[a]z[b]'),
            'accessor callback' => array(
                '{foreach $list as $row}{$.leak}[{$row}]{/foreach}', '', '[a][b]'),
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
     * A closure registered with addFunction() keeps receiving $var by reference
     * (the restored 1.1.0 contract), so it shares the scope exactly as upstream.
     */
    public function testClosureFunctionStillSharesTheScope()
    {
        $this->assertSame('[LEAK][LEAK]', $this->render('{foreach $list as $row}{leak}[{$row}]{/foreach}', ''));
    }

    /**
     * What the parent itself writes to the loop variable is what a later
     * {include} in the same iteration sees.
     */
    public static function providerParentWrites(): array
    {
        return array(
            'set' => array('{foreach $list as $row}{set $row = "P"}{include "child.tpl"}|{/foreach}',
                'c={$row}', 'c=P|c=P|'),
            'set element' => array('{foreach $rows as $row}{$row.x = 1}{include "child.tpl"}|{/foreach}',
                'c={$row.x}', '1c=1|1c=1|'),
            'set key' => array('{foreach $list as $k => $row}{set $k = "K"}{include "child.tpl"}|{/foreach}',
                'c={$k}', 'c=K|c=K|'),
        );
    }

    /**
     * @dataProvider providerParentWrites
     */
    public function testParentWritesReachTheInclude(string $parent, string $child, string $expected)
    {
        $this->assertSame($expected, $this->render($parent, $child));
        $this->assertSame($expected, $this->render($parent, $child, \pbFenom::FORCE_INCLUDE));
    }

    /**
     * {insert} pastes the child into the parent: one scope, as upstream.
     */
    public function testInsertSharesTheScope()
    {
        $this->assertSame('[SHARED][SHARED]',
            $this->render('{foreach $list as $row}{insert "child.tpl"}[{$row}]{/foreach}', '{set $row = "SHARED"}'));
    }

    /**
     * The local references must not outlive the loop.
     */
    public function testLoopReleasesItsLocals()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        foreach (array(
            '{foreach $list as $k => $row}{$row}{/foreach}',
            '{foreach $list as $k => $row}{$row}{foreachelse}-{/foreach}',
        ) as $code) {
            $body = $fenom->compileCode($code)->getBody();
            preg_match_all('/(\$t\w+) = &\$var\["(?:k|row)"\]/', $body, $m);
            $this->assertCount(2, $m[1], $body);
            $this->assertMatchesRegularExpression('/\} unset\(([^)]*)\); \}/', $body, $code);
            preg_match('/\} unset\(([^)]*)\); \}/', $body, $u);
            $unset = array_map('trim', explode(',', $u[1]));
            foreach ($m[1] as $local) {
                $this->assertContains($local, $unset, $code);
            }
        }
    }
}
