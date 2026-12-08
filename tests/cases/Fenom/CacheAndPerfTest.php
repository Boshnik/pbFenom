<?php

namespace pbFenom;

/**
 * Regression tests for the cache-key signature and the codegen optimisations.
 */
class CacheAndPerfTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_cacheperf_' . getmypid();
        Provider::rm($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0777, true);
        @mkdir($this->sandbox . '/cache', 0777, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fenom(): \pbFenom
    {
        return \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
    }

    /* ------------------------------------------------- cache-key signature */

    /**
     * The cache key was name + option mask only, so two instances sharing a compile
     * directory but registering different modifiers served each other's artifacts.
     */
    public function testInstancesWithDifferentModifiersDoNotShareCache()
    {
        file_put_contents($this->sandbox . '/tpl/m.tpl', '[{$x|mymod}]');

        $a = $this->fenom(); $a->addModifier('mymod', 'strtoupper');
        $b = $this->fenom(); $b->addModifier('mymod', 'strrev');

        $this->assertSame('[ABC]', $a->fetch('m.tpl', array('x' => 'abc')));
        $this->assertSame('[cba]', $b->fetch('m.tpl', array('x' => 'abc')));
        $this->assertCount(2, glob($this->sandbox . '/cache/*.php'));
    }

    public function testSignatureChangesWithRegistryAndCharset()
    {
        $a = $this->fenom();
        $base = $a->getSignature();

        $a->addModifier('extra', 'strrev');
        $this->assertNotSame($base, $a->getSignature(), 'a new modifier must change the signature');

        $b = $this->fenom();
        $this->assertSame($base, $b->getSignature(), 'an identical configuration must match');

        $charset = \pbFenom::$charset;
        try {
            \pbFenom::$charset = 'ISO-8859-1';
            $this->assertNotSame($base, $this->fenom()->getSignature(), 'charset is baked into the artifact');
        } finally {
            \pbFenom::$charset = $charset;
        }
    }

    /**
     * Closures compile to a runtime call_user_func(), so they are not baked into the
     * artifact and must not destabilise the key across processes.
     */
    public function testClosureModifiersDoNotDestabiliseTheSignature()
    {
        $a = $this->fenom(); $a->addModifier('cl', fn($v) => $v);
        $b = $this->fenom(); $b->addModifier('cl', fn($v) => strrev($v));
        $this->assertSame($a->getSignature(), $b->getSignature());
    }

    public static function whoA(): string
    {
        return 'A';
    }

    public static function whoB(): string
    {
        return 'B';
    }

    /**
     * The PHP code of a smart accessor is pasted into the artifact, but only the
     * accessor's name used to reach the signature: both instances printed `site-A`.
     */
    public function testSmartAccessorCodeIsPartOfTheSignature()
    {
        file_put_contents($this->sandbox . '/tpl/acc.tpl', '{$.who}');

        $a = $this->fenom(); $a->addAccessorSmart('who', '"site-A"');
        $b = $this->fenom(); $b->addAccessorSmart('who', '"site-B"');

        $this->assertSame('site-A', $a->fetch('acc.tpl'));
        $this->assertSame('site-B', $b->fetch('acc.tpl'));
        $this->assertCount(2, glob($this->sandbox . '/cache/*.php'));
    }

    /**
     * A string callback of a function is pasted into the artifact as a direct call,
     * but only the tag's name used to reach the signature: both instances printed `A`.
     */
    public function testFunctionCallbackIsPartOfTheSignature()
    {
        file_put_contents($this->sandbox . '/tpl/fn.tpl', '{who}');

        $a = $this->fenom(); $a->addFunction('who', self::class . '::whoA');
        $b = $this->fenom(); $b->addFunction('who', self::class . '::whoB');

        $this->assertSame('A', $a->fetch('fn.tpl'));
        $this->assertSame('B', $b->fetch('fn.tpl'));
        $this->assertCount(2, glob($this->sandbox . '/cache/*.php'));
    }

    /**
     * The DENY_NATIVE_FUNCS whitelist is checked at compile time only, so a strict
     * instance used to run a call compiled by a neighbour that allows it.
     */
    public function testAllowedFunctionsArePartOfTheSignature()
    {
        file_put_contents($this->sandbox . '/tpl/rev.tpl', '{strrev("abc")}');

        $lax = $this->fenom()->setOptions(['disable_native_funcs' => true])->addAllowedFunctions(['strrev']);
        $strict = $this->fenom()->setOptions(['disable_native_funcs' => true]);

        $this->assertSame('cba', $lax->fetch('rev.tpl'));
        $this->expectException(\pbFenom\Error\CompileException::class);
        $strict->fetch('rev.tpl');
    }

    /**
     * Call filters are checked at compile time too.
     */
    public function testCallFiltersArePartOfTheSignature()
    {
        file_put_contents($this->sandbox . '/tpl/call.tpl', '{$.php.strrev("abc")}');

        $lax = $this->fenom()->addCallFilter('str*');
        $strict = $this->fenom()->addCallFilter('foo*');

        $this->assertSame('cba', $lax->fetch('call.tpl'));
        $this->expectException(\pbFenom\Error\CompileException::class);
        $strict->fetch('call.tpl');
    }

    /**
     * These used to change the data the signature is built from without dropping the
     * memoised value, so the first signature computed stuck.
     */
    public function testEveryRegistryChangeResetsTheMemoisedSignature()
    {
        $changes = [
            'addAccessorSmart'    => fn(\pbFenom $f) => $f->addAccessorSmart('who', '"x"'),
            'addAccessorCallback' => fn(\pbFenom $f) => $f->addAccessorCallback('who', 'strrev'),
            'addAllowedFunctions' => fn(\pbFenom $f) => $f->addAllowedFunctions(['strrev']),
            'addCallFilter'       => fn(\pbFenom $f) => $f->addCallFilter('str*'),
        ];
        foreach ($changes as $method => $change) {
            $f = $this->fenom();
            $before = $f->getSignature();
            $change($f);
            $this->assertNotSame($before, $f->getSignature(), "$method must reset the signature");
            $this->assertSame($f->getSignature(), $change($this->fenom())->getSignature(), $method);
        }
    }

    /**
     * Template::out() leaves the charset argument out of htmlspecialchars() when it
     * matches default_charset, so both the static $charset and the ini value shape the
     * artifact — and either can change after the signature was memoised.
     */
    public function testCharsetChangesAfterMemoisationAreSeen()
    {
        $f = $this->fenom();
        $base = $f->getSignature();
        $charset = \pbFenom::$charset;
        $ini = ini_get('default_charset');
        try {
            \pbFenom::$charset = 'ISO-8859-1';
            $this->assertNotSame($base, $f->getSignature(), 'pbFenom::$charset changed after memoisation');
            \pbFenom::$charset = $charset;
            $this->assertSame($base, $f->getSignature());

            ini_set('default_charset', strcasecmp($charset, (string)$ini) === 0 ? 'ISO-8859-1' : $charset);
            $this->assertNotSame($base, $f->getSignature(), 'default_charset changed after memoisation');
        } finally {
            \pbFenom::$charset = $charset;
            ini_set('default_charset', (string)$ini);
        }
        $this->assertSame($base, $f->getSignature());
    }

    /**
     * The same set registered in another order must give the same signature, so
     * identically configured instances keep sharing artifacts.
     */
    public function testSignatureDoesNotDependOnRegistrationOrder()
    {
        $steps = [
            fn(\pbFenom $f) => $f->addModifier('m1', 'strrev'),
            fn(\pbFenom $f) => $f->addModifier('m2', 'strtoupper'),
            fn(\pbFenom $f) => $f->addFunction('f1', self::class . '::whoA'),
            fn(\pbFenom $f) => $f->addFunction('f2', self::class . '::whoB'),
            fn(\pbFenom $f) => $f->addAccessorSmart('a1', '"x"'),
            fn(\pbFenom $f) => $f->addAccessorCallback('a2', 'strrev'),
            fn(\pbFenom $f) => $f->addAllowedFunctions(['strrev', 'ucfirst']),
            fn(\pbFenom $f) => $f->addAllowedFunctions(['lcfirst']),
            fn(\pbFenom $f) => $f->addCallFilter('str*'),
            fn(\pbFenom $f) => $f->addCallFilter('App\\*'),
            fn(\pbFenom $f) => $f->addTest('t1', 'is_null(%s)'),
        ];
        $a = $this->fenom();
        foreach ($steps as $step) {
            $step($a);
        }
        $b = $this->fenom();
        foreach (array_reverse($steps) as $step) {
            $step($b);
        }
        $this->assertSame($a->getSignature(), $b->getSignature());
    }

    /**
     * One configuration with every kind of entry the signature reads: closures, an
     * object-bound compiler, smart and callback accessors, whitelist, call filters.
     */
    public static function configureForSignature(string $dir): \pbFenom
    {
        $f = \pbFenom::factory($dir . '/tpl', $dir . '/cache');
        $f->addModifier('cl', fn($v) => $v);
        $f->addFunction('who', self::class . '::whoA');
        $f->addBlockCompilerSmart('for', new Compiler(), ['break', 'continue'], ['break']);
        $f->addAccessorSmart('who', '"site-A"');
        $f->addAccessorCallback('cb', fn() => 1);
        $f->addAllowedFunctions(['strrev']);
        $f->addCallFilter('str*');
        return $f;
    }

    /**
     * The signature names the artifact on disk, so another process configured the same
     * way must compute the same value.
     */
    public function testSignatureIsStableAcrossProcesses()
    {
        $script = $this->sandbox . '/sig.php';
        file_put_contents(
            $script,
            '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n"
            . 'require_once ' . var_export(dirname(__DIR__, 2) . '/autoload.php', true) . ";\n"
            . 'echo ' . self::class . '::configureForSignature(' . var_export($this->sandbox, true) . ')->getSignature();'
        );
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script));
        $here = self::configureForSignature($this->sandbox)->getSignature();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $here);
        $this->assertSame($here, $out);
    }

    /* ----------------------------------------------------- debug comments */

    public function testDebugCommentsAreOffByDefault()
    {
        $body = $this->fenom()->compileCode('a{$x}b')->getBody();
        $this->assertStringNotContainsString('/*', $body);
    }

    public function testDebugCommentsCanBeEnabled()
    {
        $fenom = \pbFenom::factory(
            $this->sandbox . '/tpl',
            $this->sandbox . '/cache',
            array('debug_comments' => true)
        );
        $body = $fenom->compileCode('a{$x}b')->getBody();
        $this->assertStringContainsString('/*', $body);
        $this->assertStringContainsString('{$x}', $body);
    }

    /**
     * The comment must still survive a tag source containing the comment terminator.
     */
    public function testDebugCommentsEscapeCommentTerminator()
    {
        $fenom = \pbFenom::factory(
            $this->sandbox . '/tpl',
            $this->sandbox . '/cache',
            array('debug_comments' => true, 'force_compile' => true)
        );
        $this->assertSame('aXb', $fenom->compileCode('{$css|replace:"*/":"X"}')->fetch(array('css' => 'a*/b')));
    }

    /* -------------------------------------------------- include memoisation */

    /**
     * {include} with a static name used to re-enter getTemplate() on every iteration.
     */
    public function testStaticIncludeIsResolvedOncePerRender()
    {
        file_put_contents($this->sandbox . '/tpl/leaf.tpl', '<i>{$row}</i>');
        file_put_contents($this->sandbox . '/tpl/loop.tpl',
            '{foreach $rows as $row}{include "leaf.tpl"}{/foreach}');

        $fenom = $this->fenom();
        $body  = $fenom->compile('loop.tpl', false)->getBody();
        $this->assertMatchesRegularExpression('/\?\?=.*getTemplate/', $body, 'the lookup must be memoised');

        $this->assertSame('<i>a</i><i>b</i>', $fenom->fetch('loop.tpl', array('rows' => array('a', 'b'))));
    }

    /**
     * A dynamic name resolves to a different template per iteration and must not be
     * memoised.
     */
    public function testDynamicIncludeIsNotMemoised()
    {
        file_put_contents($this->sandbox . '/tpl/one.tpl', '1');
        file_put_contents($this->sandbox . '/tpl/two.tpl', '2');
        file_put_contents($this->sandbox . '/tpl/dyn.tpl',
            '{foreach $names as $n}{include $n}{/foreach}');

        $fenom = $this->fenom();
        $body  = $fenom->compile('dyn.tpl', false)->getBody();
        $this->assertStringNotContainsString('??=', $body);
        $this->assertSame('12', $fenom->fetch('dyn.tpl', array('names' => array('one.tpl', 'two.tpl'))));
    }

    /* ------------------------------------------------------ AUTO_RELOAD path */

    public function testAutoReloadPicksUpAChangedTemplate()
    {
        $tpl = $this->sandbox . '/tpl/live.tpl';
        file_put_contents($tpl, 'v1:{$x}');
        $fenom = \pbFenom::factory(
            $this->sandbox . '/tpl',
            $this->sandbox . '/cache',
            \pbFenom::AUTO_RELOAD
        );
        $this->assertSame('v1:a', $fenom->fetch('live.tpl', array('x' => 'a')));

        file_put_contents($tpl, 'v2:{$x}');
        touch($tpl, time() + 2);
        clearstatcache(true, $tpl);
        $fenom->flush();

        $this->assertSame('v2:a', $fenom->fetch('live.tpl', array('x' => 'a')));
    }

    /**
     * isValid() now always goes through verify(), which compares each dependency
     * against its own recorded mtime — including the parent of an {extends} chain.
     */
    public function testAutoReloadTracksExtendsDependencies()
    {
        file_put_contents($this->sandbox . '/tpl/b.tpl', '{block "x"}base{/block}');
        file_put_contents($this->sandbox . '/tpl/c.tpl', '{extends "b.tpl"}');
        $fenom = \pbFenom::factory(
            $this->sandbox . '/tpl',
            $this->sandbox . '/cache',
            \pbFenom::AUTO_RELOAD
        );
        $this->assertSame('base', $fenom->fetch('c.tpl', array()));

        file_put_contents($this->sandbox . '/tpl/b.tpl', '{block "x"}changed{/block}');
        touch($this->sandbox . '/tpl/b.tpl', time() + 2);
        clearstatcache();
        $fenom->flush();

        $this->assertSame('changed', $fenom->fetch('c.tpl', array()));
    }

    /* ------------------------------------------- {foreach} variable aliasing */

    /**
     * The loop value is bound to a local *reference*, so the body reads one hash
     * level instead of two while $var[...] stays in sync for everything that
     * observes the context.
     */
    public function testForeachBindsLoopVariableToALocal()
    {
        $body = $this->fenom()->compileCode('{foreach $rows as $row}{$row.n}{/foreach}')->getBody();
        $this->assertMatchesRegularExpression('/\$t\w+ = &\$var\["row"\]/', $body);
        $this->assertStringNotContainsString('$var["row"]["n"]', $body, 'the body should use the local');
    }

    public static function providerAliasSafety(): array
    {
        return array(
            'include still sees $var' => array(
                '{foreach $rows as $row}<i>{include "leaf.tpl"}</i>{/foreach}', '<i>a</i><i>b</i>'),
            'nested loop, same name' => array(
                '{foreach $rows as $row}[{foreach $rows as $row}{$row.n}{/foreach}]{/foreach}', '[ab][ab]'),
            'variable survives the loop' => array(
                '{foreach $rows as $row}{$row.n}{/foreach}|{$row.n}', 'ab|b'),
            'assignment writes through' => array(
                '{foreach $rows as $row}{set $row.n = "X"}{$row.n}{/foreach}', 'XX'),
            'used as an array key' => array(
                '{foreach $rows as $row}{$m[$row.n]}{/foreach}', '12'),
            'string interpolation' => array(
                '{foreach $rows as $row}{"v={$row.n}"}{/foreach}', 'v=av=b'),
            'foreachelse' => array(
                '{foreach $e as $row}{$row.n}{foreachelse}none{/foreach}', 'none'),
            'key and value' => array(
                '{foreach $rows as $k => $row}{$k}{$row.n}{/foreach}', '0a1b'),
            'macro call inside the loop' => array(
                '{macro m(v)}<{$v}>{/macro}{foreach $rows as $row}{macro.m v=$row.n}{/foreach}', '<a><b>'),
            'last= property' => array(
                '{foreach $rows as $row last=$l}{$row.n}{if $l}!{/if}{/foreach}', 'ab!'),
        );
    }

    /**
     * @dataProvider providerAliasSafety
     */
    public function testAliasingKeepsSemantics(string $tpl, string $expected)
    {
        file_put_contents($this->sandbox . '/tpl/leaf.tpl', '{$row.n}');
        $fenom = $this->fenom();
        $vars  = array(
            'rows' => array(array('n' => 'a'), array('n' => 'b')),
            'e'    => array(),
            'm'    => array('a' => 1, 'b' => 2),
        );
        $this->assertSame($expected, $fenom->compileCode($tpl)->fetch($vars));
    }

    /**
     * A recursive macro body becomes its own closure, where an enclosing loop's
     * local does not exist — aliases must be suspended while compiling it.
     */
    public function testRecursiveMacroDefinedInsideALoop()
    {
        $tpl = '{foreach $rows as $row}'
             . '{macro tree(items)}{foreach $items as $i}[{$i.n}{if $i.c}{macro.tree items=$i.c}{/if}]{/foreach}{/macro}'
             . '{macro.tree items=$row.c}{/foreach}';
        $vars = array('rows' => array(array('c' => array(array('n' => 'a', 'c' => array(array('n' => 'b', 'c' => null)))))));
        $this->assertSame('[a[b]]', $this->fenom()->compileCode($tpl)->fetch($vars));
    }
}
