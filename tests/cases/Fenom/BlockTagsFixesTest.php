<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * {for}, {switch}, {macro} and {import} bugs fixed in 1.3.0.
 *
 * - {for ... step=$s last=$l}: with a step only known at run time the `last=` test was
 *   inverted (`<=`/`>=` instead of `>`/`<`), so $l was true on every iteration but the last.
 * - {for} `first=`/`last=`/`index=` took any expression: `first=1` compiled to `1 = true;`
 *   and failed with a ParseError.
 * - {switch} declared `float_tags => ['break' => 1]` without a `break` tag of its own:
 *   dead configuration. A {break}/{continue} inside a {switch} belongs to the enclosing
 *   loop, as the loop tags' documentation says (the {switch} is compiled to if/elseif).
 * - {macro m($x = -1)} failed with "Macro parameters may have only scalar defaults".
 * - {import}: a recursive macro imported under an alias kept calling itself by its
 *   original name (runtime "macro cnt not found"); a chained import left a leading dot
 *   in the name (`.hi`); a donor without macros was not recorded as a dependency.
 *
 * PHP warnings and notices are turned into exceptions in every test (see noWarnings()).
 */
class BlockTagsFixesTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_blocktags_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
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

    private function put(string $name, string $code): string
    {
        $path = $this->sandbox . '/tpl/' . $name;
        file_put_contents($path, $code);
        return $path;
    }

    // ---- {for ... last=} with a run-time step ----

    public static function providerForLast(): array
    {
        $up   = '{for $i=1 to=3 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}';
        $down = '{for $i=3 to=1 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}';
        return [
            'step=$s, +1'          => [$up, ['s' => 1], '1:- 2:- 3:L '],
            'step=$s, -1'          => [$down, ['s' => -1], '3:- 2:- 1:L '],
            'step=$s, +2, exact'   => ['{for $i=1 to=5 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}', ['s' => 2], '1:- 3:- 5:L '],
            'step=$s, +2, overrun' => ['{for $i=1 to=4 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}', ['s' => 2], '1:- 3:L '],
            'step=$s, -2, overrun' => ['{for $i=6 to=1 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}', ['s' => -2], '6:- 4:- 2:L '],
            'step=$s, one pass'    => ['{for $i=1 to=1 step=$s last=$l}{$i}:{if $l}L{else}-{/if} {/for}', ['s' => 1], '1:L '],
            // the static steps were right already: the same results
            'step=1'               => ['{for $i=1 to=3 step=1 last=$l}{$i}:{if $l}L{else}-{/if} {/for}', [], '1:- 2:- 3:L '],
            'step=-1'              => ['{for $i=3 to=1 step=-1 last=$l}{$i}:{if $l}L{else}-{/if} {/for}', [], '3:- 2:- 1:L '],
            'step=2, overrun'      => ['{for $i=1 to=4 step=2 last=$l}{$i}:{if $l}L{else}-{/if} {/for}', [], '1:- 3:L '],
        ];
    }

    /**
     * @dataProvider providerForLast
     */
    public function testForLastWithRuntimeStep(string $code, array $vars, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code, $vars));
    }

    // ---- {for} first= / last= / index= must be variables ----

    public static function providerForPropNotAVariable(): array
    {
        return [
            'first=1'      => ['{for $i=1 to=2 first=1}{$i}{/for}', 'first'],
            'last=1'       => ['{for $i=1 to=2 last=1}{$i}{/for}', 'last'],
            'index=1'      => ['{for $i=1 to=2 index=1}{$i}{/for}', 'index'],
            'first="f"'    => ['{for $i=1 to=2 first="f"}{$i}{/for}', 'first'],
            'last=true'    => ['{for $i=1 to=2 last=true}{$i}{/for}', 'last'],
            'index=$.get'  => ['{for $i=1 to=2 index=$.get.i}{$i}{/for}', 'index'],
            'index=(...)'  => ['{for $i=1 to=2 index=($k)}{$i}{/for}', 'index'],
            'first before' => ['{for $i=1 first=2 to=3}{$i}{/for}', 'first'],
        ];
    }

    /**
     * @dataProvider providerForPropNotAVariable
     */
    public function testForPropMustBeAVariable(string $code, string $param): void
    {
        $e = $this->compileError($code);
        $this->assertStringContainsString("Parameter '$param' of {for} must be a variable", $e->getMessage());
    }

    /**
     * An expression that merely starts with a variable is not a variable either.
     */
    public function testForPropExpressionIsRejected(): void
    {
        foreach (['index=$k + 1', 'first=$f|upper', 'last=$a ?: $b', 'index=$k++', 'first=$f = 1'] as $param) {
            $e = $this->compileError('{for $i=1 to=2 ' . $param . '}{$i}{/for}');
            $this->assertStringStartsWith('Unexpected token', $e->getMessage(), $param);
        }
    }

    public function testForPropNotAVariableLeavesNoCache(): void
    {
        $this->put('for_bad.tpl', '{for $i=1 to=2 first=1}{$i}{/for}');
        $fenom = $this->sandboxFenom();
        try {
            $this->noWarnings(fn() => $fenom->fetch('for_bad.tpl'));
            $this->fail('for_bad.tpl must not compile');
        } catch (CompileException $e) {
            $this->assertStringContainsString("Parameter 'first' of {for} must be a variable", $e->getMessage());
        }
        $this->assertSame([], glob($this->sandbox . '/cache/*'));
    }

    public static function providerForPropVariables(): array
    {
        $vars = ['m' => ['x' => 0], 'rows' => [['n' => 'a'], ['n' => 'b']]];
        return [
            'plain'           => ['{for $i=1 to=3 index=$k first=$f last=$l}{$k}{if $f}F{/if}{if $l}L{/if},{/for}', [], '0F,1,2L,'],
            'after the loop'  => ['{for $i=1 to=3 index=$k}{/for}{$k}', [], '3'],
            'array element'   => ['{for $i=1 to=2 index=$m.x}{$m.x}{/for}', $vars, '01'],
            'array [key]'     => ['{for $i=1 to=2 last=$m["l"]}{if $m.l}L{else}-{/if}{/for}', $vars, '-L'],
            'variable key'    => ['{set $key = "q"}{for $i=1 to=2 first=$m[$key]}{if $m.q}F{else}-{/if}{/for}', $vars, 'F-'],
            // T07: a {foreach} value is a local alias of $var["row"]
            'foreach value'   => ['{foreach [10, 20] as $row}{for $j=1 to=2 index=$row}{$row}{/for};{/foreach}', [], '01;01;'],
            'foreach value.k' => ['{foreach $rows as $row}{for $j=1 to=2 last=$row.l}{$row.n}{if $row.l}L{/if}{/for};{/foreach}', $vars, 'aaL;bbL;'],
            // T07: so is a {foreach} index= counter
            'foreach index='  => ['{foreach [5, 6] as $v index=$k}{for $j=1 to=2 first=$f}{$k}{if $f}F{/if}{/for};{/foreach}', [], '0F0;1F1;'],
        ];
    }

    /**
     * @dataProvider providerForPropVariables
     */
    public function testForPropVariablesStillWork(string $code, array $vars, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code, $vars));
    }

    public function testForUnknownParameterStillFails(): void
    {
        $e = $this->compileError('{for $i=1 to=2 foo=$x}{$i}{/for}');
        $this->assertStringContainsString("Unknown parameter 'foo'", $e->getMessage());
        $e = $this->compileError('{for $i=1 to=2 first}{$i}{/for}');
        $this->assertStringContainsString("Invalid value for parameter 'first'", $e->getMessage());
    }

    // ---- {break}/{continue} inside {switch} ----

    public function testSwitchHasNoFloatBreak(): void
    {
        $switch = $this->fenom->getTag('switch');
        $this->assertIsArray($switch);
        $this->assertArrayNotHasKey('float_tags', $switch);
        $this->assertArrayNotHasKey('break', $switch['tags']);
        $this->assertSame(['foreach', 'for', 'while'], $this->fenom->getTagOwners('break'));
    }

    public static function providerSwitchInLoop(): array
    {
        $body = '{switch $v}{case 2}{%s}{case 3}three{default}{$v}{/switch},';
        return [
            'foreach break'    => ['{foreach [1, 2, 3] as $v}' . sprintf($body, 'break') . '{/foreach}|', '1,|'],
            'foreach continue' => ['{foreach [1, 2, 3] as $v}' . sprintf($body, 'continue') . '{/foreach}|', '1,three,|'],
            'for break'        => ['{for $v=1 to=3}' . sprintf($body, 'break') . '{/for}|', '1,|'],
            'for continue'     => ['{for $v=1 to=3}' . sprintf($body, 'continue') . '{/for}|', '1,three,|'],
            'while break'      => ['{set $v = 0}{while $v < 3}{set $v = $v + 1}' . sprintf($body, 'break') . '{/while}|', '1,|'],
            'while continue'   => ['{set $v = 0}{while $v < 3}{set $v = $v + 1}' . sprintf($body, 'continue') . '{/while}|', '1,three,|'],
            // the case body is reused for every value it lists
            'shared case'      => ['{foreach [1, 2, 3] as $v}{switch $v}{case 1, 3}{continue}{default}{$v}{/switch}!{/foreach}', '2!'],
            'nested loops'     => ['{foreach [1, 2] as $a}{foreach [1, 2, 3] as $v}{switch $v}{case 2}{break}{default}{$a}{$v}{/switch}{/foreach};{/foreach}', '11;21;'],
        ];
    }

    /**
     * {break} and {continue} inside a {switch} act on the enclosing loop, like everywhere
     * else in the loop body: "Tag {break} aborts the iteration" (docs/en/tags/foreach.md).
     *
     * @dataProvider providerSwitchInLoop
     */
    public function testBreakInsideSwitchBelongsToTheLoop(string $code, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code));
    }

    public function testBreakInsideSwitchWithoutLoop(): void
    {
        foreach (['break', 'continue'] as $tag) {
            $e = $this->compileError('{switch 1}{case 1}{' . $tag . '}{/switch}');
            $this->assertStringContainsString("Unexpected tag '$tag'", $e->getMessage());
        }
    }

    // ---- {macro} signed defaults ----

    public static function providerMacroSignedDefaults(): array
    {
        return [
            'acceptance'      => ['{macro m($x = -1, $y = -2.5)}{$x},{$y}{/macro}{macro.m}', '-1,-2.5'],
            'override'        => ['{macro m($x = -1, $y = -2.5)}{$x},{$y}{/macro}{macro.m x=5}', '5,-2.5'],
            'plus'            => ['{macro m($x = +3, $y = +0.5)}{$x},{$y}{/macro}{macro.m}', '3,0.5'],
            'no sigil'        => ['{macro m(x = -7)}{$x}{/macro}{macro.m}', '-7'],
            'arithmetic'      => ['{macro m($x = -1)}{$x + 1}{/macro}{macro.m}', '0'],
            'exponent'        => ['{macro m($x = -1e3)}{$x}{/macro}{macro.m}', '-1000'],
            'zero'            => ['{macro m($x = -0)}{$x}{/macro}{macro.m}', '0'],
            'unsigned still'  => ['{macro m($x = 1, $y = "s", $z = null)}{$x}{$y}{$z}{/macro}{macro.m}', '1s'],
            'recursive'       => ['{macro r($n = 3, $d = -1)}{$n}{if $n > 1}{macro.r n=$n+$d}{/if}{/macro}{macro.r}', '321'],
        ];
    }

    /**
     * @dataProvider providerMacroSignedDefaults
     */
    public function testMacroSignedDefaults(string $code, string $expected): void
    {
        $this->assertSame($expected, $this->fetchCode($code));
    }

    public function testMacroNonScalarDefaultsStillFail(): void
    {
        foreach (['-"a"', '-$a', '- -1', '-', '-true', '-null', '+"1"'] as $default) {
            $e = $this->compileError('{macro m($x = ' . $default . ')}{$x}{/macro}');
            $this->assertStringContainsString('Macro parameters may have only scalar defaults', $e->getMessage(), $default);
        }
    }

    // ---- {import}: recursive macros under an alias ----

    private const REC = '{macro cnt($n)}{$n}{if $n > 1}{macro.cnt n=$n-1}{/if}{/macro}';

    public function testImportRecursiveMacroWithAlias(): void
    {
        $this->put('rec.tpl', self::REC);
        $fenom = $this->sandboxFenom();
        $this->put('main.tpl', '{import "rec.tpl" as r}{r.cnt n=3}');
        $this->assertSame('321', $this->noWarnings(fn() => $fenom->fetch('main.tpl')));
        $this->put('pick.tpl', '{import [cnt] from "rec.tpl" as r}{r.cnt n=2}');
        $this->assertSame('21', $this->noWarnings(fn() => $fenom->fetch('pick.tpl')));
        // unchanged without an alias
        $this->put('plain.tpl', '{import "rec.tpl"}{macro.cnt n=3}');
        $this->assertSame('321', $this->noWarnings(fn() => $fenom->fetch('plain.tpl')));
        // ... and from the compiled cache in a fresh instance
        $this->assertSame('321', $this->noWarnings(fn() => $this->sandboxFenom()->fetch('main.tpl')));
    }

    /**
     * Calls are renamed by the exact var_export() literal of the macro name: `cnt` does
     * not touch `cnt2`, the recursive calls made by other imported macros (recursive or
     * inlined) follow the rename, and template text that looks like a call is left alone.
     */
    public function testImportRenamesExactMacroNames(): void
    {
        $this->put('rec2.tpl',
            self::REC
            . '{macro cnt2($n)}[{$n}{if $n > 1}{macro.cnt2 n=$n-1}{/if}]{macro.cnt n=1}{/macro}'
            . '{macro wrap()}<{macro.cnt n=2}>{/macro}'
            . '{macro text()}$tpl->callMacro(\'cnt\', [] {macro.cnt n=1}{/macro}'
        );
        $this->put('main.tpl', '{import "rec2.tpl" as r}{r.cnt n=3}|{r.cnt2 n=2}|{r.wrap}|{r.text}');
        $fenom = $this->sandboxFenom();
        $this->assertSame("321|[2[1]1]1|<21>|\$tpl->callMacro('cnt', [] 1", $this->noWarnings(fn() => $fenom->fetch('main.tpl')));
        $body = $fenom->compile('main.tpl', false)->getTemplateCode();
        $this->assertStringContainsString("\$tpl->callMacro('r.cnt', ", $body);
        $this->assertStringContainsString("\$tpl->callMacro('r.cnt2', ", $body);
        // the only one left is the template text of text()
        $this->assertSame(1, substr_count($body, "\$tpl->callMacro('cnt', "));
        $this->assertStringContainsString("?>\$tpl->callMacro('cnt', [] <?php", $body);
        $this->assertStringNotContainsString("\$tpl->callMacro('cnt2', ", $body);
        $this->assertStringNotContainsString("r.r.", $body);
    }

    // ---- {import}: chains ----

    public function testImportChain(): void
    {
        $this->put('imp3.tpl', '{macro hi()}hi{/macro}{macro down($n)}{$n}{if $n > 1}{macro.down n=$n-1}{/if}{/macro}');
        $this->put('imp2.tpl', '{import "imp3.tpl" as a}{macro twice()}<{a.down n=2}>{/macro}');
        $this->put('imp1.tpl', '{import "imp2.tpl" as b}{b.hi}|{b.down n=3}|{b.twice}');
        $fenom = $this->sandboxFenom();
        $this->assertSame('hi|321|<21>', $this->noWarnings(fn() => $fenom->fetch('imp1.tpl')));
        // without an alias the donor's namespace is dropped
        $this->put('imp1_plain.tpl', '{import "imp2.tpl"}{macro.hi}|{macro.down n=2}|{macro.twice}');
        $this->assertSame('hi|21|<21>', $this->noWarnings(fn() => $fenom->fetch('imp1_plain.tpl')));
        // the [list] filter matches the name without the namespace
        $this->put('imp1_pick.tpl', '{import [hi] from "imp2.tpl" as b}{b.hi}');
        $this->assertSame('hi', $this->noWarnings(fn() => $fenom->fetch('imp1_pick.tpl')));
        // three levels
        $this->put('imp0.tpl', '{import "imp1.tpl" as c}{c.hi}|{c.down n=2}');
        $this->assertSame('hi|21', $this->noWarnings(fn() => $fenom->fetch('imp0.tpl')));
    }

    // ---- {import}: a donor without macros is still a dependency ----

    public function testImportFromEmptyDonorIsADependency(): void
    {
        $lib = $this->put('lib.tpl', 'no macros here');
        touch($lib, time() - 100);
        $this->put('main.tpl', '{import "lib.tpl" as l}ok');
        $fenom = $this->sandboxFenom(pbFenom::AUTO_RELOAD);

        $tpl = $fenom->getTemplate('main.tpl');
        $this->assertSame('ok', $tpl->fetch([]));
        $this->assertArrayHasKey('lib.tpl', $tpl->getDepends()['']);
        $this->assertTrue($tpl->isValid());
        $this->assertSame($tpl, $fenom->getTemplate('main.tpl'));

        // a macro is added to the donor: main.tpl must be compiled again
        file_put_contents($lib, '{macro hi()}hi{/macro}');
        touch($lib, time() + 100);
        clearstatcache();
        $this->assertFalse($tpl->isValid());
        $fresh = $fenom->getTemplate('main.tpl');
        $this->assertNotSame($tpl, $fresh);
        $this->assertTrue($fresh->isValid());

        // the donor gets broken: the recompilation reaches it
        file_put_contents($lib, '{macro hi()}unclosed');
        touch($lib, time() + 200);
        clearstatcache();
        try {
            $this->noWarnings(fn() => $fenom->fetch('main.tpl'));
            $this->fail('main.tpl must be recompiled and fail on the broken donor');
        } catch (CompileException $e) {
            $this->assertStringContainsString('lib.tpl', $e->getMessage());
        }
    }

    /**
     * The same through the compiled cache: a fresh instance loads main.tpl from disk and
     * must notice the donor change as well.
     */
    public function testImportFromEmptyDonorInvalidatesTheCache(): void
    {
        $lib = $this->put('lib.tpl', '');
        touch($lib, time() - 100);
        $this->put('main.tpl', '{import "lib.tpl"}ok');
        $this->assertSame('ok', $this->sandboxFenom(pbFenom::AUTO_RELOAD)->fetch('main.tpl'));
        $this->assertCount(1, glob($this->sandbox . '/cache/*'));

        file_put_contents($lib, '{macro hi()}unclosed');
        touch($lib, time() + 100);
        clearstatcache();
        $this->expectException(CompileException::class);
        $this->noWarnings(fn() => $this->sandboxFenom(pbFenom::AUTO_RELOAD)->fetch('main.tpl'));
    }
}
