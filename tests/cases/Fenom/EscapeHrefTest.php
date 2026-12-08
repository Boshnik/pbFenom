<?php

namespace pbFenom;

/**
 * |escape:'href' — a URL for href/src attributes. html/attr escaping and auto_escape
 * leave `javascript:alert(1)` working in `href="{$url}"`, and in PageBlocks/MODX the
 * links in blocks are often typed by editors.
 *
 * The strategy drops tabs/newlines anywhere and C0 controls/spaces at the ends (as the
 * browser's URL parser does), lets through only http(s)://, mailto:, tel: and links
 * without a scheme (not protocol-relative), returns '' for anything else, and
 * HTML-escapes what passes.
 */
class EscapeHrefTest extends TestCase
{
    /**
     * @return array<string, array{string, string}> input => exact escaped output
     */
    public static function providerAccepted(): array
    {
        return [
            'https with quotes and &'  => ['https://example.com/a?b=1&c="2"', 'https://example.com/a?b=1&amp;c=&quot;2&quot;'],
            'http'                     => ['http://site.ru', 'http://site.ru'],
            'mailto'                   => ['mailto:a@b.ru', 'mailto:a@b.ru'],
            'tel'                      => ['tel:+79991234567', 'tel:+79991234567'],
            'absolute path'            => ['/about/page', '/about/page'],
            'relative file'            => ['page.html', 'page.html'],
            'dot relative'             => ['./sub', './sub'],
            'dot-dot relative'         => ['../up', '../up'],
            'fragment'                 => ['#section', '#section'],
            'query'                    => ['?a=1&b=2', '?a=1&amp;b=2'],
            'colon after slash'        => ['path/with:colon', 'path/with:colon'],
            // beyond the acceptance list
            'scheme upper case'        => ['HTTPS://Example.com/', 'HTTPS://Example.com/'],
            'scheme mixed case mailto' => ['MailTo:a@b.ru', 'MailTo:a@b.ru'],
            'trimmed'                  => ["  \t/about/page \n", '/about/page'],
            'trimmed controls'         => ["\x01\x7F/a\x00", '/a'],
            'tab inside dropped'       => ["https://exa\tmple.com/", 'https://example.com/'],
            'single quote'             => ["/a'onmouseover='x", '/a&apos;onmouseover=&apos;x'],
            'angle brackets'           => ['/a"><script>', '/a&quot;&gt;&lt;script&gt;'],
            // the value is escaped, not decoded: the browser decodes &amp;colon; to the
            // literal text "&colon;", so this stays a relative path
            'entity is not decoded'    => ['javascript&colon;alert(1)', 'javascript&amp;colon;alert(1)'],
            // '#' starts a fragment, so this is the relative link "&" + "#106;avascript:..."
            'numeric entity'           => ['&#106;avascript:alert(1)', '&amp;#106;avascript:alert(1)'],
            'colon after query'        => ['page?x=a:b', 'page?x=a:b'],
            'colon after fragment'     => ['page#a:b', 'page#a:b'],
            'fragment with scheme'     => ['#javascript:alert(1)', '#javascript:alert(1)'],
            'backslash inside path'    => ['/a\\b', '/a\\b'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providerRejected(): array
    {
        return [
            'javascript'               => ['javascript:alert(1)'],
            'JAVASCRIPT'               => ['JAVASCRIPT:alert(1)'],
            'mixed case javascript'    => ['JaVaScRiPt:alert(1)'],
            'leading spaces'           => ['  javascript:alert(1)'],
            'tab in scheme'            => ["java\tscript:alert(1)"],
            'newline in scheme'        => ["java\nscript:alert(1)"],
            'CR in scheme'             => ["java\rscript:alert(1)"],
            'tab before colon'         => ["javascript\t:alert(1)"],
            'leading control'          => ["\x01javascript:alert(1)"],
            'leading NUL'              => ["\x00javascript:alert(1)"],
            'leading DEL'              => ["\x7Fjavascript:alert(1)"],
            'inner control'            => ["java\x01script:alert(1)"],
            'vbscript'                 => ['vbscript:msgbox(1)'],
            'data'                     => ['data:text/html,<script>alert(1)</script>'],
            'blob'                     => ['blob:https://example.com/uuid'],
            'file'                     => ['file:///etc/passwd'],
            'protocol-relative'        => ['//evil.com/x'],
            'slash backslash'          => ['/\\evil.com'],
            'backslash slash'          => ['\\/evil.com'],
            'double backslash'         => ['\\\\evil.com'],
            'leading backslash'        => ['\\evil'],
            'tab between slashes'      => ["/\t/evil.com"],
            'newline between slashes'  => ["/\n\\evil.com"],
            'http without slashes'     => ['http:evil.com'],
            'https slash backslash'    => ['https:/\\evil.com'],
            'unknown scheme'           => ['ftp://example.com/'],
            'colon first'              => [':alert(1)'],
            'empty'                    => [''],
            'spaces only'              => [" \t\n "],
            'controls only'            => ["\x00\x1F\x7F"],
        ];
    }

    /**
     * @dataProvider providerAccepted
     */
    public function testAccepted(string $url, string $expected)
    {
        $this->assertSame($expected, Modifier::escape($url, 'href'));
        $this->assertSame(
            $expected,
            $this->fenom->compileCode('{$url|escape:"href"}')->fetch(['url' => $url])
        );
    }

    /**
     * @dataProvider providerRejected
     */
    public function testRejected(string $url)
    {
        $this->assertSame('', Modifier::escape($url, 'href'));
        $this->assertSame(
            '<a href="">',
            $this->fenom->compileCode('<a href="{$url|escape:"href"}">')->fetch(['url' => $url])
        );
    }

    public function testNullIsEmpty()
    {
        $this->assertSame('', Modifier::escape(null, 'href'));
        $this->assertSame('[]', $this->fenom->compileCode('[{$nope|escape:"href"}]')->fetch(['nope' => null]));
    }

    public function testStrategyNameIsCaseInsensitiveAndAliased()
    {
        $vars = ['url' => 'javascript:alert(1)', 'ok' => '/a?b&c'];
        $this->assertSame(
            '[][/a?b&amp;c][]',
            $this->fenom->compileCode('[{$url|e:"href"}][{$ok|e:"HREF"}][{$url|escape:"Href"}]')->fetch($vars)
        );
    }

    public function testCharsetIsHonoured()
    {
        $latin1 = "/caf\xE9";
        // a valid single-byte value survives under its own charset (htmlspecialchars only
        // touches the special characters)
        $this->assertSame($latin1, Modifier::escape($latin1, 'href', 'ISO-8859-1'));
        // the default charset is UTF-8: an invalid byte is substituted, not dropped
        $this->assertSame("/caf\u{FFFD}", Modifier::escape($latin1, 'href'));
    }

    public function testUnknownStrategyStillThrowsAndNamesHref()
    {
        try {
            Modifier::escape('/a', 'hrefx');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("'hrefx'", $e->getMessage());
            $this->assertStringContainsString('href', str_replace("'hrefx'", '', $e->getMessage()));
            return;
        }
        $this->fail('an unknown strategy must throw');
    }

    /**
     * Under auto_escape a tag whose last operation is |escape:'href' is not escaped a
     * second time (F6, see AutoEscapeExplicitTest): the same single escape as {raw ...}
     * and {autoescape false}. Before 1.3.0 `&` in an accepted URL became `&amp;amp;`.
     * Something after the modifier is auto-escaped again. A rejected URL is '' either way.
     */
    public function testUnderAutoEscape()
    {
        $vars = ['url' => 'https://a.ru/?x=1&y=2', 'bad' => 'javascript:alert(1)'];
        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);

        $this->assertSame(
            '<a href="https://a.ru/?x=1&amp;y=2">',
            $this->fenom->compileCode('<a href="{raw $url|escape:"href"}">')->fetch($vars)
        );
        $this->assertSame(
            '<a href="https://a.ru/?x=1&amp;y=2">',
            $this->fenom->compileCode('{autoescape false}<a href="{$url|escape:"href"}">{/autoescape}')->fetch($vars)
        );
        $this->assertSame(
            '<a href=""><a href="">',
            $this->fenom->compileCode('<a href="{raw $bad|escape:"href"}"><a href="{$bad|escape:"href"}">')->fetch($vars)
        );
        // escaped once
        $this->assertSame(
            '<a href="https://a.ru/?x=1&amp;y=2">',
            $this->fenom->compileCode('<a href="{$url|escape:"href"}">')->fetch($vars)
        );
        // the modifier is not the last operation: auto-escaped again
        $this->assertSame(
            '<a href="https://a.ru/?x=1&amp;amp;y=2#top">',
            $this->fenom->compileCode('<a href="{$url|escape:"href" ~ "#top"}">')->fetch($vars)
        );
    }
}
