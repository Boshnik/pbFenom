<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;

/**
 * The DENY_NATIVE_FUNCS whitelist ($_allowed_funcs). It used to ship `constant`, so a
 * sandboxed template read any global or class constant ({constant("MODX_CORE_PATH")})
 * with $.const, $.env and Class::CONST all refused, and there was no way to take a
 * function off the list: only addAllowedFunctions() existed.
 */
class AllowedFunctionsTest extends TestCase
{
    private const DEFAULTS = array(
        'count', 'explode', 'gettype', 'implode', 'ip2long', 'is_array', 'is_double',
        'is_int', 'is_numeric', 'is_object', 'is_string', 'json_decode', 'json_encode',
        'long2ip', 'nl2br', 'strip_tags', 'strtotime',
    );

    private string $sandbox = '';

    public function tearDown(): void
    {
        if ($this->sandbox !== '') {
            Provider::rm($this->sandbox);
        }
        parent::tearDown();
    }

    private function compileError(string $code, string $class, string $message): void
    {
        try {
            $this->fenom->compileCode($code, 'allowed.tpl');
        } catch (\Throwable $e) {
            $this->assertSame($class, get_class($e), "Exception $code: " . $e->getMessage());
            $this->assertStringStartsWith($message, $e->getMessage());
            return;
        }
        $this->fail("Code $code must be refused");
    }

    public static function providerRestrictedModes(): array
    {
        return array(
            'sandbox'           => array(array('sandbox' => true)),
            'deny native funcs' => array(pbFenom::DENY_NATIVE_FUNCS),
        );
    }

    /* ------------------------------------------------------------------ constant() */

    public function testConstantIsNotAllowedByDefault()
    {
        $this->assertNotContains('constant', $this->fenom->getAllowedFunctions());
    }

    /**
     * @dataProvider providerRestrictedModes
     */
    public function testConstantIsRefused(int|array $options)
    {
        $this->fenom->setOptions($options);
        $this->compileError('{constant("PHP_VERSION")}', CompileException::class, 'Function constant not found');
        $this->compileError('{constant("pbFenom::VERSION")}', CompileException::class, 'Function constant not found');
        // the whitelist governs a function used as a modifier too
        $this->compileError('{"PHP_VERSION"|constant}', CompileException::class, 'Modifier constant not found');
    }

    /**
     * {$.php} obeys the same whitelist once DENY_PHP_CALLS is off.
     */
    public function testConstantIsRefusedThroughPhpAccessor()
    {
        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->compileError('{$.php.constant("PHP_VERSION")}', SecurityException::class, 'Callback constant is not allowed');
    }

    /**
     * @dataProvider providerRestrictedModes
     */
    public function testAddAllowedFunctionsBringsConstantBack(int|array $options)
    {
        $this->fenom->setOptions($options);
        $this->fenom->addAllowedFunctions(array('constant'));
        $this->assertSame(PHP_VERSION, $this->fenom->compileCode('{constant("PHP_VERSION")}')->fetch(array()));
        $this->assertSame(pbFenom::VERSION, $this->fenom->compileCode('{constant("pbFenom::VERSION")}')->fetch(array()));
    }

    /**
     * Without DENY_NATIVE_FUNCS every existing PHP function is callable, constant() too:
     * the whitelist only matters while the option is on.
     */
    public function testConstantStillWorksWithoutRestrictions()
    {
        $this->assertSame(PHP_VERSION, $this->fenom->compileCode('{constant("PHP_VERSION")}')->fetch(array()));
    }

    /* ------------------------------------------------------------------ getAllowedFunctions() */

    public function testGetAllowedFunctionsReturnsTheSortedDefaults()
    {
        $this->assertSame(self::DEFAULTS, $this->fenom->getAllowedFunctions());
    }

    public function testGetAllowedFunctionsIsSortedAfterAdding()
    {
        $this->fenom->addAllowedFunctions(array('zlib_encode', 'abs', 'count'));
        $list = $this->fenom->getAllowedFunctions();
        $expected = array_merge(self::DEFAULTS, array('abs', 'zlib_encode'));
        sort($expected, SORT_STRING);
        $this->assertSame($expected, $list);
        $this->assertTrue(array_is_list($list));
        $this->assertContainsOnly('string', $list);
    }

