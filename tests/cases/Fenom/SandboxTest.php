<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;
use pbFenom\Error\TemplateException;

/**
 * The sandbox used to be assembled by hand from four flags, and `disable_accessor`
 * refused every accessor, harmless {$.block} and {$.tpl} included. These pin the
 * `sandbox` preset, the accessor whitelist, and the escapes fixed earlier in 1.2.0
 * (hostile block names, hostile template names, method chains) under the preset.
 */
class SandboxTest extends TestCase
{
    private const FOUR_FLAGS = pbFenom::DENY_NATIVE_FUNCS | pbFenom::DENY_METHODS
        | pbFenom::DENY_PHP_CALLS | pbFenom::DENY_ACCESSOR;

    private const BUILTIN_ACCESSORS = array(
        'get', 'env', 'post', 'request', 'cookie', 'globals', 'server', 'session', 'files',
        'tpl', 'version', 'const', 'php', 'call', 'fetch', 'block',
    );

    public function setUp(): void
    {
        parent::setUp();
        // a string callback compiles to a direct call, a closure to call_user_func_array()
        $this->fenom->addModifier('mk', SandboxProbe::class . '::make');
        $this->fenom->addModifier('obj', fn() => new SandboxProbe());
    }

    private function sandboxed(array $allowed = array()): CustomFenom
    {
        $this->fenom->setOptions(array('sandbox' => true));
        if ($allowed) {
            $this->fenom->allowAccessors($allowed);
        }
        return $this->fenom;
    }

    private function compileError(string $code, string $message, string $class = SecurityException::class): void
    {
        try {
            $this->fenom->compileCode($code, 'sandbox.tpl');
        } catch (\Throwable $e) {
            $this->assertSame($class, get_class($e), "Exception $code: " . $e->getMessage());
            $this->assertStringStartsWith($message, $e->getMessage());
            return;
        }
        $this->fail("Code $code must be refused");
    }

    /* ------------------------------------------------------------------ the preset */

    public function testPresetIsTheFourFlags()
    {
        $this->assertSame(self::FOUR_FLAGS, pbFenom::SANDBOX);
    }

