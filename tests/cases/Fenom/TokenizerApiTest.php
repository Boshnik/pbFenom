<?php

namespace pbFenom;

use pbFenom\Error\UnexpectedTokenException;

/**
 * T14: the public API of Tokenizer, pinned before its checks became variadic and its
 * token accessors stopped caching.
 *
 * - is(), isNext(), isPrev(), get(), skipIf(), need() and hasBackList() need at least one
 *   token; getNext(), skip() and getAndNext() take any number, none included. Each token
 *   is a token id, a one-character token or a Tokenizer::MACRO_* group, and any of the
 *   given ones matches.
 * - currToken(), prevToken() and nextToken() read the token array at the cursor. They
 *   used to cache the three tokens until next()/back()/seek()/end(), so moving the cursor
 *   with the public $p left them on the old position.
 */
class TokenizerApiTest extends TestCase
{
    /**
     * 0 foo · 1 = · 2 - · 3 1 · 4 + · 5 $b
     */
    private function tokens(): Tokenizer
    {
        return new Tokenizer('foo = -1 + $b');
    }

    private function noWarnings(callable $fn): mixed
    {
        set_error_handler(static function (int $errno, string $message, string $file = '', int $line = 0): bool {
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    private function unexpected(callable $fn): string
    {
        try {
            $fn();
        } catch (UnexpectedTokenException $e) {
            return $e->getMessage();
        }
        $this->fail('No UnexpectedTokenException');
    }

    /* ------------------------------------------------------------ arguments */

    public static function providerOneTokenRequired(): array
    {
        return [
            'is'          => ['is'],
            'isNext'      => ['isNext'],
            'isPrev'      => ['isPrev'],
            'get'         => ['get'],
            'skipIf'      => ['skipIf'],
            'need'        => ['need'],
            'hasBackList' => ['hasBackList'],
        ];
    }

    /**
     * @dataProvider providerOneTokenRequired
     */
    public function testOneTokenRequired(string $method): void
    {
        $tokens = $this->tokens();
        $this->assertSame(1, (new \ReflectionMethod(Tokenizer::class, $method))->getNumberOfRequiredParameters());
        $this->assertSame('token1', (new \ReflectionMethod(Tokenizer::class, $method))->getParameters()[0]->getName());
        try {
            $tokens->$method();
            $this->fail("$method() without arguments");
        } catch (\ArgumentCountError) {
        }
        $this->assertSame(0, $tokens->p);
    }

    public function testTypedFirstToken(): void
    {
        foreach (['get', 'skipIf', 'need', 'hasBackList'] as $method) {
            $this->assertSame('string|int', (string)(new \ReflectionMethod(Tokenizer::class, $method))->getParameters()[0]->getType(), $method);
        }
        foreach (['is', 'isNext', 'isPrev'] as $method) {
            $this->assertNull((new \ReflectionMethod(Tokenizer::class, $method))->getParameters()[0]->getType(), $method);
        }
    }

    public function testNoTokenRequired(): void
    {
        foreach (['getNext', 'skip', 'getAndNext'] as $method) {
            $this->assertSame(0, (new \ReflectionMethod(Tokenizer::class, $method))->getNumberOfRequiredParameters(), $method);
        }
    }

    public function testPublicAndProtectedMembers(): void
    {
        $class = new \ReflectionClass(Tokenizer::class);
        $props = array_map(fn($p) => $p->getName(), $class->getProperties(\ReflectionProperty::IS_PUBLIC | \ReflectionProperty::IS_PROTECTED));
        sort($props);
        $this->assertSame(['description', 'macros', 'p', 'quotes', 'tokens'], $props);
        foreach ([
            'isIncomplete', 'current', 'next', '_next', 'getNext', 'isNextToken', 'getAndNext', 'isNext', 'is',
            'isPrev', 'get', 'back', 'hasBackList', 'prevToken', 'currToken', 'nextToken', 'count', 'key',
            'valid', 'getName', 'skip', 'skipIf', 'need', 'getSnippet', 'getSnippetAsString', 'isSpecialVal',
            'isLast', 'end', 'getLine', 'isWhiteSpaced', 'getWhitespace', 'seek',
        ] as $method) {
            $this->assertTrue($class->getMethod($method)->isPublic(), $method);
        }
        $this->assertTrue($class->getMethod('cleanTokenCache')->isProtected());
    }

    public function testNamedFirstToken(): void
    {
        $tokens = $this->tokens();
        $this->assertTrue($tokens->is(token1: T_STRING));
        $this->assertSame('foo', $tokens->get(token1: T_STRING));
        $this->assertSame($tokens, $tokens->need(token1: T_STRING));
        $this->assertSame(1, $tokens->skipIf(token1: T_STRING)->p);
    }

    /* ------------------------------------------------------------ is / isNext / isPrev */

    public function testIs(): void
    {
        $tokens = $this->tokens();
        $this->assertTrue($tokens->is(T_STRING));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_STRING));
        $this->assertFalse($tokens->is(T_VARIABLE));
        $this->assertFalse($tokens->is('foo'), 'the text is not the token');
        $this->assertFalse($tokens->is(Tokenizer::MACRO_SCALAR));
        $this->assertFalse($tokens->is(T_VARIABLE, '=', Tokenizer::MACRO_SCALAR));
        $this->assertTrue($tokens->is(T_VARIABLE, '=', T_STRING));
        $this->assertTrue($tokens->is(T_VARIABLE, Tokenizer::MACRO_STRING));
        $this->assertTrue($tokens->is(T_STRING, T_STRING));

        $tokens->next();
        $this->assertTrue($tokens->is('='));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_EQUALS));
        $this->assertFalse($tokens->is(Tokenizer::MACRO_BINARY));
        $this->assertFalse($tokens->is(T_IS_EQUAL));

