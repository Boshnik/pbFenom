<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\TemplateException;

class SmartFuncProbe
{
    public function join(?string $a, string $b): string
    {
        return ($a ?? 'NULL') . ':' . $b;
    }

    public static function sjoin(?string $a, string $b): string
    {
        return ($a ?? 'NULL') . ':' . $b;
    }

    public static function rest(string $a, string ...$rest): string
    {
        return $a . ':' . implode(',', $rest);
    }

    public function pair(?string $a, string $b = 'd'): string
    {
        return ($a ?? 'NULL') . ':' . $b;
    }

    public static function spair(?string $a, string $b = 'd'): string
    {
        return ($a ?? 'NULL') . ':' . $b;
    }
}

/**
 * smartFuncParser() and the render/macro depth counters, fixed in 1.3.0.
 *
 * - A parameter without a default that accepts null was skipped when the tag did not
 *   pass it, so the next argument slid into its place: `fn(?string $a, string $b)` with
 *   `{f b="ok"}` called `f("ok")` (ArgumentCountError). It now gets `null`.
 * - A variadic parameter is optional, and getDefaultValue() on it threw a
 *   ReflectionException; only one of several positional arguments reached it.
 * - pbFenom::enterRender() and Render::callMacro() set their counter to 0 before
 *   throwing at the limit, although the `finally` blocks on the way out decrement it
 *   level by level. Code that caught the exception at an intermediate depth went on with
 *   the levels still open forgotten (render) or a negative counter (macros), so the
 *   next nesting went deeper than the limit.
 */
class SmartFuncDepthTest extends TestCase
{
    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_smartdepth_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function render(string $code, array $vars = []): string
    {
        return $this->fenom->compileCode($code, 'inline.tpl')->fetch($vars);
    }

    private static function renderDepth(pbFenom $fenom): int
    {
        return (new \ReflectionProperty(pbFenom::class, '_render_depth'))->getValue($fenom);
    }

    private static function macroDepth(Render $tpl): int
    {
        return (new \ReflectionProperty(Render::class, '_macro_depth'))->getValue($tpl);
    }

    /* ------------------------------------------------------- smartFuncParser() */

    public static function providerNullable(): array
    {
        return [
            'nullable skipped'         => ['{f b="ok"}', 'NULL:ok'],
            'nullable passed null'     => ['{f a=null b="ok"}', 'NULL:ok'],
            'nullable passed by name'  => ['{f a="x" b="ok"}', 'x:ok'],
            'positional'               => ['{f "x" "ok"}', 'x:ok'],
            'positional null variable' => ['{f $a "ok"}', 'NULL:ok'],
            'positional then named'    => ['{f "x" b="ok"}', 'x:ok'],
            'named then positional'    => ['{f b="ok" "x"}', 'x:ok'],
            'from variables'           => ['{f a=$a b=$b}', 'NULL:ok'],
        ];
    }

    /**
     * Register f(?string $a, string $b), v(string $a, string ...$rest) and
     * g(?string $a, string $b = 'd') as a closure, an [object, 'method'] pair or a
     * "Class::method" string (the last one is called by name in the compiled code, the
     * other two through the registry).
     */
    private function register(string $form): void
    {
        $probe = new SmartFuncProbe();
        $class = SmartFuncProbe::class;
        $functions = match ($form) {
            'closure' => [
                'f' => fn(?string $a, string $b): string => ($a ?? 'NULL') . ':' . $b,
                'v' => fn(string $a, string ...$rest): string => $a . ':' . implode(',', $rest),
                'g' => fn(?string $a, string $b = 'd'): string => ($a ?? 'NULL') . ':' . $b,
            ],
            'method' => [
                'f' => [$probe, 'join'],
                'v' => [$probe, 'rest'],
                'g' => [$probe, 'pair'],
            ],
            'static' => [
                'f' => $class . '::sjoin',
                'v' => $class . '::rest',
                'g' => $class . '::spair',
            ],
        };
        foreach ($functions as $name => $callable) {
            $this->fenom->addFunctionSmart($name, $callable);
        }
    }

    /**
     * fn(?string $a, string $b): a nullable parameter without a default gets null when
     * the tag leaves it out, instead of taking the next argument's place.
     *
     * @dataProvider providerNullable
     */
    public function testNullableParameterWithoutDefault(string $code, string $expected)
    {
        foreach (['closure', 'method', 'static'] as $form) {
            $this->register($form);
            $this->assertSame($expected, $this->render($code, ['a' => null, 'b' => 'ok']), $form);
        }
    }

    /**
     * A "Class::method" string is called by name: the skipped argument is a literal null.
     */
    public function testSkippedNullableIsANullLiteralInTheCompiledCall()
    {
        $this->register('static');
        $this->assertStringContainsString(
            SmartFuncProbe::class . '::sjoin(null, "ok")',
            $this->fenom->compileCode('{f b="ok"}', 'inline.tpl')->getTemplateCode()
        );
    }

