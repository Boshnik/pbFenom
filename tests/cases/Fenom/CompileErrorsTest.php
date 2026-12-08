<?php

namespace pbFenom;

use pbFenom\Error\CompileException;
use pbFenom\Error\ProviderNotFoundException;
use pbFenom\Error\SecurityException;
use pbFenom\Error\TemplateException;

/**
 * Templates that used to compile into broken PHP, or to take quadratic time before
 * failing, are rejected by the compiler with a CompileException.
 */
class CompileErrorsTest extends TestCase
{
    private string $sandbox;

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_compileerrors_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    public function testForWithoutToIsCompileError()
    {
        $this->execError('{for $i=1}{$i}{/for}', CompileException::class, "Tag {for} requires the 'to' parameter");
    }

    public function testForWithoutToLeavesNoArtifact()
    {
        file_put_contents($this->sandbox . '/tpl/for.tpl', '{for $i=1}{$i}{/for}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', \pbFenom::AUTO_RELOAD);
        try {
            $fenom->fetch('for.tpl');
            $this->fail('Expected CompileException');
        } catch (CompileException $e) {
            $this->assertStringContainsString("Tag {for} requires the 'to' parameter in for.tpl line 1", $e->getMessage());
        }
        $this->assertSame([], glob($this->sandbox . '/cache/*'));
    }

    public function testForWithToStillWorks()
    {
        $this->exec('{for $i=1 to=3}{$i}{/for}', [], '123');
        file_put_contents($this->sandbox . '/tpl/for.tpl', '{for $i=1 to=3}{$i}{/for}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', \pbFenom::AUTO_RELOAD);
        $this->assertSame('123', $fenom->fetch('for.tpl'));
        $this->assertCount(1, glob($this->sandbox . '/cache/*.php'));
    }

    public function testUnclosedStringInTagFailsFast()
    {
        $code  = "a\n" . '{"' . str_repeat('}', 100000);
        $start = hrtime(true);
        try {
            $this->fenom->compileCode($code, 'inline.tpl');
            $this->fail('Expected CompileException');
        } catch (CompileException $e) {
            $elapsed = (hrtime(true) - $start) / 1e9;
            $this->assertStringStartsWith('Unclosed string in tag in inline.tpl line 2', $e->getMessage());
            $this->assertSame(2, $e->getLine());
        }
        // a handful of milliseconds with the limit; without it the tag was re-tokenized at every '}' (seconds)
        $this->assertLessThan(1.0, $elapsed);
    }

    public function testClosingBracesInsideStringsStillWork()
    {
        $this->exec('{set $x = \'{"a":{"b":{}}}\'}{$x}', [], '{"a":{"b":{}}}');
        $this->exec('{var $x = "{"}{$x}', [], '{');
        $this->fenom->addFunction('fx', function (array $params) {
            return $params['data'];
        });
        $this->exec('{fx data=\'{"a":{"b":{}}}\'}', [], '{"a":{"b":{}}}');
        $many = str_repeat('}', 900);
        $this->exec('{set $x = "' . $many . '"}{$x|length}', [], '900');
    }

    /* ------------------------------------- errors that are not policy violations */

    public function testMissingIncludeIsCompileErrorNotSecurityError()
    {
        $this->execError('{include "nope.tpl"}', CompileException::class, 'Template nope.tpl not found');
        $this->execError('{include "x:nope.tpl"}', CompileException::class, 'Template x:nope.tpl not found');
    }

    public function testUnknownProviderIsCompileErrorNotSecurityError()
    {
        $this->execError(
            '{include "x:nope.tpl"}',
            CompileException::class,
            "Provider for 'x' not found",
            \pbFenom::FORCE_INCLUDE
        );
        $this->execError('{import "x:nope.tpl"}', CompileException::class, "Provider for 'x' not found");
        $this->execError('{use "x:nope.tpl"}', CompileException::class, "Provider for 'x' not found");
    }

    private function sandboxFenom(): \pbFenom
    {
        return \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
    }

