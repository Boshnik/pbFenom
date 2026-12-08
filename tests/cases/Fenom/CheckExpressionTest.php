<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;

/**
 * A storage with a property for the ACCESSOR_PROPERTY accessor below.
 */
class CheckExpressionFenom extends pbFenom
{
    public array $w = ['u' => 5];
}

/**
 * The check operators test a plain variable with isset()/empty() and anything else as an
 * expression: `(<expr>) !== null`, `!<expr>`, `<expr> ?: …`.
 *
 * Before 1.3.0 two kinds of terms reached isset() although they were not variables, and
 * PHP refused the compiled template with an uncatchable fatal error when it loaded it
 * ("Cannot use isset() on the result of an expression"):
 *
 * - a variable after a unary operator: `{-$a!}`, `{!$a is set}`, `{~$a !: 1}`,
 *   `{if -$a.b is set}` compiled to `isset(-$var["a"])`;
 * - a writable accessor (ACCESSOR_VAR, ACCESSOR_PROPERTY) under FORCE_VERIFY, or followed
 *   by ++/-- or a method call: `{$.acc.u!}` compiled to `isset((isset(…) ? … : null))`.
 *
 * Such a term is no longer a variable, so it cannot be assigned to either: `{-$a = 5}`
 * (PHP's `-($a = 5)`) is a CompileException, `{-($a = 5)}` does the same. `{for -$i = 1 …}`
 * used to compile into an endless loop.
 */
class CheckExpressionTest extends TestCase
{
    private string $sandbox = '';

    /**
     * Terms the checks are applied to: those that broke and those that never did.
     */
    private const TERMS = [
        // a unary operator before a variable
        '-$u', '!$u', '~$u', '-$u.k', '!$u.k.j', '-$u[0]', '!$u->p', '-$u?->p',
        // writable accessors, with and without a unary operator, ++ or a call
        '$.av.u', '-$.av.u', '!$.av.u', '$.ap.u', '~$.ap.u', '$.av.u++', '-$.av.u++',
        '$.av.u->m()', '!$.av.u->m()',
        // never broke: plain variables and other expressions
        '$u', '$u.k', '$u->p', '$u?->p', '-strlen("x")', '-$.get.u', '-($u)', '$u + 1', '-$u ~ "x"',
    ];

    /**
     * Every way to check a term; %s is the term.
     */
    private const CHECKS = [
        '{%s?}', '{%s!}', '{%s is set}', '{%s is not set}', '{%s is empty}', '{%s is not empty}',
        '{%s ?: "d"}', '{%s !: "d"}', '{%s ? "y" : "n"}', '{%s ! "y" : "n"}', '{%s ?? "d"}',
        '{%s? && 1}', '{1 && %s!}', '{%s! || 0}', '{%s is set ? 1 : 2}',
        '{[%s is set]|join}', '{strlen(%s is set)}', '{set $q = %s!}', '{set $q = %s is not empty}',
        '{if %s is set}Y{/if}', '{if %s!}Y{elseif %s?}N{/if}', '{foreach %s as $v}{/foreach}',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_check_' . getmypid();
        Provider::clean($this->sandbox);
        @mkdir($this->sandbox . '/tpl', 0700, true);
        @mkdir($this->sandbox . '/cache', 0700, true);
        @mkdir($this->sandbox . '/lint', 0700, true);
    }

