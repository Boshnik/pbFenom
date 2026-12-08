<?php

namespace pbFenom;

use pbFenom;

/**
 * T13: compiler and modifier optimisations.
 *
 * - Modifier::dateFormat() converted a strftime() format with 25 preg_replace() passes;
 *   one preg_replace_callback() over a constant table now does it. The conversion is
 *   the same except for `%%`, which used to reach date() as `%%` and print two percent
 *   signs, and is now a literal `%`.
 * - pbFenom::isAllowedAccessor() answers DENY_ACCESSOR with one isset() instead of
 *   sorting the whole whitelist for every `{$.name}` in a sandboxed template.
 * - Tag::cutContent() / Tag::replaceContent() take the tag's content with one
 *   array_splice() instead of popping and prepending chunk by chunk (quadratic).
 */
class CompilerOptimizationsTest extends TestCase
{
    private const TS = 1343323616; // 2012-07-26, a Thursday

    /* ------------------------------------------------------------ date_format */

    /**
     * Every specifier dateFormat() converts, and the date() character it becomes.
     */
    public static function providerStrftimeTable(): array
    {
        $table = [
            '%O' => 'S', '%d' => 'd', '%a' => 'D', '%e' => 'j', '%A' => 'l', '%u' => 'N', '%w' => 'w', '%j' => 'z',
            '%V' => 'W',
            '%B' => 'F', '%m' => 'm', '%b' => 'M', '%-m' => 'n',
            '%G' => 'o', '%Y' => 'Y', '%y' => 'y',
            '%P' => 'a', '%p' => 'A', '%l' => 'g', '%I' => 'h', '%H' => 'H', '%M' => 'i', '%S' => 's',
            '%z' => 'O', '%Z' => 'T',
            '%s' => 'U',
        ];
        $cases = [];
        foreach ($table as $from => $to) {
            $cases[$from] = [$from, $to];
        }
        return $cases;
    }

    /**
     * @dataProvider providerStrftimeTable
     */
    public function testStrftimeSpecifier(string $from, string $to)
    {
        $this->assertSame(date($to, self::TS), Modifier::dateFormat(self::TS, $from));
        $this->assertSame(date("[$to]", self::TS), Modifier::dateFormat(self::TS, "[$from]"));
        $this->assertSame(date("$to$to", self::TS), Modifier::dateFormat(self::TS, "$from$from"));
    }

    public function testAllSpecifiersInOneFormat()
    {
        $from = $to = [];
        foreach (self::providerStrftimeTable() as [$f, $t]) {
            $from[] = $f;
            $to[] = $t;
        }
        $this->assertSame(date(implode('|', $to), self::TS), Modifier::dateFormat(self::TS, implode('|', $from)));
        $this->assertSame(date(implode('', $to), self::TS), Modifier::dateFormat(self::TS, implode('', $from)));
    }

    /**
     * Formats that convert exactly as before: the expected value is the date() format
     * the old 25-pass conversion produced.
     */
    public static function providerFormatsAsBefore(): array
    {
        return [
            'default'                 => ['%b %e, %Y', 'M j, Y'],
            'date and time'           => ['%Y-%m-%d %H:%M:%S', 'Y-m-d H:i:s'],
            'no % at all: date()'     => ['Y-m-d', 'Y-m-d'],
            'adjacent'                => ['%d%m%Y', 'dmY'],
            '%-m and %m'              => ['%-m/%m', 'n/m'],
            'unknown left as is'      => ['%C %D %T %x %k %U %W %c', '%C %D %T %x %k %U %W %c'],
            '%-d is unknown'          => ['%-d', '%-d'],
            'trailing %'              => ['%Y%', 'Y%'],
            'lone %'                  => ['%', '%'],
            'backslash keeps %Y'      => ['\\%Y', '\\%Y'],
            'escaped backslash'       => ['\\\\%Y', '\\\\%Y'],
            'letters go to date()'    => ['%Y d', 'Y d'],
            'escaped letters'         => ['\\T\\o\\d\\a\\y %d', '\\T\\o\\d\\a\\y d'],
            'utf-8 text'              => ['%e марта %Y', 'j марта Y'],
        ];
    }

    /**
     * @dataProvider providerFormatsAsBefore
     */
    public function testFormatConvertsAsBefore(string $format, string $date_format)
    {
        $this->assertSame(date($date_format, self::TS), Modifier::dateFormat(self::TS, $format));
    }

    /**
     * `%%` is a literal percent sign. It used to be left as `%%`, which date() printed
     * as two percent signs. As for every other character outside a specifier, what
     * follows is passed to date() as is (`%%Y` is `%` and the year).
     */
    public static function providerPercent(): array
    {
        return [
            'alone'          => ['%%', '%'],
            'after text'     => ['100%%', '100%'],
            'after a spec'   => ['%d%%', '26%'],
            'before a spec'  => ['%%%d', '%26'],
            'two'            => ['%%%%', '%%'],
            'three and spec' => ['%%%%%%%Y', '%%%2012'],
            'then a letter'  => ['%%Y', '%2012'],
            'in a sentence'  => ['%e%% / %B', '26% / July'],
        ];
    }

    /**
     * @dataProvider providerPercent
     */
    public function testDoublePercentIsALiteralPercent(string $format, string $expected)
    {
        $this->assertSame($expected, Modifier::dateFormat(self::TS, $format));
    }