    public static function providerVariadic(): array
    {
        return [
            'named, no rest'           => ['{v a="x"}', 'x:'],
            'positional, no rest'      => ['{v "x"}', 'x:'],
            'one rest'                 => ['{v "x" "y"}', 'x:y'],
            'several rest'             => ['{v "x" "y" "z"}', 'x:y,z'],
            'rest from variables'      => ['{v $a $b $a}', 'p:q,p'],
            // positional index = parameter position: index 0 is `a`, passed by name
            'named, then rest'         => ['{v a="x" "-" "y" "z"}', 'x:y,z'],
        ];
    }

    /**
     * fn(string $a, string ...$rest): the variadic parameter takes every remaining
     * positional argument, or none.
     *
     * @dataProvider providerVariadic
     */
    public function testVariadicParameter(string $code, string $expected)
    {
        foreach (['closure', 'method', 'static'] as $form) {
            $this->register($form);
            $this->assertSame($expected, $this->render($code, ['a' => 'p', 'b' => 'q']), $form);
        }
    }

    public static function providerDefaultAfterNullable(): array
    {
        return [
            'nothing'          => ['{g}', 'NULL:d'],
            'only the default' => ['{g b="x"}', 'NULL:x'],
            'only nullable'    => ['{g "a"}', 'a:d'],
            'both'             => ['{g a="a" b="x"}', 'a:x'],
        ];
    }

    /**
     * fn(?string $a, string $b = 'd'): the default of $b used to land in $a.
     *
     * @dataProvider providerDefaultAfterNullable
     */
    public function testDefaultAfterNullableWithoutDefault(string $code, string $expected)
    {
        foreach (['closure', 'method', 'static'] as $form) {
            $this->register($form);
            $this->assertSame($expected, $this->render($code), $form);
        }
    }

    /**
     * A default before the variadic, and a native variadic function called by name.
     */
    public function testVariadicAfterDefaultAndNativeVariadic()
    {
        $this->fenom->addFunctionSmart(
            'w',
            fn(string $a, int $n = 2, string ...$rest): string => $a . $n . ':' . implode(',', $rest)
        );
        $this->assertSame('x2:', $this->render('{w "x"}'));
        $this->assertSame('x5:', $this->render('{w a="x" n=5}'));
        $this->assertSame('x3:y,z', $this->render('{w "x" 3 "y" "z"}'));

        $this->fenom->addFunctionSmart('fmt', 'sprintf');
        $this->assertSame('plain', $this->render('{fmt "plain"}'));
        $this->assertSame('a-b', $this->render('{fmt "%s-%s" "a" "b"}'));
        // a positional argument goes to the parameter at its index, as before: index 0
        // belongs to `format`, passed by name, so the first positional value is not used
        $this->assertSame('b-c', $this->render('{fmt format="%s-%s" "a" "b" "c"}'));
    }

    /**
     * A variadic parameter passed by its name still gets that one value, as before.
     */
    public function testVariadicPassedByName()
    {
        $this->register('closure');
        $this->assertSame('x:y', $this->render('{v a="x" rest="y"}'));
    }

    /**
     * Unchanged: a required parameter that does not accept null is still a compile error.
     */
    public function testRequiredNonNullableIsStillReported()
    {
        $this->fenom->addFunctionSmart('needs', fn(?string $a, string $b): string => $a . $b);
        $this->expectException(Error\CompileException::class);
        $this->expectExceptionMessageMatches("/requires the 'b' argument/");
        $this->fenom->compileCode('{needs a="x"}');
    }

    /* ---------------------------------------------------------- render depth */

    private function depthFenom(array &$marks): pbFenom
    {
        file_put_contents($this->sandbox . '/tpl/rec.tpl', '{mark n=$n}{include "rec.tpl" n=$n + 1}');
        $fenom = pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        $fenom->addFunction('mark', function (array $params) use (&$marks): string {
            $marks[] = $params['n'];
            return '';
        });
        return $fenom;
    }

    /**
     * Catch the "too deep" exception two templates down, then nest again: the counter
     * still knows about the two open levels and the limit fires at the same depth.
     */
    public function testRenderDepthSurvivesACaughtLimit()
    {
        $marks = [];
        $fenom = $this->depthFenom($marks);
        $limit = pbFenom::$max_template_depth;
        $log   = [];
        $fenom->addFunction('trap', function () use ($fenom, &$marks, &$log): string {
            $log[] = ['before', self::renderDepth($fenom)];
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $marks = [];
                try {
                    $fenom->fetch('rec.tpl', ['n' => 1]);
                    $log[] = ['no exception'];
                } catch (TemplateException $e) {
                    $log[] = ['caught', max($marks), self::renderDepth($fenom), $e->getMessage()];
                }
            }
            return 'trapped';
        });
        file_put_contents($this->sandbox . '/tpl/outer.tpl', '[{include "mid.tpl"}]');
        file_put_contents($this->sandbox . '/tpl/mid.tpl', '{trap}');

        $this->assertSame('[trapped]', $fenom->fetch('outer.tpl', []));

