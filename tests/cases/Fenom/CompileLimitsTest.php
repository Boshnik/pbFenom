<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * Compile-time denial of service.
 *
 * A non-recursive {macro} is inlined into the body verbatim, so a few hundred bytes of
 * nested macros grew without bound: 8 levels of 10 calls each wanted more than a
 * gigabyte and killed PHP with "Allowed memory size exhausted", the sandbox preset
 * included. pbFenom::$max_compiled_size now caps the compiled code a template may hold.
 *
 * {import} loaded its donor around pbFenom::compile() and its nesting counter, so a
 * cyclic or self {import} ended in "Maximum call stack size reached", a fatal error
 * nothing can catch.
 *
 * The cases that used to take PHP down run in a child process with a memory limit, so a
 * regression fails the test instead of the whole PHPUnit run.
 */
class CompileLimitsTest extends TestCase
{
    private const DEFAULT_LIMIT = 2_097_152;

    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_limits_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        if (property_exists(pbFenom::class, 'max_compiled_size')) {
            pbFenom::$max_compiled_size = self::DEFAULT_LIMIT;
        }
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    /**
     * $levels nested macros, each one calling the previous $calls times, and one call
     * of the outermost: the body ends up with $calls ** ($levels - 1) copies of m1.
     */
    private static function macroBomb(int $levels, int $calls, bool $call = true): string
    {
        $src = '{macro m1}<b>x</b>{/macro}';
        for ($i = 2; $i <= $levels; $i++) {
            $src .= "{macro m$i}" . str_repeat('{macro.m' . ($i - 1) . '}', $calls) . '{/macro}';
        }
        return $call ? $src . "{macro.m$levels}" : $src;
    }

    private function put(string $name, string $code): void
    {
        file_put_contents($this->sandbox . '/tpl/' . $name, $code);
    }

    private function sandboxFenom(int|array $options = 0): pbFenom
    {
        return pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
    }

    /**
     * fetch() $name in a separate PHP process limited to 128 MB.
     *
     * @return array{class: ?string, message: string, time: float, peak: int}
     */
    private function fetchInChild(string $name, int|array $options): array
    {
        $script = $this->sandbox . '/child.php';
        file_put_contents($script, '<?php
require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
$dir   = ' . var_export($this->sandbox, true) . ';
$fenom = \pbFenom::factory($dir . "/tpl", $dir . "/cache", ' . var_export($options, true) . ');
$start = microtime(true);
try {
    $out = $fenom->fetch(' . var_export($name, true) . ', ["x" => 1]);
    $res = ["class" => null, "message" => "rendered " . strlen($out) . " bytes"];
} catch (\Throwable $e) {
    $res = ["class" => get_class($e), "message" => $e->getMessage()];
}
$res["time"] = microtime(true) - $start;
$res["peak"] = memory_get_peak_usage();
echo "\n", json_encode($res);
');
        $out = (string)shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -d display_errors=1 '
            . escapeshellarg($script) . ' 2>&1'
        );
        $lines = explode("\n", trim($out));
        $res   = json_decode((string)end($lines), true);
        $this->assertIsArray($res, "The child process died: " . substr($out, 0, 500));
        return $res;
    }

    private function assertTooBig(callable $compile, string $where = ''): void
    {
        try {
            $compile();
        } catch (CompileException $e) {
            $this->assertSame(CompileException::class, get_class($e), $e->getMessage());
            $this->assertStringStartsWith('Compiled template exceeds maximum size', $e->getMessage());
            if ($where !== '') {
                $this->assertStringContainsString($where, $e->getMessage());
            }
            return;
        }
        $this->fail('The template must be refused as too big');
    }

    /* ------------------------------------------------------------ macro bomb */

    public function testDefaultLimit()
    {
        $this->assertSame(self::DEFAULT_LIMIT, pbFenom::$max_compiled_size);
    }

    /**
     * The acceptance case: 8 levels x 10 calls under the sandbox preset. It used to die
     * with "Allowed memory size exhausted"; now it is an ordinary CompileException, fast,
     * in a few megabytes, and nothing is written to the compile directory.
     */
    public function testMacroBombIsRefusedQuickly()
    {
        $this->put('bomb.tpl', self::macroBomb(8, 10));

        $res = $this->fetchInChild('bomb.tpl', array('sandbox' => true));

        $this->assertSame(CompileException::class, $res['class'], $res['message']);
        $this->assertStringStartsWith('Compiled template exceeds maximum size', $res['message']);
        $this->assertStringContainsString('bomb.tpl line', $res['message']);
        $this->assertLessThan(0.1, $res['time']);
        $this->assertLessThan(16 * 1024 * 1024, $res['peak']);
        $this->assertSame(array(), glob($this->sandbox . '/cache/*'));
    }

