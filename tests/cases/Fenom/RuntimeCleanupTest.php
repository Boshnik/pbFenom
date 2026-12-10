<?php

namespace pbFenom;

use pbFenom\Error\TemplateException;

/**
 * Runtime state a render must not leave behind: stale opcache entries after a
 * recompile, and output buffers opened by a template that threw.
 */
class RuntimeCleanupTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_runtime_' . getmypid();
        Provider::rm($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fenom(): \pbFenom
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->addModifier('boom', function ($value) {
            throw new \RuntimeException('boom');
        });
        $fenom->addBlockFunction('wrap', function ($params, $content) {
            return '[' . $content . ']';
        });
        return $fenom;
    }

    private function put(string $name, string $code): void
    {
        file_put_contents($this->sandbox . '/tpl/' . $name, $code);
    }

    /* ------------------------------------------------------------ opcache */

    /**
     * The artifact is replaced with rename(). Without opcache_invalidate() an opcache
     * that does not revalidate keeps serving the old opcodes: after a template edit
     * auto_reload printed the old text and recompiled on every request.
     */
    public function testRecompiledArtifactIsNotServedStaleFromOpcache()
    {
        // JIT is off: with xdebug or another extension that overrides zend_execute_ex()
        // (CI collects coverage) PHP prints "JIT is incompatible ..." into the output
        $flags = ' -d opcache.enable_cli=1 -d opcache.file_update_protection=0'
            . ' -d opcache.validate_timestamps=0 -d opcache.jit=disable -d opcache.jit_buffer_size=0';
        if (!extension_loaded('Zend OPcache')) {
            $flags .= ' -d zend_extension=opcache';
        }
        $php    = escapeshellarg(PHP_BINARY) . $flags;
        $active = shell_exec($php . ' -r ' . escapeshellarg(
            'echo (int)(function_exists("opcache_get_status") && opcache_get_status(false) !== false);'
        ));
        if (trim((string)$active) !== '1') {
            $this->markTestSkipped('opcache is not available to the CLI');
        }

        $script = $this->sandbox . '/opcache.php';
        $dir    = var_export($this->sandbox, true);
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
class CountingFenom extends \pbFenom {
    public static int $compiles = 0;
    public function compile(array|string $tpl, bool $store = true, int $options = 0): \pbFenom\Template {
        self::$compiles++;
        return parent::compile($tpl, $store, $options);
    }
}
$dir = ' . $dir . ';
$request = function () use ($dir) {
    $fenom = CountingFenom::factory($dir . "/tpl", $dir . "/cache", \pbFenom::AUTO_RELOAD);
    return $fenom->fetch("page.tpl", []) . ":" . CountingFenom::$compiles;
};
file_put_contents($dir . "/tpl/page.tpl", "v1");
touch($dir . "/tpl/page.tpl", time() - 100);
$out = [$request()];
file_put_contents($dir . "/tpl/page.tpl", "v2");
touch($dir . "/tpl/page.tpl", time() - 50);
clearstatcache();
for ($i = 0; $i < 3; $i++) {
    $out[] = $request();
}
echo implode(",", $out);
');
        $out = shell_exec($php . ' ' . escapeshellarg($script) . ' 2>&1');
        // request 1 compiles v1; request 2 sees the edit and compiles v2;
        // requests 3 and 4 include the fresh artifact without compiling
        $this->assertSame('v1:1,v2:2,v2:2,v2:2', $out);
    }

    /* ----------------------------------------------------- output buffers */

    /**
     * Runs $render and returns how many buffers it left open above the level it started
     * at, closing them so PHPUnit does not see them.
     */
    private function leakedBuffers(callable $render): int
    {
        $level = ob_get_level();
        try {
            $render();
            $this->fail('the template was expected to throw');
        } catch (TemplateException $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        } finally {
            $leaked = ob_get_level() - $level;
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        return $leaked;
    }

    public static function providerThrowingTemplates(): array
    {
        return [
            'set'          => ['{set $a}x{$y|boom}{/set}'],
            'add'          => ['{add $a}x{$y|boom}{/add}'],
            'filter, set'  => ['{filter|upper}a{set $a}x{$y|boom}{/set}b{/filter}'],
            'block func'   => ['{wrap}x{$y|boom}{/wrap}'],
            'set, wrap'    => ['{set $a}{wrap}{filter|upper}x{$y|boom}{/filter}{/wrap}{/set}'],
        ];
    }

    /**
     * @dataProvider providerThrowingTemplates
     */
    public function testFetchClosesBuffersOnException(string $code)
    {
        $this->put('t.tpl', $code);
        $fenom = $this->fenom();
        $this->assertSame(0, $this->leakedBuffers(fn() => $fenom->fetch('t.tpl', ['y' => 1])));
    }

    /**
     * @dataProvider providerThrowingTemplates
     */
    public function testDisplayClosesBuffersOnException(string $code)
    {
        $this->put('t.tpl', $code);
        $fenom = $this->fenom();
        ob_start();
        try {
            $this->assertSame(0, $this->leakedBuffers(fn() => $fenom->display('t.tpl', ['y' => 1])));
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @dataProvider providerThrowingTemplates
     */
    public function testPipeClosesBuffersOnException(string $code)
    {
        $this->put('t.tpl', $code);
        $fenom = $this->fenom();
        $this->assertSame(0, $this->leakedBuffers(fn() => $fenom->pipe('t.tpl', fn($chunk) => '', ['y' => 1])));
    }

    /**
     * A failing pipe() hands nothing to the enclosing output: the half-rendered page goes
     * to the callback only, and the callback's return value is dropped.
     */
    public function testFailedPipeDoesNotPrint()
    {
        $this->put('t.tpl', 'head{$y|boom}');
        $fenom = $this->fenom();
        $seen  = '';
        $callback = function ($chunk) use (&$seen) {
            $seen .= $chunk;
            return $chunk;
        };
        ob_start();
        try {
            $this->assertSame(0, $this->leakedBuffers(function () use ($fenom, $callback) {
                $fenom->pipe('t.tpl', $callback, ['y' => 1]);
            }));
        } finally {
            $printed = ob_get_clean();
        }
        $this->assertSame('', $printed);
        $this->assertSame('head', $seen);
    }

    public function testPipeStillFlushesOnSuccess()
    {
        $this->put('t.tpl', 'a{set $b}x{/set}{$b}c');
        $fenom = $this->fenom();
        $level = ob_get_level();
        ob_start();
        $fenom->pipe('t.tpl', fn($chunk) => strtoupper($chunk));
        $this->assertSame('AXC', ob_get_clean());
        $this->assertSame($level, ob_get_level());
    }

    /**
     * The error comes from a nested template rendered inside the parent's {set}: each
     * level closes what it opened.
     */
    public function testIncludeFailingInsideParentSetClosesBuffers()
    {
        $this->put('inner.tpl', '{set $z}{filter|upper}x{$y|boom}{/filter}{/set}');
        $this->put('outer.tpl', '{set $a}<{include "inner.tpl"}>{/set}{$a}');
        $fenom = $this->fenom();
        $this->assertSame(0, $this->leakedBuffers(fn() => $fenom->fetch('outer.tpl', ['y' => 1])));
        $this->assertSame(0, $this->leakedBuffers(fn() => $fenom->pipe('outer.tpl', fn($c) => '', ['y' => 1])));
    }

    /**
     * A buffer the caller opened before rendering is not the template's to close.
     */
    public function testCallerBuffersAreLeftOpen()
    {
        $this->put('t.tpl', 'partial{set $a}x{$y|boom}{/set}');
        $fenom = $this->fenom();
        $level = ob_get_level();
        ob_start();
        echo 'mine:';
        try {
            $fenom->display('t.tpl', ['y' => 1]);
            $this->fail('the template was expected to throw');
        } catch (TemplateException $e) {
        }
        $this->assertSame($level + 1, ob_get_level());
        $this->assertSame('mine:partial', ob_get_clean());
    }

    /**
     * A template that fails while rendering through a block function's own fetch() can be
     * caught there without disturbing the outer render's buffers.
     */
    public function testCaughtNestedFailureKeepsOuterBuffers()
    {
        $this->put('bad.tpl', '{set $a}x{$y|boom}{/set}');
        $this->put('t.tpl', '{set $a}<{safe}{/set}[{$a}]');
        $fenom = $this->fenom();
        $fenom->addFunction('safe', function () use ($fenom) {
            try {
                return $fenom->fetch('bad.tpl', ['y' => 1]);
            } catch (TemplateException $e) {
                return 'caught';
            }
        });
        $level = ob_get_level();
        $this->assertSame('[<caught]', $fenom->fetch('t.tpl', []));
        $this->assertSame($level, ob_get_level());
    }
}