        $message = "Template nesting is too deep ($limit) at `rec.tpl`, probably a cyclic {include}";
        $this->assertSame([
            ['before', 2],
            // rec.tpl n=1 is level 3; entering level $limit + 1 fails
            ['caught', $limit - 2, 2, $message],
            ['caught', $limit - 2, 2, $message],
            ['caught', $limit - 2, 2, $message],
        ], $log);
        $this->assertSame(0, self::renderDepth($fenom));

        // from the top the whole depth is available again
        $marks = [];
        try {
            $fenom->fetch('rec.tpl', ['n' => 1]);
            $this->fail('rec.tpl must hit the limit');
        } catch (TemplateException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame($limit, max($marks));
        $this->assertSame(0, self::renderDepth($fenom));
        $this->assertSame('[trapped]', $fenom->fetch('outer.tpl', []));
        $this->assertSame(0, self::renderDepth($fenom));
    }

    /**
     * An uncaught limit: every attempt from the top fails at the same depth and leaves
     * the counter at 0.
     */
    public function testRenderDepthAfterAnUncaughtLimit()
    {
        $marks = [];
        $fenom = $this->depthFenom($marks);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $marks = [];
            try {
                $fenom->fetch('rec.tpl', ['n' => 1]);
                $this->fail('rec.tpl must hit the limit');
            } catch (TemplateException $e) {
                $this->assertStringStartsWith('Template nesting is too deep', $e->getMessage());
            }
            $this->assertSame(pbFenom::$max_template_depth, max($marks), "attempt $attempt");
            $this->assertSame(0, self::renderDepth($fenom), "attempt $attempt");
        }
    }

    /* ----------------------------------------------------------- macro depth */

    private const MACROS = '{macro rec(n)}{mark n=$n}{macro.rec n=$n + 1}{/macro}'
        . '{macro outer(d)}{if $d > 0}{macro.outer d=$d - 1}{else}{trap}{/if}{/macro}';

    /**
     * Catch the macro limit four recursive calls down, then recurse again: the counter
     * keeps the four open calls and the limit fires at the same depth.
     */
    public function testMacroDepthSurvivesACaughtLimit()
    {
        $marks = [];
        $log   = [];
        $limit = pbFenom::MAX_MACRO_RECURSIVE;
        $fenom = $this->fenom;
        $fenom->addFunction('mark', function (array $params) use (&$marks): string {
            $marks[] = $params['n'];
            return '';
        });
        $fenom->addFunction('trap', function (array $params, Render $tpl) use (&$marks, &$log): string {
            $log[] = ['before', self::macroDepth($tpl)];
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $marks = [];
                try {
                    $tpl->callMacro('rec', ['n' => 1]);
                    $log[] = ['no exception'];
                } catch (TemplateException $e) {
                    $log[] = ['caught', max($marks), self::macroDepth($tpl), $e->getMessage()];
                }
            }
            return 'trapped';
        });
        $tpl = $fenom->compileCode(self::MACROS . '[{macro.outer d=3}]', 'macros.tpl');

        $this->assertSame('[trapped]', $tpl->fetch([]));

        $message = "Macro 'rec' recursed deeper than $limit levels in the template `macros.tpl`";
        $this->assertSame([
            // outer d=3, 2, 1, 0
            ['before', 4],
            // rec n=1 runs at depth 4; the call made at depth $limit fails
            ['caught', $limit - 4, 4, $message],
            ['caught', $limit - 4, 4, $message],
            ['caught', $limit - 4, 4, $message],
        ], $log);
        $this->assertSame(0, self::macroDepth($tpl));

        // from the top the whole depth is available again
        $marks = [];
        try {
            $tpl->callMacro('rec', ['n' => 1]);
            $this->fail('rec must hit the limit');
        } catch (TemplateException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame($limit, max($marks));
        $this->assertSame(0, self::macroDepth($tpl));
        $this->assertSame('[trapped]', $tpl->fetch([]));
        $this->assertSame(0, self::macroDepth($tpl));
    }

    /**
     * An uncaught macro limit: every render of the same Render fails at the same depth
     * and leaves the counter at 0.
     */
    public function testMacroDepthAfterAnUncaughtLimit()
    {
        $marks = [];
        $this->fenom->addFunction('mark', function (array $params) use (&$marks): string {
            $marks[] = $params['n'];
            return '';
        });
        $tpl = $this->fenom->compileCode(
            '{macro rec(n)}{mark n=$n}{macro.rec n=$n + 1}{/macro}{macro.rec n=1}',
            'macros.tpl'
        );
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $marks = [];
            try {
                $tpl->fetch([]);
                $this->fail('rec must hit the limit');
            } catch (TemplateException $e) {
                $this->assertStringStartsWith("Macro 'rec' recursed deeper than", $e->getMessage());
            }
            $this->assertSame(pbFenom::MAX_MACRO_RECURSIVE, max($marks), "attempt $attempt");
            $this->assertSame(0, self::macroDepth($tpl), "attempt $attempt");
        }
    }
}
