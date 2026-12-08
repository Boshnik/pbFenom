<?php

namespace pbFenom;

use pbFenom;

/**
 * Templates served by a provider other than the filesystem one, e.g. names taken from a
 * database row: the name is data, not code.
 */
class MemoryProvider implements ProviderInterface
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

/**
 * The template name used to reach the compiled PHP unescaped: inside the header comment of
 * the artifact and inside the template list that a dynamic {extends} compiles to.
 */
class TemplateNameTest extends TestCase
{
    private const SANDBOX = pbFenom::DENY_ACCESSOR | pbFenom::DENY_METHODS
        | pbFenom::DENY_NATIVE_FUNCS | pbFenom::DENY_PHP_CALLS | pbFenom::DENY_STATICS;

    public static function providerHostileNames(): array
    {
        return array(
            'comment terminator' => array("x*/echo 'PWNED';/*"),
            'single quote'       => array("c'.print('PWNED').'"),
            'double quote'       => array('c".print("PWNED")."'),
            'backslash'          => array('c\\'),
            'backslash quote'    => array("c\\'.print('PWNED').'"),
            'dollar'             => array('c$var{$var}'),
            'close tag'          => array("c?>PWNED<?php echo 'PWNED'; ?>"),
            'newline'            => array("c\n*/echo 'PWNED';/*"),
        );
    }

    /**
     * fetch() plus anything echoed outside its output buffer, e.g. while the artifact loads
     */
    private function fetchAll(pbFenom $fenom, string|array $name, array $vars): string
    {
        ob_start();
        try {
            $result = $fenom->fetch($name, $vars);
        } finally {
            $leaked = ob_get_clean();
        }
        return $leaked . $result;
    }

    private function fenomWith(array $templates, int $options): pbFenom
    {
        return CustomFenom::factory(new MemoryProvider($templates), $this->getCompilePath(), $options);
    }

    /**
     * @dataProvider providerHostileNames
     */
    public function testHostileNameInArtifactHeader(string $name)
    {
        $templates = array($name => 'hello');

        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('hello', $this->fetchAll($fenom, $name, array()));
        $this->assertSame($name, $fenom->getTemplate($name)->getName());

        // a fresh instance includes the artifact that the first one wrote to disk
        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('hello', $this->fetchAll($fenom, $name, array()));
        $this->assertSame($name, $fenom->getTemplate($name)->getName());
    }

    /**
     * @dataProvider providerHostileNames
     */
    public function testHostileNameWithDynamicExtends(string $name)
    {
        $templates = array(
            $name        => '{extends $parent}{block "a"}child{/block}',
            'parent.tpl' => '[{block "a"}parent{/block}]',
        );
        $vars = array('parent' => 'parent.tpl');

        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('[child]', $this->fetchAll($fenom, $name, $vars));

        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('[child]', $this->fetchAll($fenom, $name, $vars));

        $fenom = $this->fenomWith($templates, self::SANDBOX | pbFenom::DISABLE_CACHE);
        $this->assertSame('[child]', $this->fetchAll($fenom, $name, $vars));
    }

    /**
     * The list a dynamic {extends} compiles to also carries the names of the templates
     * already chained in front of it, here by fetch() with an array of names.
     *
     * @dataProvider providerHostileNames
     */
    public function testHostileNameInExtendsChain(string $name)
    {
        $templates = array(
            $name      => '{block "a"}child{/block}',
            'dyn.tpl'  => '{extends $parent}{block "a"}dyn{/block}',
            'base.tpl' => '[{block "a"}base{/block}]',
        );
        $vars = array('parent' => 'base.tpl');

        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('[child]', $this->fetchAll($fenom, array($name, 'dyn.tpl'), $vars));

        $fenom = $this->fenomWith($templates, self::SANDBOX);
        $this->assertSame('[child]', $this->fetchAll($fenom, array($name, 'dyn.tpl'), $vars));
    }

    public function testArtifactHeaderCarriesNoName()
    {
        $name  = "x*/echo 'PWNED';/*";
        $fenom = $this->fenomWith(array($name => 'hello'), 0);
        $code  = $fenom->compile($name, false)->getTemplateCode();
        $this->assertStringNotContainsString($name, $code);
        $this->assertStringContainsString("'name' => " . var_export($name, true), $code);
    }
}
