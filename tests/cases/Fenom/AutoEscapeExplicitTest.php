<?php

namespace pbFenom;

use pbFenom\Error\CompileException;

/**
 * An explicit |escape under auto_escape (F6).
 *
 * auto_escape wrapped every output tag in htmlspecialchars(), so {$a|escape} came out
 * escaped twice (`&` → `&amp;amp;`), and {$u|escape:'href'} broke the `&` of every
 * accepted link.
 *
 * The rule: auto-escaping is left out only when the last operation of the whole output
 * expression is the built-in pbFenom\Modifier::escape applied as a |modifier with a
 * strategy written in the template whose result is safe both as HTML text and inside a
 * quoted attribute: the default html, attr, href, url, query. The value printed is then
 * exactly what that modifier returned. Decided by the compiler from the expression,
 * never by looking at the string at render time. js (its literal keeps bare `"`, which
 * close a quoted attribute), a strategy in a variable or an expression, anything after
 * the modifier (another modifier, ~, an operator, ?:, ??, brackets), a value that went
 * through a variable, and a different callable registered as `escape` / `e` are
 * escaped automatically as before.
 */
class AutoEscapeExplicitTest extends TestCase
{
    private const A = 'a&b<';
    private const A_ONCE = 'a&amp;b&lt;';
    private const A_TWICE = 'a&amp;amp;b&amp;lt;';

    /**
     * @return array<string, mixed>
     */
    private static function vars(): array
    {
        return [
            'a'    => self::A,
            'b'    => 'x&y',
            'c'    => 'c"d',
            'u'    => 'https://a.ru/?x=1&y=2',
            'bad'  => 'javascript:alert(1)',
            'h'    => '&lt;b&gt;',
            'type' => 'attr',
            'zero' => '',
            'x'    => 'a onmouseover=alert(1) x',
        ];
    }

    private function render(string $code, int $options = \pbFenom::AUTO_ESCAPE, array $vars = []): string
    {
        $this->fenom->setOptions($options);
        // Each render on its own: what one marks would let an equal value of the next
        // one through (Markup), and these cases are about the compiled escaping.
        \pbFenom\Markup::forget();
        return $this->fenom->compileCode($code)->fetch($vars + self::vars());
    }

    private function body(string $code, int $options = \pbFenom::AUTO_ESCAPE): string
    {
        $this->fenom->setOptions($options);
        return $this->fenom->compileCode($code)->getBody();
    }

    /**
     * @return array<string, array{string, string}> template => output under auto_escape
     */
    public static function providerEscapedOnce(): array
    {
        return [
            'escape'               => ['{$a|escape}', self::A_ONCE],
            'e'                    => ['{$a|e}', self::A_ONCE],
            'html'                 => ['{$a|escape:"html"}', self::A_ONCE],
            'attr'                 => ['{$a|escape:\'attr\'}', self::A_ONCE],
            'e:attr'               => ['{$a|e:"attr"}', self::A_ONCE],
            'quote'                => ['<b title="{$c|escape}">', '<b title="c&quot;d">'],
            'href'                 => ['<a href="{$u|escape:\'href\'}">', '<a href="https://a.ru/?x=1&amp;y=2">'],
            'href rejected'        => ['<a href="{$bad|escape:\'href\'}">', '<a href="">'],
            'url'                  => ['{$a|escape:"url"}', 'a%26b%3C'],
            'query'                => ['{$a|escape:"query"}', 'a%26b%3C'],
            'js then html'         => ['<b onclick="f({$c|escape:\'js\'|escape})">', '<b onclick="f(' . htmlspecialchars(json_encode('c"d', JSON_HEX_QUOT), Modifier::HTML_ESCAPE_FLAGS) . ')">'],
            'strategy in any case' => ['{$a|escape:"HTML"}{$a|e:\'Attr\'}', self::A_ONCE . self::A_ONCE],
            'charset argument'     => ['{$a|escape:"html":"UTF-8"}', self::A_ONCE],
            'after other modifier' => ['{$a|upper|escape}', 'A&amp;B&lt;'],
            'lower then escape'    => ['{$a|lower|escape}', self::A_ONCE],
            'escape twice by hand' => ['{$a|escape|e}', self::A_TWICE],
            'empty value'          => ['[{$zero|escape}]', '[]'],
            'function call first'  => ['{upper($a)|escape}', 'A&amp;B&lt;'],
            'inside a block'       => ['{if 1}{$a|escape}{/if}', self::A_ONCE],
            'inside foreach'       => ['{foreach [$a, $b] as $v}[{$v|escape}]{/foreach}', '[' . self::A_ONCE . '][x&amp;y]'],
            'next tag still auto'  => ['{$a|escape}{$a}', self::A_ONCE . self::A_ONCE],
        ];
    }

