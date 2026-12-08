<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;
use pbFenom\Error\TemplateException;

/**
 * compileCode($code, $name, $options): an inline template (MODX / PageBlocks keep them in
 * the database) gets per-call options the way getTemplate($name, $options) does, and
 * every template it reaches inherits them. compileCode() used to take no options, so
 * a sandboxed inline template needed a sandboxed instance.
 */
class CompileCodeOptionsTest extends TestCase
{
    private string $dir;

    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pbfenom_codeopts_' . getmypid();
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

    /**
     * The inline template must be refused under SANDBOX: at compile time, or, for what
     * is looked up at render time, when it is rendered. Then the instance must be as it was.
     */
    private function refused(pbFenom $fenom, string $code, string $message, array $vars = array()): void
    {
        $options   = $fenom->getOptions();
        $signature = $fenom->getSignature();
        $level     = ob_get_level();
        try {
            $fenom->compileCode($code, 'inline.tpl', pbFenom::SANDBOX)->fetch($vars);
            $this->fail("$code must be refused under SANDBOX");
        } catch (TemplateException $e) {
            // a nested template compiled at render time: render wraps the error, once
            // for every template rendered on the way to it
            $cause = $e;
            while ($cause instanceof TemplateException && $cause->getPrevious()) {
                $cause = $cause->getPrevious();
            }
            $this->assertInstanceOf(CompileException::class, $cause, $code);
            $this->assertStringContainsString($message, $cause->getMessage(), $code);
        } catch (CompileException $e) {
            $this->assertStringContainsString($message, $e->getMessage(), $code);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $this->assertSame($options, $fenom->getOptions(), $code);
        $this->assertSame($signature, $fenom->getSignature(), $code);
    }

    /* ------------------------------------------------------------ the template itself */

    public function testAutoEscape()
    {
        $fenom = $this->fenom();
        $tpl   = $fenom->compileCode('<b>{$x}</b>', 'inline.tpl', pbFenom::AUTO_ESCAPE);
        $this->assertSame('<b>&lt;i&gt;</b>', $tpl->fetch(array('x' => '<i>')));
        $this->assertSame(pbFenom::AUTO_ESCAPE, $tpl->getOptions());
        $this->assertSame(pbFenom::AUTO_ESCAPE, $tpl->getExtraOptions());
        $this->assertSame('inline.tpl', $tpl->getName());
        $this->assertSame(0, $fenom->getOptions());
        $this->assertSame(array(), $this->artifacts(), 'an inline template stores nothing');

        // the same code without options, on the same instance
        $this->assertSame('<b><i></b>', $fenom->compileCode('<b>{$x}</b>', 'inline.tpl')->fetch(array('x' => '<i>')));
        $this->assertSame('<b><i></b>', $fenom->compileCode('<b>{$x}</b>')->fetch(array('x' => '<i>')));
    }

    public function testSandbox()
    {
        $fenom = $this->fenom();
        try {
            $fenom->compileCode('{phpversion()}', 'inline.tpl', pbFenom::SANDBOX);
            $this->fail('phpversion() must be refused');
        } catch (CompileException $e) {
            $this->assertStringContainsString('phpversion', $e->getMessage());
        }
        $this->refused($fenom, '{$o->run()}', 'Forbidden to call methods');
        $this->refused($fenom, '{$.php.strrev("abc")}', 'is disabled');
        $this->refused($fenom, '{"abc"|strrev}', 'strrev');
        $this->assertSame('cba', $fenom->compileCode('{"abc"|strrev}')->fetch(array()));
    }

    public function testOptionTheInstanceAlreadyHasAddsNothing()
    {
        $this->put('inc.tpl', '[{$v}]');
        $fenom = $this->fenom(pbFenom::AUTO_ESCAPE);
        $tpl   = $fenom->compileCode('{$v}{include "inc.tpl"}', 'inline.tpl', pbFenom::AUTO_ESCAPE);
        $this->assertSame(0, $tpl->getExtraOptions());
        $this->assertStringContainsString('getTemplate("inc.tpl")', $tpl->getBody());
        $this->assertSame('&lt;[&lt;]', $tpl->fetch(array('v' => '<')));
        $this->assertCount(1, $this->artifacts());
    }

    /* ------------------------------------------------------- inheritance: AUTO_ESCAPE */

    public function testIncludeInherits()
    {
        $this->put('inc.tpl', '[{$v}]');
        $fenom = $this->fenom();
        $vars  = array('v' => '<b>', 'name' => 'inc.tpl');
        $tpl   = $fenom->compileCode(
            '{foreach [1,2] as $i}{include "inc.tpl"}{/foreach}{include $name}{include "inc.tpl" v="<i>"}',
            'inline.tpl',
            pbFenom::AUTO_ESCAPE
        );
        $this->assertStringContainsString('getTemplate("inc.tpl", ' . pbFenom::AUTO_ESCAPE . ')', $tpl->getBody());
        $this->assertSame('[&lt;b&gt;][&lt;b&gt;][&lt;b&gt;][&lt;i&gt;]', $tpl->fetch($vars));
        $this->assertSame('[<b>]', $fenom->fetch('inc.tpl', $vars));
    }

    public function testForceIncludeInherits()
    {
        $this->put('inc.tpl', '[{$v}]');
        $vars = array('v' => '<b>');

        // the instance inlines, the option comes from the call
        $fenom = $this->fenom(pbFenom::FORCE_INCLUDE);
        $this->assertSame('[&lt;b&gt;]', $fenom->compileCode('{include "inc.tpl"}', 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('[<b>]', $fenom->compileCode('{include "inc.tpl"}', 'inline.tpl')->fetch($vars));
        $this->assertSame(array(), $this->artifacts(), 'an inlined template stores nothing');

        // FORCE_INCLUDE itself comes from the call
        $fenom = $this->fenom();
        $tpl   = $fenom->compileCode('{include "inc.tpl"}', 'inline.tpl', pbFenom::FORCE_INCLUDE | pbFenom::AUTO_ESCAPE);
        $this->assertStringNotContainsString('getTemplate', $tpl->getBody());
        $this->assertSame('[&lt;b&gt;]', $tpl->fetch($vars));
        $this->assertSame(array(), $this->artifacts());
    }

    public function testInsertUseImportAndStaticExtendsInherit()
    {
        $this->put('ins.tpl', 'I{$v}');
        $this->put('blocks.tpl', '{block "used"}U{$v}{/block}');
        $this->put('macros.tpl', '{macro m($x)}M{$x}{/macro}');
        $this->put('parent.tpl', 'P{$v}{block "body"}{/block}{block "used"}{/block}');
        $code = '{extends "parent.tpl"}{use "blocks.tpl"}{import "macros.tpl" as lib}'
            . '{block "body"}B{$v}{insert "ins.tpl"}{lib.m x=$v}{/block}';
        $fenom = $this->fenom();
        $vars  = array('v' => '<');

        $this->assertSame('P&lt;B&lt;I&lt;M&lt;U&lt;', $fenom->compileCode($code, 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('P<B<I<M<U<', $fenom->compileCode($code, 'inline.tpl')->fetch($vars));
        $this->assertSame(array(), $this->artifacts(), 'everything is compiled into the inline template');
    }

    public function testDynamicExtendsInherits()
    {
        // {extends $p} renders the chain by name, so it is reached through a named
        // template: an inline one has no name to be loaded by, with or without options
        $this->put('parent.tpl', 'P{$v}{block "body"}{/block}');
        $this->put('child.tpl', '{extends $p}{block "body"}B{$v}{/block}');
        $code  = '{include "child.tpl"}';
        $fenom = $this->fenom();
        $vars  = array('v' => '<', 'p' => 'parent.tpl');

        $this->assertSame('P&lt;B&lt;', $fenom->compileCode($code, 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('P<B<', $fenom->compileCode($code, 'inline.tpl')->fetch($vars));
        $this->assertSame('P<B<', $fenom->fetch('child.tpl', $vars));
    }

    public function testFetchAccessorInherits()
    {
        $this->put('inc.tpl', '[{$v}]');
        $code  = '{$.fetch("inc.tpl")}{$.fetch($name, ["v" => "<i>"])}';
        $fenom = $this->fenom();
        $vars  = array('v' => '<b>', 'name' => 'inc.tpl');

        // the nested template escapes its own output; what {$.fetch()} returns is then
        // printed by the inline template, which escapes it once more
        $this->assertSame(
            '[&amp;lt;b&amp;gt;][&amp;lt;i&amp;gt;]',
            $fenom->compileCode($code, 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars)
        );
        $this->assertSame('[<b>][<i>]', $fenom->compileCode($code, 'inline.tpl')->fetch($vars));
    }

    public function testMacrosInherit()
    {
        $code  = '{macro m($x)}M{$x}{/macro}{macro.m x=$v}';
        $fenom = $this->fenom();
        $vars  = array('v' => '<');
        $this->assertSame('M&lt;', $fenom->compileCode($code, 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('M<', $fenom->compileCode($code, 'inline.tpl')->fetch($vars));
    }

    /* ----------------------------------------------------------- inheritance: SANDBOX */

    public function testNestedTemplatesAreSandboxed()
    {
        $this->put('bad.tpl', '{phpversion()}');
        $this->put('blocks.tpl', '{block "b"}{phpversion()}{/block}');
        $this->put('macros.tpl', '{macro m()}{phpversion()}{/macro}');
        $this->put('parent.tpl', '{phpversion()}{block "body"}{/block}');
        $this->put('dyn.tpl', '{extends $p}{block "body"}x{/block}');
        $fenom  = $this->fenom();
        $forced = $this->fenom(pbFenom::FORCE_INCLUDE);
        $vars   = array('name' => 'bad.tpl', 'p' => 'parent.tpl');

        // DENY_ACCESSOR of the call refuses {$.fetch()} itself
        $this->refused($fenom, '{$.fetch("bad.tpl")}', 'Accessor $.fetch is disabled');
        // whitelisted, it fetches under the call's options
        $fenom->allowAccessors(array('fetch'));

        foreach (array(
            '{include "bad.tpl"}',
            '{include $name}',
            '{insert "bad.tpl"}',
            '{extends "parent.tpl"}{block "body"}x{/block}',
            '{include "dyn.tpl"}',
            '{use "blocks.tpl"}',
            '{import "macros.tpl" as lib}{lib.m}',
            '{$.fetch("bad.tpl")}',
            '{$.fetch($name)}',
            '{macro m()}{phpversion()}{/macro}{macro.m}',
        ) as $code) {
            $this->refused($fenom, $code, 'phpversion', $vars);
        }
        // FORCE_INCLUDE from the instance, and from the call
        $this->refused($forced, '{include "bad.tpl"}', 'phpversion');
        try {
            $fenom->compileCode('{include "bad.tpl"}', 'inline.tpl', pbFenom::SANDBOX | pbFenom::FORCE_INCLUDE);
            $this->fail('FORCE_INCLUDE from the call must compile bad.tpl under SANDBOX');
        } catch (CompileException $e) {
            $this->assertStringContainsString('phpversion', $e->getMessage());
        }

        // the same templates without the options, on the same instances
        $version = phpversion();
        $this->assertSame($version, $fenom->compileCode('{include "bad.tpl"}')->fetch(array()));
        $this->assertSame($version, $fenom->compileCode('{insert "bad.tpl"}')->fetch(array()));
        $this->assertSame($version . 'x', $fenom->compileCode('{extends "parent.tpl"}{block "body"}x{/block}')->fetch($vars));
        $this->assertSame($version . 'x', $fenom->compileCode('{include "dyn.tpl"}')->fetch($vars));
        $this->assertSame('', $fenom->compileCode('{use "blocks.tpl"}')->fetch($vars));
        $this->assertSame($version, $fenom->compileCode('{macro m()}{phpversion()}{/macro}{macro.m}')->fetch($vars));
        $this->assertSame($version, $fenom->compileCode('{import "macros.tpl" as lib}{lib.m}')->fetch(array()));
        $this->assertSame($version, $fenom->compileCode('{$.fetch($name)}')->fetch($vars));
        $this->assertSame($version, $forced->compileCode('{include "bad.tpl"}')->fetch(array()));
        $this->assertSame($version, $fenom->fetch('bad.tpl'));
    }

    public function testSandboxedIncludeOfAnAllowedTemplate()
    {
        $this->put('ok.tpl', '[{$v|upper}]');
        $fenom = $this->fenom();
        $fenom->allowAccessors(array('fetch'));
        $tpl   = $fenom->compileCode('{include "ok.tpl"}{insert "ok.tpl"}{$.fetch("ok.tpl")}', 'inline.tpl', pbFenom::SANDBOX);
        $this->assertSame('[A][A][A]', $tpl->fetch(array('v' => 'a')));
    }

    /* ---------------------------------------------------------------- what stays put */

    public function testTheInstanceKeepsNothing()
    {
        $this->put('a.tpl', '{$v}');
        $fenom     = $this->fenom(pbFenom::FORCE_VERIFY);
        $options   = $fenom->getOptions();
        $signature = $fenom->getSignature();
        $vars      = array('v' => '<');

        $this->assertSame('&lt;', $fenom->compileCode('{$v}', 'inline.tpl', pbFenom::AUTO_ESCAPE | pbFenom::SANDBOX)->fetch($vars));
        $this->assertSame($options, $fenom->getOptions());
        $this->assertSame($signature, $fenom->getSignature());
        $this->assertSame($options, $fenom->getRawTemplate()->getOptions());
        $this->assertSame('<', $fenom->compileCode('{$v}')->fetch($vars));
        $this->assertSame('<', $fenom->fetch('a.tpl', $vars));
        $this->assertSame('<', $fenom->compile('a.tpl', false)->fetch($vars));
    }

    public function testTheInstanceKeepsNothingAfterAnException()
    {
        $this->put('bad.tpl', '{"abc"|strrev}');
        $fenom     = $this->fenom();
        $options   = $fenom->getOptions();
        $signature = $fenom->getSignature();

        // refused in the inline template itself, in an inserted one, and a syntax error
        foreach (array('{"abc"|strrev}', '{insert "bad.tpl"}', '{if}', '{include "missing.tpl"}') as $code) {
            try {
                $fenom->compileCode($code, 'inline.tpl', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE);
                $this->fail("$code must not compile");
            } catch (CompileException $e) {
            }
            $this->assertSame($options, $fenom->getOptions(), $code);
            $this->assertSame($signature, $fenom->getSignature(), $code);
            $this->assertSame($options, $fenom->getRawTemplate()->getOptions(), $code);
            $this->assertSame('cba<', $fenom->compileCode('{"abc"|strrev}{$v}')->fetch(array('v' => '<')), $code);
            $this->assertSame('cba', $fenom->fetch('bad.tpl'), $code);
        }
    }

    public function testCompileCodeInsideACompileKeepsTheOuterOptions()
    {
        // a tag compiler that compiles an inline snippet while a template requested with
        // options is being compiled: the snippet keeps them, as it did before, and its
        // own options are added only for its own compile
        $this->put('a.tpl', '{$v}{probe}{$v}');
        $fenom = $this->fenom();
        $seen  = array();
        $fenom->addCompiler('probe', function () use ($fenom, &$seen) {
            $seen[] = $fenom->compileCode('{$v}')->getOptions();
            $seen[] = $fenom->compileCode('{$v}', 'snippet', pbFenom::FORCE_VERIFY)->getOptions();
            $seen[] = $fenom->getRawTemplate()->getOptions();
            return '';
        });
        $this->assertSame('&lt;&lt;', $fenom->getTemplate('a.tpl', pbFenom::AUTO_ESCAPE)->fetch(array('v' => '<')));
        $this->assertSame(
            array(pbFenom::AUTO_ESCAPE, pbFenom::AUTO_ESCAPE | pbFenom::FORCE_VERIFY, pbFenom::AUTO_ESCAPE),
            $seen
        );
    }

    /* ------------------------------------------------------------------------ caching */

    public function testPlainArtifactFirstThenInlineWithOptions()
    {
        $this->put('inc.tpl', '[{$v}]');
        $vars = array('v' => '<');

        $this->assertSame('[<]', $this->fenom()->fetch('inc.tpl', $vars));
        $this->assertCount(1, $this->artifacts());
        // a new instance finds the plain artifact on disk and must not use it
        $fenom = $this->fenom();
        $this->assertSame('[&lt;]', $fenom->compileCode('{include "inc.tpl"}', 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertCount(2, $this->artifacts());
        // and the same instance still serves the plain one
        $this->assertSame('[<]', $fenom->fetch('inc.tpl', $vars));
        $this->assertSame('[<]', $this->fenom()->fetch('inc.tpl', $vars));
        $this->assertCount(2, $this->artifacts());
    }

    public function testInlineWithOptionsFirstThenPlainArtifact()
    {
        $this->put('inc.tpl', '[{$v}]');
        $vars = array('v' => '<');

        $fenom = $this->fenom();
        $this->assertSame('[&lt;]', $fenom->compileCode('{include "inc.tpl"}', 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertCount(1, $this->artifacts());
        $this->assertSame('[<]', $fenom->fetch('inc.tpl', $vars));
        $this->assertSame('[<]', $this->fenom()->fetch('inc.tpl', $vars));
        $this->assertCount(2, $this->artifacts());
        // and back: the escaped artifact is still there, and still escaped
        $this->assertSame('[&lt;]', $this->fenom()->compileCode('{include "inc.tpl"}', 'inline.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertSame('[&lt;]', $this->fenom()->getTemplate('inc.tpl', pbFenom::AUTO_ESCAPE)->fetch($vars));
        $this->assertCount(2, $this->artifacts());
    }
}