    public function testSmallMacroBombIsRefusedOverTheLimit()
    {
        pbFenom::$max_compiled_size = 8192;
        // 4 x 5 grows 250 bytes of source to about 19 KB
        $this->assertTooBig(
            fn() => $this->fenom->compileCode(self::macroBomb(4, 5), 'small_bomb.tpl'),
            'small_bomb.tpl line '
        );
    }

    /**
     * The definitions grow inside the body before {/macro} cuts them out: a bomb that is
     * never called is refused as well.
     */
    public function testMacroDefinitionsCountWithoutACall()
    {
        pbFenom::$max_compiled_size = 8192;
        $this->assertTooBig(fn() => $this->fenom->compileCode(self::macroBomb(4, 5, false), 'defs.tpl'));
    }

    /**
     * A macro body leaves the body at {/macro} but stays in memory: many small macros
     * each holding a copy of one big macro must not slip under the limit.
     */
    public function testCopiesOfABigMacroAddUp()
    {
        pbFenom::$max_compiled_size = 8192;
        $src = '{macro big}' . str_repeat('x', 3000) . '{/macro}';
        for ($i = 0; $i < 5; $i++) {
            $src .= "{macro copy$i}{macro.big}{/macro}";
        }
        $this->assertTooBig(fn() => $this->fenom->compileCode($src, 'copies.tpl'));
    }

    public function testZeroDisablesTheLimit()
    {
        pbFenom::$max_compiled_size = 0;
        $tpl = $this->fenom->compileCode(self::macroBomb(4, 5), 'unlimited.tpl');
        $this->assertSame(str_repeat('<b>x</b>', 125), $tpl->fetch(array()));
    }

    public function testMacrosWithinTheLimitAreUnchanged()
    {
        $tpl = $this->fenom->compileCode(self::macroBomb(4, 5), 'within.tpl');
        $this->assertSame(str_repeat('<b>x</b>', 125), $tpl->fetch(array()));

        pbFenom::$max_compiled_size = 1_000_000;
        $tpl = $this->fenom->compileCode(self::macroBomb(4, 10), 'within2.tpl');
        $this->assertSame(str_repeat('<b>x</b>', 1000), $tpl->fetch(array()));
    }

    public function testRecursiveMacroIsNotInlined()
    {
        pbFenom::$max_compiled_size = 4096;
        $tpl = $this->fenom->compileCode(
            '{macro count(n)}{$n}{if $n > 0}{macro.count n=$n-1}{/if}{/macro}{macro.count n=20}',
            'recursive.tpl'
        );
        $this->assertSame(implode('', range(20, 0)), $tpl->fetch(array()));
    }

    /**
     * Plain text counts too: the limit is on the compiled template, not on macros.
     */
    public function testPlainTextOverTheLimit()
    {
        pbFenom::$max_compiled_size = 1000;
        $this->assertTooBig(fn() => $this->fenom->compileCode(str_repeat('a', 1001), 'text.tpl'), 'text.tpl line 1');
        $this->assertSame(1000, strlen($this->fenom->compileCode(str_repeat('a', 1000), 'text.tpl')->getBody()));
    }

    /**
     * The counter follows the body exactly: content a block tag wraps in place
     * ({foreach}, {if}, {switch}, {filter}...) is not counted twice, so a template whose
     * compiled body is N bytes compiles with a limit of N and not with N - 1.
     */
    public function testLimitMatchesTheCompiledSize()
    {
        $inner = str_repeat('<p>{$x}</p>', 20);
        $src = '{foreach $list as $k => $v}{foreach $list as $w}{if $v}' . $inner . '{else}-{/if}'
            . '{switch $w}{case 1}one' . $inner . '{case 2, 3}two{default}def{/switch}'
            . '{/foreach}{/foreach}{for $i=1 to=3}{$i}{/for}{filter|upper}abc{$x}{/filter}'
            . '{autoescape true}{$x}{/autoescape}{ignore}{literal}{/ignore}{set $y}' . $inner . '{/set}'
            . '{test_block_function}' . $inner . '{/test_block_function}{block "b"}' . $inner . '{/block}tail';
        // a file, not compileCode(): temporary variables are then named after the template,
        // so every compile gives the same body
        $this->put('exact.tpl', $src);
        $fenom = $this->sandboxFenom();
        $fenom->addBlockFunction('test_block_function', __CLASS__ . '::blockFunction');
        pbFenom::$max_compiled_size = 0;
        $size = strlen($fenom->compile('exact.tpl', false)->getBody());

        pbFenom::$max_compiled_size = $size;
        $this->assertSame($size, strlen($fenom->compile('exact.tpl', false)->getBody()));

        pbFenom::$max_compiled_size = $size - 1;
        $this->assertTooBig(fn() => $fenom->compile('exact.tpl', false));
    }