    public function testSandboxOptionSetsTheFourBits()
    {
        $this->fenom->setOptions(array('sandbox' => true));
        $this->assertSame(pbFenom::SANDBOX, $this->fenom->getOptions());

        $fenom = pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), array('sandbox' => true));
        $this->assertSame(pbFenom::SANDBOX, $fenom->getOptions());
    }

    public function testSandboxOptionKeepsOtherBits()
    {
        $this->fenom->setOptions(pbFenom::AUTO_ESCAPE);
        $this->fenom->setOptions(array('sandbox' => true));
        $this->assertSame(pbFenom::AUTO_ESCAPE | pbFenom::SANDBOX, $this->fenom->getOptions());
    }

    public function testSandboxOffClearsTheFourBits()
    {
        $this->fenom->setOptions(pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE);
        $this->fenom->setOptions(array('sandbox' => false));
        $this->assertSame(pbFenom::AUTO_ESCAPE, $this->fenom->getOptions());

        // a single flag set on its own is cleared too
        $this->fenom->setOptions(array('disable_methods' => true));
        $this->fenom->setOptions(array('sandbox' => false));
        $this->assertSame(pbFenom::AUTO_ESCAPE, $this->fenom->getOptions());
    }

    public function testArrayKeysApplyInOrder()
    {
        $this->fenom->setOptions(0);
        $this->fenom->setOptions(array('sandbox' => true, 'disable_methods' => false));
        $this->assertSame(pbFenom::SANDBOX & ~pbFenom::DENY_METHODS, $this->fenom->getOptions());
    }

    public static function providerPresetBehaviour(): array
    {
        return array(
            // a native function outside the whitelist is reported as an unknown function
            'native function' => array('{phpversion()}', 'Function phpversion not found', CompileException::class),
            'method'          => array('{$o->run()}', 'Forbidden to call methods'),
            'static call'     => array('{pbFenom\SandboxProbe::make()}', 'Static methods are disabled'),
            'accessor'        => array('{$.server.PATH}', 'Accessor $.server is disabled'),
            '$.php'           => array('{$.php.strrev("a")}', 'Accessor $.php is disabled'),
        );
    }

    /**
     * @dataProvider providerPresetBehaviour
     */
    public function testPresetRefusesWhatTheFourFlagsRefuse(string $code, string $message, string $class = SecurityException::class)
    {
        $this->fenom->setOptions(self::FOUR_FLAGS);
        $this->compileError($code, $message, $class);
        $this->fenom->setOptions(0);
        $this->sandboxed();
        $this->compileError($code, $message, $class);
    }

    /* --------------------------------------------------------- accessor whitelist */

    public function testWhitelistedBlockAccessorWorks()
    {
        $this->assertSame($this->fenom, $this->sandboxed(array('block')));
        $tpl = $this->fenom->compileCode('{block "x"}b{/block}[{$.block.x}]{if $.block.x}yes{/if}', 'sandbox.tpl');
        $this->assertSame('b[1]yes', $tpl->fetch(array()));
    }

    public static function providerNotWhitelisted(): array
    {
        return array(
            array('{$.server.PATH}', 'Accessor $.server is disabled'),
            array('{$.php.strrev("a")}', 'Accessor $.php is disabled'),
            array('{$.globals.x}', 'Accessor $.globals is disabled'),
            array('{$.call.strrev("a")}', 'Accessor $.call is disabled'),
            array('{$.tpl.name}', 'Accessor $.tpl is disabled'),
            array('{if $.block.x && $.get.y}{/if}', 'Accessor $.get is disabled'),
            array('{set $a = $.env.HOME}', 'Accessor $.env is disabled'),
        );
    }

    /**
     * @dataProvider providerNotWhitelisted
     */
    public function testAccessorsOutsideTheWhitelistAreRefused(string $code, string $message)
    {
        $this->sandboxed(array('block'));
        $this->compileError($code, $message);
    }

    public function testWhitelistIsCumulative()
    {
        $this->sandboxed(array('block'));
        $this->fenom->allowAccessors(array('tpl', 'block'));
        $this->assertSame(array('block', 'tpl'), $this->fenom->getAllowedAccessors());
        $this->assertSame('sandbox.tpl', $this->fenom->compileCode('{$.tpl.name}', 'sandbox.tpl')->fetch(array()));
    }

    public function testWhitelistRejectsNonStrings()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->fenom->allowAccessors(array('block', 1));
    }

    public function testWhitelistDoesNotMatterWithoutDenyAccessor()
    {
        $_SERVER['fenom_sandbox_probe'] = 'ok';
        $this->fenom->allowAccessors(array('block'));
        $this->fenom->setOptions(pbFenom::DENY_METHODS);
        $this->assertSame('ok', $this->fenom->compileCode('{$.server.fenom_sandbox_probe}', 'sandbox.tpl')->fetch(array()));
    }

    /**
     * Whitelisting an accessor only lifts DENY_ACCESSOR for it. $.php and $.call keep
     * answering to DENY_PHP_CALLS and the DENY_NATIVE_FUNCS whitelist.
     */
    public function testWhitelistedPhpAccessorsStillObeyTheOtherFlags()
    {
        $this->sandboxed(array('php', 'call'));
        $this->compileError('{$.php.strrev("a")}', 'Callback strrev is disabled');
        $this->compileError('{$.call.strrev("a")}', 'Callback strrev is disabled');
        $this->compileError('{$.php.pbFenom.SandboxProbe::make()}', 'Callback pbFenom.SandboxProbe::make is disabled');

        // with php calls back on, the native function whitelist still applies
        $this->fenom->setOptions(array('disable_php_calls' => false));
        $this->compileError('{$.php.strrev("a")}', 'Callback strrev is not allowed');
        $this->assertSame('2', $this->fenom->compileCode('{$.php.count([1, 2])}', 'sandbox.tpl')->fetch(array()));
    }

    public function testWhitelistedTplAccessorCannotReachMethods()
    {
        $this->sandboxed(array('tpl'));
        $this->assertSame('sandbox.tpl', $this->fenom->compileCode('{$.tpl.name}', 'sandbox.tpl')->fetch(array()));
        $this->compileError('{$.tpl.storage->setOptions(0)}', 'Forbidden to call methods');
    }

    public function testTemplateFetchedByWhitelistedAccessorIsSandboxed()
    {
        $this->tpls(array(
            'sandbox_fetched_ok.tpl'  => 'fetched',
            'sandbox_fetched_bad.tpl' => '{phpversion()}',
        ));
        $this->sandboxed(array('fetch'));
        $this->assertSame('[fetched]', $this->fenom->compileCode('[{$.fetch("sandbox_fetched_ok.tpl")}]', 'sandbox.tpl')->fetch(array()));
        $tpl = $this->fenom->compileCode('{$.fetch($name)}', 'sandbox.tpl');
        try {
            $tpl->fetch(array('name' => 'sandbox_fetched_bad.tpl'));
            $this->fail('the fetched template must be refused');
        } catch (TemplateException $e) {
            // compiled at render time, so it arrives wrapped by the outer template
            $this->assertInstanceOf(CompileException::class, $e->getPrevious());
            $this->assertStringStartsWith('Function phpversion not found', $e->getPrevious()->getMessage());
        }
    }

    /* ----------------------------------------------------------- cache signature */

    public function testWhitelistChangesTheSignature()
    {
        $plain = $this->fenom->getSignature();
        $this->fenom->allowAccessors(array('block'));
        $block = $this->fenom->getSignature();
        $this->assertNotSame($plain, $block);
        $this->fenom->allowAccessors(array('tpl'));
        $this->assertNotSame($block, $this->fenom->getSignature());
    }

    public function testSignatureIgnoresWhitelistOrder()
    {
        $a = pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath());
        $a->allowAccessors(array('block', 'tpl'));
        $b = pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath());
        $b->allowAccessors(array('tpl'));
        $b->allowAccessors(array('block', 'tpl'));
        $this->assertSame($a->getSignature(), $b->getSignature());
    }

    /**
     * An artifact compiled where an accessor is whitelisted must not be served to an
     * instance sharing the compile directory where it is not.
     */
    public function testSharedCompileDirDoesNotLeakTheWhitelist()
    {
        $_SERVER['fenom_sandbox_probe'] = 'ok';
        $this->tpl('sandbox_server.tpl', '{$.server.fenom_sandbox_probe}');

        $open = pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), array('sandbox' => true));
        $open->allowAccessors(array('server'));
        $this->assertSame('ok', $open->fetch('sandbox_server.tpl', array()));

        $closed = pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), array('sandbox' => true));
        $this->expectException(SecurityException::class);
        $this->expectExceptionMessage('Accessor $.server is disabled');
        $closed->fetch('sandbox_server.tpl', array());
    }

    /* ------------------------------------- escapes fixed in 1.2.0, under the preset */

    public static function providerWhitelists(): array
    {
        return array(
            'no accessors'  => array(array()),
            'all built-ins' => array(self::BUILTIN_ACCESSORS),
        );
    }

    public static function providerHostileBlockNames(): array
    {
        $names = array(
            'comment terminator' => "a*/echo 'PWNED';/*",
            'close tag'          => "a?>PWNED<?php echo 'PWNED'; ?>",
            'single quote'       => "a'.print('PWNED').'",
            'newline'            => "a\necho 'PWNED';",
        );
        $out = array();
        foreach (self::providerWhitelists() as $wl => [$allowed]) {
            foreach ($names as $label => $name) {
                $out["$label, $wl"] = array($name, $allowed);
            }
        }
        return $out;
    }

    /**
     * {block "a*\/echo 'PWNED';/*"}x{parent}y{/block}
     *
     * @dataProvider providerHostileBlockNames
     */
    public function testHostileBlockNameWithParent(string $name, array $allowed)
    {
        $this->sandboxed($allowed);
        $block = '{block ' . var_export($name, true) . '}';
        $tpl = $this->fenom->compileCode($block . 'x{parent}y{/block}', 'sandbox.tpl');
        $this->assertSame('xy', $tpl->fetch(array()));
        $this->assertStringNotContainsString($name, $tpl->getTemplateCode());

        $this->tpls(array(
            'sandbox_hostile_base.tpl'  => "[{$block}A{/block}]",
            'sandbox_hostile_child.tpl' => "{extends 'sandbox_hostile_base.tpl'}{$block}<{parent}>{/block}",
        ));
        $this->assertSame('[<A>]', $this->fenom->fetch('sandbox_hostile_child.tpl', array()));
    }

    public static function providerHostileTemplateNames(): array
    {
        $names = array(
            'comment terminator' => "x*/echo 'PWNED';/*",
            'single quote'       => "c'.print('PWNED').'",
            'close tag'          => "c?>PWNED<?php echo 'PWNED'; ?>",
            'newline'            => "c\n*/echo 'PWNED';/*",
        );
        $out = array();
        foreach (self::providerWhitelists() as $wl => [$allowed]) {
            foreach ($names as $label => $name) {
                $out["$label, $wl"] = array($name, $allowed);
            }
        }
        return $out;
    }

    private function memoryFenom(array $templates, array $allowed): pbFenom
    {
        $fenom = pbFenom::factory(new SandboxMemoryProvider($templates), $this->getCompilePath(), array('sandbox' => true));
        return $fenom->allowAccessors($allowed);
    }

    private static function fetchAll(pbFenom $fenom, string $name, array $vars): string
    {
        ob_start();
        try {
            $result = $fenom->fetch($name, $vars);
        } finally {
            $leaked = ob_get_clean();
        }
        return $leaked . $result;
    }

    /**
     * Template names from a custom provider: the artifact header and a dynamic {extends}.
     *
     * @dataProvider providerHostileTemplateNames
     */
    public function testHostileTemplateName(string $name, array $allowed)
    {
        $templates = array(
            $name        => '{extends $parent}{block "a"}child{/block}',
            'parent.tpl' => '[{block "a"}parent{/block}]',
        );
        $vars = array('parent' => 'parent.tpl');
        $this->assertSame('[child]', self::fetchAll($this->memoryFenom($templates, $allowed), $name, $vars));
        // a fresh instance includes the artifact the first one wrote
        $fenom = $this->memoryFenom($templates, $allowed);
        $this->assertSame('[child]', self::fetchAll($fenom, $name, $vars));
        $this->assertSame($name, $fenom->getTemplate($name)->getName());
    }

    public static function providerMethodChains(): array
    {
        $chains = array(
            'function'             => '{mk()->run()}',
            'closure modifier'     => '{obj()->run()}',
            'after property'       => '{mk()->prop->run()}',
            'method after method'  => '{mk()->self()->run()}',
            'invoke the result'    => '{mk()()}',
            'inside set'           => '{set $z = mk()->run()}{$z}',
            'inside if'            => '{if mk()->run()}y{/if}',
            'variable'             => '{$o->run()}',
            'accessor result'      => '{$.tpl.storage->getOptions()}',
        );
        $out = array();
        foreach (self::providerWhitelists() as $wl => [$allowed]) {
            foreach ($chains as $label => $code) {
                $message = ($code[2] === '.' && !$allowed) ? 'Accessor $.tpl is disabled' : 'Forbidden to call methods';
                $out["$label, $wl"] = array($code, $allowed, $message);
            }
            $out["static method, $wl"] = array('{pbFenom\SandboxProbe::make()->run()}', $allowed, 'Static methods are disabled');
        }
        return $out;
    }

    /**
     * @dataProvider providerMethodChains
     */
    public function testMethodChains(string $code, array $allowed, string $message)
    {
        $this->sandboxed($allowed);
        $this->compileError($code, $message);
    }
}

class SandboxMemoryProvider implements ProviderInterface
{
    public function __construct(private array $templates)
    {
    }

    public function templateExists(string $tpl): bool
    {
        return isset($this->templates[$tpl]);
    }

    public function getSource(string $tpl, float &$time): string
    {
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

class SandboxProbe
{
    public SandboxProbe $prop;

    public function __construct()
    {
        $this->prop = $this;
    }

    public static function make(): self
    {
        return new self();
    }

    public function self(): self
    {
        return $this;
    }

    public function run(): string
    {
        return 'run';
    }

    public function __invoke(): string
    {
        return 'invoked';
    }
}
