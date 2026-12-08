<?php

namespace pbFenom;

use pbFenom;

/**
 * Dependencies are transitive: a template that compiles in code of another template
 * ({import}, {use}, {extends}, {insert}, {include} under FORCE_INCLUDE, an array chain)
 * also depends on every template that one compiled in. addDepend() used to record the
 * donor alone, so with `a.tpl` {import "b.tpl"} and `b.tpl` {import "c.tpl"} an edit of
 * `c.tpl` was never seen by `a.tpl` under AUTO_RELOAD — neither in the instance that
 * holds it nor by a new instance that loads its artifact from the compile directory.
 *
 * Every chain is checked with an edit of each template below the root. Sources get an
 * explicit old mtime; an edit gets a newer one, so no test waits for the clock.
 * PHP warnings and notices are turned into exceptions (see noWarnings()).
 */
class TransitiveDependsTest extends TestCase
{
    private string $sandbox = '';
    private int $t0 = 0;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_depends_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/other', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
        $this->t0 = time() - 1000;
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function noWarnings(callable $fn): mixed
    {
        set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $errno)) {
                return false; // silenced with @
            }
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    /** A new instance on the shared directories; `o:` is a second provider. */
    private function fenom(int $options): pbFenom
    {
        $fenom = pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options | pbFenom::AUTO_RELOAD);
        $fenom->addProvider('o', new Provider($this->sandbox . '/other'));
        return $fenom;
    }

    private function put(string $name, string $code, int $mtime): void
    {
        $path = str_starts_with($name, 'o:')
            ? $this->sandbox . '/other/' . substr($name, 2)
            : $this->sandbox . '/tpl/' . $name;
        file_put_contents($path, $code);
        touch($path, $mtime);
    }

    /** @param array<string, string> $files */
    private function putAll(array $files): void
    {
        foreach ($files as $name => $code) {
            $this->put($name, $code, $this->t0);
        }
    }

    private function edit(string $name, string $code): void
    {
        $this->put($name, $code, $this->t0 + 500);
        clearstatcache();
    }

    /** @return string[] sorted `scm:name` (just `name` for the default provider) */
    private static function depends(Render $tpl): array
    {
        $list = [];
        foreach ($tpl->getDepends() as $scm => $templates) {
            foreach ($templates as $name => $time) {
                $list[] = ($scm === '' ? '' : $scm . ':') . $name;
            }
        }
        sort($list);
        return $list;
    }

    /**
     * Chains of at least three levels. `edits` maps a template to its new source and the
     * output of the root after that edit.
     */
    private static function chains(): array
    {
        return [
            'import' => [
                'files'   => [
                    'a.tpl' => '{import "b.tpl" as b}[{b.m}]',
                    'b.tpl' => '{import "c.tpl" as c}{macro m}b{c.m}{/macro}',
                    'c.tpl' => '{import "d.tpl" as d}{macro m}c{d.m}{/macro}',
                    'd.tpl' => '{macro m}d{/macro}',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '[bcd]',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['{import "c.tpl" as c}{macro m}B{c.m}{/macro}', '[Bcd]'],
                    'c.tpl' => ['{import "d.tpl" as d}{macro m}C{d.m}{/macro}', '[bCd]'],
                    'd.tpl' => ['{macro m}D{/macro}', '[bcD]'],
                ],
            ],
            'use' => [
                'files'   => [
                    'a.tpl'    => '{extends "base.tpl"}{use "b.tpl"}',
                    'base.tpl' => '<{block "x"}-{/block}|{block "y"}-{/block}>',
                    'b.tpl'    => '{use "c.tpl"}{block "x"}b{/block}',
                    'c.tpl'    => '{block "y"}c{/block}',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '<b|c>',
                'depends' => ['a.tpl', 'b.tpl', 'base.tpl', 'c.tpl'],
                'edits'   => [
                    'base.tpl' => ['[{block "x"}-{/block}|{block "y"}-{/block}]', '[b|c]'],
                    'b.tpl'    => ['{use "c.tpl"}{block "x"}B{/block}', '<B|c>'],
                    'c.tpl'    => ['{block "y"}C{/block}', '<b|C>'],
                ],
            ],
            'extends' => [
                'files'   => [
                    'a.tpl' => '{extends "b.tpl"}{block "x"}a{parent}{/block}',
                    'b.tpl' => '{extends "c.tpl"}{block "x"}b{parent}{/block}',
                    'c.tpl' => '{extends "d.tpl"}{block "x"}c{parent}{/block}',
                    'd.tpl' => '<{block "x"}d{/block}>',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '<abcd>',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['{extends "c.tpl"}{block "x"}B{parent}{/block}', '<aBcd>'],
                    'c.tpl' => ['{extends "d.tpl"}{block "x"}C{parent}{/block}', '<abCd>'],
                    'd.tpl' => ['[{block "x"}d{/block}]', '[abcd]'],
                ],
            ],
            'array chain' => [
                'files'   => [
                    'a.tpl' => '{block "x"}a{parent}{/block}',
                    'b.tpl' => '{import "c.tpl" as c}<{block "x"}b{c.m}{/block}>',
                    'c.tpl' => '{import "d.tpl" as d}{macro m}c{d.m}{/macro}',
                    'd.tpl' => '{macro m}d{/macro}',
                ],
                'root'    => ['a.tpl', 'b.tpl'],
                'options' => 0,
                'before'  => '<abcd>',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['{import "c.tpl" as c}[{block "x"}b{c.m}{/block}]', '[abcd]'],
                    'c.tpl' => ['{import "d.tpl" as d}{macro m}C{d.m}{/macro}', '<abCd>'],
                    'd.tpl' => ['{macro m}D{/macro}', '<abcD>'],
                ],
            ],
            'insert' => [
                'files'   => [
                    'a.tpl' => '[{insert "b.tpl"}]',
                    'b.tpl' => 'b{insert "c.tpl"}',
                    'c.tpl' => 'c{insert "d.tpl"}',
                    'd.tpl' => 'd',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '[bcd]',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['B{insert "c.tpl"}', '[Bcd]'],
                    'c.tpl' => ['C{insert "d.tpl"}', '[bCd]'],
                    'd.tpl' => ['D', '[bcD]'],
                ],
            ],
            'force_include' => [
                'files'   => [
                    'a.tpl' => '[{include "b.tpl"}]',
                    'b.tpl' => 'b{include "c.tpl"}',
                    'c.tpl' => 'c{include "d.tpl"}',
                    'd.tpl' => 'd',
                ],
                'root'    => 'a.tpl',
                'options' => pbFenom::FORCE_INCLUDE,
                'before'  => '[bcd]',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['B{include "c.tpl"}', '[Bcd]'],
                    'c.tpl' => ['C{include "d.tpl"}', '[bCd]'],
                    'd.tpl' => ['D', '[bcD]'],
                ],
            ],
            // c.tpl includes the root again: FORCE_INCLUDE leaves that one to run time
            'force_include cycle' => [
                'files'   => [
                    'a.tpl' => '[{include "b.tpl"}]',
                    'b.tpl' => 'b{include "c.tpl"}',
                    'c.tpl' => 'c{if 0}{include "a.tpl"}{/if}',
                ],
                'root'    => 'a.tpl',
                'options' => pbFenom::FORCE_INCLUDE,
                'before'  => '[bc]',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl'],
                'edits'   => [
                    'b.tpl' => ['B{include "c.tpl"}', '[Bc]'],
                    'c.tpl' => ['C{if 0}{include "a.tpl"}{/if}', '[bC]'],
                ],
            ],
            // {extends} -> {import} -> {insert} -> {include} under FORCE_INCLUDE
            'mixed' => [
                'files'   => [
                    'a.tpl' => '{extends "b.tpl"}',
                    'b.tpl' => '{import "c.tpl" as c}<{block "x"}{c.m}{/block}>',
                    'c.tpl' => '{macro m}{insert "d.tpl"}{/macro}',
                    'd.tpl' => 'd{include "e.tpl"}',
                    'e.tpl' => 'e',
                ],
                'root'    => 'a.tpl',
                'options' => pbFenom::FORCE_INCLUDE,
                'before'  => '<de>',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl', 'e.tpl'],
                'edits'   => [
                    'b.tpl' => ['{import "c.tpl" as c}[{block "x"}{c.m}{/block}]', '[de]'],
                    'c.tpl' => ['{macro m}C{insert "d.tpl"}{/macro}', '<Cde>'],
                    'd.tpl' => ['D{include "e.tpl"}', '<De>'],
                    'e.tpl' => ['E', '<dE>'],
                ],
            ],
            'use then import' => [
                'files'   => [
                    'a.tpl'    => '{extends "base.tpl"}{use "b.tpl"}',
                    'base.tpl' => '<{block "x"}-{/block}>',
                    'b.tpl'    => '{import "c.tpl" as c}{block "x"}b{c.m}{/block}',
                    'c.tpl'    => '{macro m}c{/macro}',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '<bc>',
                'depends' => ['a.tpl', 'b.tpl', 'base.tpl', 'c.tpl'],
                'edits'   => [
                    'b.tpl' => ['{import "c.tpl" as c}{block "x"}B{c.m}{/block}', '<Bc>'],
                    'c.tpl' => ['{macro m}C{/macro}', '<bC>'],
                ],
            ],
            // dependencies of another provider keep their scheme, in both directions
            'two providers' => [
                'files'   => [
                    'a.tpl'   => '[{insert "o:b.tpl"}]',
                    'o:b.tpl' => 'b{import "c.tpl" as c}{c.m}',
                    'c.tpl'   => '{macro m}c{insert "o:d.tpl"}{/macro}',
                    'o:d.tpl' => 'd',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '[bcd]',
                'depends' => ['a.tpl', 'c.tpl', 'o:b.tpl', 'o:d.tpl'],
                'edits'   => [
                    'o:b.tpl' => ['B{import "c.tpl" as c}{c.m}', '[Bcd]'],
                    'c.tpl'   => ['{macro m}C{insert "o:d.tpl"}{/macro}', '[bCd]'],
                    'o:d.tpl' => ['D', '[bcD]'],
                ],
            ],
            // d.tpl is reached twice and recorded once
            'diamond' => [
                'files'   => [
                    'a.tpl' => '{import "b.tpl" as b}{import "c.tpl" as c}[{b.m}{c.m}]',
                    'b.tpl' => '{import "d.tpl" as d}{macro m}b{d.m}{/macro}',
                    'c.tpl' => '{import "d.tpl" as d}{macro m}c{d.m}{/macro}',
                    'd.tpl' => '{macro m}d{/macro}',
                ],
                'root'    => 'a.tpl',
                'options' => 0,
                'before'  => '[bdcd]',
                'depends' => ['a.tpl', 'b.tpl', 'c.tpl', 'd.tpl'],
                'edits'   => [
                    'b.tpl' => ['{import "d.tpl" as d}{macro m}B{d.m}{/macro}', '[Bdcd]'],
                    'c.tpl' => ['{import "d.tpl" as d}{macro m}C{d.m}{/macro}', '[bdCd]'],
                    'd.tpl' => ['{macro m}D{/macro}', '[bDcD]'],
                ],
            ],
        ];
    }

    public static function providerEdits(): array
    {
        $cases = [];
        foreach (self::chains() as $label => $chain) {
            foreach ($chain['edits'] as $name => [$code, $after]) {
                $cases[$label . ', ' . $name . ' edited'] = [
                    $chain['files'], $chain['root'], $chain['options'], $chain['before'],
                    $chain['depends'], $name, $code, $after,
                ];
            }
        }
        return $cases;
    }

    /**
     * The instance that compiled the root keeps it in memory: an edit anywhere down the
     * chain makes it invalid and the next fetch() compiles it again.
     *
     * @dataProvider providerEdits
     */
    public function testSameInstance(
        array $files, string|array $root, int $options, string $before,
        array $depends, string $edited, string $code, string $after
    ): void {
        $this->putAll($files);
        $fenom = $this->fenom($options);
        $tpl   = $fenom->getTemplate($root);
        $this->assertSame($before, $this->noWarnings(fn() => $tpl->fetch([])));
        $this->assertSame($depends, self::depends($tpl));
        $this->assertTrue($tpl->isValid());
        $this->assertSame($tpl, $fenom->getTemplate($root));

        $this->edit($edited, $code);
        $this->assertFalse($tpl->isValid(), "$edited is not a dependency of the root");
        $fresh = $fenom->getTemplate($root);
        $this->assertNotSame($tpl, $fresh);
        $this->assertSame($after, $this->noWarnings(fn() => $fresh->fetch([])));
        $this->assertTrue($fresh->isValid());
        $this->assertSame($depends, self::depends($fresh));
    }

    /**
     * A new instance loads the root from its artifact: the dependencies written there
     * must cover the whole chain.
     *
     * @dataProvider providerEdits
     */
    public function testNewInstanceFromCache(
        array $files, string|array $root, int $options, string $before,
        array $depends, string $edited, string $code, string $after
    ): void {
        $this->putAll($files);
        $this->assertSame($before, $this->noWarnings(fn() => $this->fenom($options)->fetch($root)));

        $cached = $this->fenom($options)->getTemplate($root);
        $this->assertNotInstanceOf(Template::class, $cached, 'loaded from the compile directory');
        $this->assertSame($depends, self::depends($cached));
        $this->assertTrue($cached->isValid());

        $this->edit($edited, $code);
        $this->assertFalse($cached->isValid(), "$edited is not a dependency of the cached root");
        $this->assertSame($after, $this->noWarnings(fn() => $this->fenom($options)->fetch($root)));

        // the artifact written again is valid and serves the new output
        $again = $this->fenom($options)->getTemplate($root);
        $this->assertNotInstanceOf(Template::class, $again);
        $this->assertTrue($again->isValid());
        $this->assertSame($depends, self::depends($again));
        $this->assertSame($after, $this->noWarnings(fn() => $again->fetch([])));
    }

    /**
     * {include} without FORCE_INCLUDE stays a run-time call: the included template is
     * checked when it is rendered and is not a dependency of the caller.
     */
    public function testRunTimeIncludeIsNotADependency(): void
    {
        $this->putAll([
            'a.tpl' => '[{include "b.tpl"}]',
            'b.tpl' => 'b{insert "c.tpl"}',
            'c.tpl' => 'c',
        ]);
        $fenom = $this->fenom(0);
        $tpl   = $fenom->getTemplate('a.tpl');
        $this->assertSame('[bc]', $tpl->fetch([]));
        $this->assertSame(['a.tpl'], self::depends($tpl));
        $this->assertSame(['b.tpl', 'c.tpl'], self::depends($fenom->getTemplate('b.tpl')));

        $this->edit('c.tpl', 'C');
        $this->assertTrue($tpl->isValid());
        $this->assertSame('[bC]', $fenom->fetch('a.tpl'));
        $this->assertSame('[bC]', $this->fenom(0)->fetch('a.tpl'));
    }

    /**
     * An unchanged chain does not invalidate itself: a new instance keeps serving the
     * artifact, with every dependency recorded at its own mtime.
     */
    public function testUnchangedChainStaysValid(): void
    {
        $this->putAll([
            'a.tpl' => '{import "b.tpl" as b}{b.m}',
            'b.tpl' => '{import "c.tpl" as c}{macro m}b{c.m}{/macro}',
            'c.tpl' => '{macro m}c{/macro}',
        ]);
        $this->put('c.tpl', '{macro m}c{/macro}', $this->t0 - 300);
        $this->assertSame('bc', $this->fenom(0)->fetch('a.tpl'));
        $artifacts = glob($this->sandbox . '/cache/*');
        $this->assertCount(1, $artifacts);
        $written = filemtime($artifacts[0]);
        touch($artifacts[0], $written - 50);
        clearstatcache();

        $cached  = $this->fenom(0)->getTemplate('a.tpl');
        $depends = $cached->getDepends();
        $this->assertSame([''], array_keys($depends));
        $times = array_map('floatval', $depends['']);
        ksort($times);
        $this->assertSame(
            ['a.tpl' => (float)$this->t0, 'b.tpl' => (float)$this->t0, 'c.tpl' => (float)($this->t0 - 300)],
            $times
        );
        $this->assertTrue($cached->isValid());
        $this->assertSame('bc', $cached->fetch([]));
        clearstatcache();
        $this->assertSame($written - 50, filemtime($artifacts[0]), 'not compiled again');
    }
}
