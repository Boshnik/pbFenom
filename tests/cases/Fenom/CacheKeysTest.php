<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * Cache keys: the compiled filename (getCompileName()) and the in-memory slot
 * (getTemplate() / templateExists()).
 *
 * - Source filters change the generated code but were not part of getSignature(), so
 *   two instances sharing a compile directory, one with a filter and one without,
 *   served each other's artifact.
 * - _resetSignature() kept the in-memory cache: once a template was loaded, a later
 *   addModifier(), allowAccessors(), addPreFilter()... on the same instance had no
 *   effect on the next fetch() of it.
 * - The array form of a template name was joined into the key with "." (compile name)
 *   and "," (memory slot), so ['a', 'b'] shared a digest with 'a.b', ['a.b', 'c'] with
 *   ['a', 'b.c'], and a memory slot with the template named 'a,b'.
 */
class CacheKeysTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_cache_keys_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fresh(int $options = 0): \pbFenom
    {
        return \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->sandbox . '/tpl/' . $name, $code);
    }

    /**
     * @return string[] compiled artifacts in the shared directory
     */
    private function artifacts(): array
    {
        return glob($this->sandbox . '/cache/*.php') ?: [];
    }

    public static function upper(Template $tpl, string $text): string
    {
        return strtoupper($text);
    }

    public static function exclaim(Template $tpl, string $text): string
    {
        return str_replace('c', 'c!', $text);
    }

    /* ------------------------------------------------------ filters in the signature */

    public static function providerFilters(): array
    {
        return [
            'pre filter'  => [
                fn(\pbFenom $f) => $f->addPreFilter(fn(Template $tpl, string $src): string => str_replace('abc', 'pre', $src)),
                'pre 1 2',
            ],
            'filter'      => [
                fn(\pbFenom $f) => $f->addFilter(fn(Template $tpl, string $text): string => strtoupper($text)),
                'ABC 1 2',
            ],
            'tag filter'  => [
                fn(\pbFenom $f) => $f->addTagFilter(fn(string $tag, Template $tpl): string => $tag === '$a' ? '$b' : $tag),
                'abc 2 2',
            ],
            'post filter' => [
                fn(\pbFenom $f) => $f->addPostFilter(fn(Template $tpl, string $body): string => $body . ' post'),
                'abc 1 2 post',
            ],
        ];
    }

    /**
     * @dataProvider providerFilters
     */
    public function testFilterResetsTheMemoisedSignature(\Closure $add)
    {
        $fenom = $this->fresh();
        $before = $fenom->getSignature();
        $add($fenom);
        $this->assertNotSame($before, $fenom->getSignature());
        // the same configuration gives the same signature
        $this->assertSame($fenom->getSignature(), $add($this->fresh())->getSignature());
    }

    /**
     * @dataProvider providerFilters
     */
    public function testInstancesWithAndWithoutFilterDoNotShareArtifacts(\Closure $add, string $filtered)
    {
        $this->write('t.tpl', 'abc {$a} {$b}');
        $vars = ['a' => 1, 'b' => 2];

        // the filtered instance compiles first, then the plain one asks for the same name
        $this->assertSame($filtered, $add($this->fresh())->fetch('t.tpl', $vars));
        $this->assertSame('abc 1 2', $this->fresh()->fetch('t.tpl', $vars));
        $this->assertCount(2, $this->artifacts());

        // and the other way round, with a warm directory and fresh instances
        Provider::clean($this->sandbox . '/cache');
        $this->assertSame('abc 1 2', $this->fresh()->fetch('t.tpl', $vars));
        $this->assertSame($filtered, $add($this->fresh())->fetch('t.tpl', $vars));
        $this->assertCount(2, $this->artifacts());
    }

    /**
     * Filters are an ordered list: the same string callbacks in another order give
     * another artifact, while the same order gives the same one.
     */
    public function testFilterOrderIsPartOfTheSignature()
    {
        $this->write('t.tpl', 'abc');
        $first = $this->fresh()->addFilter([self::class, 'upper'])->addFilter([self::class, 'exclaim']);
        $second = $this->fresh()->addFilter([self::class, 'exclaim'])->addFilter([self::class, 'upper']);
        $same = $this->fresh()->addFilter([self::class, 'upper'])->addFilter([self::class, 'exclaim']);

        $this->assertNotSame($first->getSignature(), $second->getSignature());
        $this->assertSame($first->getSignature(), $same->getSignature());
        $this->assertSame('ABC', $first->fetch('t.tpl'));
        $this->assertSame('ABC!', $second->fetch('t.tpl'));
        $this->assertSame('ABC', $same->fetch('t.tpl'));
        $this->assertCount(2, $this->artifacts());
    }

    /* ---------------------------------------------- a change drops the memory cache */

    public function testModifierChangeIsSeenByTheNextFetch()
    {
        $this->write('t.tpl', '{$v|m}');
        $fenom = $this->fresh();
        $fenom->addModifier('m', 'strtoupper');
        $this->assertSame('ABC', $fenom->fetch('t.tpl', ['v' => 'abc']));
        $fenom->addModifier('m', 'strrev');
        $this->assertSame('cba', $fenom->fetch('t.tpl', ['v' => 'abc']));
    }

    public function testFilterChangeIsSeenByTheNextFetch()
    {
        $this->write('t.tpl', 'abc');
        $fenom = $this->fresh();
        $this->assertSame('abc', $fenom->fetch('t.tpl'));
        $fenom->addPreFilter(fn(Template $tpl, string $src): string => strrev($src));
        $this->assertSame('cba', $fenom->fetch('t.tpl'));
    }

    public function testWhitelistChangeIsSeenByTheNextFetch()
    {
        $this->write('f.tpl', '{json_encode($l)}');
        $this->write('a.tpl', '{$.get.x}');
        $fenom = $this->fresh(pbFenom::DENY_NATIVE_FUNCS);
        $this->assertSame('[1]', $fenom->fetch('f.tpl', ['l' => [1]]));
        $this->assertSame('', $fenom->fetch('a.tpl'));

        $fenom->removeAllowedFunctions(['json_encode']);
        $fenom->removeAccessor('get');
        foreach (['f.tpl' => 'Function json_encode not found', 'a.tpl' => 'get'] as $name => $message) {
            try {
                $fenom->fetch($name, ['l' => [1]]);
                $this->fail("$name must not be served from memory after the whitelist change");
            } catch (CompileException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * Dropping the memory cache drops the instance's references only: a Render the
     * caller already holds keeps working, with the code it was compiled with.
     */
    public function testHeldRenderSurvivesTheReset()
    {
        $this->write('t.tpl', '{$v|m}');
        $fenom = $this->fresh();
        $fenom->addModifier('m', 'strtoupper');
        $held = $fenom->getTemplate('t.tpl');
        $this->assertSame('ABC', $held->fetch(['v' => 'abc']));

        $fenom->addModifier('m', 'strrev');
        $this->assertSame('ABC', $held->fetch(['v' => 'abc']));
        $fresh = $fenom->getTemplate('t.tpl');
        $this->assertNotSame($held, $fresh);
        $this->assertSame('cba', $fresh->fetch(['v' => 'abc']));
        $this->assertSame('ABC', $held->fetch(['v' => 'abc']));
    }

    /**
     * A registry change in the middle of a render: the template being rendered goes on
     * with its own code, a template it includes afterwards is loaded under the new
     * configuration.
     */
    public function testResetDuringRenderKeepsTheRenderGoing()
    {
        $this->write('inner.tpl', '[{$v|m}]');
        $this->write('outer.tpl', '{$v|m}{$v|switch}{include "inner.tpl"}{$v|m}');
        $fenom = $this->fresh();
        $fenom->addModifier('m', 'strtoupper');
        $fenom->addModifier('switch', function (string $v) use ($fenom): string {
            $fenom->addModifier('m', 'strrev');
            return '|';
        });
        // inner.tpl is in memory before the change
        $this->assertSame('[ABC]', $fenom->fetch('inner.tpl', ['v' => 'abc']));

        $this->assertSame('ABC|[cba]ABC', $fenom->fetch('outer.tpl', ['v' => 'abc']));
        $this->assertSame('[cba]', $fenom->fetch('inner.tpl', ['v' => 'abc']));
    }

    /* ------------------------------------------------------- array vs string names */

    private static function digest(string $compileName): string
    {
        self::assertMatchesRegularExpression('~\.([0-9a-f]{32})\.php$~D', $compileName);
        preg_match('~\.([0-9a-f]{32})\.php$~D', $compileName, $m);
        return $m[1];
    }

    public function testArrayAndStringNamesHaveDistinctDigests()
    {
        $fenom = $this->fresh();
        $names = [
            "['a', 'b']"   => $fenom->getCompileName(['a', 'b']),
            "'a.b'"        => $fenom->getCompileName('a.b'),
            "['a.b', 'c']" => $fenom->getCompileName(['a.b', 'c']),
            "['a', 'b.c']" => $fenom->getCompileName(['a', 'b.c']),
            "['a']"        => $fenom->getCompileName(['a']),
            "'a'"          => $fenom->getCompileName('a'),
        ];
        $digests = array_map(self::digest(...), $names);
        $this->assertSame(array_values($digests), array_values(array_unique($digests)), var_export($digests, true));
        // the readable part of the name is unchanged
        $this->assertStringStartsWith('a~b.', $names["['a', 'b']"]);
        $this->assertStringStartsWith('a.b.', $names["'a.b'"]);
        // and stable
        $this->assertSame($names["['a', 'b']"], $fenom->getCompileName(['a', 'b']));
        $this->assertSame($names["'a'"], $fenom->getCompileName('a'));
    }

    /**
     * The chain ['a', 'b'] and the template named 'a,b' used to share a memory slot:
     * whichever was loaded first was served for both.
     */
    public function testChainAndCommaNameDoNotShareMemory()
    {
        $this->write('a', 'A{block "x"}a{/block}');
        $this->write('b', 'B{block "x"}b{/block}');
        $this->write('a,b', 'COMMA');

        $fenom = $this->fresh();
        $this->assertSame('COMMA', $fenom->fetch('a,b'));
        $this->assertSame('Ba', $fenom->fetch(['a', 'b']));
        $this->assertSame('COMMA', $fenom->fetch('a,b'));

        $fenom = $this->fresh();
        $this->assertSame('Ba', $fenom->fetch(['a', 'b']));
        $this->assertSame('COMMA', $fenom->fetch('a,b'));
        $this->assertSame('Ba', $fenom->fetch(['a', 'b']));
    }

    /**
     * templateExists() looks at the memory cache first; a loaded chain must not make a
     * missing template of the joined name exist.
     */
    public function testLoadedChainDoesNotMakeTheJoinedNameExist()
    {
        $this->write('a', 'A{block "x"}a{/block}');
        $this->write('b', 'B{block "x"}b{/block}');
        $fenom = $this->fresh();
        $this->assertSame('Ba', $fenom->fetch(['a', 'b']));
        $this->assertFalse($fenom->templateExists('a,b'));
        $this->assertTrue($fenom->templateExists('a'));

        // a loaded name is still found in memory: the provider (no stat cache) no longer
        // sees the file, templateExists() answers from the slot getTemplate() filled
        $this->write('a,b', 'COMMA');
        $fenom = $this->fresh();
        $fenom->getProvider()->setClearCachedStats();
        $this->assertSame('COMMA', $fenom->fetch('a,b'));
        unlink($this->sandbox . '/tpl/a,b');
        $this->assertTrue($fenom->templateExists('a,b'));
        $this->assertFalse($fenom->templateExists('b,a'));
    }

    /**
     * clearAllCompiles() still recognises every artifact by its `.<32 hex>.php` tail.
     */
    public function testClearAllCompilesRemovesArtifactsOfBothForms()
    {
        $this->write('a', 'A{block "x"}a{/block}');
        $this->write('b', 'B{block "x"}b{/block}');
        $fenom = $this->fresh();
        $fenom->fetch('a');
        $fenom->fetch(['a', 'b']);
        $this->assertCount(2, $this->artifacts());
        $fenom->clearAllCompiles();
        $this->assertSame([], $this->artifacts());
    }
}