    /* ------------------------------------------------------------------ setAllowedFunctions() */

    public function testSetAllowedFunctionsReplacesTheList()
    {
        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->assertSame($this->fenom, $this->fenom->setAllowedFunctions(array('count')));
        $this->assertSame(array('count'), $this->fenom->getAllowedFunctions());

        $this->assertSame('2', $this->fenom->compileCode('{count($l)}')->fetch(array('l' => array(1, 2))));
        $this->compileError('{json_encode($l)}', CompileException::class, 'Function json_encode not found');
        $this->compileError('{strtotime("now")}', CompileException::class, 'Function strtotime not found');
    }

    public function testSetAllowedFunctionsNormalisesKeys()
    {
        $this->fenom->setAllowedFunctions(array('x' => 'strrev', 5 => 'count', 'strrev'));
        $this->assertSame(array('count', 'strrev'), $this->fenom->getAllowedFunctions());

        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->assertSame('cba', $this->fenom->compileCode('{strrev("abc")}')->fetch(array()));
    }

    public function testSetAllowedFunctionsAcceptsAnEmptyList()
    {
        $this->fenom->setAllowedFunctions(array());
        $this->assertSame(array(), $this->fenom->getAllowedFunctions());

        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->compileError('{count($l)}', CompileException::class, 'Function count not found');
    }

    public static function providerNotStrings(): array
    {
        return array(
            'int'    => array(array('count', 1)),
            'null'   => array(array(null)),
            'array'  => array(array(array('count'))),
            'object' => array(array(new \stdClass())),
        );
    }

    /**
     * @dataProvider providerNotStrings
     */
    public function testSetAllowedFunctionsRejectsNotStrings(array $funcs)
    {
        try {
            $this->fenom->setAllowedFunctions($funcs);
            $this->fail('setAllowedFunctions() must reject a name that is not a string');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('Function names must be strings', $e->getMessage());
        }
        // nothing is changed by a rejected call
        $this->assertSame(self::DEFAULTS, $this->fenom->getAllowedFunctions());
    }

    /* ------------------------------------------------------------------ removeAllowedFunctions() */

    public function testRemoveAllowedFunctionsRemovesOnlyTheNamedOnes()
    {
        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->assertSame($this->fenom, $this->fenom->removeAllowedFunctions(array('json_decode')));
        $this->assertSame(array_values(array_diff(self::DEFAULTS, array('json_decode'))), $this->fenom->getAllowedFunctions());

        $this->compileError('{json_decode("[1]")}', CompileException::class, 'Function json_decode not found');
        $this->assertSame('[1]', $this->fenom->compileCode('{json_encode($l)}')->fetch(array('l' => array(1))));
    }

    public function testRemovingAnUnknownFunctionIsANoOp()
    {
        $this->fenom->removeAllowedFunctions(array('no_such_function', 'strrev'));
        $this->assertSame(self::DEFAULTS, $this->fenom->getAllowedFunctions());
    }

    public function testRemoveAllowedFunctionsUndoesAdd()
    {
        $this->fenom->setOptions(pbFenom::DENY_NATIVE_FUNCS);
        $this->fenom->addAllowedFunctions(array('constant'));
        $this->fenom->removeAllowedFunctions(array('constant'));
        $this->compileError('{constant("PHP_VERSION")}', CompileException::class, 'Function constant not found');
    }

    /**
     * @dataProvider providerNotStrings
     */
    public function testRemoveAllowedFunctionsRejectsNotStrings(array $funcs)
    {
        try {
            $this->fenom->removeAllowedFunctions($funcs);
            $this->fail('removeAllowedFunctions() must reject a name that is not a string');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('Function names must be strings', $e->getMessage());
        }
        $this->assertSame(self::DEFAULTS, $this->fenom->getAllowedFunctions());
    }

    /* ------------------------------------------------------------------ cache signature */

    private function freshFenom(): \pbFenom
    {
        return \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', pbFenom::DENY_NATIVE_FUNCS);
    }

    public static function providerWhitelistChanges(): array
    {
        return array(
            'setAllowedFunctions'    => array(fn(\pbFenom $f) => $f->setAllowedFunctions(array('count'))),
            'removeAllowedFunctions' => array(fn(\pbFenom $f) => $f->removeAllowedFunctions(array('json_encode'))),
            'addAllowedFunctions'    => array(fn(\pbFenom $f) => $f->addAllowedFunctions(array('constant'))),
        );
    }

