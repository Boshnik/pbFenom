<?php

namespace pbFenom;

/**
 * Where compiled templates are written.
 *
 * - _checkCompileDir() only asked is_writable(), so a writable regular file was taken
 *   for a compile directory.
 * - Without setCompileDir() the directory was "", and a fetch() wrote
 *   "/<name>.<digest>.php.<random>.tmp" into the filesystem root.
 * - getCompileName() kept a readable part of up to $filename_length (200) bytes, then
 *   the compile ID and ".<32 hex>.php" were added, and _compile() adds
 *   ".<16 hex>.tmp" for the temporary file: 58 bytes on top, past NAME_MAX (255) on
 *   ext4/XFS/APFS/tmpfs, and the compile died with "File name too long".
 */
class CompileTargetTest extends TestCase
{
    private const NAME_MAX = 255;

    /** ".<16 hex>.tmp" that _compile() appends for the temporary file */
    private const TMP_SUFFIX = 21;

    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_compile_target_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    /* ------------------------------------------------------------ compile dir */

    public function testRegularFileIsNotACompileDir()
    {
        $file = $this->sandbox . '/cache.txt';
        file_put_contents($file, '');
        chmod($file, 0600);
        $fenom = new \pbFenom(new Provider($this->sandbox . '/tpl'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not a directory');
        $fenom->setCompileDir($file);
    }

    public function testFactoryRefusesRegularFile()
    {
        $file = $this->sandbox . '/cache.txt';
        file_put_contents($file, '');
        chmod($file, 0600);
        $this->expectException(\LogicException::class);
        \pbFenom::factory($this->sandbox . '/tpl', $file);
    }

    public function testProviderCompilePathMustBeADirectory()
    {
        $file = $this->sandbox . '/cache.txt';
        file_put_contents($file, '');
        chmod($file, 0600);
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not a directory');
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $file);
    }

    public function testMissingDirectoryIsStillRefusedAsBefore()
    {
        $fenom = new \pbFenom(new Provider($this->sandbox . '/tpl'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not writable');
        $fenom->setCompileDir($this->sandbox . '/missing');
    }

    public static function providerUnsetCompileDir(): array
    {
        return [
            'fetch'       => [static fn(\pbFenom $f) => $f->fetch('a.tpl')],
            'display'     => [static fn(\pbFenom $f) => $f->display('a.tpl')],
            'getTemplate' => [static fn(\pbFenom $f) => $f->getTemplate('a.tpl')],
            'chain'       => [static fn(\pbFenom $f) => $f->fetch(['a.tpl', 'b.tpl'])],
            'compile'     => [static fn(\pbFenom $f) => $f->compile('a.tpl')],
            'compileAll'  => [static function (\pbFenom $f) {
                $result = $f->compileAll();
                if ($result['failed']) {
                    throw new \LogicException(reset($result['failed']));
                }
            }],
        ];
    }

    /**
     * @dataProvider providerUnsetCompileDir
     */
    public function testUnsetCompileDirIsRefused(callable $call)
    {
        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A');
        file_put_contents($this->sandbox . '/tpl/b.tpl', '{extends "a.tpl"}');
        $fenom = new \pbFenom(new Provider($this->sandbox . '/tpl'));
        try {
            ob_start();
            try {
                $call($fenom);
            } finally {
                ob_end_clean();
            }
            $this->fail('a template must not be stored without a compile directory');
        } catch (\LogicException $e) {
            $this->assertSame('Compile directory is not set', $e->getMessage());
        }
    }

    /**
     * Nothing is written, so nothing needs a directory.
     */
    public function testUnsetCompileDirIsFineWhenNothingIsStored()
    {
        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A{insert "b.tpl"}');
        file_put_contents($this->sandbox . '/tpl/b.tpl', 'B');
        $fenom = new \pbFenom(new Provider($this->sandbox . '/tpl'));
        $this->assertSame('', $fenom->getCompileDir());
        $this->assertSame('x', $fenom->compileCode('{"x"}')->fetch([]));
        $this->assertSame('AB', $fenom->compile('a.tpl', false)->fetch([]));
        $fenom->setOptions(\pbFenom::DISABLE_CACHE);
        $this->assertSame('AB', $fenom->fetch('a.tpl'));
    }

    /**
     * A provider with a compile path of its own works without the default one.
     */
    public function testProviderCompilePathWorksWithoutDefault()
    {
        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A');
        $fenom = new \pbFenom(new Provider($this->sandbox . '/tpl'));
        $fenom->addProvider('m', new Provider($this->sandbox . '/tpl'), $this->sandbox . '/cache');
        $this->assertSame('A', $fenom->fetch('m:a.tpl'));
        $this->assertCount(1, glob($this->sandbox . '/cache/*.php'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Compile directory is not set');
        $fenom->fetch('a.tpl');
    }

    /* -------------------------------------------------------------- NAME_MAX */

    public static function providerLongNames(): array
    {
        $names = [
            'cyrillic 32 + ab.tpl' => str_repeat('ж', 32) . 'ab.tpl',
            'ascii 194'            => str_repeat('a', 190) . '.tpl',
            'ascii 197'            => str_repeat('b', 193) . '.tpl',
            'ascii 198'            => str_repeat('c', 194) . '.tpl',
            'ascii 200'            => str_repeat('d', 196) . '.tpl',
            'ascii 201'            => str_repeat('e', 197) . '.tpl',
            'ascii 230'            => str_repeat('f', 226) . '.tpl',
            'ascii 250'            => str_repeat('g', 246) . '.tpl',
            'url-encoded 3x'       => str_repeat('%', 60) . '.tpl',
        ];
        $ids = [
            'no id'      => '',
            'prefix_'    => 'prefix_',
            'id 100'     => str_repeat('i', 100),
            'id 157'     => str_repeat('j', 157),
            'id 197 max' => str_repeat('k', 197),
        ];
        $cases = [];
        foreach ($names as $label => $name) {
            foreach ($ids as $idLabel => $id) {
                $cases["$label, $idLabel"] = [$name, $id];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider providerLongNames
     */
    public function testLongNamesCompileToDisk(string $name, string $id)
    {
        file_put_contents($this->sandbox . '/tpl/' . $name, 'long {$x}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->setCompileId($id);
        $this->assertSame('long 1', $fenom->fetch($name, ['x' => 1]));

        $artifact = $fenom->getCompileName($name);
        $this->assertFileExists($this->sandbox . '/cache/' . $artifact);
        $this->assertLessThanOrEqual(self::NAME_MAX, strlen($artifact) + self::TMP_SUFFIX);
        $this->assertSame($id, substr($artifact, 0, strlen($id)));
        $this->assertSame([$this->sandbox . '/cache/' . $artifact], glob($this->sandbox . '/cache/*'));

        // the same artifact is found again, by a new instance
        $again = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $again->setCompileId($id);
        $this->assertSame('long 2', $again->fetch($name, ['x' => 2]));
        $this->assertCount(1, glob($this->sandbox . '/cache/*'));
    }

    /**
     * A chain joins its names into one readable part.
     */
    public function testLongChainCompilesToDisk()
    {
        $parent = str_repeat('p', 120) . '.tpl';
        $child  = str_repeat('c', 120) . '.tpl';
        file_put_contents($this->sandbox . '/tpl/' . $parent, 'P{block "b"}-{/block}');
        file_put_contents($this->sandbox . '/tpl/' . $child, '{block "b"}C{/block}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->setCompileId('prefix_');
        $this->assertSame('PC', $fenom->fetch([$child, $parent]));
        $this->assertCount(1, glob($this->sandbox . '/cache/*.php'));
    }

    /**
     * The whole temporary name stays within NAME_MAX for every name length and ID,
     * and a name that fits stays readable.
     */
    public function testCompileNameAlwaysFitsNameMax()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        foreach (['', 'prefix_', str_repeat('i', 100), str_repeat('j', 197)] as $id) {
            $fenom->setCompileId($id);
            $budget = self::NAME_MAX - self::TMP_SUFFIX - 37 - strlen($id);
            $bad = [];
            for ($len = 1; $len <= 300; $len++) {
                $tpl  = str_repeat('a', $len);
                $name = $fenom->getCompileName($tpl);
                if (strlen($name) + self::TMP_SUFFIX > self::NAME_MAX) {
                    $bad[] = "$len: too long (" . strlen($name) . ")";
                }
                if (!preg_match('~\.[0-9a-f]{32}\.php$~D', $name)) {
                    $bad[] = "$len: no digest";
                }
                if ($len <= min(\pbFenom::$filename_length, $budget)
                    && substr($name, 0, strlen($id) + $len + 1) !== $id . $tpl . '.') {
                    $bad[] = "$len: a name that fits must stay readable";
                }
            }
            $this->assertSame([], $bad, 'compile ID of ' . strlen($id) . ' bytes');
        }
    }

    public function testShortNamesStayReadableWithPrefix()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->setCompileId('prefix_');
        $this->assertStringStartsWith('prefix_page.tpl.', $fenom->getCompileName('page.tpl'));
    }

    /**
     * Names that are hashed still get different artifacts.
     */
    public function testHashedNamesStayDistinct()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->setCompileId(str_repeat('k', 197));
        $a = $fenom->getCompileName(str_repeat('a', 250) . '.tpl');
        $b = $fenom->getCompileName(str_repeat('b', 250) . '.tpl');
        $this->assertNotSame($a, $b);
    }

    public function testTooLongCompileIdIsRefused()
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        try {
            $fenom->setCompileId(str_repeat('x', 198));
            $this->fail('a compile ID that leaves no room for the file name must be refused');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('Compile ID is too long', $e->getMessage());
        }
        // the old one is kept
        $this->assertStringStartsWith('page.tpl.', $fenom->getCompileName('page.tpl'));
        // bytes, not characters
        $this->expectException(\LogicException::class);
        $fenom->setCompileId(str_repeat('ж', 99));
    }

    /**
     * A subclass may set the protected property directly: getCompileName() refuses it
     * the same way instead of failing later with "File name too long".
     */
    public function testTooLongCompileIdSetDirectlyIsRefused()
    {
        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A');
        $fenom = new class(new Provider($this->sandbox . '/tpl')) extends \pbFenom {
            public function forceCompileId(string $id): void
            {
                $this->_compile_id = $id;
            }
        };
        $fenom->setCompileDir($this->sandbox . '/cache');
        $fenom->forceCompileId(str_repeat('x', 230));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Compile ID is too long');
        $fenom->fetch('a.tpl');
    }
}
