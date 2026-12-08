<?php

namespace pbFenom;


class AutoEscapeTest extends TestCase
{


    public static function providerHTML()
    {
        $html = "<script>alert('injection');</script>";
        $escaped = htmlspecialchars($html, \pbFenom\Modifier::HTML_ESCAPE_FLAGS, 'UTF-8');
        $vars = array(
            "html" => $html
        );
        return array(
            // variable
            array('{$html}, {$html}', "$html, $html", $vars, 0),
            array('{$html}, {$html}', "$escaped, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{raw $html}, {$html}', "$html, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{raw $html}, {$html}', "$html, $html", $vars, 0),
            array('{raw "{$html|up}"}, {$html}', strtoupper($html) . ", $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{autoescape true}{$html}{/autoescape}, {$html}', "$escaped, $html", $vars, 0),
            array('{autoescape false}{$html}{/autoescape}, {$html}', "$html, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{autoescape true}{$html}{/autoescape}, {$html}', "$escaped, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{autoescape false}{$html}{/autoescape}, {$html}', "$html, $html", $vars, 0),
            array('{autoescape true}{raw $html}{/autoescape}, {$html}', "$html, $html", $vars, 0),
            array('{autoescape false}{raw $html}{/autoescape}, {$html}', "$html, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{autoescape true}{raw $html}{/autoescape}, {$html}', "$html, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{autoescape false}{raw $html}{/autoescape}, {$html}', "$html, $html", $vars, 0),
            // inline function
            array('{test_function text=$html}, {$html}', "$html, $html", $vars, 0),
            array('{test_function text=$html}, {$html}', "$escaped, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array('{test_function:raw text=$html}, {$html}', "$html, $escaped", $vars, \pbFenom::AUTO_ESCAPE),
            array(
                '{test_function:raw text="{$html|up}"}, {$html}',
                strtoupper($html) . ", $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_function text=$html}{/autoescape}, {test_function text=$html}',
                "$escaped, $html",
                $vars,
                0
            ),
            array(
                '{autoescape false}{test_function text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_function text=$html}{/autoescape}, {test_function text=$html}',
                "$escaped, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape false}{test_function text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $html",
                $vars,
                0
            ),
            array(
                '{autoescape true}{test_function:raw text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $html",
                $vars,
                0
            ),
            array(
                '{autoescape false}{test_function:raw text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_function:raw text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape false}{test_function:raw text=$html}{/autoescape}, {test_function text=$html}',
                "$html, $html",
                $vars,
                0
            ),
            // block function
            array('{test_block_function}{$html}{/test_block_function}', $html, $vars, 0),
            array('{test_block_function}{$html}{/test_block_function}', $escaped, $vars, \pbFenom::AUTO_ESCAPE),
            array('{test_block_function:raw}{$html}{/test_block_function}', $html, $vars, \pbFenom::AUTO_ESCAPE),
            array(
                '{test_block_function:raw}{"{$html|up}"}{/test_block_function}',
                strtoupper($html),
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_block_function}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$escaped, $html",
                $vars,
                0
            ),
            array(
                '{autoescape false}{test_block_function}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$html, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_block_function}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$escaped, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape false}{test_block_function}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$html, $html",
                $vars,
                0
            ),
            array(
                '{autoescape true}{test_block_function:raw}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$html, $html",
                $vars,
                0
            ),
            array(
                '{autoescape false}{test_block_function:raw}{$html}{/test_block_function}{/autoescape}, {test_block_function}{$html}{/test_block_function}',
                "$html, $escaped",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_block_function}{$html}{/test_block_function}{/autoescape}, {test_block_function:raw}{$html}{/test_block_function}',
                "$escaped, $html",
                $vars,
                \pbFenom::AUTO_ESCAPE
            ),
            array(
                '{autoescape true}{test_block_function:raw}{$html}{/test_block_function}{/autoescape}, {test_block_function:raw}{$html}{/test_block_function}',
                "$html, $html",
                $vars,
                0
            ),
        );
    }

    /**
     * @dataProvider providerHTML
     */
    public function testEscaping($tpl, $result, $vars, $options)
    {
        $this->values = $vars;
        $this->fenom->setOptions($options);
        $this->assertRender($tpl, $result);
    }

    public function testCycleIsEscaped()
    {
        $html = '<b>x</b>';
        $escaped = '&lt;b&gt;x&lt;/b&gt;';
        $vars = array('a' => array($html));

        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);
        $this->assertRender('{cycle $a}', $escaped, $vars);
        $this->assertRender('{cycle $a index=1}', $escaped, $vars);
        $this->assertRender('{cycle ["<i>", "&"]}{cycle ["<i>", "&"]}', '&lt;i&gt;&lt;i&gt;', $vars);
        $this->assertRender('{cycle:raw $a}', $html, $vars);
        $this->assertRender('{autoescape false}{cycle $a}{/autoescape}', $html, $vars);

        $this->fenom->setOptions(0);
        $this->assertRender('{cycle $a}', $html, $vars);
        $this->assertRender('{cycle $a index=1}', $html, $vars);
        $this->assertRender('{cycle:escape $a}', $escaped, $vars);
        $this->assertRender('{autoescape true}{cycle $a}{/autoescape}', $escaped, $vars);
    }

    public function testNullIsEscapedWithoutDeprecation()
    {
        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);
        $template = $this->fenom->compileCode('[{$n}][{cycle [$n]}]');
        $errors = $this->collectErrors(function () use ($template) {
            $this->assertSame('[][]', $template->fetch(array('n' => null)));
        });
        $this->assertSame(array(), $errors);
    }

    public function testArrayIsEscapedLikeUnescapedOutput()
    {
        $vars = array('arr' => array(1));

        $this->fenom->setOptions(0);
        $plain = $this->fenom->compileCode('[{$arr}]');
        $plainErrors = $this->collectErrors(function () use ($plain, $vars) {
            $this->assertSame('[Array]', $plain->fetch($vars));
        });

        $this->fenom->setOptions(\pbFenom::AUTO_ESCAPE);
        $escaped = $this->fenom->compileCode('[{$arr}]');
        $escapedErrors = $this->collectErrors(function () use ($escaped, $vars) {
            $this->assertSame('[Array]', $escaped->fetch($vars));
        });

        $this->assertSame(array(array(E_WARNING, 'Array to string conversion')), $plainErrors);
        $this->assertSame($plainErrors, $escapedErrors);
    }

    /**
     * Runs the callback and returns the PHP errors it raised as [errno, message] pairs.
     */
    private function collectErrors(callable $callback): array
    {
        $errors = array();
        set_error_handler(function ($errno, $message) use (&$errors) {
            $errors[] = array($errno, $message);
            return true;
        });
        try {
            $callback();
        } finally {
            restore_error_handler();
        }
        return $errors;
    }
}
