<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * Lexer, compiler and Provider edge cases fixed in 1.3.0.
 *
 * - A `{` as the last character of a template ("hello {", "{") made Template::compile()
 *   call strpos() with an offset past the end: an uncaught ValueError.
 * - `{*}` closed itself: the search for `*}` started at the `*` that opened the comment,
 *   so `{*}hello` silently dropped `{*}` instead of reporting the unclosed comment.
 * - Inside `{ignore}` comments were still cut out (`{* b *}` vanished) and an unclosed
 *   `{*` or a lone `{` broke the block. The ignored body is now copied up to the first
 *   closing tag as plain text.
 * - `new Tokenizer("")` (a tag filter returning "") read `$tokens[-1]`: PHP warnings.
 * - `{include "inc_" ~ $s}` / `{extends "base_" ~ $s}` took the leading string for a
 *   static name.
 * - Provider::getSource() wrote null into the float mtime and failed with a TypeError
 *   on an unreadable file; Provider::verify() took a vanished file (`false == 0.0`)
 *   for an unchanged one.
 *
 * PHP warnings and notices are turned into exceptions in every test (see noWarnings()).
 */
class LexerEdgeCasesTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_lexer_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        pbFenom::$max_compiled_size = 2_097_152;
        @chmod($this->sandbox . '/tpl/locked', 0700);
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    /**
     * Run $fn with every PHP warning/notice/deprecation that is not silenced with `@`
     * turned into an ErrorException.
     */
    private function noWarnings(callable $fn): mixed
    {
        set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $errno)) {
                return false; // silenced with @
            }
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    private function fetchCode(string $code, array $vars = [], int $options = 0): string
    {
        $this->fenom->setOptions($options);
        return $this->noWarnings(fn() => $this->fenom->compileCode($code, 'inline.tpl')->fetch($vars));
    }

    private function compileError(string $code, int $options = 0): CompileException
    {
        $this->fenom->setOptions($options);
        try {
            $this->noWarnings(fn() => $this->fenom->compileCode($code, 'inline.tpl'));
        } catch (CompileException $e) {
            return $e;
        }
        $this->fail('Code ' . json_encode($code) . ' must not compile');
    }

    private function sandboxFenom(int $options = 0): pbFenom
    {
        return pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
    }

    private function put(string $name, string $code): void
    {
        file_put_contents($this->sandbox . '/tpl/' . $name, $code);
    }

    // ---- a `{` at the very end of the template ----

    public static function providerTrailingBrace(): array
    {
        return [
            'hello {'        => ['hello {', 1],
            'lone {'         => ['{', 1],
            'after a tag'    => ['{$a}{', 1],
            'on line 3'      => ["a\nb\nc {", 3],
            'after ignore'   => ["{ignore}x{/ignore}\n{", 2],
            'after comment'  => ["{* x\n *}{", 2],
        ];
    }

    /**
     * @dataProvider providerTrailingBrace
     */
    public function testTrailingBraceIsAnUnclosedTag(string $code, int $line): void
    {
        $e = $this->compileError($code);
        $this->assertSame("Unclosed tag in inline.tpl line $line", $e->getMessage());
        $this->assertSame($line, $e->getLine());
    }

    public function testTrailingBraceInAFileTemplate(): void
    {
        $this->put('brace.tpl', 'hello {');
        $fenom = $this->sandboxFenom();
        try {
            $this->noWarnings(fn() => $fenom->fetch('brace.tpl'));
            $this->fail('brace.tpl must not compile');
        } catch (CompileException $e) {
            $this->assertSame('Unclosed tag in brace.tpl line 1', $e->getMessage());
        }
        $this->assertSame([], glob($this->sandbox . '/cache/*'));
    }

    /**
     * Unchanged: a `{` followed by whitespace or `}` is text, at the end as well.
     */
    public function testBraceBeforeWhitespaceIsStillText(): void
    {
        $this->assertSame('hello { ', $this->fetchCode('hello { '));
        $this->assertSame("a {\n", $this->fetchCode("a {\n"));
        $this->assertSame('a {}', $this->fetchCode('a {}'));
        $this->assertSame('a {} b', $this->fetchCode('a {} b'));
    }

    // ---- {*} ----

    public static function providerUnclosedComment(): array
    {
        return [
            '{*}hello'     => ['{*}hello', 1],
            '{*}'          => ['{*}', 1],
            'text {*}'     => ["a\nb {*} c", 2],
            '{* x}'        => ['{* x}', 1],
        ];
    }

    /**
     * @dataProvider providerUnclosedComment
     */
    public function testStarBraceDoesNotCloseItsOwnComment(string $code, int $line): void
    {
        $e = $this->compileError($code);
        $this->assertSame("Unclosed comment block in inline.tpl line $line", $e->getMessage());
    }

    public static function providerComments(): array
    {
        return [
            'empty {**}'      => ['a{**}b', 'ab'],
            'star text'       => ['a{* x *}b', 'ab'],
            'no nesting'      => ['a{* {*} *}b', 'a *}b'],
            'closed by *}'    => ['a{*}*}b', 'ab'],
            'three stars'     => ['a{***}b', 'ab'],
            'tag inside'      => ['a{* {$a} *}b', 'ab'],
        ];
    }

    /**
     * @dataProvider providerComments
     */
    public function testComments(string $code, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code, ['a' => 'A']));
    }

    public function testLineAfterMultilineComment(): void
    {
        $e = $this->compileError("{* a\nb\n*}\n{\$a.}");
        $this->assertStringEndsWith('in inline.tpl line 4, near \'{$a.\' <- there', $e->getMessage());
    }

    // ---- {ignore} ----

    public static function providerIgnoredBodies(): array
    {
        return [
            'acceptance'          => ['{ignore}a {* b *} c { d {/ignore}', 'a {* b *} c { d '],
            'unclosed comment'    => ['{ignore}a{*b}{/ignore}', 'a{*b}'],
            'open comment only'   => ['{ignore}a{*{/ignore}z', 'a{*z'],
            'lone brace'          => ['{ignore}a{b{/ignore}z', 'a{bz'],
            'brace before close'  => ['{ignore}{{/ignore}', '{'],
            'closing brace'       => ['{ignore}}{/ignore}', '}'],
            'variable'            => ['{ignore}{$a}{/ignore}', '{$a}'],
            'other closing tag'   => ['{ignore}{/if}{/foreach}{/ignore}', '{/if}{/foreach}'],
            'json'                => ['{ignore}{"a": {"b": [1, 2]}}{/ignore}', '{"a": {"b": [1, 2]}}'],
            'js function'         => ['{ignore}function () { return {a: 1}; }{/ignore}', 'function () { return {a: 1}; }'],
            'empty'               => ['a{ignore}{/ignore}b', 'ab'],
            'twice'               => ['{ignore}{$a}{/ignore}{$a}{ignore}{$a}{/ignore}', '{$a}A{$a}'],
            'around tags'         => ['{$a}{ignore}{$a}{/ignore}{$a}', 'A{$a}A'],
            'not a close'         => ['{ignore}{/ignore }{/IGNORE}{ /ignore}{/ignore}', '{/ignore }{/IGNORE}{ /ignore}'],
            'php open tag'        => ['{ignore}<?php echo 1; ?>{/ignore}', '<?php echo 1; ?>'],
            'inside if'           => ['{if 1}<{ignore}{*{/ignore}>{/if}', '<{*>'],
            'inside false if'     => ['{if 0}<{ignore}{*{/ignore}>{/if}x', 'x'],
            'inside foreach'      => ['{foreach [1, 2] as $v}{$v}{ignore}{$v}{/ignore}{/foreach}', '1{$v}2{$v}'],
            'if:ignore'           => ['{if:ignore 1}x{$a}{* c *}{/if}', 'x{$a}{* c *}'],
            'if:ignore false'     => ['{if:ignore 0}x{$a}{* c {/if}y', 'y'],
            'foreach:ignore'      => ['{foreach:ignore [1, 2] as $v}{$v}{*{/foreach}', '{$v}{*{$v}{*'],
            // the newline right after the opening tag is eaten by the closing PHP tag of its code, as before
            'multiline'           => ["{ignore}\n{\$a\n}\n{*\n{/ignore}", "{\$a\n}\n{*\n"],
        ];
    }

    /**
     * @dataProvider providerIgnoredBodies
     */
    public function testIgnoredBodyIsCopiedVerbatim(string $code, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code, ['a' => 'A']));
    }

    /**
     * {ignore} does not nest: the first closing tag ends it, as before (and as {literal}
     * does elsewhere). The second {/ignore} then has no opening tag.
     */
    public function testIgnoreDoesNotNest(): void
    {
        $this->assertSame('a{ignore}b', $this->fetchCode('{ignore}a{ignore}b{/ignore}'));
        $this->assertSame('a{ignore}bc', $this->fetchCode('{ignore}a{ignore}b{/ignore}c'));
        $e = $this->compileError('{ignore}a{ignore}b{/ignore}c{/ignore}');
        $this->assertStringStartsWith("Unexpected closing of the tag 'ignore'", $e->getMessage());
        // the same for an :ignore block tag
        $e = $this->compileError('{if:ignore 1}{if 1}a{/if}b{/if}');
        $this->assertStringStartsWith("Unexpected closing of the tag 'if'", $e->getMessage());
    }

    public static function providerUnclosedIgnore(): array
    {
        return [
            'no close'           => ['{ignore}abc', 'ignore', 1],
            'brace and space'    => ['{ignore}abc { x', 'ignore', 1],
            'brace'              => ['{ignore}abc {x', 'ignore', 1],
            'trailing brace'     => ['{ignore}abc {', 'ignore', 1],
            'open comment'       => ['{ignore}a{*b', 'ignore', 1],
            'misspelt close'     => ["\n\n{ignore}\nabc{/ignor}", 'ignore', 3],
            'close with space'   => ['{ignore}abc{/ignore }', 'ignore', 1],
            'if:ignore'          => ["\n{if:ignore 1}x{/ignore}", 'if', 2],
        ];
    }

    /**
     * @dataProvider providerUnclosedIgnore
     */
    public function testUnclosedIgnore(string $code, string $tag, int $line): void
    {
        $e = $this->compileError($code);
        $this->assertSame("Unclosed tag: {{$tag}} opened in inline.tpl line $line", $e->getMessage());
        $this->assertSame($line, $e->getLine());
    }

    public static function providerLineAfterIgnore(): array
    {
        return [
            'plain lines'        => ["{ignore}\n\n{/ignore}\n{\$a.}", 4],
            'multiline tag'      => ["{ignore}\n{\$a\n}\n{/ignore}\n{\$a.}", 5],
            'open comment'       => ["{ignore}\n{*\n{/ignore}\n{\$a.}", 4],
            'lone brace'         => ["\n{ignore}{b\n{/ignore}\n{\$a.}", 4],
            'comment'            => ["{ignore}{* a\nb *}\n{/ignore}{\$a.}", 3],
            'if:ignore'          => ["{if:ignore 1}\n{\$a\n}{/if}\n{\$a.}", 4],
            'two blocks'         => ["{ignore}\n{/ignore}{ignore}\n\n{/ignore}\n{\$a.}", 5],
        ];
    }

    /**
     * Line numbers in errors after an {ignore} block count the lines inside it.
     *
     * @dataProvider providerLineAfterIgnore
     */
    public function testLineNumbersAfterIgnore(string $code, int $line): void
    {
        $e = $this->compileError($code);
        $this->assertSame("Unexpected end of expression in inline.tpl line $line, near '{\$a.' <- there", $e->getMessage());
        $this->assertSame($line, $e->getLine());
    }

    public function testLineNumbersAfterIgnoreWithDebugComments(): void
    {
        $tpl = $this->noWarnings(fn() => $this->fenom->compileCode("{ignore}\n{*\n{/ignore}\n{\$a}", 'inline.tpl'));
        $this->assertSame(4, $tpl->getLine());
        $this->fenom->setOptions(pbFenom::DEBUG_COMMENTS);
        $tpl = $this->noWarnings(fn() => $this->fenom->compileCode("{ignore}\n{*\n{/ignore}\n{\$a}", 'inline.tpl'));
        $this->assertStringContainsString('inline.tpl:4: {$a}', $tpl->getBody());
    }

    /**
     * AUTO_STRIP and the text filters see the ignored body as text, as they did when
     * it was copied tag by tag.
     */
    public function testAutoStripInsideIgnore(): void
    {
        $this->assertSame(
            ' <b></b> {$x} y ',
            $this->fetchCode("{ignore}  <b> </b>  {\$x}\n\n  y  {/ignore}", [], pbFenom::AUTO_STRIP)
        );
        $this->assertSame(
            '<?php echo 1; ?>',
            $this->fetchCode('{ignore}<?php echo 1; ?>{/ignore}', [], pbFenom::AUTO_STRIP)
        );
        $this->assertSame(
            ' a {* b *} c { d ',
            $this->fetchCode("{ignore} a\n {* b *}\n c { d {/ignore}", [], pbFenom::AUTO_STRIP)
        );
        // each text chunk is stripped on its own, as before
        $this->assertSame(
            'x  {$a}  y',
            $this->fetchCode("{strip true}x {ignore}  {\$a}  {/ignore} y{/strip}")
        );
        $this->assertSame(
            "x  {\$a} <b></b> y",
            $this->fetchCode("{strip true}x {ignore}  {\$a}  \n\n <b> </b>{/ignore} y{/strip}")
        );
    }

    public function testTextFiltersInsideIgnore(): void
    {
        $this->fenom->addFilter(fn($tpl, string $text) => str_replace('$', 'S', $text));
        $this->assertSame('x{Sa}{* S *}y', $this->fetchCode('{ignore}x{$a}{* $ *}y{/ignore}'));
        $this->assertSame('<?php echo S; ?>', $this->fetchCode('{ignore}<?php echo $; ?>{/ignore}'));
    }

    /**
     * Tag filters see the tags that are compiled, not the ignored body.
     */
    public function testTagFiltersSkipTheIgnoredBody(): void
    {
        $seen = [];
        $this->fenom->addTagFilter(function (string $tag) use (&$seen) {
            $seen[] = $tag;
            return str_replace('$b', '$a', $tag);
        });
        $this->assertSame('A{$b}{if 0}A', $this->fetchCode('{$b}{ignore}{$b}{if 0}{/ignore}{$b}', ['a' => 'A']));
        $this->assertContains('ignore', $seen);
        $this->assertNotContains('if 0', $seen);
        $this->assertSame(2, count(array_keys($seen, '$b')));
    }

    /**
     * The ignored body is appended through _appendText(), so it counts towards
     * pbFenom::$max_compiled_size like any other text.
     */
    public function testIgnoredBodyCountsTowardsTheSizeLimit(): void
    {
        pbFenom::$max_compiled_size = 1000;
        $this->assertSame(600, strlen($this->fetchCode('{ignore}' . str_repeat('x', 600) . '{/ignore}')));
        $e = $this->compileError('{ignore}' . str_repeat('x', 600) . '{/ignore}{ignore}' . str_repeat('y', 600) . '{/ignore}');
        $this->assertStringStartsWith('Compiled template exceeds maximum size', $e->getMessage());
        $e = $this->compileError('{ignore}' . str_repeat('x', 1200) . '{/ignore}');
        $this->assertStringStartsWith('Compiled template exceeds maximum size', $e->getMessage());
    }

    public function testIgnoreInAFileTemplateWithInclude(): void
    {
        $this->put('ign.tpl', '[{ignore}{$v}{* {/ignore}{$v}]');
        $this->put('outer.tpl', '{include "ign.tpl" v=1}|{insert "ign.tpl"}');
        foreach ([0, pbFenom::FORCE_INCLUDE] as $options) {
            $fenom = $this->sandboxFenom($options);
            $this->assertSame('[{$v}{* 1]|[{$v}{* 2]', $this->noWarnings(fn() => $fenom->fetch('outer.tpl', ['v' => 2])), "options $options");
        }
    }

    // ---- empty Tokenizer ----

    public static function providerEmptyQueries(): array
    {
        return [
            'empty'     => [''],
            'spaces'    => ['   '],
            'newline'   => ["\n"],
            'tab'       => ["\t\n "],
        ];
    }

    /**
     * @dataProvider providerEmptyQueries
     */
    public function testEmptyTokenizer(string $query): void
    {
        $tokens = $this->noWarnings(fn() => new Tokenizer($query));
        $this->assertFalse($this->noWarnings(fn() => $tokens->isIncomplete()));
        $this->assertFalse($tokens->valid());
        $this->assertNull($tokens->current());
        $this->assertSame(1, $tokens->getLine());
    }

    public function testTagFilterReturningEmptyString(): void
    {
        $this->fenom->addTagFilter(fn(string $tag) => $tag === 'drop' ? '' : $tag);
        $e = $this->compileError('a{drop}b{$a}');
        $this->assertStringStartsWith('Unexpected end of expression in inline.tpl line 1', $e->getMessage());
    }

    // ---- parsePlainArg ----

    private function includeFenom(int $options = 0): pbFenom
    {
        $this->put('inc_x.tpl', 'INC[{$v}]');
        $this->put('base_x.tpl', 'B<{block "b"}base{/block}>');
        return $this->sandboxFenom($options);
    }

    public static function providerDynamicNames(): array
    {
        return [
            'include ~'           => ['{include "inc_" ~ $s}', 'INC[1]'],
            'include ~ params'    => ['{include "inc_" ~ $s v=5}', 'INC[5]'],
            'include ~ ~'         => ['{include "inc" ~ "_" ~ $s}', 'INC[1]'],
            'include |'           => ['{include "INC_X.TPL"|lower}', 'INC[1]'],
            'include ?:'          => ['{include "" ?: "inc_x.tpl"}', 'INC[1]'],
            'include ??'          => ['{include "inc_x.tpl" ?? "none.tpl"}', 'INC[1]'],
            'include ternary'     => ['{include "inc_x.tpl" == "a" ? "none.tpl" : "inc_x.tpl"}', 'INC[1]'],
            'include !='          => ['{include "inc_x.tpl" != "" ? "inc_x.tpl" : "none.tpl"}', 'INC[1]'],
            'include static'      => ['{include "inc_x.tpl"}', 'INC[1]'],
            'include static par'  => ['{include "inc_x.tpl" v=3}', 'INC[3]'],
            'extends ~'           => ['{extends "base_" ~ $s}{block "b"}child{/block}', 'B<child>'],
            'extends static'      => ['{extends "base_x.tpl"}{block "b"}child{/block}', 'B<child>'],
            'fetch ~'             => ['{$.fetch("inc_" ~ $s)}', 'INC[1]'],
            'fetch static'        => ['{$.fetch("inc_x.tpl")}', 'INC[1]'],
            'insert static'       => ['{insert "inc_x.tpl"}', 'INC[1]'],
        ];
    }

    /**
     * @dataProvider providerDynamicNames
     */
    public function testExpressionAfterAString(string $code, string $expected): void
    {
        foreach ([0, pbFenom::FORCE_INCLUDE] as $options) {
            $fenom = $this->includeFenom($options);
            $this->put('main.tpl', $code);
            $this->assertSame($expected, $this->noWarnings(fn() => $fenom->fetch('main.tpl', ['s' => 'x.tpl', 'v' => 1])), "$code ($options)");
        }
    }

    /**
     * A plain string is still a static name: resolved (and checked) at compile time,
     * inlined under FORCE_INCLUDE.
     */
    public function testStaticNamesStayStatic(): void
    {
        $fenom = $this->includeFenom();
        $e = null;
        try {
            $fenom->compileCode('{include "missing.tpl"}');
        } catch (CompileException $e) {
        }
        $this->assertNotNull($e);
        $this->assertStringStartsWith('Template missing.tpl not found', $e->getMessage());

        // a dynamic name is only looked up when rendered
        $tpl = $fenom->compileCode('{include "missing_" ~ $s}');
        $this->assertStringContainsString('getTemplate(', $tpl->getBody());

        $tpl = $fenom->compileCode('{include "inc_x.tpl"}');
        $this->assertStringContainsString('getTemplate("inc_x.tpl")', $tpl->getBody());

        $fenom = $this->includeFenom(pbFenom::FORCE_INCLUDE);
        $tpl = $fenom->compileCode('{include "inc_x.tpl"}');
        $this->assertStringNotContainsString('getTemplate(', $tpl->getBody());
        $tpl = $fenom->compileCode('{include "inc_" ~ $s}');
        $this->assertStringContainsString('getTemplate(', $tpl->getBody());
    }

    public function testInsertNeedsAStaticName(): void
    {
        $fenom = $this->includeFenom();
        try {
            $fenom->compileCode('{insert "inc_" ~ $s}');
            $this->fail('{insert} with an expression must not compile');
        } catch (CompileException $e) {
            $this->assertStringStartsWith('Tag {insert} accept only static template name', $e->getMessage());
        }
    }

    // ---- Provider ----

    private function provider(): Provider
    {
        return new Provider($this->sandbox . '/tpl');
    }

    public function testGetSourceSetsAFloatTime(): void
    {
        $this->put('p.tpl', 'P');
        $time = null;
        $this->assertSame('P', $this->provider()->getSource('p.tpl', $time));
        $this->assertIsFloat($time);
        $this->assertSame((float)filemtime($this->sandbox . '/tpl/p.tpl'), $time);
    }

    public function testGetSourceOfAVanishedFile(): void
    {
        $this->put('p.tpl', 'P');
        $provider = $this->provider();
        $this->assertTrue($provider->templateExists('p.tpl')); // the path is memoised
        unlink($this->sandbox . '/tpl/p.tpl');
        $time = 5.0;
        try {
            $this->noWarnings(function () use ($provider, &$time) {
                return $provider->getSource('p.tpl', $time);
            });
            $this->fail('getSource() of a vanished file must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed to read template p.tpl', $e->getMessage());
        }
        $this->assertSame(0.0, $time);
    }

    public function testGetSourceOfAnUnreadableFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads any file');
        }
        $this->put('p.tpl', 'P');
        chmod($this->sandbox . '/tpl/p.tpl', 0000);
        $time = 0.0;
        try {
            $this->noWarnings(function () use (&$time) {
                return $this->provider()->getSource('p.tpl', $time);
            });
            $this->fail('getSource() of an unreadable file must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed to read template p.tpl', $e->getMessage());
        }
        $this->assertSame((float)filemtime($this->sandbox . '/tpl/p.tpl'), $time);

        // through the template loader: a RuntimeException, not a TypeError
        try {
            $this->noWarnings(fn() => $this->sandboxFenom()->fetch('p.tpl'));
            $this->fail('fetch() of an unreadable file must throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to read template p.tpl', $e->getMessage());
        }
    }

    public function testVerifyRefusesAVanishedFile(): void
    {
        $this->put('p.tpl', 'P');
        $provider = $this->provider();
        $mtime = (float)filemtime($this->sandbox . '/tpl/p.tpl');
        $this->assertTrue($provider->verify(['p.tpl' => $mtime]));
        $this->assertTrue($provider->verify(['p.tpl' => (int)$mtime]));
        $this->assertFalse($provider->verify(['p.tpl' => $mtime - 1]));
        unlink($this->sandbox . '/tpl/p.tpl');
        foreach ([0.0, 0, $mtime] as $stale) {
            $this->assertFalse($this->noWarnings(fn() => $provider->verify(['p.tpl' => $stale])), var_export($stale, true));
        }
    }

    public function testVerifyRefusesAnUnreachableFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads any directory');
        }
        @mkdir($this->sandbox . '/tpl/locked', 0700);
        $this->put('locked/p.tpl', 'P');
        $provider = $this->provider();
        $this->assertTrue($provider->templateExists('locked/p.tpl'));
        chmod($this->sandbox . '/tpl/locked', 0600); // no search permission: stat() fails
        clearstatcache();
        $this->assertFalse($this->noWarnings(fn() => $provider->verify(['locked/p.tpl' => 0.0])));
    }

    public function testVerifyWithClearedStatCache(): void
    {
        $this->put('p.tpl', 'P');
        $provider = $this->provider();
        $provider->setClearCachedStats();
        unlink($this->sandbox . '/tpl/p.tpl');
        $this->assertFalse($this->noWarnings(fn() => $provider->verify(['p.tpl' => 0.0])));
    }
}
