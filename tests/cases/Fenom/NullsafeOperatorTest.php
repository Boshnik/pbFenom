<?php

namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\SecurityException;

/**
 * The PHP 8 nullsafe operator ?-> in templates: {$user?->profile?->name}.
 *
 * A method call through ?-> answers to DENY_METHODS wherever the chain starts, like ->
 * does since 1.2.0 (DenyMethodsChainTest). PHP refuses ?-> in a write context when it
 * compiles the code ("Can't use nullsafe operator in write context" is a fatal error,
 * not an exception), so every write through ?-> must be a CompileException before any
 * PHP is generated, and every read must compile to valid PHP in every mode.
 */
class NullsafeOperatorTest extends TestCase
{
    private const SANDBOX = pbFenom::DENY_ACCESSOR | pbFenom::DENY_METHODS
        | pbFenom::DENY_NATIVE_FUNCS | pbFenom::DENY_PHP_CALLS | pbFenom::DENY_STATICS;

    private const WRITE = "Can't use the nullsafe operator ?-> in write context";

    public function setUp(): void
    {
        parent::setUp();
        // a string callback compiles to a direct call, a closure to call_user_func_array()
        $this->fenom->addModifier('mk', NullsafeProbe::class . '::make');
        $this->fenom->addModifier('none', NullsafeProbe::class . '::none');
        $this->fenom->addModifier('obj', fn() => new NullsafeProbe());
        $this->fenom->addAccessorSmart('probe', '\\' . NullsafeProbe::class . '::make()', pbFenom::ACCESSOR_VAR);
        $this->fenom->addAccessorSmart('mkcall', '\\' . NullsafeProbe::class . '::make', pbFenom::ACCESSOR_CALL);
    }

    private static function vars(): array
    {
        return array(
            'o'    => new NullsafeProbe(),
            'n'    => null,
            'list' => array(new NullsafeProbe()),
            'map'  => array('probe' => 'P', 'run' => 'R'),
        );
    }

    // --- acceptance -------------------------------------------------------------------

    public function testPropertyChain()
    {
        $profile       = new \stdClass();
        $profile->name = 'Ann';
        $user          = new \stdClass();
        $user->profile = $profile;
        $empty          = new \stdClass();
        $empty->profile = null;

        foreach (array(0, pbFenom::FORCE_VERIFY, pbFenom::DENY_METHODS, self::SANDBOX) as $options) {
            $this->exec('{$user?->profile?->name}', array('user' => null), '', $options);
            $this->exec('{$user?->profile?->name}', array('user' => $empty), '', $options);
            $this->exec('{$user?->profile?->name}', array('user' => $user), 'Ann', $options);
            $this->exec('{$user?->name ?? "guest"}', array('user' => null), 'guest', $options);
            $this->exec('{$user?->profile?->name ?? "guest"}', array('user' => $empty), 'guest', $options);
            $this->exec('{$user?->profile?->name ?? "guest"}', array('user' => $user), 'Ann', $options);
        }
    }

    public function testMethodCallsWithoutDenyMethods()
    {
        $this->exec('{$o?->getName()}', self::vars(), 'probe');
        $this->exec('{$n?->getName()}', self::vars(), '');
        $this->exec('{mk()?->getName()}', self::vars(), 'probe');
        $this->exec('{none()?->getName()}', self::vars(), '');
        $this->exec('{none()?->prop?->getName()}', self::vars(), '');
        $this->exec('{$o?->getName() ?? "x"}', self::vars(), 'probe');
        $this->exec('{$n?->getName() ?? "x"}', self::vars(), 'x');
        $this->exec('{$o?->getName(" ")}', self::vars(), 'probe ');
        $this->exec('{$o?->getName()|upper}', self::vars(), 'PROBE');
        // the right side of ?-> is not evaluated on null, arguments included
        $this->exec('{$n?->getName(mk()->count())}{mk()->counter()}', self::vars(), '0');
    }

    // --- DENY_METHODS -----------------------------------------------------------------

