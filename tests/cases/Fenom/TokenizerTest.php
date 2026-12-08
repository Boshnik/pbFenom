<?php
namespace pbFenom;

use pbFenom\Error\UnexpectedTokenException;
use pbFenom\Tokenizer;

class TokenizerTest extends TestCase
{

    public function testGetName()
    {
        $this->assertSame('T_DOUBLE_COLON', Tokenizer::getName(T_DOUBLE_COLON));
        $this->assertSame('++', Tokenizer::getName('++'));
        $this->assertSame('T_STRING', Tokenizer::getName(array(T_STRING, 'all', "", 1, "T_STRING")));
        $this->assertNull(Tokenizer::getName(false));
    }

    public function testTokens()
    {
        $code   = 'hello, please  resolve this example: sin($x)+tan($x*$t) = {U|[0,1]}';
        $tokens = new Tokenizer($code);
        $this->assertSame(27, $tokens->count());
        $this->assertSame($tokens, $tokens->back());
        $this->assertSame(T_STRING, $tokens->key());
        $this->assertSame("hello", $tokens->current());
        $this->assertSame(1, $tokens->getLine());


        $this->assertTrue($tokens->isNext(","));

        $this->assertFalse($tokens->isNext("="));
        $this->assertFalse($tokens->isNext(T_STRING));
        $this->assertFalse($tokens->isNext($tokens::MACRO_UNARY));

        $this->assertFalse($tokens->isNext("=", T_STRING, $tokens::MACRO_UNARY));
        $this->assertTrue($tokens->isNext("=", T_STRING, $tokens::MACRO_UNARY, ","));

        $this->assertSame(",", $tokens->getNext());
        $this->assertSame(",", $tokens->key());
        $this->assertSame("please", $tokens->getNext(T_STRING));
        $this->assertSame(
            array(
                T_STRING,
                'please',
                '  ',
                1
            ),
            $tokens->currToken()
        );
        $this->assertSame("resolve", $tokens->getNext($tokens::MACRO_UNARY, T_STRING));

        $tokens->next();
        $tokens->next();
        $tokens->next();

        $this->assertSame(":", $tokens->current());
        $this->assertSame(":", $tokens->key());


        $this->assertSame("sin", $tokens->getNext($tokens::MACRO_STRING));
        $this->assertSame("sin", $tokens->current());
        $this->assertTrue($tokens->isPrev(":"));
        $this->assertSame(T_STRING, $tokens->key());
        $this->assertTrue($tokens->is(T_STRING));
        $this->assertTrue($tokens->is($tokens::MACRO_STRING));
        $this->assertFalse($tokens->is($tokens::MACRO_EQUALS));
        $this->assertFalse($tokens->is(T_DNUMBER));
        $this->assertFalse($tokens->is(":"));
        $this->assertSame("(", $tokens->getNext("(", ")"));
        $this->assertTrue($tokens->hasBackList(T_STRING, ':'));
        $this->assertFalse($tokens->hasBackList(T_LNUMBER, ':'));

        $tokens->next();
        $tokens->next();
        $this->assertSame("+", $tokens->getNext($tokens::MACRO_BINARY));

        $this->assertSame($code, $tokens->getSnippetAsString(-100, 100));
        $this->assertSame('+', $tokens->getSnippetAsString(100, -100));
        $this->assertSame('sin($x)+tan($x*$t)', $tokens->getSnippetAsString(-4, 6));
        $this->assertSame('}', $tokens->end()->current());
    }

    public function testComplexTokens()
    {
        $text = "one\\two";
        $tokens = new Tokenizer($text);
        $this->assertSame("one", $tokens->current());
        $this->assertSame("\\", $tokens->next()->current());
        $this->assertSame("two", $tokens->next()->current());
        $this->assertFalse($tokens->next()->valid());

        $text = "\\one\\two";

        $tokens = new Tokenizer($text);
        $this->assertSame("\\", $tokens->current());
        $this->assertSame("one", $tokens->next()->current());
        $this->assertSame("\\", $tokens->next()->current());
        $this->assertSame("two", $tokens->next()->current());
        $this->assertFalse($tokens->next()->valid());
    }