    /**
     * The 25 passes ran one after another, so `%-%m` became `%-m` in the `%m` pass and
     * then `n` in the `%-m` pass. One pass leaves the unknown `%-` alone and converts
     * `%m`. This and `%%` are the only formats the conversion now treats differently
     * (checked against the old code on 300 000 random formats and all short ones).
     */
    public function testSpecifierIsNotJoinedToAPrecedingPercentDash()
    {
        $this->assertSame('%-07', Modifier::dateFormat(self::TS, '%-%m'));
        $this->assertSame('7/%-07', Modifier::dateFormat(self::TS, '%-m/%-%m'));
    }

    public function testDoublePercentInATemplate()
    {
        $this->assertSame(
            'Done: 26% (2012)',
            $this->fenom->compileCode('Done: {$ts|date_format:"%d%% (%Y)"}')->fetch(['ts' => self::TS])
        );
    }

    /* ------------------------------------------------------- isAllowedAccessor */

    public function testIsAllowedAccessor()
    {
        $this->assertFalse($this->fenom->isAllowedAccessor('block'));
        $this->fenom->allowAccessors(['block', 'tpl']);
        $this->assertTrue($this->fenom->isAllowedAccessor('block'));
        $this->assertTrue($this->fenom->isAllowedAccessor('tpl'));
        $this->assertFalse($this->fenom->isAllowedAccessor('server'));
        $this->assertFalse($this->fenom->isAllowedAccessor('Block'));
        $this->assertFalse($this->fenom->isAllowedAccessor(''));
    }

    /**
     * A numeric name becomes an int key of the whitelist; it is still found by name,
     * as getAllowedAccessors() lists it as a string.
     */
    public function testIsAllowedAccessorWithANumericName()
    {
        $this->fenom->allowAccessors(['1']);
        $this->assertTrue($this->fenom->isAllowedAccessor('1'));
        $this->assertSame(['1'], $this->fenom->getAllowedAccessors());
    }

    /**
     * The compiler asks isAllowedAccessor(): a subclass can widen or narrow it.
     */
    public function testCompilerAsksIsAllowedAccessor()
    {
        $fenom = new class(new Provider(FENOM_RESOURCES . '/template')) extends pbFenom {
            public function isAllowedAccessor(string $name): bool
            {
                return $name === 'tpl';
            }
        };
        $fenom->setCompileDir($this->getCompilePath());
        $fenom->setOptions(pbFenom::DENY_ACCESSOR);
        $this->assertSame('t.tpl', $fenom->compileCode('{$.tpl.name}', 't.tpl')->fetch([]));

        $fenom->allowAccessors(['block']);
        $this->expectException(\pbFenom\Error\CompileException::class);
        $this->expectExceptionMessage('Accessor $.block is disabled');
        $fenom->compileCode('{$.block.x}', 't.tpl');
    }

    public function testDenyAccessorUsesTheWhitelist()
    {
        $this->fenom->setOptions(pbFenom::DENY_ACCESSOR);
        $this->fenom->allowAccessors(['tpl']);
        $this->assertSame('t.tpl', $this->fenom->compileCode('{$.tpl.name}', 't.tpl')->fetch([]));
        $this->expectException(\pbFenom\Error\CompileException::class);
        $this->expectExceptionMessage('Accessor $.server is disabled');
        $this->fenom->compileCode('{$.server.x}', 't.tpl');
    }

    /* ------------------------------------------- Tag::cutContent / replaceContent */

    /**
     * A macro body of many chunks comes out whole and in order.
     */
    public function testBigMacroBodyKeepsItsOrder()
    {
        $body = '';
        $expected = '';
        for ($i = 0; $i < 300; $i++) {
            $body .= "<$i>{\$a.$i}";
            $expected .= "<$i>v$i";
        }
        $vars = ['a' => array_map(fn($i) => "v$i", range(0, 299))];
        $tpl = $this->fenom->compileCode('{macro m(a)}' . $body . '{/macro}[{macro.m a=$a}][{macro.m a=$a}]');
        $this->assertSame("[$expected][$expected]", $tpl->fetch($vars));
    }

    /**
     * Nested macros and blocks cut and replace their own chunks only.
     */
    public function testNestedContentIsCutPerTag()
    {
        $src = '{macro in(x)}i{$x}{/macro}'
            . '{macro out(x)}<{if $x}a{macro.in x=$x}b{else}c{/if}{filter|upper}d{$x}{/filter}>{/macro}'
            . '1{macro.out x=$x}2{filter|lower}E{macro.out x=$x}F{/filter}3';
        $this->assertSame('1<aiybDY>2e<aiybdy>f3', $this->fenom->compileCode($src)->fetch(['x' => 'y']));
    }

    /**
     * With AUTO_STRIP, adjacent tags (no text between them) and the text around them
     * compile as before.
     */
    public function testAdjacentTagsWithAutoStrip()
    {
        $this->fenom->setOptions(pbFenom::AUTO_STRIP);
        $tpl = $this->fenom->compileCode(str_repeat('{$a}', 50) . "  \n <b> " . '{$a}' . " </b>  ");
        $this->assertSame(str_repeat('x', 50) . ' <b> x </b> ', $tpl->fetch(['a' => 'x']));
    }
}
