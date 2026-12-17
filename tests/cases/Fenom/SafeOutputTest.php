<?php

namespace pbFenom;

/**
 * Modifiers and functions the host marks as returning markup (addSafeModifiers(),
 * addSafeFunctions()): under auto_escape their result is printed as is, decided at
 * compile time from how the expression is built, the same rule as a trailing |escape.
 */
class SafeOutputTest extends TestCase
{
    private const H = '<b>x</b>';
    private const H_ESC = '&lt;b&gt;x&lt;/b&gt;';

    public function setUp(): void
    {
        parent::setUp();
        $this->fenom->addModifier('card', static fn($v) => '<i>' . htmlspecialchars((string)$v) . '</i>');
        $this->fenom->addModifier('plain_card', static fn($v) => '<i>' . $v . '</i>');
        $this->fenom->addFunction('widget', static fn($params) => '<i>' . ($params['text'] ?? '') . '</i>');
        $this->fenom->addFunctionSmart('smart_widget', static fn($text) => '<u>' . $text . '</u>');
        $this->fenom->addBlockFunction('wrap', static fn($params, $content) => '<div>' . $content . '</div>');
        $this->fenom->addSafeModifiers(['card']);
        $this->fenom->addSafeFunctions(['widget', 'smart_widget', 'wrap']);
    }

    public static function providerAutoEscape(): array
    {
        $h = self::H;
        $e = self::H_ESC;
        return [
            'safe modifier last'           => ['{$h|card}', '<i>' . $e . '</i>'],
            'safe modifier after another'  => ['{$h|upper|card}', '<i>&lt;B&gt;X&lt;/B&gt;</i>'],
            'modifier after safe one'      => ['{$h|card|upper}', '&lt;I&gt;&amp;LT;B&amp;GT;X&amp;LT;/B&amp;GT;&lt;/I&gt;'],
            'concat after safe one'        => ['{$h|card ~ "!"}', '&lt;i&gt;&amp;lt;b&amp;gt;x&amp;lt;/b&amp;gt;&lt;/i&gt;!'],
            'ternary after safe one'       => ['{$h|card ?: "-"}', '&lt;i&gt;&amp;lt;b&amp;gt;x&amp;lt;/b&amp;gt;&lt;/i&gt;'],
            'safe modifier in an argument' => ['{$h|append:($h|card)}', htmlspecialchars($h . '<i>' . $e . '</i>', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5)],
            'not marked'                   => ['{$h|plain_card}', '&lt;i&gt;' . $e . '&lt;/i&gt;'],
            'called as a function'         => ['{card($h)}', '<i>' . $e . '</i>'],
            'function form, then concat'   => ['{card($h) ~ "!"}', '&lt;i&gt;&amp;lt;b&amp;gt;x&amp;lt;/b&amp;gt;&lt;/i&gt;!'],
            'safe inline function'         => ['{widget text="<s>"}', '<i><s></i>'],
            'safe smart function'          => ['{smart_widget text="<s>"}', '<u><s></u>'],
            'safe function, :escape wins'  => ['{widget:escape text="<s>"}', '&lt;i&gt;&lt;s&gt;&lt;/i&gt;'],
            'ordinary function'            => ['{test_function text=$h}', $e],
            'safe block: body escaped'     => ['{wrap}{$h}<p>{/wrap}', '<div>' . $e . '<p></div>'],
            'safe block: raw in body'      => ['{wrap}{raw $h}{/wrap}', '<div>' . $h . '</div>'],
            // the ordinary block takes its body raw and escapes the result once
            'safe block inside ordinary'   => ['{test_block_function}{wrap}{$h}{/wrap}{/test_block_function}', '&lt;div&gt;' . $e . '&lt;/div&gt;'],
            'ordinary block unchanged'     => ['{test_block_function}{$h}<p>{/test_block_function}', $e . '&lt;p&gt;'],
            'escape after safe block'      => ['{wrap}a{/wrap}{$h}', '<div>a</div>' . $e],
            'raw of a safe modifier'       => ['{raw $h|card}', '<i>' . $e . '</i>'],
        ];
    }

    /**
     * @dataProvider providerAutoEscape
     */
    public function testAutoEscape(string $code, string $expected)
    {
        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);
        $this->assertRender($code, $expected, ['h' => self::H]);
    }

    public static function providerWithoutAutoEscape(): array
    {
        $h = self::H;
        $e = self::H_ESC;
        return [
            ['{$h|card}', '<i>' . $e . '</i>'],
            ['{$h|card|upper}', '<I>&LT;B&GT;X&LT;/B&GT;</I>'],
            ['{widget text=$h}', '<i>' . $h . '</i>'],
            ['{wrap}{$h}{/wrap}', '<div>' . $h . '</div>'],
            ['{test_block_function}{$h}{/test_block_function}', $h],
        ];
    }

    /**
     * The lists change nothing without auto_escape.
     *
     * @dataProvider providerWithoutAutoEscape
     */
    public function testWithoutAutoEscape(string $code, string $expected)
    {
        $this->fenom->setOptions(0);
        $this->assertRender($code, $expected, ['h' => self::H]);
    }

    public function testListsAreInTheSignature()
    {
        $before = $this->fenom->getSignature();
        $this->fenom->addSafeModifiers(['plain_card']);
        $afterModifier = $this->fenom->getSignature();
        $this->fenom->addSafeFunctions(['test_function']);
        $afterFunction = $this->fenom->getSignature();

        $this->assertNotSame($before, $afterModifier);
        $this->assertNotSame($afterModifier, $afterFunction);
    }

    public function testMarkingLaterRecompiles()
    {
        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);
        $this->tpl('safe_later.tpl', '{$h|plain_card}');
        $this->assertSame('&lt;i&gt;' . self::H_ESC . '&lt;/i&gt;', $this->fenom->fetch('safe_later.tpl', ['h' => self::H]));

        $this->fenom->addSafeModifiers(['plain_card']);
        $this->assertSame('<i>' . self::H . '</i>', $this->fenom->fetch('safe_later.tpl', ['h' => self::H]));
    }

    public function testIsSafe()
    {
        $this->assertTrue($this->fenom->isSafeModifier('card'));
        $this->assertFalse($this->fenom->isSafeModifier('plain_card'));
        $this->assertTrue($this->fenom->isSafeFunction('wrap'));
        $this->assertFalse($this->fenom->isSafeFunction('test_function'));
    }
}