        $tokens->next();
        $this->assertTrue($tokens->is('-'));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_UNARY));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_BINARY));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_MATH));
        $this->assertFalse($tokens->is(Tokenizer::MACRO_COND));
        $this->assertTrue($tokens->is(Tokenizer::MACRO_COND, Tokenizer::MACRO_EQUALS, Tokenizer::MACRO_MATH));

        $tokens->next();
        $this->assertTrue($tokens->is(Tokenizer::MACRO_SCALAR));
        $this->assertFalse($tokens->is('1'), 'a string never matches an int token');

        $tokens->end();
        $this->assertTrue($tokens->is(T_VARIABLE));
        $tokens->next();
        $this->assertFalse($tokens->is(T_VARIABLE));
        $this->assertFalse($tokens->is(T_VARIABLE, T_STRING, Tokenizer::MACRO_STRING));
    }

    public function testIsNext(): void
    {
        $tokens = $this->tokens();
        $this->assertTrue($tokens->isNext('='));
        $this->assertTrue($tokens->isNext(Tokenizer::MACRO_EQUALS));
        $this->assertFalse($tokens->isNext(T_STRING));
        $this->assertFalse($tokens->isNext(T_STRING, Tokenizer::MACRO_BINARY));
        $this->assertTrue($tokens->isNext(T_STRING, Tokenizer::MACRO_BINARY, '='));
        $this->assertSame(0, $tokens->p, 'isNext() does not move');

        $tokens->seek(4);
        $this->assertTrue($tokens->isNext(T_VARIABLE));
        $tokens->next();
        $this->assertFalse($tokens->isNext(T_VARIABLE));
        $this->assertFalse($tokens->isNext(T_VARIABLE, '+'));
    }

    public function testIsPrev(): void
    {
        $tokens = $this->tokens();
        $this->assertFalse($tokens->isPrev(T_STRING));
        $this->assertFalse($tokens->isPrev(T_STRING, '='));
        $tokens->next();
        $this->assertTrue($tokens->isPrev(T_STRING));
        $this->assertTrue($tokens->isPrev(Tokenizer::MACRO_STRING));
        $this->assertFalse($tokens->isPrev('='));
        $this->assertTrue($tokens->isPrev('=', T_STRING));
        $tokens->seek(3);
        $this->assertTrue($tokens->isPrev(Tokenizer::MACRO_UNARY));
        $tokens->end()->next();
        $this->assertTrue($tokens->isPrev(T_VARIABLE), 'past the end the previous token is the last');
    }

    /* ------------------------------------------------------------ get / getNext / getAndNext */

    public function testGet(): void
    {
        $tokens = $this->tokens();
        $this->assertSame('foo', $tokens->get(T_STRING));
        $this->assertSame('foo', $tokens->get(Tokenizer::MACRO_STRING));
        $this->assertSame('foo', $tokens->get('=', T_STRING));
        $this->assertSame(0, $tokens->p, 'get() does not move');

        $this->assertSame("Unexpected token 'foo' in expression, expect '='", $this->unexpected(fn() => $tokens->get('=')));
        $this->assertSame("Unexpected token 'foo' in expression", $this->unexpected(fn() => $tokens->get(T_VARIABLE)));
        $this->assertSame("Unexpected token 'foo' in expression", $this->unexpected(fn() => $tokens->get('=', '+')));
        $this->assertSame(0, $tokens->p);

        $tokens->end()->next();
        $this->assertSame("Unexpected end of expression, expect '='", $this->unexpected(fn() => $tokens->get('=')));
        $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->get(T_VARIABLE)));
    }

    public function testGetNext(): void
    {
        $tokens = $this->tokens();
        $this->assertSame('=', $tokens->getNext());
        $this->assertSame(1, $tokens->p);
        $this->assertSame('-', $tokens->getNext('-'));
        $this->assertSame('1', $tokens->getNext(T_VARIABLE, Tokenizer::MACRO_SCALAR));

        // the cursor moves before the check
        $this->assertSame("Unexpected token '+' in expression, expect '='", $this->unexpected(fn() => $tokens->getNext('=')));
        $this->assertSame(4, $tokens->p);
        $this->assertSame("Unexpected token '\$b' in expression", $this->unexpected(fn() => $tokens->getNext(T_STRING, '=')));
        $this->assertSame(5, $tokens->p);
        $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->getNext()));
        $this->assertSame(6, $tokens->p);
        $this->assertSame("Unexpected end of expression, expect '='", $this->unexpected(fn() => $tokens->getNext('=')));
        $this->assertSame(6, $tokens->p, 'next() stops one past the last token');
    }

    public function testInternalNext(): void
    {
        $tokens = $this->tokens();
        $tokens->_next([]);
        $this->assertSame('=', $tokens->current());
        $tokens->_next(['-', T_STRING]);
        $this->assertSame('-', $tokens->current());
        $this->assertSame("Unexpected token '1' in expression", $this->unexpected(fn() => $tokens->_next([T_STRING])));
    }

    public function testGetAndNext(): void
    {
        $tokens = $this->tokens();
        $this->assertSame('foo', $tokens->getAndNext());
        $this->assertSame('=', $tokens->getAndNext(T_VARIABLE), 'the tokens only name what was expected');
        $this->assertSame(2, $tokens->p);
        $tokens->end();
        $this->assertSame('$b', $tokens->getAndNext());
        $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->getAndNext()));
        $this->assertSame("Unexpected end of expression, expect ')'", $this->unexpected(fn() => $tokens->getAndNext(')')));
        $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->getAndNext(')', ']')));
        $this->assertSame(6, $tokens->p);
    }

    /* ------------------------------------------------------------ skip / skipIf / need */

    public function testSkip(): void
    {
        $tokens = $this->tokens();
        $this->assertSame($tokens, $tokens->skip());
        $this->assertSame(1, $tokens->p);
        $this->assertSame($tokens, $tokens->skip('='));
        $this->assertSame($tokens, $tokens->skip(Tokenizer::MACRO_UNARY));
        $this->assertSame($tokens, $tokens->skip(T_STRING, Tokenizer::MACRO_SCALAR));
        $this->assertSame(4, $tokens->p);

        $this->assertSame("Unexpected token '+' in expression, expect '-'", $this->unexpected(fn() => $tokens->skip('-')));
        $this->assertSame("Unexpected token '+' in expression", $this->unexpected(fn() => $tokens->skip('-', '=')));
        $this->assertSame(4, $tokens->p, 'a failed skip() does not move');

        $tokens->skip()->skip()->skip();
        $this->assertSame(6, $tokens->p);
        $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->skip(T_VARIABLE)));
    }

    public function testSkipIf(): void
    {
        $tokens = $this->tokens();
        $this->assertSame($tokens, $tokens->skipIf('='));
        $this->assertSame(0, $tokens->p);
        $this->assertSame($tokens, $tokens->skipIf(T_STRING));
        $this->assertSame(1, $tokens->p);
        $tokens->skipIf(T_STRING, Tokenizer::MACRO_BINARY);
        $this->assertSame(1, $tokens->p);
        $tokens->skipIf(T_STRING, Tokenizer::MACRO_EQUALS);
        $this->assertSame(2, $tokens->p);
        $tokens->skipIf(Tokenizer::MACRO_UNARY);
        $this->assertSame(3, $tokens->p);
        $tokens->end()->next()->skipIf(T_VARIABLE);
        $this->assertSame(6, $tokens->p);
    }

    public function testNeed(): void
    {
        $tokens = $this->tokens();
        $this->assertSame($tokens, $tokens->need(T_STRING));
        $this->assertSame($tokens, $tokens->need(Tokenizer::MACRO_STRING));
        $this->assertSame($tokens, $tokens->need('=', T_STRING));
        $this->assertSame(0, $tokens->p, 'need() does not move');
        $this->assertSame("Unexpected token 'foo' in expression, expect '('", $this->unexpected(fn() => $tokens->need('(')));
        $this->assertSame("Unexpected token 'foo' in expression", $this->unexpected(fn() => $tokens->need(T_VARIABLE)));
        $this->assertSame("Unexpected token 'foo' in expression", $this->unexpected(fn() => $tokens->need('(', '[')));
        $tokens->end()->next();
        $this->assertSame("Unexpected end of expression, expect '('", $this->unexpected(fn() => $tokens->need('(')));
    }

    public function testHasBackList(): void
    {
        $tokens = $this->tokens();
        $this->assertFalse($tokens->hasBackList(T_STRING));
        $tokens->seek(3);
        $this->assertTrue($tokens->hasBackList('-'));
        $this->assertTrue($tokens->hasBackList('-', '='));
        $this->assertTrue($tokens->hasBackList('-', '=', T_STRING));
        $this->assertFalse($tokens->hasBackList('-', '=', T_STRING, T_STRING), 'past the first token');
        $this->assertFalse($tokens->hasBackList('=', '-'), 'the order counts');
        $this->assertFalse($tokens->hasBackList(Tokenizer::MACRO_UNARY), 'no macro groups');
        $tokens->end()->next();
        $this->assertTrue($tokens->hasBackList(T_VARIABLE, '+'));
    }

    /* ------------------------------------------------------------ cursor and tokens */

    public function testTokensAtTheCursor(): void
    {
        $tokens = $this->tokens();
        $this->assertSame(5, $tokens->count());
        $this->assertNull($tokens->prevToken());
        $this->assertSame([T_STRING, 'foo', ' ', 1], $tokens->currToken());
        $this->assertSame(['=', '=', ' ', 1], $tokens->nextToken());
        $this->assertFalse($tokens->isWhiteSpaced());
        $this->assertSame(' ', $tokens->getWhitespace());
        $this->assertTrue($tokens->isNextToken('='));

        $tokens->next()->next();
        $this->assertSame(['=', '=', ' ', 1], $tokens->prevToken());
        $this->assertSame(['-', '-', '', 1], $tokens->currToken());
        $this->assertSame([T_LNUMBER, '1', ' ', 1], $tokens->nextToken());
        $this->assertTrue($tokens->isWhiteSpaced());
        $this->assertSame('', $tokens->getWhitespace());
        $tokens->next();
        $this->assertFalse($tokens->isWhiteSpaced());

        $tokens->back();
        $this->assertSame('-', $tokens->current());
        $this->assertSame('=', $tokens->prevToken()[1]);
        $tokens->seek(0)->back();
        $this->assertSame(0, $tokens->p);
        $this->assertSame('foo', $tokens->current());

        $tokens->end();
        $this->assertTrue($tokens->isLast());
        $this->assertSame([T_VARIABLE, '$b', '', 1], $tokens->currToken());
        $this->assertNull($tokens->nextToken());
        $this->assertFalse($tokens->isNextToken('+'));

        $tokens->next();
        $this->assertFalse($tokens->isLast());
        $this->assertFalse($tokens->valid());
        $this->assertNull($tokens->currToken());
        $this->assertNull($tokens->current());
        $this->assertNull($tokens->key());
        $this->assertNull($tokens->nextToken());
        $this->assertFalse($tokens->getWhitespace());
        $this->assertSame([T_VARIABLE, '$b', '', 1], $tokens->prevToken());
        $this->assertSame(1, $tokens->getLine());

        $tokens->back();
        $this->assertSame('$b', $tokens->current());
        $tokens->seek(100);
        $this->assertNull($tokens->currToken());
        $tokens->seek(2);
        $this->assertSame('-', $tokens->current());
    }

    /**
     * The tokens at the cursor follow the public $p. They used to be cached until next(),
     * back(), seek() or end(), so `$tokens->p = …` kept the old ones.
     */
    public function testTokensFollowThePublicCursor(): void
    {
        $tokens = $this->tokens();
        $this->assertSame('foo', $tokens->current());
        $this->assertNull($tokens->prevToken());
        $this->assertSame('=', $tokens->nextToken()[1]);
        $tokens->p = 3;
        $this->assertSame('1', $tokens->current());
        $this->assertSame(T_LNUMBER, $tokens->key());
        $this->assertSame('-', $tokens->prevToken()[1]);
        $this->assertSame('+', $tokens->nextToken()[1]);
        $this->assertTrue($tokens->is(Tokenizer::MACRO_SCALAR));
        $this->assertTrue($tokens->isNext('+'));
        $this->assertTrue($tokens->isPrev('-'));
    }

    /**
     * A cursor before the first token reads nothing, without warnings.
     */
    public function testCursorBeforeTheFirstToken(): void
    {
        $tokens = $this->tokens();
        $tokens->seek(-1);
        $this->noWarnings(function () use ($tokens) {
            $this->assertNull($tokens->currToken());
            $this->assertNull($tokens->prevToken());
            $this->assertSame('foo', $tokens->nextToken()[1]);
            $this->assertFalse($tokens->valid());
            $this->assertFalse($tokens->is(T_STRING));
            $this->assertTrue($tokens->isNext(T_STRING));
        });
    }

    /* ------------------------------------------------------------ empty query */

    public function testEmptyTokenizer(): void
    {
        $tokens = new Tokenizer('');
        $this->noWarnings(function () use ($tokens) {
            $this->assertSame(-1, $tokens->count());
            $this->assertSame([], $tokens->tokens);
            $this->assertNull($tokens->currToken());
            $this->assertNull($tokens->prevToken());
            $this->assertNull($tokens->nextToken());
            $this->assertNull($tokens->key());
            $this->assertFalse($tokens->is(T_STRING));
            $this->assertFalse($tokens->is(T_STRING, Tokenizer::MACRO_STRING));
            $this->assertFalse($tokens->isNext(T_STRING));
            $this->assertFalse($tokens->isPrev(T_STRING));
            $this->assertFalse($tokens->hasBackList(T_STRING));
            $this->assertFalse($tokens->isLast());
            $this->assertSame($tokens, $tokens->skipIf(T_STRING));
            $this->assertSame($tokens, $tokens->next());
            $this->assertSame($tokens, $tokens->skip());
            $this->assertSame(0, $tokens->p);
            $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->get(T_STRING)));
            $this->assertSame("Unexpected end of expression, expect '='", $this->unexpected(fn() => $tokens->need('=')));
            $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->getNext()));
            $this->assertSame("Unexpected end of expression", $this->unexpected(fn() => $tokens->getAndNext()));
            $this->assertSame(1, $tokens->getLine());
        });
    }

    /**
     * end() of an empty query puts the cursor at -1; nothing is read there.
     */
    public function testEndOfEmptyTokenizer(): void
    {
        $tokens = new Tokenizer(' ');
        $tokens->end();
        $this->assertSame(-1, $tokens->p);
        $this->noWarnings(function () use ($tokens) {
            $this->assertFalse($tokens->valid());
            $this->assertNull($tokens->current());
            $this->assertNull($tokens->prevToken());
            $this->assertTrue($tokens->isLast(), 'the cursor is on _max, -1');
            $this->assertSame(1, $tokens->getLine());
        });
    }
}
