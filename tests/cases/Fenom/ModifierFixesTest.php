<?php

namespace pbFenom;

use pbFenom;

class IterableProbe implements \IteratorAggregate
{
    public function getIterator(): \Iterator
    {
        return new \ArrayIterator([1, 2]);
    }
}

/**
 * Modifiers, {cycle} and the odd/even/third tests under PHP 8.2+, fixed in 1.3.0.
 *
 * - |date_format checked `instanceof \DateTime` (a \DateTimeImmutable was cast to string:
 *   Error) and |date took ?string only (TypeError for any date object).
 * - `is iterable` / |iterable checked `instanceof \Iterator`: an \ArrayObject or any
 *   \IteratorAggregate, which {foreach} walks, was not iterable.
 * - Modifier::in() looked the value up as a key whatever its type: `1.5` and `true` became
 *   key 1, so `1.5 in $list` and `true in $list` were true for any list of two values.
 * - Compiler::cycle() read `$vals[$i]`: an associative array gave "Undefined array key 0"
 *   and empty output, a non-array a TypeError.
 * - |truncate built `.{N}` into a PCRE pattern: over 65535 it warned and returned the
 *   string whole, below 0 the quantifier was read as text and nothing was cut.
 * - |strip returned preg_replace()'s null on a PCRE error: TypeError.
 * - `is odd` / `is even` / `is third` applied `&` / `%` to the value as is:
 *   `"abc" is odd` was a TypeError (Unsupported operand types).
 */
class ModifierFixesTest extends TestCase
{
    private string $sandbox = '';

    public function tearDown(): void
    {
        \pbFenom::$charset = 'UTF-8';
        if ($this->sandbox !== '') {
            Provider::rm($this->sandbox);
        }
        parent::tearDown();
    }

