<?php
declare(strict_types=1);
/*
 * This file is part of pbFenom.
 *
 * (c) 2013 Ivan Shalganov
 *
 * For the full copyright and license information, please view the license.md
 * file that was distributed with this source code.
 */
namespace pbFenom;

use pbFenom\Error\UnexpectedTokenException;

/**
 * Each token have structure
 *  - Token (constant T_* or text)
 *  - Token name (textual representation of the token)
 *  - Whitespace (whitespace symbols after token)
 *  - Line number of the token
 *
 * @see http://php.net/tokenizer
 *
 * @package    pbFenom
 * @author     Ivan Shalganov <a.cobest@gmail.com>
 */
class Tokenizer
{
    const TOKEN      = 0;
    const TEXT       = 1;
    const WHITESPACE = 2;
    const LINE       = 3;

    /**
     * How many times one tag is lexed again after `__halt_compiler`, see lex()
     */
    const MAX_HALT_PASSES = 64;

    /**
     * Some text value: foo, bar, new, class ...
     */
    const MACRO_STRING = 1000;
    /**
     * Unary operation: ~, !, ^
     */
    const MACRO_UNARY = 1001;
    /**
     * Binary operation (operation between two values): +, -, *, /, &&, or , ||, >=, !=, ...
     */
    const MACRO_BINARY = 1002;
    /**
     * Equal operation
     */
    const MACRO_EQUALS = 1003;
    /**
     * Scalar values (such as int, float, escaped strings): 2, 0.5, "foo", 'bar\'s'
     */
    const MACRO_SCALAR = 1004;
    /**
     * Increment or decrement: ++ --
     */
    const MACRO_INCDEC = 1005;
    /**
     * Boolean operations: &&, ||, or, xor, and
     */
    const MACRO_BOOLEAN = 1006;
    /**
     * Math operation
     */
    const MACRO_MATH = 1007;
    /**
     * Condition operation
     */
    const MACRO_COND = 1008;

    public array $tokens;
    public int $p = 0;
    public int $quotes = 0;
    private int $_max;
    private mixed $_last_no;

