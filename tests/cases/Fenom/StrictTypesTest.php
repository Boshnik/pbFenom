<?php

namespace pbFenom;

/**
 * src/ declares strict_types, compiled templates do not. A template value that
 * reaches a typed PHP function from inside src/ is therefore no longer coerced the
 * way it was in upstream Fenom, and "5" vs 5 turned into a TypeError. Every
 * scenario here renders in upstream Fenom 3.1.0 (or is an error there too and now
 * has a defined fallback).
 */
class StrictTypesTest extends TestCase
{
    public static function providerIn(): array
    {
        return array(
            'int in string'        => array('{if $n in $s}yes{else}no{/if}', array('n' => 5, 's' => '12345'), 'yes'),
            'float in string'      => array('{if $n in $s}yes{else}no{/if}', array('n' => 4.5, 's' => 'x4.5'), 'yes'),
            'bool in string'       => array('{if $n in $s}yes{else}no{/if}', array('n' => true, 's' => 'a1'), 'yes'),
            'int not in string'    => array('{if $n in $s}yes{else}no{/if}', array('n' => 7, 's' => '12345'), 'no'),
            'int not in, inverted' => array('{if $n not in $s}yes{else}no{/if}', array('n' => 7, 's' => '12345'), 'yes'),
            'modifier form'        => array('{if $n|in:$s}yes{else}no{/if}', array('n' => 5, 's' => '12345'), 'yes'),
            'null stays false'     => array('{if $n in $s}yes{else}no{/if}', array('n' => null, 's' => 'abc'), 'no'),
        );
    }

    /**
     * @dataProvider providerIn
     */
    public function testInCoercesScalarNeedle(string $code, array $vars, string $result)
    {
        $this->assertSame($result, $this->fenom->compileCode($code)->fetch($vars));
    }

    public static function providerRangeFrom(): array
    {
        return array(
            'numeric string' => array('1', '1,2,3,'),
            'float'          => array(1.0, '1,2,3,'),
            'bool'           => array(true, '1,2,3,'),
            'int'            => array(1, '1,2,3,'),
        );
    }

    /**
     * @dataProvider providerRangeFrom
     */
    public function testRangeModifierCoercesStart(mixed $from, string $result)
    {
        $this->assertSame(
            $result,
            $this->fenom->compileCode('{foreach $a|range:3 as $i}{$i},{/foreach}')->fetch(array('a' => $from))
        );
    }

    public function testRangeModifierRejectsNonNumericStart()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('string given');
        try {
            $this->fenom->compileCode('{foreach $a|range:3 as $i}{$i},{/foreach}')->fetch(array('a' => 'abc'));
        } catch (Error\TemplateException $e) {
            throw $e->getPrevious();
        }
    }

    public static function providerBrokenRegexp(): array
    {
        return array(
            'ereplace returns the value' => array('{$a|ereplace:"/(/":"x"}', 'abc'),
            'ematch returns 0'           => array('{$a|ematch:"/(/"}', '0'),
            'esplit returns [value]'     => array('{foreach $a|esplit:"/(/" as $i}[{$i}]{/foreach}', '[abc]'),
        );
    }

    /**
     * An invalid pattern makes preg_*() return null/false. The modifiers are typed
     * string/int/array, so that used to surface as "Return value must be of type...".
     * PHP's own warning about the pattern is still raised and is fine.
     *
     * @dataProvider providerBrokenRegexp
     */
    public function testBrokenRegexpFallsBack(string $code, string $result)
    {
        $tpl      = $this->fenom->compileCode($code);
        $warnings = array();
        set_error_handler(function ($errno, $message) use (&$warnings) {
            $warnings[] = $message;
            return true;
        });
        try {
            $out = $tpl->fetch(array('a' => 'abc'));
        } finally {
            restore_error_handler();
        }
        $this->assertSame($result, $out);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Compilation failed', $warnings[0]);
    }

    public function testDynamicExtendsWithIntName()
    {
        $this->tpls(array(
            '5'          => 'P[{block "b"}base{/block}]',
            'child.tpl'  => '{extends $p}{block "b"}child{/block}',
        ));
        $this->assertSame('P[child]', $this->fenom->fetch('child.tpl', array('p' => 5)));
        $this->assertSame('P[child]', $this->fenom->fetch(array('child.tpl', 5)));
    }

    public static function providerRangeCount(): array
    {
        return array(
            array(1, 10, 1),
            array(1, 10, 3),
            array(1, 10, -1),
            array(1, 10, -2),
            array(1, 10, -3),
            array(-4, 4, 3),
            array(1, 1, 1),
            array(1, 1, -1),
            array(1, 3, 0),
            array(5, 1, 1),
            array(5, 1, -1),
        );
    }

    /**
     * @dataProvider providerRangeCount
     */
    public function testRangeIteratorCount(int $min, int $max, int $step)
    {
        $range = new RangeIterator($min, $max, $step);
        $this->assertSame(count(iterator_to_array($range)), count($range));
    }

    public function testRangeIteratorCountAfterSetStep()
    {
        $range = (new RangeIterator(1, 10))->setStep(4);
        $this->assertSame(3, count($range));
        $this->assertSame(array(1, 5, 9), iterator_to_array($range));
    }

    /**
     * A zero step is one jump from min to max; with min == max next() used to add
     * zero forever.
     */
    public function testZeroStepOnASingleElementRangeTerminates()
    {
        $this->assertSame(array(1), iterator_to_array(new RangeIterator(1, 1, 0)));
        $this->assertSame(1, count(new RangeIterator(1, 1, 0)));
        $this->assertSame(array(4), iterator_to_array((new RangeIterator(4, 4))->setStep(0)));
        $this->assertSame(array(1, 3), iterator_to_array(new RangeIterator(1, 3, 0)));
        $this->assertSame(array(), iterator_to_array(new RangeIterator(3, 1, 0)));
        $this->exec('{foreach range(1..1, 0) as $i last=$l}{$i}{if $l}L{/if},{/foreach}', array(), '1L,');
        $this->exec('{foreach range(7..7, 0) as $i}{$i},{/foreach}', array(), '7,');
    }

    public static function providerSteppedLast(): array
    {
        return array(
            array('{foreach range(1..10, 3) as $i last=$l}{$i}{if $l}L{/if},{/foreach}', '1,4,7,10L,'),
            array('{foreach range(1..10, -3) as $i last=$l}{$i}{if $l}L{/if},{/foreach}', '10,7,4,1L,'),
            array('{foreach range(1..3, -1) as $i last=$l}{$i}{if $l}L{/if},{/foreach}', '3,2,1L,'),
            array('{foreach 5..1 as $i last=$l}{$i}{if $l}L{/if},{/foreach}', ''),
        );
    }

    /**
     * {foreach ... last=} relies on count() of the iterated value.
     *
     * @dataProvider providerSteppedLast
     */
    public function testForeachLastOnSteppedRange(string $code, string $result)
    {
        $this->exec($code, array(), $result);
    }
}
