<?php

namespace pbFenom;

use pbFenom\Error\CompileException;

/**
 * The compile directory holds PHP that is include()d unconditionally. These cover the
 * ways it could be weakened: a provider-specific compile path that skipped the
 * world-writable check, guessable temporary names, and clearAllCompiles() wiping
 * files it does not own.
 */
class CompileDirTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_compiledir_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        mkdir($this->sandbox . '/shared', 0700, true);
        chmod($this->sandbox . '/shared', 0777);
    }

    public function tearDown(): void
    {
        // Provider::clean() skips dotfiles, so this one would keep the directory alive
        @unlink($this->sandbox . '/cache/.gitkeep');
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    public function testAddProviderRefusesWorldWritableCompileDir()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('world-writable');
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $this->sandbox . '/shared');
    }

    public function testAddProviderRefusesUnwritableCompileDir()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not writable');
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $this->sandbox . '/missing');
    }

    public function testAddProviderAcceptsSharedCompileDirWhenAllowed()
    {
        file_put_contents($this->sandbox . '/tpl/m.tpl', 'M');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->allowSharedCompileDir();
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $this->sandbox . '/shared');
        $this->assertSame($this->sandbox . '/shared', $fenom->getCompileDir('m'));
        $this->assertSame('M', $fenom->fetch('m:m.tpl'));
        $this->assertCount(1, glob($this->sandbox . '/shared/*.php'));
    }

    public function testAddProviderWithoutCompilePathIsUnchanged()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'));
        $this->assertSame($this->sandbox . '/cache', $fenom->getCompileDir('m'));
    }

    /**
     * The temporary artifact used to be named NAME.mt_rand(0, 100000).tmp. The name only
     * surfaces when the final rename() fails, so make it fail and read it off the error.
     */
    public function testTemporaryNameIsRandom()
    {
        file_put_contents($this->sandbox . '/tpl/t.tpl', 'T');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        // a directory where the artifact should go makes rename() fail
        mkdir($this->sandbox . '/cache/' . $fenom->getCompileName('t.tpl'));

        set_error_handler(static fn() => true);
        try {
            $fenom->fetch('t.tpl');
            $this->fail('rename() onto a directory should have failed');
        } catch (CompileException $e) {
            $this->assertMatchesRegularExpression('~\.php\.[0-9a-f]{16}\.tmp ->~', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], glob($this->sandbox . '/cache/*.tmp'), 'the temporary file is removed');
    }

    public function testClearAllCompilesRemovesOnlyOwnArtifacts()
    {
        file_put_contents($this->sandbox . '/tpl/c.tpl', 'one');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $this->assertSame('one', $fenom->fetch('c.tpl'));
        $artifact = $this->sandbox . '/cache/' . $fenom->getCompileName('c.tpl');
        $this->assertFileExists($artifact);

        $cache = $this->sandbox . '/cache';
        $stale = $artifact . '.0123456789abcdef.tmp';   // left behind by a crashed compile
        $legacy = $artifact . '.4242.tmp';               // 1.1.x mt_rand() temporary
        file_put_contents($stale, '<?php');
        file_put_contents($legacy, '<?php');
        file_put_contents($cache . '/other-app.cache', 'keep');
        file_put_contents($cache . '/notes.php', 'keep');
        file_put_contents($cache . '/.gitkeep', '');
        mkdir($cache . '/sub');
        file_put_contents($cache . '/sub/x.0123456789abcdef0123456789abcdef.php', 'keep');
        mkdir($cache . '/dir.0123456789abcdef0123456789abcdef.php');

        // change the source, keep the mtime: only a recompile can pick it up
        $mtime = filemtime($this->sandbox . '/tpl/c.tpl');
        file_put_contents($this->sandbox . '/tpl/c.tpl', 'two');
        touch($this->sandbox . '/tpl/c.tpl', $mtime);

        $fenom->clearAllCompiles();

        $this->assertFileDoesNotExist($artifact);
        $this->assertFileDoesNotExist($stale);
        $this->assertFileDoesNotExist($legacy);
        $this->assertFileExists($cache . '/other-app.cache');
        $this->assertFileExists($cache . '/notes.php');
        $this->assertFileExists($cache . '/.gitkeep');
        $this->assertDirectoryExists($cache . '/sub');
        $this->assertFileExists($cache . '/sub/x.0123456789abcdef0123456789abcdef.php');
        $this->assertDirectoryExists($cache . '/dir.0123456789abcdef0123456789abcdef.php');

        $this->assertSame('two', $fenom->fetch('c.tpl'));
        $this->assertFileExists($artifact);
    }

    public function testClearAllCompilesCoversProviderCompileDirs()
    {
        mkdir($this->sandbox . '/cache_m', 0700);
        file_put_contents($this->sandbox . '/tpl/m.tpl', 'M');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $this->sandbox . '/cache_m');
        $this->assertSame('M', $fenom->fetch('m:m.tpl'));
        file_put_contents($this->sandbox . '/cache_m/other-app.cache', 'keep');
        $this->assertCount(1, glob($this->sandbox . '/cache_m/*.php'));

        $fenom->clearAllCompiles();

        $this->assertSame([], glob($this->sandbox . '/cache_m/*.php'));
        $this->assertFileExists($this->sandbox . '/cache_m/other-app.cache');
    }

    /**
     * An artifact-named symlink goes, its target stays.
     */
    public function testClearAllCompilesDoesNotFollowSymlinks()
    {
        $victim = $this->sandbox . '/victim.txt';
        file_put_contents($victim, 'IMPORTANT');
        $link = $this->sandbox . '/cache/x.0123456789abcdef0123456789abcdef.php';
        symlink($victim, $link);
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');

        $fenom->clearAllCompiles();

        $this->assertFalse(is_link($link));
        $this->assertFileExists($victim);
    }
}