    public function testSkip()
    {
        $text   = "1 foo: bar ( 3 + double ) ";
        $tokens = new Tokenizer($text);

        $tokens->skip()->skip(T_STRING)->skip(':');
        try {
            $tokens->skip(T_STRING)->skip('(')->skip(':');
        } catch (\Exception $e) {
            $this->assertInstanceOf('pbFenom\Error\UnexpectedTokenException', $e);
            $this->assertStringStartsWith("Unexpected token '3' in expression, expect ':'", $e->getMessage());
        }
        $this->assertTrue($tokens->valid());
        $this->assertSame("3", $tokens->current());

        $this->assertSame(T_LNUMBER, $tokens->key());
        $this->assertSame($tokens, $tokens->next());
        $tokens->next();
        $this->assertSame("double", $tokens->getAndNext());
        $this->assertSame(")", $tokens->current());
        $this->assertTrue($tokens->isLast());
        $this->assertSame($tokens, $tokens->next());
        $tokens->p = 1000;
        $this->assertSame($tokens, $tokens->next());
        $tokens->p = -1000;
        $this->assertSame($tokens, $tokens->back());
    }

    public function testFixFloats() {
        $text   = "1..3";
        $tokens = new Tokenizer($text);
        $this->assertTrue($tokens->is(T_LNUMBER));
        $this->assertTrue($tokens->next()->is('.'));
        $this->assertTrue($tokens->next()->is('.'));
        $this->assertTrue($tokens->next()->is(T_LNUMBER));
    }

    /**
     * Since PHP 8.1 token_get_all() returns `&` as T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG
     * or T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG instead of the string '&'.
     */
    public function testAmpersandIsPlainToken()
    {
        foreach (['$a & 1', '$a & $b', '$a &$b', '$a&1'] as $code) {
            $tokens = new Tokenizer($code);
            $this->assertSame('&', $tokens->next()->key(), $code);
            $this->assertSame('&', $tokens->current(), $code);
            $this->assertTrue($tokens->is(Tokenizer::MACRO_BINARY), $code);
            $this->assertTrue($tokens->is(Tokenizer::MACRO_MATH), $code);
        }
        $tokens = new Tokenizer('$a && $b');
        $this->assertSame(T_BOOLEAN_AND, $tokens->next()->key());
    }

    /**
     * token_get_all() returns everything after the third token past __halt_compiler as T_INLINE_HTML.
     */
    public function testHaltCompilerDoesNotStopTokens()
    {
        $tokens = new Tokenizer("__halt_compiler = 1 b = 2\n c");
        $this->assertSame(T_HALT_COMPILER, $tokens->key());
        $this->assertSame('=', $tokens->next()->key());
        $this->assertSame('1', $tokens->next()->current());
        $this->assertSame('b', $tokens->next()->getAndNext());
        $this->assertSame('=', $tokens->getAndNext());
        $this->assertSame('2', $tokens->current());
        $this->assertSame("\n ", $tokens->currToken()[Tokenizer::WHITESPACE]);
        $this->assertSame(T_STRING, $tokens->next()->key());
        $this->assertSame('c', $tokens->current());
        $this->assertSame(2, $tokens->getLine());
        $this->assertFalse($tokens->next()->valid());
    }

