<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\SecurityException;

/**
 * DENY_METHODS used to be checked only when a chain started at a template variable:
 * {$o->run()} was refused, while {mk()->run()} — a chain starting at a function,
 * modifier or static method — reached Template::parseChain() unchecked and ran.
 */
class DenyMethodsChainTest extends TestCase
{
    private const SANDBOX = pbFenom::DENY_ACCESSOR | pbFenom::DENY_METHODS
        | pbFenom::DENY_NATIVE_FUNCS | pbFenom::DENY_PHP_CALLS | pbFenom::DENY_STATICS;

    public function setUp(): void
    {
        parent::setUp();
        // a string callback compiles to a direct call, a closure to call_user_func_array()
        $this->fenom->addModifier('mk', DenyMethodsChainProbe::class . '::make');
        $this->fenom->addModifier('obj', fn() => new DenyMethodsChainProbe());
    }

    public static function providerMethodCalls(): array
    {
        return array(
            'function'              => array('{mk()->run()}', 'run'),
            'closure modifier'      => array('{obj()->run()}', 'run'),
            'static method'         => array('{pbFenom\DenyMethodsChainProbe::make()->run()}', 'run'),
            'after property'        => array('{mk()->prop->run()}', 'run'),
            'after two properties'  => array('{mk()->prop->prop->run()}', 'run'),
            'method after method'   => array('{mk()->self()->run()}', 'run'),
            'invoke the result'     => array('{mk()()}', 'invoked'),
            'inside set'            => array('{set $z = mk()->run()}{$z}', 'run'),
            'inside if'             => array('{if mk()->run()}y{/if}', 'y'),
            'inside array key'      => array('{set $a = ["run" => 1]}{$a[mk()->run()]}', '1'),
        );
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallIsDeniedWhateverStartsTheChain(string $code)
    {
        $this->execError($code, SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS);
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallIsDeniedUnderFullSandbox(string $code)
    {
        if (str_contains($code, '::')) {
            // DENY_STATICS refuses the static call first, which is the same outcome
            $this->execError($code, SecurityException::class, 'Static methods are disabled', self::SANDBOX);
            return;
        }
        $this->execError($code, SecurityException::class, 'Forbidden to call methods', self::SANDBOX);
    }

    /**
     * Brackets and dots after a chain go through parseVariable(), which stops at "(";
     * the call that follows must still be caught. Compile-only: the probe is not an array.
     */
    public function testMethodCallAfterArrayAccessInChainIsDenied()
    {
        $this->execError('{mk()->prop[0]->run()}', SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS);
        $this->execError('{mk()->prop.x->run()}', SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS);
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallsStillWorkWithoutDenyMethods(string $code, string $result)
    {
        $this->exec($code, array(), $result);
    }

    public static function providerPropertyReads(): array
    {
        return array(
            array('{mk()->prop}', 'probe'),
            array('{mk()->prop->prop->word}', 'probe'),
            array('{obj()->word}', 'probe'),
            array('{set $w = mk()->prop->word}{$w}', 'probe'),
        );
    }

    /**
     * @dataProvider providerPropertyReads
     */
    public function testPropertyReadsStayAllowed(string $code, string $result)
    {
        $this->exec($code, array(), $result);
        $this->exec($code, array(), $result, pbFenom::DENY_METHODS);
        $this->exec($code, array(), $result, self::SANDBOX);
    }

    public function testVariableChainIsStillDenied()
    {
        $this->execError('{$o->run()}', SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS);
    }
}

class DenyMethodsChainProbe
{
    public string $word = 'probe';
    public DenyMethodsChainProbe $prop;

    public function __construct()
    {
        $this->prop = $this;
    }

    public static function make(): self
    {
        return new self();
    }

    public function self(): self
    {
        return $this;
    }

    public function run(): string
    {
        return 'run';
    }

    public function __invoke(): string
    {
        return 'invoked';
    }

    public function __toString(): string
    {
        return $this->word;
    }
}