    /**
     * Render $code with every warning, notice and deprecation turned into an exception.
     */
    private function render(string $code, array $vars = [], int $options = 0): string
    {
        $this->fenom->setOptions($options);
        set_error_handler(function (int $errno, string $message, string $file = '', int $line = 0) {
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $this->fenom->compileCode($code)->fetch($vars);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Call $fn with every warning, notice and deprecation turned into an exception.
     */
    private function strict(callable $fn): mixed
    {
        set_error_handler(function (int $errno, string $message, string $file = '', int $line = 0) {
            throw new \ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    /* ------------------------------------------------- date_format, date */

    public static function providerDates(): array
    {
        $ts = 1343323616;
        return [
            'DateTimeImmutable'          => [new \DateTimeImmutable('@' . $ts), $ts],
            'DateTimeImmutable, zone'    => [(new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tokyo')), $ts],
            'DateTime'                   => [new \DateTime('@' . $ts), $ts],
            'DateTimeImmutable subclass' => [new class('@' . $ts) extends \DateTimeImmutable {}, $ts],
        ];
    }

    /**
     * @dataProvider providerDates
     */
    public function testDateFormatAcceptsDateTimeInterface(\DateTimeInterface $date, int $ts)
    {
        $this->assertSame(date('Y-m-d H:i:s', $ts), Modifier::dateFormat($date, '%Y-%m-%d %H:%M:%S'));
        $this->assertSame(date('Y-m-d', $ts), Modifier::dateFormat($date, 'Y-m-d'));
        $this->assertSame(date('M j, Y', $ts), Modifier::dateFormat($date));
        $this->assertSame(
            date('Y/m/d H:i', $ts),
            $this->render('{$d|date_format:"%Y/%m/%d %H:%M"}', ['d' => $date])
        );
    }

    /**
     * @dataProvider providerDates
     */
    public function testDateAcceptsDateTimeInterface(\DateTimeInterface $date, int $ts)
    {
        $this->assertSame(date('Y-m-d H:i:s', $ts), Modifier::date($date, 'Y-m-d H:i:s'));
        $this->assertSame(date('Y m d', $ts), Modifier::date($date));
        $this->assertSame(date('d.m.Y H:i', $ts), $this->render('{$d|date:"d.m.Y H:i"}', ['d' => $date]));
    }

    /**
     * What |date took before is unchanged.
     */
    public function testDateKeepsScalarInput()
    {
        $ts = 1343323616;
        $this->assertSame('2012', $this->render('{1343323616|date:"Y"}'));
        $this->assertSame('26.07.2012', $this->render('{"2012-07-26"|date:"d.m.Y"}'));
        $this->assertSame(date('Y-m-d H:i', $ts), $this->render('{$d|date:"Y-m-d H:i"}', ['d' => (string)$ts]));
        $this->assertSame(date('Y-m-d H:i', $ts), $this->render('{$d|date:"Y-m-d H:i"}', ['d' => $ts]));
        $this->assertSame(date('Y-m-d H:i', $ts), $this->render('{$d|date:"Y-m-d H:i"}', ['d' => $ts + 0.5]));
        $this->assertSame(date('Y-m-d H:i', $ts), Modifier::date(new Helper((string)$ts), 'Y-m-d H:i'));
        // null, '' and an unparsable string are the current time
        foreach ([null, '', 'not a date'] as $value) {
            $before = time();
            $out    = (int)Modifier::date($value, 'U');
            $this->assertGreaterThanOrEqual($before, $out);
            $this->assertLessThanOrEqual(time(), $out);
        }
    }

    /**
     * A value that is neither a date, a string nor a number is still a TypeError, as with
     * the old ?string parameter, not "Array to string conversion" and the current time.
     */
    public function testDateRejectsOtherValues()
    {
        foreach ([[], new \stdClass()] as $value) {
            try {
                Modifier::date($value);
                $this->fail('Expected a TypeError for ' . get_debug_type($value));
            } catch (\TypeError $e) {
                $this->assertStringContainsString(get_debug_type($value), $e->getMessage());
            }
        }
    }

    /* ------------------------------------------------- iterable */

    public static function providerIterable(): array
    {
        return [
            'ArrayObject'       => [new \ArrayObject([1, 2]), true],
            'IteratorAggregate' => [new IterableProbe(), true],
            'ArrayIterator'     => [new \ArrayIterator([1]), true],
            'generator'         => [(function () { yield 1; })(), true],
            'array'             => [[1, 2], true],
            'empty array'       => [[], true],
            'string'            => ['abc', false],
            'int'               => [1, false],
            'null'              => [null, false],
            'stdClass'          => [new \stdClass(), false],
        ];
    }

    /**
     * @dataProvider providerIterable
     */
    public function testIterable(mixed $value, bool $expected)
    {
        $this->assertSame($expected, Modifier::isIterable($value));
        $yes = $expected ? 'Y' : 'N';
        $no  = $expected ? 'N' : 'Y';
        $this->assertSame($yes, $this->render('{if $a is iterable}Y{else}N{/if}', ['a' => $value]));
        $this->assertSame($no, $this->render('{if $a is not iterable}Y{else}N{/if}', ['a' => $value]));
        $this->assertSame($yes, $this->render('{if $a|iterable}Y{else}N{/if}', ['a' => $value]));
    }

    /**
     * What `is iterable` lets through, {foreach} walks.
     */
    public function testIterableMatchesForeach()
    {
        $tpl = '{if $a is iterable}{foreach $a as $v}{$v}{/foreach}{/if}';
        $this->assertSame('12', $this->render($tpl, ['a' => new \ArrayObject([1, 2])]));
        $this->assertSame('12', $this->render($tpl, ['a' => new IterableProbe()]));
    }

    /* ------------------------------------------------- in */

    public static function providerIn(): array
    {
        return [
            // a float or a bool is not a key
            'float, list'          => [1.5, ['x', 'y'], false],
            'bool, list'           => [true, [false, 0], false],
            'float 1.0, list'      => [1.0, ['a', 'b'], false],
            'false, list'          => [false, ['a'], false],
            // ints and strings still are
            'int key'              => [1, ['a', 'b'], true],
            'string key'           => ['x', ['x' => 1], true],
            'numeric string key'   => ['1', ['a', 'b'], true],
            'int, no such key'     => [5, ['a', 'b'], false],
            'string, no such key'  => ['z', ['x' => 1], false],
            // values are found as before, by in_array()
            'float value'          => [1.5, [0, 1.5], true],
            'bool value'           => [true, [true], true],
            'int value'            => [42, [1, 3, 42], true],
            'string value'         => ['b', ['a', 'b'], true],
            'loose value'          => [true, ['a'], true],
            // strings
            'substring'            => ['cde', 'abcdefg', true],
            'int in string'        => [5, '12345', true],
            'float in string'      => [1.5, 'x1.5y', true],
            'not a substring'      => ['zz', 'abc', false],
            // not a scalar
            'null'                 => [null, ['a'], false],
            'array'                => [[1], [[1]], false],
        ];
    }

    /**
     * @dataProvider providerIn
     */
    public function testIn(mixed $value, mixed $haystack, bool $expected)
    {
        $this->assertSame($expected, $this->strict(fn() => Modifier::in($value, $haystack)));
        $yes  = $expected ? 'Y' : 'N';
        $no   = $expected ? 'N' : 'Y';
        $vars = ['v' => $value, 'h' => $haystack];
        $this->assertSame($yes, $this->render('{if $v in $h}Y{else}N{/if}', $vars));
        $this->assertSame($no, $this->render('{if $v not in $h}Y{else}N{/if}', $vars));
        $this->assertSame($yes, $this->render('{if $v|in:$h}Y{else}N{/if}', $vars));
    }

    /**
     * The cases of the plan, written as literals.
     */
    public function testInLiterals()
    {
        $this->assertSame('N', $this->render('{if 1.5 in [\'x\', \'y\']}Y{else}N{/if}'));
        $this->assertSame('N', $this->render('{if true in [false, 0]}Y{else}N{/if}'));
        $this->assertSame('N', $this->render('{if 1.5|in:[\'x\', \'y\']}Y{else}N{/if}'));
        $this->assertSame('N', $this->render('{if true|in:[false, 0]}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if 1|in:[\'a\', \'b\']}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if \'x\'|in:[\'x\' => 1]}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if 1 in keys [\'a\', \'b\']}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if 5 in [1, 5, 25, 125]}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if 99 in keys [1, 5, 25, 99 => 125]}Y{else}N{/if}'));
    }

    /* ------------------------------------------------- cycle */

    public function testCycleAssoc()
    {
        $assoc = ['x' => 'foo', 'y' => 'bar'];
        $this->assertSame('foo', $this->strict(fn() => Compiler::cycle($assoc, 0)));
        $this->assertSame('bar', $this->strict(fn() => Compiler::cycle($assoc, 1)));
        $this->assertSame('foo', $this->strict(fn() => Compiler::cycle($assoc, 2)));
        $this->assertSame('bar', $this->strict(fn() => Compiler::cycle($assoc, -1)));
        // a list with holes is a sequence of its values too
        $this->assertSame('b', $this->strict(fn() => Compiler::cycle([3 => 'a', 7 => 'b'], 1)));
        $this->assertSame('a', $this->strict(fn() => Compiler::cycle([1 => 'a', 0 => 'b'], 0)));

        $vars = ['assoc' => $assoc];
        $this->assertSame('foobarfoo', $this->render('{foreach 1..3 as $i}{cycle $assoc}{/foreach}', $vars));
        $this->assertSame('barfoobar', $this->render('{foreach 1..3 as $i}{cycle $assoc index=$i}{/foreach}', $vars));
        $this->assertSame(
            'foobarfoo',
            $this->render('{foreach 1..3 as $i}{cycle $assoc}{/foreach}', $vars, \pbFenom::AUTO_ESCAPE)
        );
        $this->assertSame(
            '[a][b][a]',
            $this->render('{foreach 1..3 as $i}[{cycle $l}]{/foreach}', ['l' => [5 => 'a', 9 => 'b']])
        );
        // a list is unchanged
        $this->assertSame('abcab', $this->render('{foreach 1..5 as $i}{cycle ["a", "b", "c"]}{/foreach}'));
    }

    public static function providerCycleNotArray(): array
    {
        return [
            'null'   => [null],
            'string' => ['abc'],
            'int'    => [5],
            'false'  => [false],
            'object' => [new \ArrayObject(['a'])],
        ];
    }

    /**
     * @dataProvider providerCycleNotArray
     */
    public function testCycleNotArray(mixed $value)
    {
        $this->assertNull($this->strict(fn() => Compiler::cycle($value, 0)));
        $this->assertNull($this->strict(fn() => Compiler::cycle($value, 3)));
        $this->assertSame('[]', $this->render('[{cycle $v}]', ['v' => $value]));
        $this->assertSame('[][][]', $this->render('{foreach 1..3 as $i}[{cycle $v}]{/foreach}', ['v' => $value]));
        $this->assertSame('[][]', $this->render('{foreach 1..2 as $i}[{cycle $v index=$i}]{/foreach}', ['v' => $value]));
        $this->assertSame('[]', $this->render('[{cycle $v}]', ['v' => $value], \pbFenom::AUTO_ESCAPE));
    }

    /* ------------------------------------------------- truncate */

    /**
     * What truncate did with ordinary lengths, recorded before it moved to mb_*().
     * `$length` counts characters of the kept text; `$etc` is added whenever the string has
     * at least `$length` characters (also when it has exactly `$length`). With `$middle` the
     * first and the last `$length` characters are kept when there are at least
     * 2 × `$length`, otherwise the string is returned whole.
     */
    public static function providerTruncateKept(): array
    {
        $lorem = 'Lorem ipsum dolor sit amet';
        $uni   = 'Лорем ипсум долор сит амет';
        $emoji = '😀😁😂🤣😃';
        return [
            // ascii
            [$lorem, 'Lorem ip...', 8],
            [$lorem, 'Lorem ip!!!', 8, '!!!'],
            [$lorem, 'Lorem ip', 8, ''],
            [$lorem, 'Lorem...', 8, '...', true],
            [$lorem, 'Lorem ip...sit amet', 8, '...', false, true],
            [$lorem, 'Lorem...amet', 8, '...', true, true],
            [$lorem, $lorem, 100, '...', true, true],
            [$lorem, $lorem, 100, '...', true, false],
            [$lorem, $lorem, 100],
            [$lorem, $lorem, 27],
            [$lorem, $lorem . '...', 26],
            [$lorem, 'Lorem ipsum dolor sit ame...', 25],
            [$lorem, 'Lorem ipsum dolor sit...', 25, '...', true],
            [$lorem, $lorem, 14, '...', false, true],
            [$lorem, 'Lorem ipsum d...olor sit amet', 13, '...', false, true],
            // exactly $length / 2 × $length
            ['abc', 'abc...', 3],
            ['abc', 'ab...', 2],
            ['abc', 'abc', 4],
            ['abc', 'abc', 2, '...', false, true],
            ['abcd', 'ab...cd', 2, '...', false, true],
            ['abcde', 'ab...de', 2, '...', false, true],
            ['', '', 5],
            ['', '', 5, '...', false, true],
            // by words
            ['hello world', 'hello...', 11, '...', true],
            ['hello world ', 'hello world...', 12, '...', true],
            ['hello  world', 'hello ...', 7, '...', true],
            ["ab\ncd ef", 'ab...', 5, '...', true],
            ['hello world foo bar', 'hello...bar', 6, '...', true, true],
            ['nowordsbreak', 'nowor...', 5, '...', true],
            ['a b', 'a...', 1, '...', true],
            ['one two three four', 'one two...four', 8, '...', true, true],
            // unicode
            [$uni, 'Лорем ип...', 8],
            [$uni, 'Лорем ип!!!', 8, '!!!'],
            [$uni, 'Лорем...', 8, '...', true],
            [$uni, 'Лорем ип...сит амет', 8, '...', false, true],
            [$uni, 'Лорем...амет', 8, '...', true, true],
            [$uni, $uni, 100, '...', true, true],
            [$uni, $uni, 100, '...', true, false],
            [$uni, $uni . '…', 26, '…'],
            // emoji: one character each
            [$emoji, '😀😁...', 2],
            [$emoji, '😀😁…🤣😃', 2, '…', false, true],
            [$emoji, '😀😁😂🤣😃', 3, '…', false, true],
            ["a😀 b😁 c", 'a😀…', 4, '…', true],
            ["😀\u{0301}x", "😀\u{0301}...", 2],
        ];
    }

    /**
     * @dataProvider providerTruncateKept
     */
    public function testTruncateKept(string $in, string $out, int $length, string $etc = '...', bool $by_words = false, bool $middle = false)
    {
        $this->assertSame($out, $this->strict(fn() => Modifier::truncate($in, $length, $etc, $by_words, $middle)));
        $this->assertSame($out, $this->render(
            '{$text|truncate:$length:$etc:$by_words:$middle}',
            ['text' => $in, 'length' => $length, 'etc' => $etc, 'by_words' => $by_words, 'middle' => $middle]
        ));
    }

    /**
     * null is an empty string; the default length is 80.
     */
    public function testTruncateDefaults()
    {
        $long = str_repeat('a', 100);
        $this->assertSame(str_repeat('a', 80) . '...', $this->render('{$s|truncate}', ['s' => $long]));
        $this->assertSame('', $this->render('{$s|truncate:5}', ['s' => null]));
        $this->assertSame('123...', $this->render('{$x|truncate:3}', ['x' => 1234567]));
    }

    /**
     * $length <= 0 keeps nothing of the string: only $etc is left, in every mode. 0 always
     * gave that (with `.{0}` every string has "at least 0 characters"); a negative length
     * used to be read by PCRE as the literal text `{-5}`, so nothing was cut.
     */
    public static function providerTruncateNotPositive(): array
    {
        $cases = [];
        foreach ([0, -5, PHP_INT_MIN] as $length) {
            foreach (['Lorem ipsum', 'Лорем ипсум', '😀😁', ''] as $in) {
                $cases[] = [$in, $length, false, false];
                $cases[] = [$in, $length, true, false];
                $cases[] = [$in, $length, false, true];
                $cases[] = [$in, $length, true, true];
            }
        }
        return $cases;
    }

    /**
     * @dataProvider providerTruncateNotPositive
     */
    public function testTruncateNotPositiveLength(string $in, int $length, bool $by_words, bool $middle)
    {
        $this->assertSame('...', $this->strict(fn() => Modifier::truncate($in, $length, '...', $by_words, $middle)));
        $this->assertSame('', $this->strict(fn() => Modifier::truncate($in, $length, '', $by_words, $middle)));
        $this->assertSame('…', $this->render(
            '{$text|truncate:$length:"…":$by_words:$middle}',
            ['text' => $in, 'length' => $length, 'by_words' => $by_words, 'middle' => $middle]
        ));
    }

    public function testTruncateNegativeLiteral()
    {
        $this->assertSame('...', $this->render('{"Lorem ipsum"|truncate:-5}'));
        $this->assertSame('!', $this->render('{"Lorem ipsum"|truncate:-5:"!":true:true}'));
    }

    /**
     * PCRE quantifiers stop at 65535: a larger length warned ("number too big in {}
     * quantifier") and never cut.
     */
    public function testTruncateLargeLength()
    {
        $this->assertSame('Lorem ipsum', $this->strict(fn() => Modifier::truncate('Lorem ipsum', 100000)));
        $this->assertSame('Lorem ipsum', $this->strict(fn() => Modifier::truncate('Lorem ipsum', PHP_INT_MAX, '...', true, true)));
        $this->assertSame('Lorem ipsum', $this->render('{"Lorem ipsum"|truncate:100000}'));

        $long = str_repeat('я', 70000);
        $this->assertSame($long, $this->strict(fn() => Modifier::truncate($long, 100000)));
        $this->assertSame($long, $this->strict(fn() => Modifier::truncate($long, 100000, '...', true, true)));
        $this->assertSame(str_repeat('я', 65536) . '...', $this->strict(fn() => Modifier::truncate($long, 65536)));
        $this->assertSame(
            str_repeat('я', 65536) . '...',
            $this->render('{$s|truncate:65536}', ['s' => $long])
        );
        $this->assertSame(
            str_repeat('я', 30000) . '|' . str_repeat('я', 30000),
            $this->strict(fn() => Modifier::truncate($long, 30000, '|', false, true))
        );
        $this->assertSame($long, $this->strict(fn() => Modifier::truncate($long, 35001, '|', false, true)));
        $this->assertSame(
            str_repeat('я', 35000) . '|' . str_repeat('я', 35000),
            $this->strict(fn() => Modifier::truncate($long, 35000, '|', false, true))
        );
        $words = str_repeat('ab ', 40000);
        $this->assertSame(
            rtrim(str_repeat('ab ', 22222)) . '...',
            $this->strict(fn() => Modifier::truncate($words, 66667, '...', true))
        );
    }

    /**
     * The one ordinary-looking difference from the PCRE version: its `$` also matched before
     * a final "\n", so with $middle the tail was taken before the newline and the newline
     * was lost ("abcd\n" gave "ab...cd"). The last $length characters are the tail now.
     */
    public function testTruncateMiddleTrailingNewline()
    {
        $this->assertSame("ab...d\n", $this->strict(fn() => Modifier::truncate("abcd\n", 2, '...', false, true)));
        $this->assertSame("ab...", $this->strict(fn() => Modifier::truncate("ab cd\n", 2, '...', true, true)));
        // without $middle nothing changes: the head is the same
        $this->assertSame('ab...', $this->strict(fn() => Modifier::truncate("ab\n", 2)));
    }

    /**
     * A malformed UTF-8 string is returned whole, as the PCRE /u version did: mb_substr()
     * would replace the broken bytes with "?".
     */
    public function testTruncateMalformedUtf8()
    {
        $bad = "ab\xffcd";
        $this->assertSame($bad, $this->strict(fn() => Modifier::truncate($bad, 2)));
        $this->assertSame($bad, $this->strict(fn() => Modifier::truncate($bad, 2, '...', true, true)));
    }

    /**
     * The length is counted in pbFenom::$charset, not assumed to be UTF-8: a Windows-1251
     * string was not valid UTF-8, so the /u pattern failed and nothing was cut.
     */
    public function testTruncateUsesCharset()
    {
        $cp = fn(string $s) => mb_convert_encoding($s, 'Windows-1251', 'UTF-8');
        $utf = fn(string $s) => mb_convert_encoding($s, 'UTF-8', 'Windows-1251');
        \pbFenom::$charset = 'Windows-1251';
        $uni = $cp('Лорем ипсум долор сит амет');
        $this->assertSame('Лорем ип...', $utf($this->strict(fn() => Modifier::truncate($uni, 8))));
        $this->assertSame('Лорем...', $utf($this->strict(fn() => Modifier::truncate($uni, 8, '...', true))));
        $this->assertSame('Лорем ип...сит амет', $utf($this->strict(fn() => Modifier::truncate($uni, 8, '...', false, true))));
        $this->assertSame('Лорем...амет', $utf($this->strict(fn() => Modifier::truncate($uni, 8, '...', true, true))));
        $this->assertSame('Лорем ип...', $utf($this->render('{$s|truncate:8}', ['s' => $uni])));
    }

    /* ------------------------------------------------- strip */

    public function testStripKeepsBehaviour()
    {
        $this->assertSame('a b c', Modifier::strip("  a   b \t c  "));
        $this->assertSame("a b\n c", Modifier::strip("a  b\n c"));
        $this->assertSame('a b c', Modifier::strip("a  b\n c", true));
        $this->assertSame('', Modifier::strip(null));
    }

    /**
     * A PCRE error (here the backtrack limit with the JIT off, set in a child process so
     * the patterns are compiled under it) used to return null from a `string` method.
     */
    public function testStripPcreError()
    {
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_modfixes_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox, 0700, true);
        $script = $this->sandbox . '/child.php';
        file_put_contents($script, '<?php
require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
$res = [];
foreach ([false, true] as $to_line) {
    try {
        $res[] = \pbFenom\Modifier::strip("  a    b \n  c  ", $to_line);
    } catch (\Throwable $e) {
        $res[] = get_class($e) . ": " . $e->getMessage();
    }
}
$res[] = preg_last_error_msg();
echo "\n", json_encode($res);
');
        $out = (string)shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 -d pcre.backtrack_limit=1 -d display_errors=1 '
            . escapeshellarg($script) . ' 2>&1'
        );
        $lines = explode("\n", trim($out));
        $res   = json_decode((string)end($lines), true);
        $this->assertIsArray($res, "The child process died: " . substr($out, 0, 500));
        $this->assertSame(["a    b \n  c", "a    b \n  c", 'Backtrack limit exhausted'], $res);
    }

    /* ------------------------------------------------- odd, even, third */

    public static function providerParity(): array
    {
        // value => [odd, even, third]
        return [
            'string'         => ['abc', [false, true, true]],
            'null'           => [null, [false, true, true]],
            'empty string'   => ['', [false, true, true]],
            'array'          => [[], [false, true, true]],
            'one-item array' => [[5], [true, false, false]],
            'true'           => [true, [true, false, false]],
            'numeric string' => ['3', [true, false, true]],
            'leading digits' => ['7 days', [true, false, false]],
            'float string'   => ['4.5', [false, true, false]],
            'float'          => [9.5, [true, false, true]],
            'zero'           => [0, [false, true, true]],
            'one'            => [1, [true, false, false]],
            'two'            => [2, [false, true, false]],
            'six'            => [6, [false, true, true]],
            'minus three'    => [-3, [true, false, true]],
        ];
    }

    /**
     * @dataProvider providerParity
     */
    public function testParityTests(mixed $value, array $expected)
    {
        foreach (['odd', 'even', 'third'] as $i => $test) {
            $yes = $expected[$i] ? 'Y' : 'N';
            $no  = $expected[$i] ? 'N' : 'Y';
            $this->assertSame($yes, $this->render("{if \$v is $test}Y{else}N{/if}", ['v' => $value]), "is $test");
            $this->assertSame($no, $this->render("{if \$v is not $test}Y{else}N{/if}", ['v' => $value]), "is not $test");
        }
    }

    public function testParityLiterals()
    {
        $this->assertSame('N', $this->render('{if "abc" is odd}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if "abc" is even}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if "abc" is third}Y{else}N{/if}'));
        $this->assertSame('N', $this->render('{if null is odd}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if null is even}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if 3 is odd}Y{else}N{/if}'));
        $this->assertSame('Y', $this->render('{if ($n + 1) is even}Y{else}N{/if}', ['n' => 1]));
        $this->assertSame('Y', $this->render('{if ($n * 3) is third}Y{else}N{/if}', ['n' => 1]));
        // the printed value is unchanged: an int for odd, a bool for even and third
        $this->assertSame('1|0|1||1|', $this->render('{3 is odd}|{2 is odd}|{2 is even}|{3 is even}|{3 is third}|{2 is third}'));
    }
}