    /**
     * A block tag nested many times around a big body: counted once, not per level.
     */
    public function testNestedBlocksAreNotCountedPerLevel()
    {
        $src = str_repeat('{if $x}', 10) . str_repeat('y', 6000) . str_repeat('{/if}', 10);
        pbFenom::$max_compiled_size = 8192;
        $this->assertSame(str_repeat('y', 6000), $this->fenom->compileCode($src, 'nested.tpl')->fetch(array('x' => 1)));
    }

    /* ---------------------------------------------- {insert}, FORCE_INCLUDE */

    public function testInsertOverTheLimit()
    {
        $this->put('part.tpl', str_repeat('p', 3000));
        $this->put('insert.tpl', str_repeat('{insert "part.tpl"}', 5));
        pbFenom::$max_compiled_size = 8192;
        $this->assertTooBig(fn() => $this->sandboxFenom()->compile('insert.tpl', false), 'insert.tpl line 1');

        pbFenom::$max_compiled_size = 0;
        $this->assertSame(str_repeat('p', 15000), $this->sandboxFenom()->fetch('insert.tpl', array()));
    }

    public function testForceIncludeOverTheLimit()
    {
        $this->put('part.tpl', str_repeat('p', 3000));
        $this->put('include.tpl', str_repeat('{include "part.tpl"}', 5));
        pbFenom::$max_compiled_size = 8192;
        $this->assertTooBig(
            fn() => $this->sandboxFenom(pbFenom::FORCE_INCLUDE)->compile('include.tpl', false),
            'include.tpl line 1'
        );

        // without FORCE_INCLUDE the part is not inlined
        $this->assertSame(str_repeat('p', 15000), $this->sandboxFenom()->fetch('include.tpl', array()));
    }

    /**
     * {extends}: the child's blocks replace the parent's in place (Tag::replaceContent),
     * so a parent repeating a block grows with the child's block.
     */
    public function testReplacedBlocksCount()
    {
        $this->put('parent.tpl', str_repeat('{block "b"}{/block}', 5));
        $this->put('child.tpl', '{extends "parent.tpl"}{block "b"}' . str_repeat('c', 3000) . '{/block}');
        pbFenom::$max_compiled_size = 8192;
        $this->assertTooBig(fn() => $this->sandboxFenom()->compile('child.tpl', false), 'parent.tpl line 1');

        pbFenom::$max_compiled_size = 0;
        $this->assertSame(str_repeat('c', 15000), $this->sandboxFenom()->fetch('child.tpl', array()));
    }

    /* -------------------------------------------------------------- {import} */

    public static function providerCyclicImport(): array
    {
        return array(
            'a -> b -> a' => array('a.tpl'),
            'self'        => array('self.tpl'),
        );
    }

    /**
     * @dataProvider providerCyclicImport
     */
    public function testCyclicImportIsAborted(string $name)
    {
        $this->put('a.tpl', '{import "b.tpl"}{macro ma}A{/macro}');
        $this->put('b.tpl', '{import "a.tpl"}{macro mb}B{/macro}');
        $this->put('self.tpl', '{import "self.tpl"}{macro ms}S{/macro}');

        $res = $this->fetchInChild($name, 0);

        $this->assertSame(CompileException::class, $res['class'], $res['message']);
        $this->assertStringStartsWith('Template nesting is too deep (32)', $res['message']);
    }

    public function testImportStillWorks()
    {
        $this->put('lib.tpl', '{macro hi(who)}Hi, {$who}!{/macro}{macro bye}Bye{/macro}');
        $this->put('page.tpl', '{import "lib.tpl"}{import [hi] from "lib.tpl" as my}{macro.hi who="A"} {my.hi who="B"} {macro.bye}');
        $this->assertSame('Hi, A! Hi, B! Bye', $this->sandboxFenom()->fetch('page.tpl', array()));
    }

    /**
     * The donor is compiled with the options the importing template was requested with
     * (pbFenom::getTemplate($name, $options)), not just the instance's own.
     */
    public function testImportKeepsTheRequestedOptions()
    {
        $this->put('lib.tpl', '{macro show(v)}{$v}{/macro}{macro php}{$.php.strrev("ab")}{/macro}');
        $this->put('show.tpl', '{import "lib.tpl"}{macro.show v=$v}');
        $this->put('php.tpl', '{import "lib.tpl"}{macro.php}');
        $fenom = $this->sandboxFenom();

        $this->assertSame('<i>', $fenom->fetch('show.tpl', array('v' => '<i>')));
        $this->assertSame('&lt;i&gt;', $fenom->getTemplate('show.tpl', pbFenom::AUTO_ESCAPE)->fetch(array('v' => '<i>')));

        $this->assertSame('ba', $fenom->fetch('php.tpl', array()));
        try {
            $fenom->getTemplate('php.tpl', pbFenom::DENY_PHP_CALLS);
            $this->fail('The imported macro must be compiled with DENY_PHP_CALLS');
        } catch (CompileException $e) {
            $this->assertStringContainsString('lib.tpl', $e->getMessage());
        }
    }
}