    public function tearDown(): void
    {
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fenomWith(int $options): CheckExpressionFenom
    {
        $fenom = CheckExpressionFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
        $fenom->addAccessorSmart('av', '$var["w"]', pbFenom::ACCESSOR_VAR);
        $fenom->addAccessorSmart('ap', 'w', pbFenom::ACCESSOR_PROPERTY);
        return $fenom;
    }

    /**
     * Lint compiled templates in a child process: a fatal compile error of PHP cannot be
     * caught in this one.
     *
     * @param array<string, string> $codes name => PHP code
     * @return array<string, string> name => error of PHP, for the code that is not valid
     */
    private function lint(array $codes): array
    {
        $files = [];
        $i     = 0;
        foreach ($codes as $name => $code) {
            $file = $this->sandbox . '/lint/' . $i++ . '.php';
            file_put_contents($file, $code);
            $files[$file] = $name;
        }
        if (!$files) {
            return [];
        }
        $out = (string)shell_exec(
            escapeshellarg(PHP_BINARY) . ' -n -d display_errors=stderr -d log_errors=0 -l '
            . implode(' ', array_map('escapeshellarg', array_keys($files))) . ' 2>&1'
        );
        $this->assertNotSame('', $out, 'php -l printed nothing');
        $errors = [];
        foreach (explode("\n", $out) as $line) {
            foreach ($files as $file => $name) {
                if (str_contains($line, $file) && !str_starts_with($line, 'No syntax errors')) {
                    // the first line is the error of PHP, then "Errors parsing …"
                    $errors[$name] ??= trim(str_replace($file, '', $line));
                }
            }
        }
        return $errors;
    }

    private function assertValidPhp(Template $tpl, string $name): void
    {
        $this->assertSame([], $this->lint([$name => $tpl->getTemplateCode()]), "Compiled $name");
    }

    public static function providerModes(): array
    {
        return [
            'default'      => [0],
            'force_verify' => [pbFenom::FORCE_VERIFY],
        ];
    }

    /**
     * Every check of every term compiles to valid PHP, or is a CompileException.
     *
     * @dataProvider providerModes
     */
    public function testEveryCheckCompilesToValidPhp(int $options)
    {
        $fenom    = $this->fenomWith($options);
        $codes    = [];
        $refused  = [];
        foreach (self::TERMS as $term) {
            foreach (self::CHECKS as $check) {
                $src = str_replace('%s', $term, $check);
                try {
                    $codes[$src] = $fenom->compileCode($src, 'check.tpl')->getTemplateCode();
                } catch (CompileException $e) {
                    $refused[$src] = $e->getMessage();
                }
            }
        }
        $this->assertSame([], $this->lint($codes));
        // a check is refused only where the term itself is not allowed
        $this->assertSame([], $refused);
        $this->assertCount(count(self::TERMS) * count(self::CHECKS), $codes);
    }

    /**
     * What the checks of an expression return. A check of a plain variable keeps
     * isset()/empty(): it is quiet on a missing variable, see testPlainVariable().
     */
    public static function providerExpressionChecks(): array
    {
        $o    = new \stdClass();
        $o->p = 0;
        return [
            // the forms that were a fatal error
            '-a!'                  => ['{-$a!}', ['a' => 5], '1'],
            '-a is set'            => ['{-$a is set}', ['a' => 5], '1'],
            '-a is not set'        => ['{-$a is not set}', ['a' => 5], ''],
            '!a!'                  => ['{!$a!}', ['a' => 0], '1'],
            '~a is set'            => ['{~$a is set}', ['a' => 5], '1'],
            '-a !:'                => ['{-$a !: "d"}', ['a' => 5], '-5'],
            '-a ! :'               => ['{-$a ! "y" : "n"}', ['a' => 5], 'y'],
            '-a is set ? :'        => ['{-$a is set ? 1 : 2}', ['a' => 5], '1'],
            'if -a is set'         => ['{if -$a is set}Y{else}N{/if}', ['a' => 5], 'Y'],
            'set -a!'              => ['{set $q = -$a!}{$q}', ['a' => 5], '1'],
            '1 && -a!'             => ['{1 && -$a!}', ['a' => 5], '1'],
            '-a.k is set'          => ['{-$a.k is set}', ['a' => ['k' => 2]], '1'],
            '-a[0]!'               => ['{-$a[0]!}', ['a' => [3]], '1'],
            '!o->p is set'         => ['{!$o->p is set}', ['o' => $o], '1'],
            '!o->p !:'             => ['{!$o->p !: "d"}', ['o' => $o], '1'],
            // the forms that compiled to empty() of the expression return the same
            '-a is empty 0'        => ['{-$a is empty}', ['a' => 0], '1'],
            '-a is empty 5'        => ['{-$a is empty}', ['a' => 5], ''],
            '-a is not empty'      => ['{-$a is not empty}', ['a' => 5], '1'],
            '!a ?:'                => ['{!$a ?: "d"}', ['a' => 1], 'd'],
            '-a ? : 0'             => ['{-$a ? "y" : "n"}', ['a' => 0], 'n'],
            '-a ? : 5'             => ['{-$a ? "y" : "n"}', ['a' => 5], 'y'],
            '-a? &&'               => ['{-$a? && 1}', ['a' => 0], ''],
            'if -a?'               => ['{if -$a?}Y{else}N{/if}', ['a' => 5], 'Y'],
            // a writable accessor
            '-av is set'           => ['{-$.av.u is set}', ['w' => ['u' => 5]], '1'],
            '!av!'                 => ['{!$.av.u!}', ['w' => ['u' => 5]], '1'],
            'av is set'            => ['{$.av.u is set}', ['w' => ['u' => 5]], '1'],
            'av is set, missing'   => ['{$.av.u is set}', ['w' => []], ''],
            'av!, missing'         => ['{$.av.u!}', [], ''],
            'av !:, missing'       => ['{$.av.u !: "d"}', ['w' => []], 'd'],
            'av ! :'               => ['{$.av.u ! "y" : "n"}', ['w' => ['u' => 0]], 'y'],
            'av++ is set'          => ['{$.av.u++ is set}|{$w.u}', ['w' => ['u' => 1]], '1|2'],
            'av++ ?:'              => ['{$.av.u++ ?: "d"}|{$w.u}', ['w' => ['u' => 1]], '1|2'],
            'ap is set'            => ['{$.ap.u is set}', [], '1'],
            '~ap !:'               => ['{~$.ap.u !: "d"}', [], '-6'],
        ];
    }

    /**
     * @dataProvider providerExpressionChecks
     */
    public function testExpressionChecks(string $code, array $vars, string $expected)
    {
        foreach ([0, pbFenom::FORCE_VERIFY] as $options) {
            $tpl = $this->fenomWith($options)->compileCode($code, 'check.tpl');
            $this->assertValidPhp($tpl, $code);
            $errors = [];
            set_error_handler(function ($errno, $message) use (&$errors) {
                $errors[] = $message;
                return true;
            });
            try {
                $out = $tpl->fetch($vars);
            } finally {
                restore_error_handler();
            }
            $this->assertSame([], $errors, "PHP errors in $code, options $options");
            $this->assertSame($expected, $out, "Output of $code, options $options");
        }
    }

    /**
     * The same through a template file: the artifact in the compile directory is valid PHP,
     * and a new instance loads it.
     *
     * @dataProvider providerModes
     */
    public function testArtifactInCompileDir(int $options)
    {
        $code = '{-$a!}|{!$a is set}|{~$a !: "d"}|{if -$a is set}Y{/if}|{-$.av.u ! "y" : "n"}|{$.av.u is set}';
        file_put_contents($this->sandbox . '/tpl/check.tpl', $code);
        // compile without loading: a fatal error of PHP would end the test run
        $this->assertValidPhp($this->fenomWith($options)->getRawTemplate()->load('check.tpl'), $code);
        $vars = ['a' => 3, 'w' => ['u' => 1]];
        $this->assertSame('1|1|-4|Y|y|1', $this->fenomWith($options)->fetch('check.tpl', $vars));
        $artifacts = glob($this->sandbox . '/cache/*.php');
        $this->assertCount(1, $artifacts);
        $this->assertSame([], $this->lint(['artifact' => (string)file_get_contents($artifacts[0])]));
        // a new instance loads the artifact
        $this->assertSame('1|1|-4|Y|y|1', $this->fenomWith($options)->fetch('check.tpl', $vars));
    }

    /**
     * A plain variable is still checked with isset()/empty(): quiet on a missing one.
     */
    public static function providerPlainVariable(): array
    {
        return [
            'a! missing'           => ['{$a!}', [], '<?php echo isset($var["a"]); ?>', ''],
            'a is set'             => ['{$a is set}', ['a' => 0], '<?php echo isset($var["a"]); ?>', '1'],
            'a.k is empty missing' => ['{$a.k is empty}', [], '<?php echo empty($var["a"]["k"]); ?>', '1'],
            'a? missing'           => ['{$a?}', [], '<?php echo !empty($var["a"]); ?>', ''],
            'a? set'               => ['{$a?}', ['a' => 5], '<?php echo !empty($var["a"]); ?>', '1'],
            'a !: missing'         => ['{$a !: "d"}', [], '<?php echo (isset($var["a"]) ? $var["a"] : ("d")); ?>', 'd'],
            'a ?: missing'         => ['{$a ?: "d"}', [], '<?php echo (empty($var["a"]) ? ("d") : $var["a"]); ?>', 'd'],
            'a ! : missing'        => ['{$a ! "y" : "n"}', [], '<?php echo (isset($var["a"]) ? "y" : "n"); ?>', 'n'],
            'o->p is set'          => ['{$o->p is set}', [], '<?php echo isset($var["o"]->p); ?>', ''],
            'av is set'            => ['{$.av.u is set}', [], '<?php echo isset($var["w"]["u"]); ?>', ''],
            'av ?:'                => ['{$.av.u ?: "d"}', [], '<?php echo (empty($var["w"]["u"]) ? ("d") : $var["w"]["u"]); ?>', 'd'],
        ];
    }

    /**
     * @dataProvider providerPlainVariable
     */
    public function testPlainVariable(string $code, array $vars, string $php, string $expected)
    {
        $tpl = $this->fenomWith(0)->compileCode($code, 'check.tpl');
        $this->assertSame($php, preg_replace('/\s+/', ' ', $tpl->getBody()));
        $errors = [];
        set_error_handler(function ($errno, $message) use (&$errors) {
            $errors[] = $message;
            return true;
        });
        try {
            $out = $tpl->fetch($vars);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $errors, "PHP errors in $code");
        $this->assertSame($expected, $out);
    }

    /**
     * A variable after a unary operator is not a variable: it cannot be assigned to.
     */
    public static function providerUnaryAssignment(): array
    {
        return [
            '-a ='       => ['{-$a = 5}'],
            '!a ='       => ['{!$a = 5}'],
            '~a ='       => ['{~$a = 5}'],
            '-a +='      => ['{-$a += 5}'],
            '-a ??='     => ['{-$a ??= 5}'],
            '-a ~='      => ['{-$a ~= "x"}'],
            '-a[] ='     => ['{-$a[] = 5}'],
            '-a.k ='     => ['{-$a.k = 5}'],
            '-av ='      => ['{-$.av.u = 5}'],
            'for -i'     => ['{for -$i = 1 to=3}{$i}{/for}'],
            'for !i'     => ['{for !$i = 1 to=3}{$i}{/for}'],
        ];
    }

    /**
     * @dataProvider providerUnaryAssignment
     */
    public function testUnaryAssignmentIsCompileError(string $code)
    {
        foreach ([0, pbFenom::FORCE_VERIFY] as $options) {
            try {
                $this->fenomWith($options)->compileCode($code, 'check.tpl');
                $this->fail("$code must be a CompileException, options $options");
            } catch (CompileException $e) {
                $this->assertStringStartsWith('Unexpected token', $e->getMessage(), $code);
            }
        }
    }

    /**
     * The way to write what `{-$a = 5}` meant, and the assignments that never changed.
     */
    public function testAssignmentStillWorks()
    {
        $fenom = $this->fenomWith(0);
        $this->assertSame('-5|5', $fenom->compileCode('{-($a = 5)}|{$a}')->fetch([]));
        $this->assertSame('|5', $fenom->compileCode('{!($a = 5)}|{$a}')->fetch([]));
        $this->assertSame('5|-5', $fenom->compileCode('{$a = 5}|{$b = -$a}')->fetch([]));
        $this->assertSame('6', $fenom->compileCode('{set $a = 1}{$a += 5}')->fetch([]));
        $this->assertSame('1,2,3,', $fenom->compileCode('{for $i = 1 to=3}{$i},{/for}')->fetch([]));
        $this->assertSame('-4', $fenom->compileCode('{set $.av.u = 4}{-$w.u}')->fetch([]));
    }
}
