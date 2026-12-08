<?php

namespace pbFenom;

use pbFenom\Error\CompileException;

/**
 * Global settings that shape the compiled code: pbFenom::$charset and default_charset
 * (Template::out() writes the charset into htmlspecialchars() when the two differ) and
 * Accessor::$vars (the PHP code `{$.get}`, `{$.server}`… compile to).
 *
 * A static property cannot announce its change, so the memoised signature and the
 * in-memory cache used to miss it: the charset was checked by getSignature(), but a
 * template already loaded kept being served by getTemplate() with the old charset;
 * Accessor::$vars was not part of the signature at all, so two configurations shared
 * one artifact. Limits ($max_template_depth, $max_compiled_size, $filename_length) do
 * not change the code of a template that compiles and stay out of the signature.
 *
 * Every test restores the statics it changes in a finally block.
 */
class StaticSettingsCacheTest extends TestCase
{
    /** an ISO-8859-1 "é": invalid UTF-8, substituted by htmlspecialchars() under UTF-8 */
    private const BYTE = "\xE9";
    private const SUBSTITUTE = "\u{FFFD}";

    private string $sandbox = '';
    private string $charset = '';
    private string $ini = '';
    /** @var array<string, string> */
    private array $vars = [];
    /** @var array<string, mixed> */
    private array $get = [];
    /** @var array<string, mixed> */
    private array $post = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir() . '/pbfenom_static_settings_' . getmypid();
        Provider::rm($this->sandbox);
        mkdir($this->sandbox . '/tpl', 0700, true);
        mkdir($this->sandbox . '/cache', 0700, true);
        $this->charset = \pbFenom::$charset;
        $this->ini = (string)ini_get('default_charset');
        $this->vars = Accessor::$vars;
        $this->get = $_GET;
        $this->post = $_POST;
        file_put_contents($this->sandbox . '/tpl/esc.tpl', '[{$a}]');
        file_put_contents($this->sandbox . '/tpl/get.tpl', '[{$.get.x}]');
        file_put_contents($this->sandbox . '/tpl/server.tpl', '[{$.server.pbfenom_x}]');
    }

    public function tearDown(): void
    {
        \pbFenom::$charset = $this->charset;
        ini_set('default_charset', $this->ini);
        Accessor::$vars = $this->vars;
        $_GET = $this->get;
        $_POST = $this->post;
        Provider::rm($this->sandbox);
        parent::tearDown();
    }

    private function fresh(int $options = \pbFenom::AUTO_ESCAPE): \pbFenom
    {
        return \pbFenom::factory($this->sandbox . '/tpl', $this->sandbox . '/cache', $options);
    }

    /**
     * @return string[] compiled artifacts in the shared directory
     */
    private function artifacts(): array
    {
        return glob($this->sandbox . '/cache/*.php') ?: [];
    }

    private function esc(\pbFenom $fenom): string
    {
        return $fenom->fetch('esc.tpl', ['a' => self::BYTE]);
    }

    /* ------------------------------------------------------------------- charset */

    public function testCharsetChangeIsSeenByTheNextFetch()
    {
        \pbFenom::$charset = 'UTF-8';
        $fenom = $this->fresh();
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($fenom));
        $utf8 = $fenom->getTemplate('esc.tpl');

        \pbFenom::$charset = 'ISO-8859-1';
        $this->assertSame('[' . self::BYTE . ']', $this->esc($fenom), 'compiled again with the new charset');
        $iso = $fenom->getTemplate('esc.tpl');
        $this->assertNotSame($utf8, $iso);
        $this->assertSame($iso, $fenom->getTemplate('esc.tpl'), 'loaded once per charset');

        $this->assertCount(2, $this->artifacts());
        $with = array_filter($this->artifacts(), fn($f) => str_contains((string)file_get_contents($f), "'ISO-8859-1'"));
        $this->assertCount(1, $with, 'the charset is written into the new artifact only');
    }

    public function testDefaultCharsetChangeIsSeenByTheNextFetch()
    {
        \pbFenom::$charset = 'UTF-8';
        ini_set('default_charset', 'UTF-8');
        $fenom = $this->fresh();
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($fenom));
        $first = $fenom->getTemplate('esc.tpl');

        // the first artifact left the charset to default_charset; now it must name UTF-8
        ini_set('default_charset', 'ISO-8859-1');
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($fenom));
        $this->assertNotSame($first, $fenom->getTemplate('esc.tpl'));
        $this->assertCount(2, $this->artifacts());
    }

    public function testInstancesWithDifferentCharsetsDoNotShareArtifacts()
    {
        \pbFenom::$charset = 'UTF-8';
        $a = $this->fresh();
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($a));

        \pbFenom::$charset = 'ISO-8859-1';
        $b = $this->fresh();
        $this->assertSame('[' . self::BYTE . ']', $this->esc($b));
        $this->assertSame('[' . self::BYTE . ']', $this->esc($a), 'A loaded the template under UTF-8');
        $this->assertCount(2, $this->artifacts());

        \pbFenom::$charset = 'UTF-8';
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($b), 'B loaded the template under ISO-8859-1');
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($a));
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($this->fresh()));
        $this->assertCount(2, $this->artifacts());
    }

    public function testReturnToThePreviousCharsetReusesItsArtifact()
    {
        \pbFenom::$charset = 'UTF-8';
        $fenom = $this->fresh();
        $base = $fenom->getSignature();
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($fenom));
        $this->assertCount(1, $this->artifacts());
        $artifact = $this->artifacts()[0];
        $inode = fileinode($artifact);

        \pbFenom::$charset = 'ISO-8859-1';
        $this->assertSame('[' . self::BYTE . ']', $this->esc($fenom));
        $this->assertNotSame($base, $fenom->getSignature());

        \pbFenom::$charset = 'UTF-8';
        $this->assertSame('[' . self::SUBSTITUTE . ']', $this->esc($fenom));
        $this->assertSame($base, $fenom->getSignature());
        $this->assertCount(2, $this->artifacts());
        clearstatcache();
        $this->assertSame($inode, fileinode($artifact), 'the UTF-8 artifact is loaded, not compiled again');
    }

    public function testUnchangedSettingsKeepTheLoadedTemplate()
    {
        $fenom = $this->fresh();
        $this->esc($fenom);
        $loaded = $fenom->getTemplate('esc.tpl');
        $this->assertSame($loaded, $fenom->getTemplate('esc.tpl'));

        // changed and changed back before the next fetch: nothing to reload
        \pbFenom::$charset = 'ISO-8859-1';
        \pbFenom::$charset = $this->charset;
        Accessor::$vars['get'] = '$_POST';
        Accessor::$vars = $this->vars;
        $this->assertSame($loaded, $fenom->getTemplate('esc.tpl'));

        // an equal value assigned anew
        \pbFenom::$charset = implode('', str_split($this->charset));
        $vars = [];
        foreach ($this->vars as $k => $v) {
            $vars[$k] = $v;
        }
        Accessor::$vars = $vars;
        $this->assertSame($loaded, $fenom->getTemplate('esc.tpl'));
    }

    public function testHeldRenderKeepsItsCharset()
    {
        \pbFenom::$charset = 'UTF-8';
        $fenom = $this->fresh();
        $held = $fenom->getTemplate('esc.tpl');
        \pbFenom::$charset = 'ISO-8859-1';
        $this->assertSame('[' . self::BYTE . ']', $this->esc($fenom));
        $this->assertSame('[' . self::SUBSTITUTE . ']', $held->fetch(['a' => self::BYTE]));
    }

    public function testIncludedTemplateFollowsTheCharset()
    {
        file_put_contents($this->sandbox . '/tpl/outer.tpl', '<{include "esc.tpl"}>');
        \pbFenom::$charset = 'UTF-8';
        $fenom = $this->fresh();
        $this->assertSame('<[' . self::SUBSTITUTE . ']>', $fenom->fetch('outer.tpl', ['a' => self::BYTE]));
        \pbFenom::$charset = 'ISO-8859-1';
        $this->assertSame('<[' . self::BYTE . ']>', $fenom->fetch('outer.tpl', ['a' => self::BYTE]));
        $this->assertSame('<[' . self::BYTE . ']>', $fenom->fetch('outer.tpl', ['a' => self::BYTE]), 'stable');
    }

    /* ------------------------------------------------------------ Accessor::$vars */

    public function testAccessorVarsChangeIsSeenByTheNextFetch()
    {
        $_GET['x'] = 'g';
        $_POST['x'] = 'p';
        $fenom = $this->fresh(0);
        $base = $fenom->getSignature();
        $this->assertSame('[g]', $fenom->fetch('get.tpl', []));

        Accessor::$vars['get'] = '$_POST';
        $this->assertNotSame($base, $fenom->getSignature(), '{$.get} compiles to other code now');
        $this->assertSame('[p]', $fenom->fetch('get.tpl', []));

        Accessor::$vars = $this->vars;
        $this->assertSame($base, $fenom->getSignature());
        $this->assertSame('[g]', $fenom->fetch('get.tpl', []));
        $this->assertCount(2, $this->artifacts());
    }

    public function testInstancesWithDifferentAccessorVarsDoNotShareArtifacts()
    {
        $_GET['x'] = 'g';
        $_POST['x'] = 'p';
        $this->assertSame('[g]', $this->fresh(0)->fetch('get.tpl', []));

        Accessor::$vars['get'] = '$_POST';
        $this->assertSame('[p]', $this->fresh(0)->fetch('get.tpl', []));
        $this->assertCount(2, $this->artifacts());

        Accessor::$vars = $this->vars;
        $this->assertSame('[g]', $this->fresh(0)->fetch('get.tpl', []));
    }

    public function testRemovedAccessorVarIsNoLongerServed()
    {
        $_SERVER['pbfenom_x'] = 's';
        try {
            $fenom = $this->fresh(0);
            $this->assertSame('[s]', $fenom->fetch('server.tpl', []));

            unset(Accessor::$vars['server']);
            try {
                $fenom->fetch('server.tpl', []);
                $this->fail('{$.server} must no longer compile');
            } catch (CompileException) {
            }
            try {
                $this->fresh(0)->fetch('server.tpl', []);
                $this->fail('{$.server} must no longer compile in a new instance');
            } catch (CompileException) {
            }
        } finally {
            unset($_SERVER['pbfenom_x']);
        }
    }

    /* ------------------------------------------------------------------- limits */

    public static function providerLimits(): array
    {
        return [
            'max_template_depth' => ['max_template_depth', 5],
            'max_compiled_size'  => ['max_compiled_size', 0],
            'filename_length'    => ['filename_length', 20],
        ];
    }

    /**
     * A limit decides whether compilation succeeds, not what the code of a template that
     * compiles looks like, so it stays out of the signature and keeps loaded templates.
     *
     * @dataProvider providerLimits
     */
    public function testLimitsAreNotPartOfTheSignature(string $property, int $value)
    {
        $fenom = $this->fresh();
        $base = $fenom->getSignature();
        $this->esc($fenom);
        $loaded = $fenom->getTemplate('esc.tpl');
        $old = \pbFenom::$$property;
        try {
            \pbFenom::$$property = $value;
            $this->assertSame($base, $fenom->getSignature());
            $this->assertSame($loaded, $fenom->getTemplate('esc.tpl'));
            $this->assertSame($base, $this->fresh()->getSignature());
        } finally {
            \pbFenom::$$property = $old;
        }
    }
}