    /**
     * @return CompileException the exception fetch() threw
     */
    private function fetchCompileError(\pbFenom $fenom, string $name): CompileException
    {
        try {
            $fenom->fetch($name, []);
        } catch (CompileException $e) {
            $this->assertSame(CompileException::class, get_class($e));
            return $e;
        }
        $this->fail("Expected CompileException from $name");
    }

    public function testUnknownProviderInExtendsIsCompileError()
    {
        file_put_contents($this->sandbox . '/tpl/child.tpl', "line 1\n{extends 'zz:foo.tpl'}\n{block 'b'}x{/block}");
        $e = $this->fetchCompileError($this->sandboxFenom(), 'child.tpl');
        $this->assertStringStartsWith("Provider for 'zz' not found in child.tpl line 2", $e->getMessage());
        $this->assertSame('child.tpl', $e->getFile());
        $this->assertSame(2, $e->getLine());
        $this->assertInstanceOf(ProviderNotFoundException::class, $e->getPrevious());
        $this->assertSame([], glob($this->sandbox . '/cache/*'));

        // inline, like {include}/{import}/{use}
        $this->execError('{extends "x:nope.tpl"}', CompileException::class, "Provider for 'x' not found in inline.tpl line 1");
    }

    public function testUnknownProviderDeeperInTheExtendsChainNamesThatParent()
    {
        file_put_contents($this->sandbox . '/tpl/child.tpl', "{extends 'mid.tpl'}\n{block 'b'}x{/block}");
        file_put_contents($this->sandbox . '/tpl/mid.tpl', "mid\n\n{extends 'zz:top.tpl'}");
        $e = $this->fetchCompileError($this->sandboxFenom(), 'child.tpl');
        $this->assertStringStartsWith("Provider for 'zz' not found in mid.tpl line 3", $e->getMessage());
        $this->assertSame('mid.tpl', $e->getFile());
        $this->assertSame(3, $e->getLine());
    }

    public function testMissingParentInExtendsIsCompileError()
    {
        file_put_contents($this->sandbox . '/tpl/child.tpl', "line 1\n{extends 'nope.tpl'}\n{block 'b'}x{/block}");
        $e = $this->fetchCompileError($this->sandboxFenom(), 'child.tpl');
        $this->assertStringStartsWith('Template nope.tpl not found in child.tpl line 2', $e->getMessage());
        $this->assertSame('child.tpl', $e->getFile());
        $this->assertSame(2, $e->getLine());
        $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        $this->assertSame([], glob($this->sandbox . '/cache/*'));

        $this->execError('{extends "nope.tpl"}', CompileException::class, 'Template nope.tpl not found in inline.tpl line 1');
    }

    public function testMissingParentDeeperInTheExtendsChainNamesThatParent()
    {
        file_put_contents($this->sandbox . '/tpl/child.tpl', "{extends 'mid.tpl'}\n{block 'b'}x{/block}");
        file_put_contents($this->sandbox . '/tpl/mid.tpl', "mid\n\n{extends 'nope.tpl'}");
        $e = $this->fetchCompileError($this->sandboxFenom(), 'child.tpl');
        $this->assertStringStartsWith('Template nope.tpl not found in mid.tpl line 3', $e->getMessage());
        $this->assertSame('mid.tpl', $e->getFile());
        $this->assertSame(3, $e->getLine());
    }

    public function testCompileErrorInTheParentStillNamesTheParent()
    {
        file_put_contents($this->sandbox . '/tpl/child.tpl', "{extends 'parent.tpl'}\n{block 'b'}x{/block}");
        file_put_contents($this->sandbox . '/tpl/parent.tpl', "p\n{if 1}");
        $e = $this->fetchCompileError($this->sandboxFenom(), 'child.tpl');
        $this->assertStringStartsWith('Unclosed tag: {if} opened in parent.tpl line 2', $e->getMessage());
        $this->assertSame('parent.tpl', $e->getFile());
    }