    /**
     * @see http://docs.php.net/manual/en/tokens.php
     * @var array groups of tokens
     */
    public static array $macros = [
        self::MACRO_STRING  => [
            \T_ABSTRACT      => 1, \T_ARRAY         => 1, \T_AS            => 1, \T_BREAK         => 1,
            \T_CASE          => 1, \T_CATCH         => 1, \T_CLASS         => 1,
            \T_CLASS_C       => 1, \T_CLONE         => 1, \T_CONST         => 1, \T_CONTINUE      => 1,
            \T_DECLARE       => 1, \T_DEFAULT       => 1, \T_DIR           => 1, \T_DO            => 1,
            \T_ECHO          => 1, \T_ELSE          => 1, \T_ELSEIF        => 1, \T_EMPTY         => 1,
            \T_ENDDECLARE    => 1, \T_ENDFOR        => 1, \T_ENDFOREACH    => 1, \T_ENDIF         => 1,
            \T_ENDSWITCH     => 1, \T_ENDWHILE      => 1, \T_EVAL          => 1, \T_EXIT          => 1,
            \T_EXTENDS       => 1, \T_FILE          => 1, \T_FINAL         => 1, \T_FOR           => 1,
            \T_FOREACH       => 1, \T_FUNCTION      => 1, \T_FUNC_C        => 1, \T_GLOBAL        => 1,
            \T_GOTO          => 1, \T_HALT_COMPILER => 1, \T_IF            => 1, \T_IMPLEMENTS    => 1,
            \T_INCLUDE       => 1, \T_INCLUDE_ONCE  => 1, \T_INSTANCEOF    => 1, \T_INSTEADOF     => 1,
            \T_INTERFACE     => 1, \T_ISSET         => 1, \T_LINE          => 1, \T_LIST          => 1,
            \T_LOGICAL_AND   => 1, \T_LOGICAL_OR    => 1, \T_LOGICAL_XOR   => 1, \T_METHOD_C      => 1,
            \T_MATCH         => 1,
            \T_NAMESPACE     => 1, \T_NS_C          => 1, \T_NEW           => 1, \T_PRINT         => 1,
            \T_PRIVATE       => 1, \T_PUBLIC        => 1, \T_PROTECTED     => 1, \T_REQUIRE       => 1,
            \T_REQUIRE_ONCE  => 1, \T_RETURN        => 1,                        \T_STRING        => 1,
            \T_SWITCH        => 1, \T_THROW         => 1, \T_TRAIT         => 1, \T_TRAIT_C => 1,
            \T_TRY           => 1, \T_UNSET         => 1, \T_USE           => 1, \T_VAR           => 1,
            \T_WHILE         => 1, \T_YIELD         => 1, \T_YIELD_FROM    => 1,
            \T_CALLABLE      => 1, \T_ENUM          => 1, \T_FINALLY       => 1, \T_FN            => 1,
            \T_READONLY      => 1, \T_STATIC        => 1,
        ],
        self::MACRO_INCDEC  => [
            \T_INC => 1, \T_DEC => 1
        ],
        self::MACRO_UNARY   => [
            "!" => 1, "~" => 1, "-" => 1
        ],
        self::MACRO_BINARY  => [
            \T_BOOLEAN_AND         => 1, \T_BOOLEAN_OR          => 1, \T_IS_GREATER_OR_EQUAL => 1,
            \T_IS_EQUAL            => 1, \T_IS_IDENTICAL        => 1, \T_IS_NOT_EQUAL        => 1,
            \T_IS_NOT_IDENTICAL    => 1, \T_IS_SMALLER_OR_EQUAL => 1, \T_LOGICAL_AND         => 1,
            \T_LOGICAL_OR          => 1, \T_LOGICAL_XOR         => 1, \T_SL                  => 1,
            \T_SR                  => 1, "+"                    => 1, "-"                    => 1,
            "*"                    => 1, "/"                    => 1, ">"                    => 1,
            "<"                    => 1, "^"                    => 1, "%"                    => 1,
            "&"                    => 1
        ],
        self::MACRO_BOOLEAN => [
            \T_LOGICAL_OR  => 1, \T_LOGICAL_XOR => 1,
            \T_BOOLEAN_AND => 1, \T_BOOLEAN_OR  => 1,
            \T_LOGICAL_AND => 1
        ],
        self::MACRO_MATH    => [
            "+" => 1, "-" => 1, "*" => 1,
            "/" => 1, "^" => 1, "%" => 1,
            "&" => 1, "|" => 1
        ],
        self::MACRO_COND    => [
            \T_IS_EQUAL            => 1, \T_IS_IDENTICAL        => 1, ">"                    => 1,
            "<"                    => 1, \T_IS_GREATER_OR_EQUAL => 1,
            \T_IS_NOT_EQUAL        => 1, \T_IS_NOT_IDENTICAL    => 1, \T_IS_SMALLER_OR_EQUAL => 1,
        ],
        self::MACRO_EQUALS  => [
            \T_AND_EQUAL   => 1, \T_DIV_EQUAL   => 1, \T_MINUS_EQUAL => 1,
            \T_MOD_EQUAL   => 1, \T_MUL_EQUAL   => 1, \T_OR_EQUAL    => 1,
            \T_PLUS_EQUAL  => 1, \T_SL_EQUAL    => 1, \T_SR_EQUAL    => 1,
            \T_XOR_EQUAL   => 1, \T_COALESCE_EQUAL => 1, '=' => 1,
        ],
        self::MACRO_SCALAR  => [
            \T_LNUMBER                  => 1,
            \T_DNUMBER                  => 1,
            \T_CONSTANT_ENCAPSED_STRING => 1
        ]
    ];

    public static array $description = [
        self::MACRO_STRING  => 'string',
        self::MACRO_INCDEC  => 'increment/decrement operator',
        self::MACRO_UNARY   => 'unary operator',
        self::MACRO_BINARY  => 'binary operator',
        self::MACRO_BOOLEAN => 'boolean operator',
        self::MACRO_MATH    => 'math operator',
        self::MACRO_COND    => 'conditional operator',
        self::MACRO_EQUALS  => 'equal operator',
        self::MACRO_SCALAR  => 'scalar value'
    ];

