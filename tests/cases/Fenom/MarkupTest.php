<?php

namespace pbFenom;

/**
 * A string rendered under auto_escape is markup; printing it from a variable keeps it.
 */
class MarkupTest extends TestCase
{
    private function auto(string $code, array $vars = []): string
    {
        return $this->fenom->compileCode($code, 'runtime.tpl', \pbFenom::AUTO_ESCAPE)->fetch($vars);
    }

    public function testFetchResultIsPrintedAsItIs()
    {
        $html = $this->auto('<div class="b">{$v}</div>', ['v' => '<i>']);
        $this->assertSame('<div class="b">&lt;i&gt;</div>', $html);
        $this->assertTrue(Markup::isMarked($html));

        $this->assertSame('[<div class="b">&lt;i&gt;</div>]', $this->auto('[{$h}]', ['h' => $html]));
        $this->assertSame('[<div class="b">&lt;i&gt;</div>]', $this->auto('[{raw $h}]', ['h' => $html]));
    }

    public function testOutputWithoutAutoEscapeIsNotMarked()
    {
        $html = $this->fenom->compileCode('<b>{$v}</b>', 'plain.tpl', 0)->fetch(['v' => '<i>']);
        $this->assertSame('<b><i></b>', $html);
        $this->assertFalse(Markup::isMarked($html));
        $this->assertSame('&lt;b&gt;&lt;i&gt;&lt;/b&gt;', $this->auto('{$h}', ['h' => $html]));
    }

    public function testAnythingBuiltFromMarkupIsEscapedAgain()
    {
        $html = $this->auto('<b>x</b>');
        $this->assertSame('&lt;b&gt;x&lt;/b&gt;&lt;b&gt;x&lt;/b&gt;', $this->auto('{$h}', ['h' => $html . $html]));
        $this->assertSame(' &lt;b&gt;x&lt;/b&gt;', $this->auto('{$h}', ['h' => ' ' . $html]));
        // only the bytes count: a result equal to a marked string is that string
        $this->assertSame('<b>x</b>', $this->auto('{$h|trim}', ['h' => ' ' . $html]));

        $joined = Markup::mark($html . $html);
        $this->assertSame('<b>x</b><b>x</b>', $this->auto('{$h}', ['h' => $joined]));
    }

    public function testModifierResultIsANewString()
    {
        $html = $this->auto('<b>x</b>');
        $this->assertSame('&lt;B&gt;X&lt;/B&gt;', $this->auto('{$h|upper}', ['h' => $html]));
    }

    public function testQuotesOfTheTextBecomeEntities()
    {
        $html = Markup::mark('<p class="t">" onmouseover="x</p>');
        $this->assertSame(
            '<i title="<p class="t">&quot; onmouseover=&quot;x</p>"></i>',
            $this->auto('<i title="{$h}"></i>', ['h' => $html])
        );
        $this->assertSame("<a x-show=\"a > b\">it&#039;s</a>", Markup::textQuotes("<a x-show=\"a > b\">it's</a>"));
        $this->assertSame('<script>var a = "<b>";</script>&quot;', Markup::textQuotes('<script>var a = "<b>";</script>"'));
        $this->assertSame('<style>a[x="y"]{}</style>', Markup::textQuotes('<style>a[x="y"]{}</style>'));
        $this->assertSame('<!-- "c" -->', Markup::textQuotes('<!-- "c" -->'));
    }

    public function testStringsThatEscapeToThemselvesAreNotKept()
    {
        Markup::mark('plain text');
        $this->assertFalse(Markup::isMarked('plain text'));
        Markup::mark('');
        $this->assertFalse(Markup::isMarked(''));
    }

    public function testTheRegistryIsBounded()
    {
        $chunk = str_repeat('<b>x</b>', 1024 * 128);
        $first = Markup::mark('<i>first</i>' . $chunk);
        for ($i = 0; $i < 10; $i++) {
            Markup::mark("<i>$i</i>" . $chunk);
        }
        $this->assertFalse(Markup::isMarked($first));
        $this->assertTrue(Markup::isMarked('<i>9</i>' . $chunk));
    }

    public function testWithoutAutoEscapeNothingChanges()
    {
        $code = $this->fenom->compileCode('{$h}', 'off.tpl', 0)->getTemplateCode();
        $this->assertStringNotContainsString('Markup', $code);
        $html = Markup::mark('<b>x</b>');
        $this->assertSame('<b>x</b>', $this->fenom->compileCode('{$h}', 'off2.tpl', 0)->fetch(['h' => $html]));
    }
}