    /**
     * @dataProvider providerEscapedOnce
     */
    public function testEscapedOnce(string $code, string $expected)
    {
        $this->assertSame($expected, $this->render($code));
    }

    /**
     * Without auto_escape nothing changes: the modifier escapes once.
     *
     * @dataProvider providerEscapedOnce
     */
    public function testSameWithoutAutoEscape(string $code, string $expected)
    {
        if ($code === '{$a|escape}{$a}') {
            $expected = self::A_ONCE . self::A;
        }
        $this->assertSame($expected, $this->render($code, 0));
    }

    /**
     * @return array<string, array{string, string}> template => output under auto_escape
     */
    public static function providerStillAutoEscaped(): array
    {
        return [
            // js: the literal's bare quotes would close a quoted attribute, so the HTML
            // escape of auto_escape stays; in <script> it needs {raw} (testJsInScript)
            'js in attribute'        => ['<b onclick="f({$x|escape:"js"})">', '<b onclick="f(&quot;a onmouseover=alert(1) x&quot;)">'],
            'js upper case'          => ['<b onclick="f({$x|escape:\'JS\'})">', '<b onclick="f(&quot;a onmouseover=alert(1) x&quot;)">'],
            'js in script'           => ['<script>var a = {$a|escape:"js"};</script>', '<script>var a = ' . htmlspecialchars(json_encode(self::A, JSON_HEX_TAG | JSON_HEX_AMP), Modifier::HTML_ESCAPE_FLAGS) . ';</script>'],
            'strategy in variable'   => ['{$a|escape:$type}', self::A_TWICE],
            'strategy in a string'   => ['{$a|escape:"{$type}"}', self::A_TWICE],
            'strategy as expression' => ['{$a|escape:("at" ~ "tr")}', self::A_TWICE],
            'modifier after escape'  => ['{$a|escape|upper}', 'A&amp;AMP;B&amp;LT;'],
            'unescape after escape'  => ['{$a|escape|unescape}', self::A_ONCE],
            'concatenation'          => ['{$a|escape ~ $b}', self::A_TWICE . 'x&amp;y'],
            'concatenation before'   => ['{$b ~ $a|escape}', 'x&amp;y' . self::A_TWICE],
            'brackets and concat'    => ['{($a|escape) ~ $b}', self::A_TWICE . 'x&amp;y'],
            'brackets'               => ['{($a|escape)}', self::A_TWICE],
            'ternary condition'      => ['{$a|escape ? $b : $c}', 'x&amp;y'],
            'ternary false branch'   => ['{$zero|escape ? $b : $c}', 'c&quot;d'],
            'ternary branch'         => ['{$b ? ($a|escape) : $c}', self::A_TWICE],
            'short ternary'          => ['{$a|escape ?: $b}', self::A_TWICE],
            'coalesce left set'      => ['{$a ?? $b|escape}', self::A_ONCE],
            'coalesce left missing'  => ['{$nope ?? $b|escape}', 'x&amp;amp;y'],
            'arithmetic'             => ['{$a|escape|length + 1}', '12'],
            'comparison'             => ['{$a|escape == $a}', ''],
            'escape as a function'   => ['{escape($a)}', self::A_TWICE],
            'e as a function'        => ['{e($a)}', self::A_TWICE],
            'through set'            => ['{set $x = $a|escape}{$x}', self::A_TWICE],
            'through inline assign'  => ['{$x = $a|escape}', self::A_TWICE],
            'through var'            => ['{var $x = $a|escape}{$x}', self::A_TWICE],
            'raw value'              => ['{$a}', self::A_ONCE],
            'unescape'               => ['{$h|unescape}', '&lt;b&gt;'],
            'tag function'           => ['{test_function text=$a|escape}', self::A_TWICE],
        ];
    }

    /**
     * @dataProvider providerStillAutoEscaped
     */
    public function testStillAutoEscaped(string $code, string $expected)
    {
        $this->assertSame($expected, $this->render($code));
    }

    /**
     * The payload of the review: |escape:'js' in a quoted event-handler attribute, with
     * the strategy written in the template or held in a variable. Before F6 and after
     * the fixup the attribute keeps its value; with the strategy skipped it printed
     * onclick="f("a onmouseover=alert(1) x")" — a new attribute.
     */
    public function testJsInAttributeStaysAutoEscaped()
    {
        $safe = '<b onclick="f(&quot;a onmouseover=alert(1) x&quot;)">';
        $this->assertSame($safe, $this->render('<b onclick="f({$x|escape:"js"})">'));
        $this->assertSame($safe, $this->render('<b onclick="f({$x|escape:$type})">', \pbFenom::AUTO_ESCAPE, ['type' => 'js']));
        $this->assertSame($safe, $this->render('<b onclick="f({$x|e:$type})">', \pbFenom::AUTO_ESCAPE, ['type' => 'JS']));
        // a strategy in a variable that turns out safe is escaped twice, never zero times
        $this->assertSame(self::A_TWICE, $this->render('{$a|escape:$type}', \pbFenom::AUTO_ESCAPE, ['type' => 'html']));
    }