    /**
     * Special tokens
     * @var array
     */
    private static array $spec = [
        'true'  => 1,
        'false' => 1,
        'null'  => 1,
        'TRUE'  => 1,
        'FALSE' => 1,
        'NULL'  => 1
    ];

    /**
     * @param string $query
     */
    public function __construct(string $query)
    {
        $tokens  = [-1 => [\T_WHITESPACE, '', '', 1]];
        $_tokens = self::lex($query);
        $line    = 1;
        $i = 0;
        foreach ($_tokens as $token) {
            if (is_array($token) && ($token[0] === \T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG || $token[0] === \T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG)) {
                // since PHP 8.1 '&' comes as one of two T_AMPERSAND_* tokens instead of the string '&'
                $token = '&';
            }
            if (is_string($token)) {
                if ($token === '"' || $token === "'" || $token === "`") {
                    $this->quotes++;
                }
                $token = [
                    $token,
                    $token,
                    $line,
                ];
            } elseif ($token[0] === \T_WHITESPACE) {
                $tokens[$i - 1][2] = $token[1];
                continue;
            } elseif ($token[0] === \T_NAME_FULLY_QUALIFIED || $token[0] === \T_NAME_QUALIFIED || $token[0] === \T_NAME_RELATIVE) {
                $parts = explode("\\", $token[1]);
                for ($k = 0; $k < count($parts); $k++) {
                    if ($parts[$k] !== "") {
                        $tokens[] = [
                            T_STRING,
                            $parts[$k],
                            "",
                            $line = $token[2]
                        ];
                        $i++;
                    }
                    if (isset($parts[$k + 1])) {
                        $tokens[] = [
                            "\\",
                            "\\",
                            "",
                            $line = $token[2]
                        ];
                        $i++;
                    }
                }
                continue;
            } elseif ($token[0] === \T_DNUMBER) { // fix .1 and 1.
                if(str_starts_with($token[1], '.')) {
                    $tokens[] = array(
                        '.',
                        '.',
                        "",
                        $line = $token[2]
                    );
                    $token = array(
                        T_LNUMBER,
                        ltrim($token[1], '.'),
                        $line = $token[2]
                    );
                } elseif(strpos($token[1], '.') === strlen($token[1]) - 1) {
                    $tokens[] = array(
                        T_LNUMBER,
                        rtrim($token[1], '.'),
                        "",
                        $line = $token[2]
                    );
                    $token = array(
                        '.',
                        '.',
                        $line = $token[2]
                    );
                }
            }
            $tokens[] = array(
                $token[0],
                $token[1],
                "",
                $line = $token[2]
            );
            $i++;

        }
        unset($tokens[-1]);
        $this->tokens   = $tokens;
        $this->_max     = count($this->tokens) - 1;
        // an empty or blank query (a tag filter may return "") has no tokens
        $this->_last_no = $this->_max >= 0 ? $this->tokens[$this->_max][3] : 1;
    }

    /**
     * token_get_all() of the query, without the open tag. token_get_all() lexes only three more
     * tokens after `__halt_compiler` and returns the rest as one T_INLINE_HTML, which is lexed
     * again. A loop, not recursion: each level of a recursive version copied the tokens of all
     * the levels below it, so a tag repeating `__halt_compiler` took quadratic time to lex.
     * Every pass still copies the rest of the query, so the passes are capped at
     * MAX_HALT_PASSES; past that the rest stays a T_INLINE_HTML token, which no tag accepts.
     *
     * @param string $query
     * @param int $line line number of the query's first line
     * @return array
     */
    private static function lex(string $query, int $line = 1): array
    {
        $result = [];
        $passes = 0;
        do {
            $passes++;
            $tokens = token_get_all("<?php " . $query);
            $rest   = null;
            $halted = false;
            foreach ($tokens as $i => $token) {
                if ($i === 0) {
                    continue; // the open tag
                }
                if (is_array($token)) {
                    if ($halted && $token[0] === \T_INLINE_HTML && $passes < self::MAX_HALT_PASSES) {
                        // always the last token: lexing stopped here
                        $rest = $token[1];
                        $line = $token[2] + $line - 1;
                        break;
                    }
                    if ($token[0] === \T_HALT_COMPILER) {
                        $halted = true;
                    }
                    $token[2] += $line - 1;
                }
                $result[] = $token;
            }
            $query = $rest;
        } while ($query !== null);
        return $result;
    }