    public function testMissingTemplateAtTopLevelIsStillRuntimeException()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Template nope.tpl not found');
        $this->sandboxFenom()->fetch('nope.tpl', []);
    }

    public function testUnknownProviderAtTopLevelIsStillProviderNotFound()
    {
        $this->expectException(ProviderNotFoundException::class);
        $this->expectExceptionMessage("Provider for 'zz' not found");
        $this->sandboxFenom()->fetch('zz:foo.tpl', []);
    }

    /**
     * A dynamic name is only known when the template runs: an unknown scheme then fails
     * the render like a dynamic {include $name} does, with the provider error as cause.
     */
    public function testUnknownProviderInDynamicExtendsFailsTheRender()
    {
        file_put_contents($this->sandbox . '/tpl/dyn.tpl', "{extends \$p}\n{block 'b'}x{/block}");
        file_put_contents($this->sandbox . '/tpl/dinc.tpl', "{include \$p}");
        $fenom = $this->sandboxFenom();
        foreach (['dyn.tpl', 'dinc.tpl'] as $name) {
            try {
                $fenom->fetch($name, ['p' => 'zz:foo.tpl']);
                $this->fail("Expected TemplateException from $name");
            } catch (TemplateException $e) {
                $this->assertStringContainsString("`$name`: Provider for 'zz' not found", $e->getMessage());
                $this->assertInstanceOf(ProviderNotFoundException::class, $e->getPrevious());
            }
        }
    }

    /* ------------------------------------- unclosed constructs name the template */

    public static function providerUnclosed(): array
    {
        return [
            'block tag'       => ["a\n{if 1}\nfoo", 'Unclosed tag: {if} opened in u.tpl line 2', 2],
            'nested tags'     => ["{if 1}\n{foreach \$a as \$b}\n", 'Unclosed tags in u.tpl: {if} opened on line 1, {foreach} opened on line 2', 2],
            'tag at the end'  => ["a\n\n{\$x", 'Unclosed tag in u.tpl line 3', 3],
            'comment'         => ["a\n{\$x}\n\n{* never closed", 'Unclosed comment block in u.tpl line 4', 4],
            'string in a tag' => ["a\n" . '{"' . str_repeat('}', 1001), 'Unclosed string in tag in u.tpl line 2', 2],
        ];
    }

    /**
     * @dataProvider providerUnclosed
     */
    public function testUnclosedConstructNamesTemplateAndLine(string $src, string $message, int $line)
    {
        file_put_contents($this->sandbox . '/tpl/u.tpl', $src);
        $e = $this->fetchCompileError($this->sandboxFenom(), 'u.tpl');
        $this->assertStringStartsWith($message, $e->getMessage());
        $this->assertSame('u.tpl', $e->getFile());
        $this->assertSame($line, $e->getLine());
    }

    public function testTagNestingErrorsAreCompileErrorsNotSecurityErrors()
    {
        $this->fenom->addBlockCompiler(
            'probe_sub',
            function (Tokenizer $tokens, Tag $scope) {
                return $scope->tag('nope', $tokens);
            },
            function () {
                return '';
            }
        );
        $this->execError('{probe_sub}{/probe_sub}', CompileException::class, 'The block tag probe_sub no have tag nope');

        $this->fenom->addCompiler('probe_end', function (Tokenizer $tokens, Tag $tag) {
            return $tag->end($tokens);
        });
        $this->execError('{probe_end}', CompileException::class, 'Tag probe_end already closed');
    }

    /**
     * A third-party tag compiler signals a policy violation with \LogicException, as the
     * built-in ones do; it still arrives as SecurityException.
     */
    public function testLogicExceptionFromTagCompilerIsStillSecurityError()
    {
        $this->fenom->addCompiler('probe_policy', function () {
            throw new \LogicException('Probe is forbidden');
        });
        $this->execError('{probe_policy}', SecurityException::class, 'Probe is forbidden');

        $this->fenom->addCompiler('probe_argument', function () {
            throw new \InvalidArgumentException('Probe argument is forbidden');
        });
        $this->execError('{probe_argument}', SecurityException::class, 'Probe argument is forbidden');
    }
}