    /**
     * Each `__halt_compiler` costs one more token_get_all() over the rest of the tag. The
     * recursive lex() also copied the tokens of every level below, and 8000 repetitions
     * took 12 seconds; the passes are a loop now and capped.
     */
    public function testHaltCompilerPassesAreCapped()
    {
        // as many as the cap allows are all lexed: 6 tokens each
        $n      = Tokenizer::MAX_HALT_PASSES - 1;
        $tokens = new Tokenizer(str_repeat("__halt_compiler = 1 b = 2\n", $n));
        $this->assertCount($n * 6, $tokens->tokens);
        $this->assertSame($n, $tokens->tokens[$n * 6 - 1][Tokenizer::LINE]);
        foreach ($tokens->tokens as $token) {
            $this->assertNotSame(T_INLINE_HTML, $token[Tokenizer::TOKEN]);
        }

        // past the cap the rest stays one T_INLINE_HTML token, and lexing stays fast
        $start  = microtime(true);
        $tokens = new Tokenizer(str_repeat("__halt_compiler = 1 b = 2 ", 20000));
        $this->assertLessThan(2.0, microtime(true) - $start);
        $last = $tokens->tokens[count($tokens->tokens) - 1];
        $this->assertSame(T_INLINE_HTML, $last[Tokenizer::TOKEN]);
        $this->assertLessThan(Tokenizer::MAX_HALT_PASSES * 6 + 2, count($tokens->tokens));
    }

    public function testTagPastTheHaltCompilerCapDoesNotCompile()
    {
        $fenom = \pbFenom::factory(FENOM_RESOURCES . '/template', FENOM_RESOURCES . '/compile');
        $fenom->addFunction('fx', fn($params) => count($params));
        $this->assertSame('2', $fenom->compileCode('{fx __halt_compiler=1 b=2}')->fetch(array()));
        $this->expectException(\pbFenom\Error\CompileException::class);
        $fenom->compileCode('{fx ' . str_repeat('__halt_compiler=1 b=2 ', 200) . '}');
    }

    public static function providerBitwiseAnd()
    {
        return array(
            array('{$a & 1}', '1'),
            array('{$a & 2}', '2'),
            array('{$a & 4}', '0'),
            array('{$a & $b}', '2'),
            array('{$a &$b}', '2'),
            array('{$a&$b}', '2'),
            array('{if $a & 2}yes{else}no{/if}', 'yes'),
            array('{if $a & 4}yes{else}no{/if}', 'no'),
            array('{set $c = $a & $b}{$c}', '2'),
            array('{($a & $b) + 1}', '3'),
            array('{$a && $b}', '1'),
        );
    }

    /**
     * @dataProvider providerBitwiseAnd
     */
    public function testBitwiseAnd($code, $result)
    {
        $this->exec($code, array('a' => 3, 'b' => 6), $result);
    }

    /**
     * Reserved words of PHP 8.2-8.4: keywords, compile-time constants and other reserved words.
     * @see https://www.php.net/manual/en/reserved.php
     */
    public static function providerReservedWords()
    {
        $words = array(
            '__halt_compiler', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
            'class', 'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else',
            'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile',
            'eval', 'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global',
            'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof',
            'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print', 'private',
            'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'static', 'switch',
            'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield', 'from',
            '__CLASS__', '__DIR__', '__FILE__', '__FUNCTION__', '__LINE__', '__METHOD__',
            '__PROPERTY__', '__NAMESPACE__', '__TRAIT__',
            'enum', 'int', 'float', 'bool', 'string', 'true', 'false', 'null', 'void', 'iterable',
            'object', 'mixed', 'never', 'resource', 'numeric', 'parent', 'self',
        );
        $data = array();
        foreach ($words as $word) {
            $data[$word] = array($word);
        }
        return $data;
    }

    /**
     * @dataProvider providerReservedWords
     */
    public function testReservedWordAsKey($word)
    {
        $this->fenom->addFunction('fx', function (array $params) {
            $out = array();
            foreach ($params as $key => $value) {
                $out[] = $key . ':' . $value;
            }
            return implode(',', $out);
        });
        $this->assertSame('value', $this->fenom->compileCode('{$i.' . $word . '}')->fetch(array('i' => array($word => 'value'))));
        $this->assertSame('value', $this->fenom->compileCode('{$i.' . strtoupper($word) . '}')->fetch(array('i' => array(strtoupper($word) => 'value'))));
        $this->assertSame($word . ':1', $this->fenom->compileCode('{fx ' . $word . '=1}')->fetch(array()));
        $this->assertSame($word . ':1,b:2', $this->fenom->compileCode('{fx ' . $word . '=1 b=2}')->fetch(array()));
    }

}