    public static function providerMethodCalls(): array
    {
        return array(
            'variable'                  => array('{$o?->run()}', 'run'),
            'variable, after property'  => array('{$o?->prop?->run()}', 'run'),
            'variable, -> then ?->'     => array('{$o->prop?->run()}', 'run'),
            'variable, ?-> then ->'     => array('{$o?->prop->run()}', 'run'),
            'variable, after method'    => array('{$o?->self()?->run()}', 'run'),
            'variable, after ->method'  => array('{$o->self()?->run()}', 'run'),
            'variable, invoke result'   => array('{$o?->self()()}', 'invoked'),
            'after brackets'            => array('{$list[0]?->run()}', 'run'),
            'after dot'                 => array('{$list.0?->run()}', 'run'),
            'after nested brackets'     => array('{$o?->items[0]?->run()}', 'run'),
            'function'                  => array('{mk()?->run()}', 'run'),
            'closure modifier'          => array('{obj()?->run()}', 'run'),
            'static method'             => array('{pbFenom\NullsafeProbe::make()?->run()}', 'run'),
            'function, after property'  => array('{mk()?->prop?->run()}', 'run'),
            'function, -> then ?->'     => array('{mk()->prop?->run()}', 'run'),
            'function, ?-> then ->'     => array('{mk()?->prop->run()}', 'run'),
            'function, after method'    => array('{mk()?->self()?->run()}', 'run'),
            'function, invoke result'   => array('{mk()?->self()()}', 'invoked'),
            'function, after brackets'  => array('{mk()?->items[0]?->run()}', 'run'),
            'function, after dot'       => array('{mk()?->items.0?->run()}', 'run'),
            'accessor'                  => array('{$.probe?->run()}', 'run'),
            'accessor, after property'  => array('{$.probe?->prop?->run()}', 'run'),
            'accessor, -> then ?->'     => array('{$.probe->prop?->run()}', 'run'),
            'accessor, ?-> then ->'     => array('{$.probe?->prop->run()}', 'run'),
            'accessor, after brackets'  => array('{$.probe?->items[0]?->run()}', 'run'),
            'call accessor'             => array('{$.mkcall()?->run()}', 'run'),
            'call accessor, property'   => array('{$.mkcall()?->prop?->run()}', 'run'),
            'inside set'                => array('{set $z = $o?->run()}{$z}', 'run'),
            'inside add'                => array('{add $z = $o?->run()}{$z}', 'run'),
            'inside if'                 => array('{if $o?->run()}y{/if}', 'y'),
            'inside array key'          => array('{$map[$o?->run()]}', 'R'),
            'inside function argument'  => array('{append($o?->run())}', 'run'),
            'inside modifier argument'  => array('{"x"|replace:"x":$o?->run()}', 'run'),
            'inside string'             => array('{"<{$o?->run()}>"}', '<run>'),
            'inside foreach'            => array('{foreach $o?->listing() as $v}{$v}{/foreach}', 'ab'),
            'with ??'                   => array('{$o?->run() ?? "x"}', 'run'),
            'with ?:'                   => array('{$o?->run() ?: "x"}', 'run'),
            'as a condition'            => array('{$o?->run() ? "y" : "n"}', 'y'),
            'with a modifier'           => array('{$o?->run()|upper}', 'RUN'),
            'concatenated'              => array('{"x" ~ $o?->run()}', 'xrun'),
            'with is'                   => array('{if $o?->run() is string}y{/if}', 'y'),
            'with in'                   => array('{if $o?->run() in ["run"]}y{/if}', 'y'),
        );
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallIsDenied(string $code)
    {
        $this->execError($code, SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS);
        $this->execError($code, SecurityException::class, 'Forbidden to call methods', pbFenom::DENY_METHODS | pbFenom::FORCE_VERIFY);
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallIsDeniedUnderSandbox(string $code)
    {
        $this->fenom->allowAccessors(array('probe', 'mkcall'));
        // DENY_STATICS refuses a static call first, which is the same outcome
        $message = str_contains($code, '::') ? 'Static methods are disabled' : 'Forbidden to call methods';
        $this->execError($code, SecurityException::class, $message, self::SANDBOX);
        $this->execError($code, SecurityException::class, $message, pbFenom::SANDBOX);
    }

    public function testAccessorStaysDisabledUnderSandbox()
    {
        $this->execError('{$.probe?->run()}', SecurityException::class, 'Accessor $.probe is disabled', self::SANDBOX);
        $this->execError('{$.probe?->word}', SecurityException::class, 'Accessor $.probe is disabled', self::SANDBOX);
    }

    /**
     * @dataProvider providerMethodCalls
     */
    public function testMethodCallsWorkWithoutDenyMethods(string $code, string $result)
    {
        $this->exec($code, self::vars(), $result);
        $this->exec($code, self::vars(), $result, pbFenom::FORCE_VERIFY);
    }

    /**
     * The same calls on null: the nullsafe operator skips them and the rest of the chain.
     */
    public function testMethodCallsOnNull()
    {
        $vars = array('o' => null, 'list' => array(null));
        $this->exec('{$o?->run()}', $vars, '');
        $this->exec('{$o?->prop?->run()}', $vars, '');
        $this->exec('{$o?->prop->run()}', $vars, '');
        $this->exec('{$o?->self()?->self()->run()}', $vars, '');
        $this->exec('{$list[0]?->run()}', $vars, '');
        $this->exec('{$o?->run() ?? "x"}', $vars, 'x');
        $this->exec('{foreach $o?->listing() as $v}{$v}{foreachelse}none{/foreach}', $vars, 'none');
    }

    public static function providerPropertyReads(): array
    {
        return array(
            array('{$o?->word}', 'probe'),
            array('{$o?->prop?->prop?->word}', 'probe'),
            array('{$o->prop?->word}', 'probe'),
            array('{$o?->prop->word}', 'probe'),
            array('{$n?->word}', ''),
            array('{$n?->prop->word}', ''),
            array('{$list[0]?->word}', 'probe'),
            array('{$list.0?->prop?->word}', 'probe'),
            array('{mk()?->word}', 'probe'),
            array('{mk()?->prop?->word}', 'probe'),
            array('{mk()->prop?->word}', 'probe'),
            array('{obj()?->word}', 'probe'),
            array('{none()?->word}', ''),
            array('{none()?->prop->word}', ''),
            array('{mk()?->items[0]?->word}', 'probe'),
            array('{mk()?->items.0?->word}', 'probe'),
            array('{$.probe?->word}', 'probe'),
            array('{$.probe?->prop?->word}', 'probe'),
            array('{$.probe->prop?->word}', 'probe'),
            array('{set $w = mk()?->prop?->word}{$w}', 'probe'),
            array('{set $w = $o?->prop?->word}{$w}', 'probe'),
            array('{$map[$o?->word]}', 'P'),
        );
    }

    /**
     * @dataProvider providerPropertyReads
     */
    public function testPropertyReadsStayAllowed(string $code, string $result)
    {
        $this->exec($code, self::vars(), $result);
        $this->exec($code, self::vars(), $result, pbFenom::FORCE_VERIFY);
        $this->exec($code, self::vars(), $result, pbFenom::DENY_METHODS);
        $this->fenom->allowAccessors(array('probe'));
        $this->exec($code, self::vars(), $result, self::SANDBOX);
    }

    // --- reads in checks: valid PHP in every mode -------------------------------------

    public static function providerChecks(): array
    {
        // [code, output when $a is null, output when $a->b is set, output when $a->b is null]
        return array(
            'plain'          => array('{$a?->b}', '', 'v', ''),
            'deep'           => array('{$a?->c?->b}', '', 'v', ''),
            'if'             => array('{if $a?->b}y{else}n{/if}', 'n', 'y', 'n'),
            'if not'         => array('{if !$a?->b}y{else}n{/if}', 'y', 'n', 'y'),
            'elseif'         => array('{if 0}{elseif $a?->b}y{else}n{/if}', 'n', 'y', 'n'),
            'if and'         => array('{if 1 && $a?->b}y{else}n{/if}', 'n', 'y', 'n'),
            '??'             => array('{$a?->b ?? "x"}', 'x', 'v', 'x'),
            '?? chain'       => array('{$a?->b ?? $a?->c?->b ?? "x"}', 'x', 'v', 'x'),
            '?:'             => array('{$a?->b ?: "x"}', 'x', 'v', 'x'),
            '!:'             => array('{$a?->b !: "x"}', 'x', 'v', 'x'),
            'ternary'        => array('{$a?->b ? "y" : "n"}', 'n', 'y', 'n'),
            'ternary !'      => array('{$a?->b ! "y" : "n"}', 'n', 'y', 'n'),
            'check ?'        => array('{if $a?->b?}y{else}n{/if}', 'n', 'y', 'n'),
            'check !'        => array('{if $a?->b!}y{else}n{/if}', 'n', 'y', 'n'),
            'check ? and'    => array('{if 1 && $a?->b?}y{else}n{/if}', 'n', 'y', 'n'),
            'is set'         => array('{if $a?->b is set}y{else}n{/if}', 'n', 'y', 'n'),
            'is not set'     => array('{if $a?->b is not set}y{else}n{/if}', 'y', 'n', 'y'),
            'is empty'       => array('{if $a?->b is empty}y{else}n{/if}', 'y', 'n', 'y'),
            'is string'      => array('{if $a?->b is string}y{else}n{/if}', 'n', 'y', 'n'),
            'is null'        => array('{if $a?->b is null}y{else}n{/if}', 'y', 'n', 'y'),
            'isset()'        => array('{if isset($a?->b)}y{else}n{/if}', 'n', 'y', 'n'),
            'empty()'        => array('{if empty($a?->c?->b)}y{else}n{/if}', 'y', 'n', 'y'),
            'in'             => array('{if $a?->b in ["v"]}y{else}n{/if}', 'n', 'y', 'n'),
            'compare'        => array('{if $a?->b == "v"}y{else}n{/if}', 'n', 'y', 'n'),
            'math'           => array('{$a?->n + 1}', '1', '3', '1'),
            'unary minus'    => array('{-$a?->n}', '0', '-2', '0'),
            'concat'         => array('{"<" ~ $a?->b ~ ">"}', '<>', '<v>', '<>'),
            'modifier'       => array('{$a?->b|upper}', '', 'V', ''),
            'modifier arg'   => array('{"<"|append:$a?->b}', '<', '<v', '<'),
            'array key'      => array('{$m[$a?->b ?? "x"]}', 'X', 'V', 'X'),
            'in a string'    => array('{"<{$a?->b}>"}', '<>', '<v>', '<>'),
            'dot after'      => array('{$a?->list.0 ?? "-"}', '-', 'l', '-'),
            'brackets after' => array('{$a?->list[0] ?? "-"}', '-', 'l', '-'),
            'brackets, ?:'   => array('{$a?->list[0] ?: "-"}', '-', 'l', '-'),
            'set'            => array('{set $x = $a?->b}{$x}', '', 'v', ''),
            'set ??'         => array('{set $x = $a?->b ?? "x"}{$x}', 'x', 'v', 'x'),
            'set capture'    => array('{set $x}{$a?->b}{/set}{$x}', '', 'v', ''),
            'foreach'        => array('{foreach $a?->list as $v}{$v}{foreachelse}-{/foreach}', '-', 'l', '-'),
            'foreach ??'     => array('{foreach $a?->list ?? [] as $v}{$v}{foreachelse}-{/foreach}', '-', 'l', '-'),
            'for'            => array('{for $i = 1 to=$a?->n}{$i}{/for}', '', '12', ''),
            'switch'         => array('{switch $a?->b}{case "v"}y{default}n{/switch}', 'n', 'y', 'n'),
            'include param'  => array('{$.fetch("nullsafe_inc.tpl", ["p" => $a?->b])}', '[]', '[v]', '[]'),
        );
    }

    /**
     * {for $i = …} does not compile under FORCE_VERIFY at all, ?-> or not ("Unexpected
     * token '='": the counter is read through isset() and stops being a variable).
     */
    private static function isForUnderForceVerify(string $code): bool
    {
        return str_starts_with($code, '{for $i ');
    }

    private static function checkVars(?object $a): array
    {
        return array('a' => $a, 'm' => array('x' => 'X', 'v' => 'V'));
    }

    private static function filled(): \stdClass
    {
        $a       = new \stdClass();
        $a->b    = 'v';
        $a->n    = 2;
        $a->list = array('l');
        $a->c    = $a;
        return $a;
    }

    private static function hollow(): \stdClass
    {
        $a       = new \stdClass();
        $a->b    = null;
        $a->n    = null;
        $a->list = null;
        $a->c    = null;
        return $a;
    }

    /**
     * @dataProvider providerChecks
     */
    public function testReadsCompileToValidPhp(string $code, string $null, string $set, string $unset)
    {
        $this->tpl('nullsafe_inc.tpl', '[{$p}]');
        foreach (array(0, pbFenom::FORCE_VERIFY, pbFenom::DENY_METHODS, pbFenom::FORCE_VERIFY | pbFenom::DENY_METHODS) as $options) {
            if (($options & pbFenom::FORCE_VERIFY) && self::isForUnderForceVerify($code)) {
                continue;
            }
            $this->exec($code, self::checkVars(null), $null, $options);
            $this->exec($code, self::checkVars(self::filled()), $set, $options);
            $this->exec($code, self::checkVars(self::hollow()), $unset, $options);
        }
    }

    /**
     * The same through a file and the compile directory, where a ParseError would be
     * cached with the template.
     *
     * @dataProvider providerChecks
     */
    public function testReadsThroughTheCompileDirectory(string $code, string $null, string $set, string $unset)
    {
        $this->tpl('nullsafe_inc.tpl', '[{$p}]');
        $this->tpl('nullsafe_read.tpl', $code);
        foreach (array(0, pbFenom::FORCE_VERIFY) as $options) {
            if (($options & pbFenom::FORCE_VERIFY) && self::isForUnderForceVerify($code)) {
                continue;
            }
            $this->fenom->setOptions($options);
            $this->assertSame($null, $this->fenom->fetch('nullsafe_read.tpl', self::checkVars(null)));
            $this->assertSame($set, $this->fenom->fetch('nullsafe_read.tpl', self::checkVars(self::filled())));
            $this->assertSame($unset, $this->fenom->fetch('nullsafe_read.tpl', self::checkVars(self::hollow())));
        }
    }

    /**
     * A check on a nullsafe path reads it through isset()/empty() like one on ->, so it
     * is quiet on a missing property too.
     */
    public function testChecksAreQuietOnMissingProperties()
    {
        $a = new \stdClass();
        set_error_handler(static function (int $no, string $message): bool {
            throw new \ErrorException($message, 0, $no);
        });
        try {
            foreach (array(
                '{$a?->b ?? "x"}'                  => 'x',
                '{$a?->b ?: "x"}'                  => 'x',
                '{$a?->c?->b ?: "x"}'              => 'x',
                '{if $a?->b is set}y{else}n{/if}'  => 'n',
                '{if $a?->b?}y{else}n{/if}'        => 'n',
                '{if $a?->b!}y{else}n{/if}'        => 'n',
                '{$a?->b ? "y" : "n"}'             => 'n',
                '{if isset($a?->c?->b)}y{else}n{/if}' => 'n',
            ) as $code => $result) {
                $this->exec($code, array('a' => $a), $result);
            }
        } finally {
            restore_error_handler();
        }
    }

    // --- writes -----------------------------------------------------------------------

    public static function providerWrites(): array
    {
        return array(
            '{set}'                  => array('{set $a?->b = 1}', self::WRITE),
            '{set}, deep'            => array('{set $a->c?->b = 1}', self::WRITE),
            '{set}, -> after'        => array('{set $a?->c->b = 1}', self::WRITE),
            '{set}, dot after'       => array('{set $a?->c.b = 1}', self::WRITE),
            '{set} []='              => array('{set $a?->list[] = 1}', self::WRITE),
            '{set} +='               => array('{set $a?->n += 1}', self::WRITE),
            '{set} capture'          => array('{set $a?->b}x{/set}', self::WRITE),
            '{add}'                  => array('{add $a?->b = 1}', self::WRITE),
            '{var}'                  => array('{var $a?->b = 1}', self::WRITE),
            '{unset}'                => array('{unset $a?->b}', self::WRITE),
            '{unset}, second'        => array('{unset $x $a?->b}', self::WRITE),
            'assign'                 => array('{$a?->b = 1}', self::WRITE),
            'assign, deep'           => array('{$a->c?->b = 1}', self::WRITE),
            'assign, -> after'       => array('{$a?->c->b = 1}', self::WRITE),
            'assign, dot after'      => array('{$a?->c.b = 1}', self::WRITE),
            'assign, brackets after' => array('{$a?->list[0] = 1}', self::WRITE),
            'assign +='              => array('{$a?->n += 1}', self::WRITE),
            'assign ??='             => array('{$a?->b ??= 1}', self::WRITE),
            'assign []='             => array('{$a?->list[] = 1}', self::WRITE),
            'assign ~='              => array('{$a?->b ~= "x"}', self::WRITE),
            'assign, chained'        => array('{set $x = $a?->b = 1}', self::WRITE),
            'assign in {if}'         => array('{if $a?->b = 1}{/if}', self::WRITE),
            'assign in {do}'         => array('{do $a?->b = 1}', self::WRITE),
            'assign in an argument'  => array('{append($a?->b = 1)}', self::WRITE),
            'postfix ++'             => array('{$a?->n++}', self::WRITE),
            'postfix --'             => array('{$a?->n--}', self::WRITE),
            'prefix ++'              => array('{++$a?->n}', self::WRITE),
            'prefix --'              => array('{--$a?->n}', self::WRITE),
            'prefix ++, deep'        => array('{++$a->c?->n}', self::WRITE),
            '++ in {set}'            => array('{set $x = $a?->n++}', self::WRITE),
            'foreach value'          => array('{foreach $l as $a?->b}{/foreach}', self::WRITE),
            'foreach key'            => array('{foreach $l as $a?->b => $v}{/foreach}', self::WRITE),
            'foreach value after key' => array('{foreach $l as $k => $a?->b}{/foreach}', self::WRITE),
            'foreach index='         => array('{foreach $l as $v index=$a?->b}{/foreach}', self::WRITE),
            'foreach first='         => array('{foreach $l as $v first=$a?->b}{/foreach}', self::WRITE),
            'foreach last='          => array('{foreach $l as $v last=$a?->b}{/foreach}', self::WRITE),
            'for variable'           => array('{for $a?->n = 1 to=3}{/for}', self::WRITE),
            'for index='             => array('{for $i = 1 to=3 index=$a?->b}{/for}', self::WRITE),
            'for first='             => array('{for $i = 1 to=3 first=$a?->b}{/for}', self::WRITE),
            'for last='              => array('{for $i = 1 to=3 last=$a?->b}{/for}', self::WRITE),
            'accessor {set}'         => array('{set $.probe?->word = 1}', 'Accessor is not writable'),
            'accessor assign'        => array('{$.probe?->word = 1}', "Unexpected token '='"),
            'accessor ++'            => array('{$.probe?->word++}', "Unexpected token '++'"),
            'function result'        => array('{mk()?->word = 1}', "Unexpected token '='"),
        );
    }

    /**
     * @dataProvider providerWrites
     */
    public function testWriteIsACompileError(string $code, string $message)
    {
        foreach (array(0, pbFenom::FORCE_VERIFY, pbFenom::DENY_METHODS) as $options) {
            $expected = (($options & pbFenom::FORCE_VERIFY) && self::isForUnderForceVerify($code))
                ? "Unexpected token '='" : $message;
            $this->execError($code, CompileException::class, $expected, $options);
        }
    }

    /**
     * Nothing reaches the compile directory: a write through ?-> would be a fatal
     * error (not even a ParseError) on every later load of the artifact.
     *
     * @dataProvider providerWrites
     */
    public function testWriteIsNotCached(string $code)
    {
        $this->tpl('nullsafe_write.tpl', $code);
        try {
            $this->fenom->fetch('nullsafe_write.tpl', array('a' => null, 'l' => array()));
            $this->fail("Code $code must be invalid");
        } catch (CompileException $e) {
            $this->assertNotInstanceOf(SecurityException::class, $e);
        }
        $this->assertSame(array(), glob($this->getCompilePath() . '/*.php'));
    }

    /**
     * A ?-> inside brackets or arguments is a read of its own: the write target is
     * the outer variable, which is valid PHP.
     */
    public function testNullsafeInsideAWriteTargetIsARead()
    {
        $this->exec('{set $m[$a?->b] = 1}{$m.v}', array('a' => self::filled(), 'm' => array()), '1');
        $this->exec('{$m[$a?->b] = 2}{$m.v}', array('a' => self::filled(), 'm' => array()), '22');
        $this->exec('{set $m[$a?->b ?? "x"] = 3}{$m.x}', array('a' => null, 'm' => array()), '3');
        $this->exec('{foreach [1, 2] as $m[$a?->b]}{/foreach}{$m.v}', array('a' => self::filled(), 'm' => array()), '2');
    }

    // --- broken chains ----------------------------------------------------------------

    public static function providerBrokenChains(): array
    {
        return array(
            array('{$a?->}'),
            array('{$a?->5}'),
            array('{$a?->$b}'),
            array('{$a?->"b"}'),
            array('{$a?->b?->}'),
            array('{mk()?->}'),
            array('{mk()?->5}'),
            array('{mk()?->$b}'),
            array('{mk()->5}'),
            array('{mk()->prop?->(1)}'),
            array('{$.probe?->}'),
            array('{$.probe?->5}'),
            array('{"x" ?-> b}'),
            array('{$a ?-> ?-> b}'),
            array('{$o|obj?->run()}'),
            array('{(mk())?->run()}'),
            array('{(mk()?->self())()}'),
        );
    }

    /**
     * ?-> must be followed by a name. A chain after a call used to loop forever on
     * {mk()->5}: the loop went on while "->" was the current token without taking it.
     *
     * @dataProvider providerBrokenChains
     */
    public function testBrokenChainIsACompileError(string $code)
    {
        try {
            $this->fenom->compileCode($code, 'inline.tpl');
            $this->fail("Code $code must be invalid");
        } catch (CompileException $e) {
            $this->assertNotInstanceOf(SecurityException::class, $e);
        }
    }
}

class NullsafeProbe
{
    public string $word = 'probe';
    public NullsafeProbe $prop;
    /** @var NullsafeProbe[] */
    public array $items;
    private static int $counter = 0;

    public function __construct()
    {
        $this->prop  = $this;
        $this->items = array($this);
    }

    public static function make(): self
    {
        return new self();
    }

    public static function none(): ?self
    {
        return null;
    }

    public function self(): self
    {
        return $this;
    }

    public function run(): string
    {
        return 'run';
    }

    public function getName(string $suffix = ''): string
    {
        return $this->word . $suffix;
    }

    public function is(mixed $value): mixed
    {
        return $value;
    }

    public function listing(): array
    {
        return array('a', 'b');
    }

    public function count(): int
    {
        return ++self::$counter;
    }

    public function counter(): int
    {
        return self::$counter;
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