    /**
     * @dataProvider providerWhitelistChanges
     */
    public function testWhitelistChangesResetTheSignature(\Closure $change)
    {
        $f = CustomFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath());
        $before = $f->getSignature();
        $change($f);
        $this->assertNotSame($before, $f->getSignature());

        // an identically configured instance gets the same signature
        $other = CustomFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath());
        $this->assertSame($f->getSignature(), $change($other)->getSignature());
    }

    public function testGetAllowedFunctionsKeepsTheSignature()
    {
        $before = $this->fenom->getSignature();
        $this->fenom->getAllowedFunctions();
        $this->assertSame($before, $this->fenom->getSignature());
    }

    /**
     * The signature follows the list, not the calls that built it.
     */
    public function testTheSameListGivesTheSameSignature()
    {
        $base = $this->fenom->getSignature();
        $this->fenom->setAllowedFunctions(array_reverse(self::DEFAULTS));
        $this->assertSame($base, $this->fenom->getSignature());

        $this->fenom->removeAllowedFunctions(array('count'))->addAllowedFunctions(array('count'));
        $this->assertSame($base, $this->fenom->getSignature());
    }

    /**
     * The whitelist is checked at compile time only: an instance with a shorter list
     * must not run an artifact compiled by a neighbour that allows more, in a shared
     * compile directory, whichever of them compiles first.
     *
     * @dataProvider providerWhitelistChanges
     */
    public function testInstancesWithDifferentWhitelistsDoNotShareArtifacts(\Closure $change)
    {
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_allowed_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        file_put_contents($this->sandbox . '/tpl/enc.tpl', '{json_encode($l)}');
        file_put_contents($this->sandbox . '/tpl/const.tpl', '{constant("PHP_VERSION")}');

        $default = $this->freshFenom();
        $changed = $change($this->freshFenom());
        $this->assertNotSame($default->getSignature(), $changed->getSignature());

        // json_encode: allowed by default, gone after set(['count']) and remove(['json_encode'])
        $encAllowed = in_array('json_encode', $changed->getAllowedFunctions(), true);
        $this->assertSame('[1]', $default->fetch('enc.tpl', array('l' => array(1))));
        $this->assertFetch($changed, 'enc.tpl', $encAllowed ? '[1]' : null);

        // constant: refused by default, allowed after add(['constant']) — compiled by the
        // permissive instance first, then requested by the default one
        $constAllowed = in_array('constant', $changed->getAllowedFunctions(), true);
        $this->assertFetch($changed, 'const.tpl', $constAllowed ? PHP_VERSION : null);
        $this->assertFetch($default, 'const.tpl', null);
    }

    private function assertFetch(\pbFenom $fenom, string $name, ?string $expected): void
    {
        try {
            $result = $fenom->fetch($name, array('l' => array(1)));
        } catch (CompileException $e) {
            $this->assertNull($expected, "$name must compile: " . $e->getMessage());
            $this->assertStringContainsString('not found', $e->getMessage());
            return;
        }
        $this->assertSame($expected, $result, "$name must be refused");
    }

    /* ------------------------------------------------------------------ tests (`is`) */

    /**
     * `is const` (defined()) and `is callable` (is_callable()) are tests, not functions:
     * the whitelist does not cover them, and their semantics stay as they are (both may
     * trigger the autoloader). Documented as a sandbox limitation, see T18.
     */
    public function testIsConstAndIsCallableAreNotGovernedByTheWhitelist()
    {
        $this->fenom->setOptions(array('sandbox' => true));
        $this->fenom->setAllowedFunctions(array());
        $this->assertSame(
            'yes|no',
            $this->fenom->compileCode("{if 'pbFenom::VERSION' is const}yes{/if}|{if 'NO_SUCH_CONST_T02' is const}yes{else}no{/if}")->fetch(array())
        );
        $this->assertSame(
            'yes|no',
            $this->fenom->compileCode('{if $c is callable}yes{/if}|{if $n is callable}yes{else}no{/if}')
                ->fetch(array('c' => 'strlen', 'n' => 'no_such_function_t02'))
        );
    }
}
