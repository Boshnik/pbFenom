<?php

namespace pbFenom;

use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;

/**
 * {$.php.X()} / {$.call.X()}: Accessor::call() ran is_callable() before any policy
 * check. For a Class::method name that triggers the autoloader, so a template refused
 * by DENY_PHP_CALLS, the DENY_NATIVE_FUNCS whitelist or a call filter could still make
 * the host load classes and learn from the error which of them exist.
 *
 * Now every policy is checked first; only a call they all allow reaches is_callable(),
 * and only then is a missing callable reported as such.
 */
class PhpCallOrderTest extends TestCase
{
    /** @var string[] class names the autoloader was asked for */
    private array $autoloaded = [];

    private ?\Closure $autoloader = null;

    private string $sandbox = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->autoloaded = [];
        $this->autoloader = function (string $class): void {
            $this->autoloaded[] = $class;
        };
        spl_autoload_register($this->autoloader);
    }

    public function tearDown(): void
    {
        if ($this->autoloader) {
            spl_autoload_unregister($this->autoloader);
        }
        if ($this->sandbox !== '') {
            Provider::rm($this->sandbox);
        }
        parent::tearDown();
    }

    private function auditLoads(): array
    {
        return array_values(array_filter(
            $this->autoloaded,
            static fn(string $class): bool => str_contains($class, 'NonExistentAudit')
        ));
    }

    /**
     * @return \Throwable the exception compiling $code threw
     */
    private function compileFails(\pbFenom $fenom, string $code): \Throwable
    {
        try {
            $fenom->compileCode($code, 'call.tpl');
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail("$code must not compile");
    }

    public static function providerPhpCalls(): array
    {
        return [
            'php static'        => ['{$.php.NonExistentAuditClass::boom()}'],
            'call static'       => ['{$.call.NonExistentAuditClass::boom()}'],
            'php namespaced'    => ['{$.php.Audit.NonExistentAuditNs::boom()}'],
            'php without args'  => ['{$.php.NonExistentAuditClass::boom}'],
            'php in expression' => ['{set $x = 1 ~ $.php.NonExistentAuditClass::boom("a")}{$x}'],
        ];
    }

    /**
     * Control for the tests below: with no policy the autoloader is asked, and a
     * missing class is a plain compile error.
     *
     * @dataProvider providerPhpCalls
     */
    public function testWithoutPolicyMissingClassIsReported(string $code)
    {
        $e = $this->compileFails(\pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath()), $code);
        $this->assertSame(CompileException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('does not exists', $e->getMessage());
        $this->assertNotEmpty($this->auditLoads(), 'the autoloader is consulted when every policy allows the call');
    }

    /**
     * @dataProvider providerPhpCalls
     */
    public function testDenyPhpCallsRefusesBeforeAutoloading(string $code)
    {
        $fenom = \pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), \pbFenom::DENY_PHP_CALLS);
        $e = $this->compileFails($fenom, $code);
        $this->assertSame(SecurityException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('is disabled', $e->getMessage());
        $this->assertSame([], $this->auditLoads(), 'DENY_PHP_CALLS must refuse before is_callable()');
    }

    /**
     * DENY_PHP_CALLS requested for one template only (getTemplate($name, $options)).
     */
    public function testPerTemplateDenyPhpCallsRefusesBeforeAutoloading()
    {
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_call_order_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        file_put_contents($this->sandbox . '/tpl/t.tpl', '{$.php.NonExistentAuditClass::boom()}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        try {
            $fenom->getTemplate('t.tpl', \pbFenom::DENY_PHP_CALLS);
            $this->fail('must not compile');
        } catch (SecurityException $e) {
            $this->assertStringContainsString('is disabled', $e->getMessage());
        }
        $this->assertSame([], $this->auditLoads());
    }

    /**
     * Call filters decide by name alone: a name no filter matches is refused without
     * looking the class up.
     */
    public function testCallFilterRefusesBeforeAutoloading()
    {
        $fenom = \pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath());
        $fenom->addCallFilter('strrev');
        $e = $this->compileFails($fenom, '{$.php.NonExistentAuditClass::boom()}');
        $this->assertSame(SecurityException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('is not available by settings', $e->getMessage());
        $this->assertSame([], $this->auditLoads());
    }

    /**
     * Under DENY_NATIVE_FUNCS a function off the whitelist is a policy violation even
     * when no such function exists (it used to be "does not exists").
     */
    public function testWhitelistRefusesMissingFunctionAsPolicy()
    {
        $fenom = \pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), \pbFenom::DENY_NATIVE_FUNCS);
        $e = $this->compileFails($fenom, '{$.php.no_such_audit_function("a")}');
        $this->assertSame(SecurityException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('Callback no_such_audit_function is not allowed', $e->getMessage());

        // the same for a whitelisted name that does not exist: it passes the policy and
        // only then is reported as missing
        $fenom->addAllowedFunctions(['no_such_audit_function']);
        $e = $this->compileFails($fenom, '{$.php.no_such_audit_function("a")}');
        $this->assertSame(CompileException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('does not exists', $e->getMessage());
    }

    /**
     * DENY_NATIVE_FUNCS requested for one template only.
     */
    public function testPerTemplateWhitelistRefusesMissingFunctionAsPolicy()
    {
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_call_order_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        file_put_contents($this->sandbox . '/tpl/t.tpl', '{$.php.no_such_audit_function()}');
        $fenom = \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache');
        try {
            $fenom->getTemplate('t.tpl', \pbFenom::DENY_NATIVE_FUNCS);
            $this->fail('must not compile');
        } catch (SecurityException $e) {
            $this->assertStringContainsString('is not allowed', $e->getMessage());
        }
    }

    /**
     * Without DENY_NATIVE_FUNCS a missing function is still a typo, not a policy matter.
     */
    public function testMissingFunctionWithoutPolicyIsReported()
    {
        $e = $this->compileFails(\pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath()), '{$.php.no_such_audit_function()}');
        $this->assertSame(CompileException::class, get_class($e), $e->getMessage());
        $this->assertStringContainsString('PHP method no_such_audit_function does not exists', $e->getMessage());
    }

    /**
     * A call every policy allows keeps working.
     */
    public function testAllowedCallsStillWork()
    {
        $fenom = \pbFenom::factory(FENOM_RESOURCES . '/template', $this->getCompilePath(), \pbFenom::DENY_NATIVE_FUNCS);
        $fenom->addAllowedFunctions(['strrev']);
        $fenom->addCallFilter('strrev');
        $fenom->addCallFilter('pbFenom\*');
        $this->assertSame('cba', $fenom->compileCode('{$.php.strrev("abc")}')->fetch([]));
        $this->assertSame('ab...', $fenom->compileCode('{$.call.pbFenom.TestCase::dots("ab")}')->fetch([]));
    }
}
