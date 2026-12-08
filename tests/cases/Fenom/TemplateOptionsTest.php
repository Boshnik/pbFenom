<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * getTemplate($name, $options) used to put $options into the artifact's file name and
 * nowhere else: the template was compiled with the instance's options, so
 * getTemplate('user.tpl', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE) ran native functions
 * and printed unescaped values. The options are now compiled in, and the templates a
 * template reaches inherit them.
 */
class TemplateOptionsTest extends TestCase
{
    private string $dir;

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pbfenom_tplopts_' . getmypid();
        Provider::rm($this->dir);
        mkdir($this->dir . '/tpl', 0700, true);
        mkdir($this->dir . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->dir);
        parent::tearDown();
    }

    private function fenom(int $options = 0): pbFenom
    {
        return pbFenom::factory($this->dir . '/tpl', $this->dir . '/cache', $options);
    }

    private function put(string $name, string $code): void
    {
        file_put_contents($this->dir . '/tpl/' . $name, $code);
    }

    /** @return string[] artifacts in the compile directory */
    private function artifacts(): array
    {
        return array_values(array_diff(scandir($this->dir . '/cache'), array('.', '..')));
    }

    private function refused(pbFenom $fenom, string $name, int $options, string $message): void
    {
        try {
            $fenom->getTemplate($name, $options)->fetch(array('o' => new TemplateOptionsProbe()));
        } catch (CompileException $e) {
            // a function off the whitelist is "not found", a plain CompileException,
            // as it is when the instance has the option; the rest are SecurityException
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail("$name must be refused under the given options");
    }

    /* ------------------------------------------------------------ the template itself */

    public function testOptionsAreCompiledIn()
    {
        $this->put('a.tpl', '{$v}|{"abc"|strrev}');
        $fenom = $this->fenom();
        $vars  = array('v' => '<b>');

        $plain   = $fenom->getTemplate('a.tpl');
        $escaped = $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE);
        $this->assertSame('<b>|cba', $plain->fetch($vars));
        $this->assertSame('&lt;b&gt;|cba', $escaped->fetch($vars));
        $this->assertSame(0, $plain->getOptions());
        $this->assertSame(pbFenom::AUTO_ESCAPE, $escaped->getOptions());
        $this->assertCount(2, $this->artifacts());
    }

    public function testEachOptionSetKeepsItsOwnArtifact()
    {
        $this->put('a.tpl', '{$v}');
        $vars = array('v' => '<b>');
        // the escaped artifact first, then the plain one from a new instance, and back
        $this->assertSame('&lt;b&gt;', $this->fenom()->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('<b>', $this->fenom()->fetch('a.tpl', $vars));
        $this->assertSame('&lt;b&gt;', $this->fenom()->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertCount(2, $this->artifacts());
    }

    public function testOptionTheInstanceAlreadyHasAddsNothing()
    {
        $this->put('a.tpl', '{$v}{include "b.tpl"}');
        $this->put('b.tpl', '{$v}');
        $fenom = $this->fenom(pbFenom::AUTO_ESCAPE);
        $tpl   = $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE);
        $this->assertSame($fenom->getTemplate('a.tpl'), $tpl);
        $this->assertSame('&lt;&lt;', $tpl->fetch(array('v' => '<')));
        $this->assertCount(2, $this->artifacts());
    }

    public function testSandboxPerTemplate()
    {
        $fenom = $this->fenom();
        $this->put('func.tpl', '{strrev("abc")}');
        $this->put('mod.tpl', '{"abc"|strrev}');
        $this->put('method.tpl', '{$o->run()}');
        $this->put('php.tpl', '{$.php.strrev("abc")}');
        $this->put('call.tpl', '{$.call.strrev("abc")}');
        $this->put('get.tpl', '{$.get.x}');

        $this->refused($fenom, 'func.tpl', pbFenom::SANDBOX, 'strrev');
        $this->refused($fenom, 'mod.tpl', pbFenom::SANDBOX, 'strrev');
        $this->refused($fenom, 'method.tpl', pbFenom::SANDBOX, 'Forbidden to call methods');
        $this->refused($fenom, 'php.tpl', pbFenom::SANDBOX, 'is disabled');
        $this->refused($fenom, 'get.tpl', pbFenom::SANDBOX, 'get');
        $this->refused($fenom, 'call.tpl', pbFenom::DENY_NATIVE_FUNCS, 'is not allowed');
        $this->assertSame(array(), $this->artifacts(), 'a refused template leaves no artifact');

        // the same templates without the options, on the same instance
        $vars = array('o' => new TemplateOptionsProbe());
        $this->assertSame('cba', $fenom->fetch('func.tpl', $vars));
        $this->assertSame('cba', $fenom->fetch('mod.tpl', $vars));
        $this->assertSame('RAN', $fenom->fetch('method.tpl', $vars));
        $this->assertSame('cba', $fenom->fetch('php.tpl', $vars));
        $this->assertSame('cba', $fenom->fetch('call.tpl', $vars));
    }

    public function testWhitelistAppliesToThePerTemplateOption()
    {
        $this->put('a.tpl', '{strrev("abc")}{"x"|str_repeat:2}');
        $fenom = $this->fenom();
        $fenom->addAllowedFunctions(array('strrev', 'str_repeat'));
        $this->assertSame('cbaxx', $fenom->getTemplate('a.tpl', pbFenom::DENY_NATIVE_FUNCS)->fetch(array()));
    }

    /* ------------------------------------------------------------------- inheritance */

    public function testIncludeInherits()
    {
        $this->put('child.tpl', '[{$v}]');
        $this->put('a.tpl', '{foreach [1,2] as $i}{include "child.tpl"}{/foreach}{include $name}{include "child.tpl" v="<i>"}');
        $fenom = $this->fenom();
        $vars  = array('v' => '<b>', 'name' => 'child.tpl');

        $this->assertSame(
            '[&lt;b&gt;][&lt;b&gt;][&lt;b&gt;][&lt;i&gt;]',
            $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars)
        );
        $this->assertSame('[<b>][<b>][<b>][<i>]', $fenom->fetch('a.tpl', $vars));
        $this->assertSame('[<b>]', $fenom->fetch('child.tpl', $vars));
    }

    public function testIncludeOfAForbiddenTemplateIsRefused()
    {
        $this->put('child.tpl', '{strrev("abc")}');
        $this->put('a.tpl', 'a{include "child.tpl"}');
        $this->put('dyn.tpl', 'a{include $name}');
        $fenom = $this->fenom();

        $this->assertSame('acba', $fenom->fetch('a.tpl'));
        foreach (array('a.tpl', 'dyn.tpl') as $name) {
            ob_start();
            try {
                $fenom->getTemplate($name, pbFenom::SANDBOX)->display(array('name' => 'child.tpl'));
                $this->fail("$name must not render child.tpl");
            } catch (\pbFenom\Error\TemplateException $e) {
                // child.tpl is compiled when the include runs, so render wraps the error
                $this->assertInstanceOf(CompileException::class, $e->getPrevious());
                $this->assertStringContainsString('Function strrev not found', $e->getMessage());
            } finally {
                ob_end_clean();
            }
        }
    }

    public function testForceIncludeInherits()
    {
        $this->put('child.tpl', '[{$v}]');
        $this->put('a.tpl', '{include "child.tpl"}');
        $vars = array('v' => '<b>');

        // the instance inlines, the option comes from the call
        $fenom = $this->fenom(pbFenom::FORCE_INCLUDE);
        $this->assertSame('[&lt;b&gt;]', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('[<b>]', $fenom->fetch('a.tpl', $vars));

        // FORCE_INCLUDE itself comes from the call: one artifact, nothing for child.tpl
        Provider::clean($this->dir . '/cache');
        $fenom = $this->fenom();
        $tpl   = $fenom->getTemplate('a.tpl', pbFenom::FORCE_INCLUDE | pbFenom::AUTO_ESCAPE);
        $this->assertSame('[&lt;b&gt;]', $tpl->fetch($vars));
        $this->assertCount(1, $this->artifacts());
    }

    public function testInsertUseImportAndExtendsInherit()
    {
        $this->put('ins.tpl', 'I{$v}');
        $this->put('blocks.tpl', '{block "used"}U{$v}{/block}');
        $this->put('macros.tpl', '{macro m($x)}M{$x}{/macro}');
        $this->put('parent.tpl', 'P{$v}{block "body"}{/block}{block "used"}{/block}');
        $this->put(
            'a.tpl',
            '{extends "parent.tpl"}{use "blocks.tpl"}{import "macros.tpl" as lib}'
            . '{block "body"}B{$v}{insert "ins.tpl"}{lib.m x=$v}{/block}'
        );
        $fenom = $this->fenom();
        $vars  = array('v' => '<');

        $this->assertSame(
            'P&lt;B&lt;I&lt;M&lt;U&lt;',
            $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars)
        );
        $this->assertSame('P<B<I<M<U<', $fenom->fetch('a.tpl', $vars));
    }

    public function testInsertedTemplateIsSandboxedToo()
    {
        $this->put('ins.tpl', '{strrev("abc")}');
        $this->put('a.tpl', 'a{insert "ins.tpl"}');
        $fenom = $this->fenom();
        $this->refused($fenom, 'a.tpl', pbFenom::SANDBOX, 'strrev');
        $this->assertSame('acba', $fenom->fetch('a.tpl'));
    }

    public function testDynamicExtendsInherits()
    {
        $this->put('parent.tpl', 'P{$v}{block "body"}{/block}');
        $this->put('a.tpl', '{extends $p}{block "body"}B{$v}{/block}');
        $fenom = $this->fenom();
        $vars  = array('v' => '<', 'p' => 'parent.tpl');

        $this->assertSame('P&lt;B&lt;', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('P<B<', $fenom->fetch('a.tpl', $vars));
    }

    public function testFetchAccessorInherits()
    {
        $this->put('child.tpl', '[{$v}]');
        $this->put('a.tpl', '{$.fetch("child.tpl")}{$.fetch($name, ["v" => "<i>"])}');
        $fenom = $this->fenom();
        $vars  = array('v' => '<b>', 'name' => 'child.tpl');

        // the child escapes its own output; what {$.fetch()} returns is then printed
        // by the parent, which escapes it once more
        $this->assertSame(
            '[&amp;lt;b&amp;gt;][&amp;lt;i&amp;gt;]',
            $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars)
        );
        $this->assertSame('[<b>][<i>]', $fenom->fetch('a.tpl', $vars));
    }

    /* ---------------------------------------------------------------- what stays put */

    public function testCodeWithoutOptionsIsUnchanged()
    {
        $this->put('child.tpl', '[{$v}]');
        $this->put('a.tpl', '{include "child.tpl"}{include $name}{$.fetch("child.tpl")}');
        $fenom = $this->fenom();
        $body  = $fenom->compile('a.tpl', false)->getBody();
        $this->assertStringContainsString('getTemplate("child.tpl")', $body);
        $this->assertStringContainsString('->fetch("child.tpl", ', $body);

        $body = $fenom->compile('a.tpl', false, pbFenom::AUTO_ESCAPE)->getBody();
        $this->assertStringContainsString('getTemplate("child.tpl", ' . pbFenom::AUTO_ESCAPE . ')', $body);
    }

    public function testOptionsDoNotLeakIntoLaterCompiles()
    {
        $this->put('a.tpl', '{$v}');
        $this->put('b.tpl', '{$v}');
        $this->put('bad.tpl', '{strrev("abc")}');
        $fenom = $this->fenom();
        $vars  = array('v' => '<');

        $this->assertSame('&lt;', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('<', $fenom->fetch('b.tpl', $vars));
        // a compile that fails must not leave its options behind either
        $this->refused($fenom, 'bad.tpl', pbFenom::SANDBOX, 'strrev');
        $this->assertSame('cba', $fenom->fetch('bad.tpl'));
        $this->assertSame('<', $fenom->compileCode('{$v}')->fetch($vars));
    }

    public function testTemplateFetchedByATagCompilerDoesNotInherit()
    {
        $this->put('plain.tpl', '{$v}');
        $this->put('a.tpl', '{$v}{probe}');
        $fenom = $this->fenom();
        $fenom->addCompiler('probe', function () use ($fenom) {
            // a template of its own, requested by name while a.tpl is being compiled
            return 'echo ' . var_export($fenom->fetch('plain.tpl', array('v' => '<p>')), true) . ';';
        });
        $vars = array('v' => '<a>');

        $this->assertSame('&lt;a&gt;<p>', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('<a>', $fenom->fetch('plain.tpl', $vars));
    }

    public function testUnderForceCompileAndDisableCache()
    {
        $this->put('child.tpl', '[{$v}]');
        $this->put('a.tpl', '{$v}{include "child.tpl"}');
        $vars = array('v' => '<');
        foreach (array(pbFenom::FORCE_COMPILE, pbFenom::DISABLE_CACHE, pbFenom::AUTO_RELOAD) as $mode) {
            Provider::clean($this->dir . '/cache');
            $fenom = $this->fenom($mode);
            $this->assertSame('&lt;[&lt;]', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars), "mode $mode");
            $this->assertSame('<[<]', $fenom->fetch('a.tpl', $vars), "mode $mode");
        }
    }
}

class TemplateOptionsProbe
{
    public function run(): string
    {
        return 'RAN';
    }
}