    /**
     * js inside <script> under auto_escape: {raw} or {autoescape false} print the literal.
     */
    public function testJsInScript()
    {
        $literal = '<script>var a = ' . json_encode(self::A, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
        $this->assertSame($literal, $this->render('<script>var a = {raw $a|escape:"js"};</script>'));
        $this->assertSame($literal, $this->render('{autoescape false}<script>var a = {$a|escape:"js"};</script>{/autoescape}'));
        $this->assertSame($literal, $this->render('<script>var a = {$a|escape:"js"};</script>', 0));
    }

    /**
     * @return array<string, array{string}> the strategies skipped by auto_escape
     */
    public static function providerSafeStrategies(): array
    {
        return ['html' => ['html'], 'attr' => ['attr'], 'href' => ['href'], 'url' => ['url'], 'query' => ['query']];
    }

    /**
     * Every strategy auto_escape trusts keeps a hostile value inside a quoted attribute:
     * no `"`, `'`, `<`, `>` in its result and every `&` starts an entity.
     *
     * @dataProvider providerSafeStrategies
     */
    public function testSafeStrategyInQuotedAttribute(string $strategy)
    {
        $payload = 'p" onmouseover=alert(1) x=\' <b>&amp;';
        $escaped = Modifier::escape($payload, $strategy);
        $this->assertDoesNotMatchRegularExpression('~["\'<>]|&(?![a-z]+;)~i', $escaped);
        foreach (["\"", "'"] as $q) {
            $this->assertSame(
                "<b title=$q$escaped$q>",
                $this->render("<b title=$q{\$p|escape:'$strategy'}$q>", \pbFenom::AUTO_ESCAPE, ['p' => $payload])
            );
        }
        $this->assertStringNotContainsString('Markup::escape', $this->body("{\$p|escape:\"$strategy\"}"));
    }

    /**
     * The decision is made at compile time: the artifact of {$a|escape} has no
     * htmlspecialchars() of its own, a compound expression keeps it.
     */
    public function testDecidedAtCompileTime()
    {
        $once = $this->body('{$a|escape}');
        $this->assertStringContainsString('pbFenom\Modifier::escape(', $once);
        $this->assertStringNotContainsString('Markup::escape', $once);
        $this->assertStringContainsString('Markup::escape', $this->body('{$a|escape|upper}'));
        $this->assertStringContainsString('Markup::escape', $this->body('{$a|escape ~ $b}'));
        $this->assertStringContainsString('Markup::escape', $this->body('{$a}'));
        $this->assertStringContainsString('Markup::escape', $this->body('{$a|escape:"js"}'));
        $this->assertStringContainsString('Markup::escape', $this->body('{$a|escape:$type}'));
    }

    /**
     * {raw}, {autoescape false} and :raw are unchanged; {autoescape true} / {escape true}
     * in a template without auto_escape follow the same rule as auto_escape.
     */
    public function testEscapeBlocksAndRaw()
    {
        $this->assertSame(self::A_ONCE, $this->render('{raw $a|escape}'));
        $this->assertSame(self::A, $this->render('{raw $a}'));
        $this->assertSame(json_encode(self::A, JSON_HEX_TAG | JSON_HEX_AMP), $this->render('{raw $a|escape:"js"}'));
        $this->assertSame(self::A_ONCE . '|' . self::A, $this->render('{autoescape false}{$a|escape}|{$a}{/autoescape}'));
        $this->assertSame(self::A_ONCE . '|' . self::A_ONCE, $this->render('{autoescape true}{$a|escape}|{$a}{/autoescape}', 0));
        $this->assertSame(self::A_ONCE . '|' . self::A_ONCE, $this->render('{escape true}{$a|escape}|{$a}{/escape}', 0));
        $this->assertSame(
            'A&amp;AMP;B&amp;LT;|' . self::A_ONCE,
            $this->render('{autoescape true}{$a|escape|upper}|{$a|e}{/autoescape}', 0)
        );
        $this->assertSame(self::A_ONCE, $this->render('{test_function:raw text=$a|escape}'));
    }

    /**
     * There is no |raw modifier; that stays a compile error.
     */
    public function testRawIsNotAModifier()
    {
        $this->expectException(CompileException::class);
        $this->expectExceptionMessage('Modifier raw not found');
        $this->render('{$a|raw}');
    }

    public function testWithForceVerify()
    {
        $options = \pbFenom::AUTO_ESCAPE | \pbFenom::FORCE_VERIFY;
        $this->assertSame(self::A_ONCE, $this->render('{$a|escape}', $options));
        $this->assertSame('[]', $this->render('[{$nope|escape}]', $options));
        $this->assertSame('A&amp;AMP;B&amp;LT;', $this->render('{$a|escape|upper}', $options));
    }

    /**
     * Each template decides for its own tags: an included template, {$.fetch()} and a
     * macro escape their own {$v|escape} once. What a template receives is a value:
     * an already escaped one is escaped again, as with {set}.
     */
    public function testIncludeFetchAndMacros()
    {
        $this->tpl('f6_inc.tpl', '[{$v}|{$v|escape}]');
        $this->assertSame(
            '[' . self::A_ONCE . '|' . self::A_ONCE . ']',
            $this->render('{include "f6_inc.tpl" v=$a}')
        );
        $this->assertSame(
            '[' . self::A_TWICE . '|' . self::A_TWICE . ']',
            $this->render('{include "f6_inc.tpl" v=$a|escape}')
        );
        // {$.fetch()} returns HTML rendered under auto_escape: printing it keeps it as
        // it is (Markup), so does {raw}
        $this->assertSame(
            '[' . self::A_ONCE . '|' . self::A_ONCE . ']',
            $this->render('{raw $.fetch("f6_inc.tpl", ["v" => $a])}')
        );
        $this->assertSame(
            '[' . self::A_ONCE . '|' . self::A_ONCE . ']',
            $this->render('{$.fetch("f6_inc.tpl", ["v" => $a])}')
        );
        $this->assertSame(
            '(' . self::A_ONCE . ')(' . self::A_TWICE . ')',
            $this->render('{macro m(v)}({$v|escape}){/macro}{macro.m v=$a}{macro.m v=$a|escape}')
        );
        // a recursive macro is compiled into a closure of its own
        $this->assertSame(
            '(' . self::A_ONCE . ')',
            $this->render('{macro r(v, n=0)}{if $n}{macro.r v=$v n=$n - 1}{else}({$v|escape}){/if}{/macro}{macro.r v=$a n=2}')
        );
        // an imported macro
        $this->tpl('f6_mac.tpl', '{macro m(v)}({$v|escape}|{$v}){/macro}');
        $this->assertSame(
            '(' . self::A_ONCE . '|' . self::A_ONCE . ')',
            $this->render('{import "f6_mac.tpl" as lib}{lib.m v=$a}')
        );
    }

    /**
     * Only the built-in modifier is trusted: a different callable registered as
     * `escape` or `e` returns whatever it likes, so its result is auto-escaped. The
     * built-in registered under another name is the same function and is trusted.
     */
    public function testOnlyTheBuiltInModifier()
    {
        $this->fenom->addModifier('escape', fn ($v) => strrev((string)$v));
        $this->assertSame('&lt;b&amp;a', $this->render('{$a|escape}'));
        $this->fenom->addModifier('e', 'strrev');
        $this->assertSame('&lt;b&amp;a', $this->render('{$a|e}'));
        $this->fenom->addModifier('e', [Modifier::class, 'escape']);
        $this->assertSame(self::A_TWICE, $this->render('{$a|e}'));

        $this->fenom->addModifier('esc', 'pbFenom\Modifier::escape');
        $this->assertSame(self::A_ONCE, $this->render('{$a|esc}'));
        $this->fenom->addModifier('esc2', '\pbFenom\Modifier::escape');
        $this->assertSame(self::A_ONCE, $this->render('{$a|esc2:"href"}'));
    }

    /**
     * A modifier after |escape — a string callable or a closure — is the last
     * operation, so the value is auto-escaped.
     */
    public function testDefaultAfterEscape()
    {
        $this->fenom->addModifier('default', fn ($v, $d = '') => $v === '' || $v === null ? $d : $v);
        $this->assertSame(self::A_TWICE, $this->render('{$a|escape|default:$b}'));
        $this->assertSame('x&amp;y', $this->render('{$zero|escape|default:$b}'));
        $this->fenom->addModifier('default', __CLASS__ . '::dflt');
        $this->assertSame(self::A_TWICE, $this->render('{$a|escape|default:$b}'));
        $this->assertSame('x&amp;y', $this->render('{$zero|escape|default:$b}'));
    }

    public static function dflt($v, $d = '')
    {
        return $v === '' || $v === null ? $d : $v;
    }

    /**
     * The `href` acceptance of the task: escaped exactly once, a rejected URL is ''.
     */
    public function testHrefOnce()
    {
        $this->assertSame(
            '<a href="https://a.ru/?x=1&amp;y=2"><a href="">',
            $this->render('<a href="{$u|escape:"href"}"><a href="{$bad|e:"href"}">')
        );
    }
}