    /**
     * Is incomplete mean some string not closed
     *
     * @return bool
     */
    public function isIncomplete(): bool
    {
        return ($this->quotes % 2) || ($this->_max >= 0 && $this->tokens[$this->_max][0] === T_ENCAPSED_AND_WHITESPACE);
    }

    /**
     * Return the current element
     *
     * @link http://php.net/manual/en/iterator.current.php
     * @return mixed Can return any type.
     * @phpstan-impure
     */
    public function current(): mixed
    {
        return $this->tokens[$this->p][1] ?? null;
    }

    /**
     * Move forward to next element
     *
     * @link http://php.net/manual/en/iterator.next.php
     * @return static
     * @phpstan-impure
     */
    public function next(): static
    {
        if ($this->p > $this->_max) {
            return $this;
        }
        $this->p++;
        return $this;
    }

    /**
     * Check token type. If token type is one of expected types return true. Otherwise return false.
     * The public checks test a single expected token inline, the same way, and call this for a list.
     *
     * @param array $expects
     * @param int|string $token
     * @return bool
     */
    private function _valid(array $expects, int|string $token): bool
    {
        foreach ($expects as $expect) {
            if (is_string($expect) || $expect < 1000) {
                if ($expect === $token) {
                    return true;
                }
            } else {

                if (isset(self::$macros[$expect][$token])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * If the next token is a valid one, move the position of cursor one step forward. Otherwise throws an exception.
     * @param array $tokens
     * @return void
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function _next(array $tokens): void
    {
        $this->next();
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr === null) {
            throw new UnexpectedTokenException($this, $tokens);
        }
        if ($tokens) {
            if ($this->_valid($tokens, $curr[0])) {
                return;
            }
        } else {
            return;
        }
        throw new UnexpectedTokenException($this, $tokens);
    }

    /**
     * Fetch next specified token or throw an exception
     * @param int|string ...$tokens any of them, or any token if none
     * @return mixed
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function getNext(mixed ...$tokens): mixed
    {
        $this->_next($tokens);
        return $this->tokens[$this->p][1];
    }

    /**
     * @param $token
     * @return bool
     * @phpstan-impure
     */
    public function isNextToken($token): bool
    {
        $next = $this->tokens[$this->p + 1] ?? null;
        return $next && $next[1] == $token;
    }

    /**
     * Return token and move pointer
     * @param int|string ...$tokens what was expected, for the exception only
     * @return mixed
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function getAndNext(mixed ...$tokens): mixed
    {
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr) {
            $this->next();
            return $curr[1];
        } else {
            throw new UnexpectedTokenException($this, $tokens);
        }
    }

    /**
     * Check if the next token is one of the specified.
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return bool
     * @phpstan-impure
     */
    public function isNext($token1, mixed ...$tokens): bool
    {
        $next = $this->tokens[$this->p + 1] ?? null;
        if ($next === null) {
            return false;
        }
        if ($tokens) {
            return $this->_valid([$token1, ...$tokens], $next[0]);
        }
        if (is_string($token1) || $token1 < 1000) {
            return $token1 === $next[0];
        }
        return isset(self::$macros[$token1][$next[0]]);
    }

    /**
     * Check if the current token is one of the specified.
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return bool
     * @phpstan-impure
     */
    public function is($token1, mixed ...$tokens): bool
    {
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr === null) {
            return false;
        }
        if ($tokens) {
            return $this->_valid([$token1, ...$tokens], $curr[0]);
        }
        if (is_string($token1) || $token1 < 1000) {
            return $token1 === $curr[0];
        }
        return isset(self::$macros[$token1][$curr[0]]);
    }

    /**
     * Check if the previous token is one of the specified.
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return bool
     * @phpstan-impure
     */
    public function isPrev($token1, mixed ...$tokens): bool
    {
        $prev = $this->tokens[$this->p - 1] ?? null;
        if ($prev === null) {
            return false;
        }
        if ($tokens) {
            return $this->_valid([$token1, ...$tokens], $prev[0]);
        }
        if (is_string($token1) || $token1 < 1000) {
            return $token1 === $prev[0];
        }
        return isset(self::$macros[$token1][$prev[0]]);
    }

    /**
     * Get specified token
     *
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return mixed
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function get(int|string $token1, mixed ...$tokens): mixed
    {
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr !== null && ($tokens
                ? $this->_valid([$token1, ...$tokens], $curr[0])
                : (is_string($token1) || $token1 < 1000 ? $token1 === $curr[0] : isset(self::$macros[$token1][$curr[0]])))
        ) {
            return $curr[1];
        }
        throw new UnexpectedTokenException($this, [$token1, ...$tokens]);
    }

    /**
     * Step back
     * @return static
     * @phpstan-impure
     */
    public function back(): static
    {
        if ($this->p === 0) {
            return $this;
        }
        $this->p--;
        return $this;
    }

    /**
     * Whether the tokens before the cursor are the given ones, nearest first (no MACRO_* groups)
     * @param int|string $token1 the token before the current one
     * @param int|string ...$tokens the ones before it
     * @return bool
     * @phpstan-impure
     */
    public function hasBackList(int|string $token1, mixed ...$tokens): bool
    {
        $c = $this->p;
        foreach ([$token1, ...$tokens] as $token) {
            $c--;
            if ($c < 0 || ($this->tokens[$c][0] ?? null) !== $token) {
                return false;
            }
        }
        return true;
    }

    /**
     * The token before the cursor, null if none
     * @phpstan-impure
     */
    public function prevToken(): mixed
    {
        return $this->tokens[$this->p - 1] ?? null;
    }

    /**
     * The token at the cursor, null past the end (or before the start)
     * @phpstan-impure
     */
    public function currToken(): mixed
    {
        return $this->tokens[$this->p] ?? null;
    }

    /**
     * The token after the cursor, null if none
     * @phpstan-impure
     */
    public function nextToken(): mixed
    {
        return $this->tokens[$this->p + 1] ?? null;
    }

    /**
     * Does nothing: the tokens at the cursor are no longer cached, they are read from $tokens.
     * Kept for subclasses that called it.
     * @deprecated 1.3.0
     */
    protected function cleanTokenCache(): void
    {
    }

    public function count(): int
    {
        return $this->_max;
    }

    /**
     * Return the key of the current element
     * @return mixed scalar on success, or null on failure.
     * @phpstan-impure
     */
    public function key(): mixed
    {
        return $this->tokens[$this->p][0] ?? null;
    }

    /**
     * Checks if current position is valid
     * @return boolean The return value will be casted to boolean and then evaluated.
     *       Returns true on success or false on failure.
     * @phpstan-impure
     */
    public function valid(): bool
    {
        return isset($this->tokens[$this->p]);
    }

    /**
     * Get token name
     * @static
     * @param mixed $token
     * @return string|null
     */
    public static function getName(mixed $token): ?string
    {
        if (is_string($token)) {
            return $token;
        } elseif (is_integer($token)) {
            return token_name($token);
        } elseif (is_array($token)) {
            return token_name($token[0]);
        } else {
            return null;
        }
    }

    /**
     * Skip specific token or throw an exception
     *
     * @param int|string ...$tokens any of them, or any token if none
     * @return static
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function skip(mixed ...$tokens): static
    {
        if (!$tokens) {
            $this->next();
            return $this;
        }
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr !== null) {
            if (isset($tokens[1])) {
                $valid = $this->_valid($tokens, $curr[0]);
            } else {
                $token1 = $tokens[0];
                $valid  = is_string($token1) || $token1 < 1000 ? $token1 === $curr[0] : isset(self::$macros[$token1][$curr[0]]);
            }
            if ($valid) {
                $this->next();
                return $this;
            }
        }
        throw new UnexpectedTokenException($this, $tokens);
    }

    /**
     * Skip specific token or do nothing
     *
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return static
     * @phpstan-impure
     */
    public function skipIf(int|string $token1, mixed ...$tokens): static
    {
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr !== null && ($tokens
                ? $this->_valid([$token1, ...$tokens], $curr[0])
                : (is_string($token1) || $token1 < 1000 ? $token1 === $curr[0] : isset(self::$macros[$token1][$curr[0]])))
        ) {
            $this->next();
        }
        return $this;
    }

    /**
     * Check current token's type
     *
     * @param int|string $token1 a token or a MACRO_* group
     * @param int|string ...$tokens more of them
     * @return static
     * @throws UnexpectedTokenException
     * @phpstan-impure
     */
    public function need(int|string $token1, mixed ...$tokens): static
    {
        $curr = $this->tokens[$this->p] ?? null;
        if ($curr !== null && ($tokens
                ? $this->_valid([$token1, ...$tokens], $curr[0])
                : (is_string($token1) || $token1 < 1000 ? $token1 === $curr[0] : isset(self::$macros[$token1][$curr[0]])))
        ) {
            return $this;
        }
        throw new UnexpectedTokenException($this, [$token1, ...$tokens]);
    }

    /**
     * Get tokens near current position
     * @param int $before count tokens before current token
     * @param int $after count tokens after current token
     * @return array
     * @phpstan-impure
     */
    public function getSnippet(int $before = 0, int $after = 0): array
    {
        $from = 0;
        $to   = $this->p;
        if ($before > 0) {
            if ($before > $this->p) {
                $from = $this->p;
            } else {
                $from = $before;
            }
        } elseif ($before < 0) {
            $from = $this->p + $before;
            if ($from < 0) {
                $from = 0;
            }
        }
        if ($after > 0) {
            $to = $this->p + $after;
            if ($to > $this->_max) {
                $to = $this->_max;
            }
        } elseif ($after < 0) {
            $to = $this->_max + $after;
            if ($to < $this->p) {
                $to = $this->p;
            }
        } elseif ($this->p > $this->_max) {
            $to = $this->_max;
        }
        $code = array();
        for ($i = $from; $i <= $to; $i++) {
            $code[] = $this->tokens[$i];
        }

        return $code;
    }

    /**
     * Return snippet as string
     * @param int $before
     * @param int $after
     * @return string
     * @phpstan-impure
     */
    public function getSnippetAsString(int $before = 0, int $after = 0): string
    {
        $str = "";
        foreach ($this->getSnippet($before, $after) as $token) {
            $str .= $token[1] . $token[2];
        }
        return trim(str_replace("\n", '↵', $str));
    }

    /**
     * Check if current is special value: true, TRUE, false, FALSE, null, NULL
     * @return bool
     * @phpstan-impure
     */
    public function isSpecialVal(): bool
    {
        return isset(self::$spec[$this->current()]);
    }

    /**
     * Check if the token is last
     * @return bool
     * @phpstan-impure
     */
    public function isLast(): bool
    {
        return $this->p === $this->_max;
    }

    /**
     * Move pointer to the end
     * @phpstan-impure
     */
    public function end(): static
    {
        $this->p = $this->_max;
        return $this;
    }

    /**
     * Return line number of the current token
     * @return mixed
     * @phpstan-impure
     */
    public function getLine(): mixed
    {
        return $this->tokens[$this->p][3] ?? $this->_last_no;
    }

    /**
     * Is current token whitespaced, means previous token has whitespace characters
     * @return bool
     * @phpstan-impure
     */
    public function isWhiteSpaced(): bool
    {
        $prev = $this->tokens[$this->p - 1] ?? null;
        return $prev && $prev[2];
    }

    /**
     * @phpstan-impure
     */
    public function getWhitespace()
    {
        return $this->tokens[$this->p][2] ?? false;
    }

    /**
     * Seek to custom element
     * @param int $p
     * @return $this
     * @phpstan-impure
     */
    public function seek(int $p): static
    {
        $this->p = $p;
        return $this;
    }
}

// __PROPERTY__ is a token of its own since PHP 8.4
if (\defined('T_PROPERTY_C')) {
    Tokenizer::$macros[Tokenizer::MACRO_STRING][\constant('T_PROPERTY_C')] = 1;
}
