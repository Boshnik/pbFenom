<?php

namespace pbFenom;

use pbFenom\Error\CompileException;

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
            $this->assertStringStartsWith('Unclosed string in tag in line 2', $e->getMessage());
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
}
