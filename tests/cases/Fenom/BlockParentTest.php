<?php

namespace pbFenom;

use pbFenom;

/**
 * {parent} used to leave the block name inside a PHP comment in the compiled code, so a
 * block name containing the comment terminator escaped the sandbox. These cases pin the
 * fix and the inheritance behaviour the placeholder exists for.
 */
class BlockParentTest extends TestCase
{
    private const SANDBOX = pbFenom::DENY_ACCESSOR | pbFenom::DENY_METHODS
        | pbFenom::DENY_NATIVE_FUNCS | pbFenom::DENY_PHP_CALLS | pbFenom::DENY_STATICS;

    public static function providerHostileBlockNames(): array
    {
        return array(
            'comment terminator' => array("a*/echo 'PWNED';/*"),
            'close tag'          => array("a?>PWNED<?php echo 'PWNED'; ?>"),
            'open tag'           => array("<?php echo 'PWNED';"),
            'single quote'       => array("a'.print('PWNED').'"),
            'double quote'       => array('a".print("PWNED")."'),
            'backslash'          => array('a\\'),
            'newline'            => array("a\necho 'PWNED';"),
            'line comment'       => array("a // */ echo 'PWNED'; /*"),
        );
    }

    private function blockTag(string $name): string
    {
        return '{block ' . var_export($name, true) . '}';
    }

    /**
     * @dataProvider providerHostileBlockNames
     */
    public function testHostileBlockNameInCompileCode(string $name)
    {
        $this->fenom->setOptions(self::SANDBOX);
        $tpl = $this->fenom->compileCode($this->blockTag($name) . 'x{parent}y{/block}', 'runtime.tpl');
        $this->assertSame('xy', $tpl->fetch(array()));
        $this->assertStringNotContainsString($name, $tpl->getTemplateCode());
    }

    /**
     * @dataProvider providerHostileBlockNames
     */
    public function testHostileBlockNameThroughCompiledFile(string $name)
    {
        $this->fenom->setOptions(self::SANDBOX);
        $this->tpl('parent_hostile.tpl', $this->blockTag($name) . 'x{parent}y{/block}');
        $this->assertSame('xy', $this->fenom->fetch('parent_hostile.tpl', array()));
        // and once more from the artifact written to disk
        $this->fenom->clearAllCompiles();
        $this->fenom->setOptions(self::SANDBOX);
        $this->assertSame('xy', $this->fenom->fetch('parent_hostile.tpl', array()));
    }

    /**
     * @dataProvider providerHostileBlockNames
     */
    public function testHostileBlockNameInheritsParentContent(string $name)
    {
        $this->fenom->setOptions(self::SANDBOX);
        $block = $this->blockTag($name);
        $this->tpls(array(
            'parent_hostile_base.tpl'  => "[{$block}A{/block}]",
            'parent_hostile_child.tpl' => "{extends 'parent_hostile_base.tpl'}{$block}<{parent}>{/block}",
        ));
        $this->assertSame('[<A>]', $this->fenom->fetch('parent_hostile_child.tpl', array()));
    }

    public function testMarkerDoesNotSurviveWithoutParentBlock()
    {
        $tpl = $this->fenom->compileCode('{block "a"}x{if 1}{parent}{/if}y{/block}', 'runtime.tpl');
        $this->assertSame('xy', $tpl->fetch(array()));
        $this->assertStringNotContainsString('%%parent#', $tpl->getTemplateCode());

        $this->tpls(array(
            'parent_root.tpl'  => '[{block "a"}r{parent}{/block}]',
            'parent_leaf.tpl'  => '{extends "parent_root.tpl"}{block "a"}l{parent}{/block}',
        ));
        $leaf = $this->fenom->compile('parent_leaf.tpl', false);
        $this->assertSame('[lr]', $leaf->fetch(array()));
        $this->assertStringNotContainsString('%%parent#', $leaf->getTemplateCode());
    }

    public function testParentThroughThreeLevels()
    {
        $this->tpls(array(
            'parent3_a.tpl' => '[{block "b"}A{parent}{/block}|{block "c"}a{/block}]',
            'parent3_b.tpl' => '{extends "parent3_a.tpl"}{block "b"}B{parent}{/block}',
            'parent3_c.tpl' => '{extends "parent3_b.tpl"}{block "b"}C{parent}{/block}{block "c"}c{parent}{/block}',
        ));
        $this->assertSame('[CBA|ca]', $this->fenom->fetch('parent3_c.tpl', array()));
        $this->assertSame('[BA|a]', $this->fenom->fetch('parent3_b.tpl', array()));
    }

    public function testParentThroughDynamicExtends()
    {
        $this->tpls(array(
            'parentd_a.tpl' => '[{block "b"}A{/block}]',
            'parentd_b.tpl' => '{extends "parentd_a.tpl"}{block "b"}B{parent}{/block}',
            'parentd_c.tpl' => '{extends $p}{block "b"}C{parent}{/block}',
        ));
        $this->assertSame('[CBA]', $this->fenom->fetch('parentd_c.tpl', array('p' => 'parentd_b.tpl')));
    }

    /**
     * {parent} inside a template that also has {use} still reaches the {extends} parent.
     * (It never reached a block imported by {use}; that is unchanged.)
     */
    public function testParentWithUse()
    {
        $this->tpls(array(
            'parentu_blocks.tpl' => '{block "b"}U{/block}{block "u"}V{/block}',
            'parentu_base.tpl'   => '[{block "b"}A{/block}|{block "u"}{/block}]',
            'parentu_child.tpl'  => '{extends "parentu_base.tpl"}{use "parentu_blocks.tpl"}{block "b"}C{parent}{/block}',
        ));
        $this->assertSame('[CA|V]', $this->fenom->fetch('parentu_child.tpl', array()));
    }
}
