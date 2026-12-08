<?php

namespace pbFenom;

use pbFenom\Error\ProviderNotFoundException;

/**
 * pbFenom::compileAll() warms the compile cache: every template of a provider is
 * compiled to the artifact a later fetch() loads, and a broken template is reported
 * without stopping the others.
 */
class CompileAllTest extends TestCase
{
    private string $sandbox;

    /** @var array<string, int> template name => how many times it was compiled */
    private array $compiled = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_compileall_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl/sub', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A={$v}');
        file_put_contents($this->sandbox . '/tpl/sub/b.tpl', 'B={$v|upper}');
        file_put_contents($this->sandbox . '/tpl/broken.tpl', '{if $v}never closed');
        $this->compiled = [];
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fenom(int $options = 0): \pbFenom
    {
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $fenom->addPreFilter(function (Template $tpl, string $src): string {
            $this->compiled[$tpl->getName()] = ($this->compiled[$tpl->getName()] ?? 0) + 1;
            return $src;
        });
        return $fenom;
    }

    private function artifacts(string $dir): array
    {
        return glob($dir . '/*.php') ?: [];
    }

    public static function providerOptions(): array
    {
        return [
            'no options'                => [0],
            'auto_reload + auto_escape' => [\pbFenom::AUTO_RELOAD | \pbFenom::AUTO_ESCAPE],
            'force_verify + strip'      => [\pbFenom::FORCE_VERIFY | \pbFenom::AUTO_STRIP],
        ];
    }

    /**
     * @dataProvider providerOptions
     */
    public function testCompilesAllTemplatesAndFetchDoesNotRecompile(int $options)
    {
        $fenom  = $this->fenom($options);
        $result = $fenom->compileAll();

        $this->assertSame(['compiled', 'failed'], array_keys($result));
        $compiled = $result['compiled'];
        sort($compiled);
        $this->assertSame(['a.tpl', 'sub/b.tpl'], $compiled);
        $this->assertSame(['broken.tpl'], array_keys($result['failed']));
        $this->assertIsString($result['failed']['broken.tpl']);
        $this->assertStringContainsString('if', $result['failed']['broken.tpl']);
        $this->assertCount(2, $this->artifacts($this->sandbox . '/cache'));

        // the same instance loads what compileAll() wrote
        $this->compiled = [];
        $this->assertSame('A=x', $fenom->fetch('a.tpl', ['v' => 'x']));
        $this->assertSame('B=X', $fenom->fetch('sub/b.tpl', ['v' => 'x']));
        $this->assertSame([], $this->compiled);

        // and so does a fresh process, which only sees the disk
        $fresh = $this->fenom($options);
        $this->assertSame('A=y', $fresh->fetch('a.tpl', ['v' => 'y']));
        $this->assertSame('B=Y', $fresh->fetch('sub/b.tpl', ['v' => 'y']));
        $this->assertSame([], $this->compiled);
        $this->assertCount(2, $this->artifacts($this->sandbox . '/cache'));
    }

    public function testWithoutCompileAllFetchCompiles()
    {
        // guards the counter itself: without warming, fetch() does compile
        $fenom = $this->fenom();
        $fenom->fetch('a.tpl', ['v' => 1]);
        $this->assertSame(['a.tpl' => 1], $this->compiled);
    }

    public function testExtensionSelectsTemplates()
    {
        file_put_contents($this->sandbox . '/tpl/page.html', 'H={$v}');
        $fenom = $this->fenom();

        $result = $fenom->compileAll();
        $this->assertNotContains('page.html', $result['compiled']);
        $this->assertArrayNotHasKey('page.html', $result['failed']);

        $result = $fenom->compileAll(null, 'html');
        $this->assertSame(['compiled' => ['page.html'], 'failed' => []], $result);
        $this->compiled = [];
        $this->assertSame('H=1', $this->fenom()->fetch('page.html', ['v' => 1]));
        $this->assertSame([], $this->compiled);
    }

    public function testProviderBySchemeUsesItsCompileDir()
    {
        mkdir($this->sandbox . '/mtpl/deep', 0700, true);
        mkdir($this->sandbox . '/mcache', 0700);
        file_put_contents($this->sandbox . '/mtpl/deep/m.tpl', 'M={$v}');
        file_put_contents($this->sandbox . '/mtpl/bad.tpl', '{foreach}');
        $setup = function (\pbFenom $fenom): \pbFenom {
            return $fenom->addProvider('m', new Provider($this->sandbox . '/mtpl'), $this->sandbox . '/mcache');
        };

        $fenom  = $setup($this->fenom());
        $result = $fenom->compileAll('m');

        // names come back as fetch() takes them
        $this->assertSame(['m:deep/m.tpl'], $result['compiled']);
        $this->assertSame(['m:bad.tpl'], array_keys($result['failed']));
        $this->assertNotSame('', $result['failed']['m:bad.tpl']);
        $this->assertCount(1, $this->artifacts($this->sandbox . '/mcache'));
        $this->assertCount(0, $this->artifacts($this->sandbox . '/cache'));

        $this->compiled = [];
        $this->assertSame('M=1', $fenom->fetch('m:deep/m.tpl', ['v' => 1]));
        $this->assertSame('M=2', $setup($this->fenom())->fetch('m:deep/m.tpl', ['v' => 2]));
        $this->assertSame([], $this->compiled);
    }

    public function testUnknownSchemeThrows()
    {
        $fenom = $this->fenom();
        try {
            $fenom->compileAll('nope');
            $this->fail('expected ProviderNotFoundException');
        } catch (ProviderNotFoundException $e) {
            $this->assertStringContainsString('nope', $e->getMessage());
        }
        $this->assertSame([], $this->compiled);
        $this->assertCount(0, $this->artifacts($this->sandbox . '/cache'));
    }

    public function testCustomProviderAndNonCompileErrorsDoNotStopTheRest()
    {
        // getList() without the $extension parameter, as ProviderInterface declares it.
        // 'ghost' is listed but has no source: the provider throws a plain exception.
        $provider = new CompileAllMemoryProvider([
            'one'    => 'one={$v}',
            'ghost'  => null,
            'error'  => 'never compiled',
            'broken' => '{if 1}',
            'two'    => 'two={$v}',
        ]);
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->addProvider('mem', $provider);
        $fenom->addPreFilter(function (Template $tpl, string $src): string {
            if ($tpl->getName() === 'mem:error') {
                throw new \TypeError('filter blew up');
            }
            return $src;
        });

        $result = $fenom->compileAll('mem');

        // the extension filter does not apply to a provider whose getList() has no such
        // parameter: every listed name is compiled
        $this->assertSame(['mem:one', 'mem:two'], $result['compiled']);
        $this->assertSame(['mem:ghost', 'mem:error', 'mem:broken'], array_keys($result['failed']));
        $this->assertStringContainsString('ghost', $result['failed']['mem:ghost']);
        $this->assertStringContainsString('filter blew up', $result['failed']['mem:error']);
        $this->assertNotSame('', $result['failed']['mem:broken']);
        $this->assertSame('one=1', $fenom->fetch('mem:one', ['v' => 1]));
    }

    public function testFailureListsEmptyMessageByClass()
    {
        $fenom = $this->fenom();
        $fenom->addPreFilter(function (Template $tpl, string $src): string {
            if ($tpl->getName() === 'a.tpl') {
                throw new \RuntimeException();
            }
            return $src;
        });
        $result = $fenom->compileAll();
        $this->assertSame(\RuntimeException::class, $result['failed']['a.tpl']);
        $this->assertSame(['sub/b.tpl'], $result['compiled']);
    }

    /**
     * Without AUTO_RELOAD an instance keeps the Render it loaded in memory. Warming with
     * that same instance used to rewrite the artifact and keep serving the old Render
     * until flush().
     */
    public function testSameInstanceServesTheWarmedVersion()
    {
        file_put_contents($this->sandbox . '/tpl/broken.tpl', 'fixed');
        $fenom = $this->fenom();
        $this->assertSame('A=1', $fenom->fetch('a.tpl', ['v' => 1]));

        file_put_contents($this->sandbox . '/tpl/a.tpl', 'A2={$v}');
        $this->assertSame('A=1', $fenom->fetch('a.tpl', ['v' => 1]), 'no AUTO_RELOAD: still the loaded version');

        $result = $fenom->compileAll();
        $this->assertSame([], $result['failed']);
        $this->compiled = [];
        $this->assertSame('A2=1', $fenom->fetch('a.tpl', ['v' => 1]));
        $this->assertSame('B=X', $fenom->fetch('sub/b.tpl', ['v' => 'x']));
        $this->assertSame([], $this->compiled, 'the warmed artifacts are loaded, not compiled again');
    }

    public function testDisableCacheChecksWithoutWriting()
    {
        $fenom  = $this->fenom(\pbFenom::DISABLE_CACHE);
        $result = $fenom->compileAll();
        $compiled = $result['compiled'];
        sort($compiled);
        $this->assertSame(['a.tpl', 'sub/b.tpl'], $compiled);
        $this->assertSame(['broken.tpl'], array_keys($result['failed']));
        $this->assertCount(0, $this->artifacts($this->sandbox . '/cache'));
    }
}

class CompileAllMemoryProvider implements ProviderInterface
{
    /** @param array<string, string|null> $templates */
    public function __construct(private array $templates)
    {
    }

    public function templateExists(string $tpl): bool
    {
        return isset($this->templates[$tpl]);
    }

    public function getSource(string $tpl, float &$time): string
    {
        if (!isset($this->templates[$tpl])) {
            throw new \RuntimeException("Template $tpl not found");
        }
        $time = 1.0;
        return $this->templates[$tpl];
    }

    public function getLastModified(string $tpl): float
    {
        return 1.0;
    }

    public function verify(array $templates): bool
    {
        return true;
    }

    public function getList(): iterable
    {
        return array_keys($this->templates);
    }
}
