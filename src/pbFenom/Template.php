<?php
declare(strict_types=1);
/*
 * This file is part of pbFenom.
 *
 * (c) 2013 Ivan Shalganov
 *
 * For the full copyright and license information, please view the license.md
 * file that was distributed with this source code.
 */
namespace pbFenom;

use pbFenom;
use pbFenom\Error\CompileException;
use pbFenom\Error\InvalidUsageException;
use pbFenom\Error\ProviderNotFoundException;
use pbFenom\Error\SecurityException;
use pbFenom\Error\TokenizeException;
use pbFenom\Error\UnexpectedTokenException;

/**
 * Template compiler
 *
 * @package    pbFenom
 * @author     Ivan Shalganov <a.cobest@gmail.com>
 */
class Template extends Render
{
    const VAR_NAME = '$var';
    const TPL_NAME = '$tpl';

    const COMPILE_STAGE_LOADED        = 1;
    const COMPILE_STAGE_PRE_FILTERED  = 2;
    const COMPILE_STAGE_PARSED        = 3;
    const COMPILE_STAGE_PROCESSED     = 4;
    const COMPILE_STAGE_POST_FILTERED = 5;

    /**
     * How many '}' the compiler tries as the end of one tag whose string is still open
     * before it gives up with "Unclosed string in tag". Each try tokenizes the tag again.
     */
    const MAX_TAG_END_ATTEMPTS = 1000;

    /**
     * Error for a write through the nullsafe operator: {set $a?->b = 1}, {$a?->b++} …
     */
    const NULLSAFE_WRITE = "Can't use the nullsafe operator ?-> in write context";

    /**
     * Disable array parser.
     */
    const DENY_ARRAY = 1;
    /**
     * Disable modifier parser.
     */
    const DENY_MODS = 2;
    /**
     * Allow parse modifiers with term
     */
    const TERM_MODS = 1;
    /**
     * Allow parse range with term
     */
    const TERM_RANGE = 1;
    /**
     * @var int shared counter
     */
    public int $i = 1;
    /**
     * @var array of macros
     */
    public array $macros = [];

    /**
     * @var array of blocks
     */
    public array $blocks = [];

    /**
     * @var string|null
     */
    public ?string $extends = null;

    /**
     * Line of the static {extends} tag, for errors raised when the parent is loaded
     */
    public int $extends_line = 0;

    /**
     * @var string|null
     */
    public ?string $extended = null;

    /**
     * Stack of extended templates
     * @var array
     */
    public array $ext_stack = [];

    public bool $extend_body = false;
    public string $dynamic_extends = "";

    /**
     * Parent template
     * @var Template
     */
    public ?Template $parent;

    /**
     * Template PHP code, accumulated as chunks and joined by getBody().
     * Appending instead of concatenating keeps Tag::cutContent() from copying
     * the whole body on every block-tag close (which made compilation O(n^2)).
     * @var string[]
     */
    private array $_body = [];
    /**
     * Bytes of compiled code the template holds while it is parsed: the chunks of
     * $_body plus the bodies of the macros defined so far, checked against
     * pbFenom::$max_compiled_size. Kept as a running total (appends add, Tag::cutContent()
     * and Tag::replaceContent() subtract what they take out) so no check has to measure
     * the body.
     */
    private int $_body_bytes = 0;
    private int $_compile_stage = 0;

    /**
     * Call stack
     * @var Tag[]
     */
    private array $_stack = [];

    /**
     * Template source
     * @var string
     */
    private string $_src;
    /**
     * @var int
     */
    private int $_line = 1;
    /**
     * @var callable[]
     */
    private array $_post = [];
    /**
     * @var string|null
     */
    private ?string $_ignore = null;

    /**
     * @var string[]
     */
    private array $_before = [];

    private array $_filters = [];

    /**
     * @var int crc32 of the template name
     */
    private int $_crc = 0;
    /**
     * @var callable[]
     */
    private array $_tag_filters;

    /**
     * @var int options this template was created with that the storage does not have
     */
    private int $_extra_options = 0;

    /**
     * The compiled strategy argument of |escape whose result needs no auto_escape: a plain
     * string literal, any case, as Modifier::escape() lower-cases it
     */
    private const SAFE_ESCAPE_STRATEGY = '~^([\'"])(?:html|attr|href|url|query)\1$~iD';

    /**
     * @var string|null the code of the last |modifier call whose result needs no
     *      auto_escape: the built-in Modifier::escape with a strategy from
     *      SAFE_ESCAPE_STRATEGY, or a modifier from pbFenom::addSafeModifiers(), see
     *      parseOneModifier() and outExpr()
     */
    private ?string $_escape_call = null;

    /**
     * @param pbFenom $fenom Template storage
     * @param int $options
     * @param Template $parent
     */
    public function __construct(pbFenom $fenom, $options, ?Template $parent = null)
    {
        $this->parent       = $parent;
        $this->_fenom       = $fenom;
        $this->_options     = $options;
        $this->_extra_options = $options & ~$fenom->getOptions();
        $this->_filters     = $this->_fenom->getFilters();
        $this->_tag_filters = $this->_fenom->getTagFilters();
    }

    /**
     * Get tag stack size
     * @return int
     */
    public function getStackSize(): int
    {
        return count($this->_stack);
    }

    /**
     * @param string $tag
     * @return Tag|null
     */
    public function getParentScope(string $tag): ?Tag
    {
        for ($i = count($this->_stack) - 1; $i >= 0; $i--) {
            if ($this->_stack[$i]->name == $tag) {
                return $this->_stack[$i];
            }
        }

        return null;
    }

    /**
     * Load source from provider
     * @param string $name
     * @param bool $compile
     * @return static
     * @throws CompileException
     */
    public function load(string $name, bool $compile = true): static
    {
        $this->_name = $name;
        $this->_crc  = crc32($this->_name);
        // strstr() yields false, not null, when there is no schema separator
        $provider = strstr($name, ':', true) ?: null;
        if ($provider !== null) {
            $this->_scm       = $provider;
            $this->_base_name = substr($name, strlen($provider) + 1);
        } else {
            $this->_base_name = $name;
        }
        $this->_provider = $this->_fenom->getProvider($provider);
        $this->_src      = $this->_provider->getSource($this->_base_name, $this->_time);
        $this->_compile_stage = self::COMPILE_STAGE_LOADED;
        if ($compile) {
            $this->compile();
        }
        return $this;
    }

    /**
     * Load custom source
     * @param string $name template name
     * @param string $src template source
     * @param bool $compile
     * @return static
     * @throws CompileException
     */
    public function source(string $name, string $src, bool $compile = true): static
    {
        $this->_name = $name;
        $this->_src  = $src;
        if ($compile) {
            $this->compile();
        }
        return $this;
    }

    /**
     * Convert template to PHP code
     *
     * @throws CompileException
     */
    public function compile()
    {
        $end = $pos = 0;
        foreach ($this->_fenom->getPreFilters() as $filter) {
            $this->_src = call_user_func($filter, $this, $this->_src);
        }
        $this->_compile_stage = self::COMPILE_STAGE_PRE_FILTERED;

        while (($start = strpos($this->_src, '{', $pos)) !== false) { // search open-symbol of tags
            if ($this->_ignore !== null) {
                // the body of {ignore} (or of a tag with the :ignore option) is text up to the
                // first closing tag: comments, lone braces and other tags inside it are copied
                $close_tag = '{/' . $this->_ignore . '}';
                $close     = strpos($this->_src, $close_tag, $pos);
                if ($close === false) {
                    break; // the rest is appended below, the open tag is reported as unclosed
                }
                $this->_appendText(substr($this->_src, $pos, $close - $pos));
                $tag           = '/' . $this->_ignore;
                $this->_ignore = null;
                $this->_appendCode($this->parseTag(new Tokenizer($tag)), $close_tag);
                $end = $close + strlen($close_tag) - 1;
                $pos = $end + 1;
                continue;
            }
            switch (substr($this->_src, $start + 1, 1)) { // check next character
                case "\n":
                case "\r":
                case "\t":
                case " ":
                case "}": // ignore the tag
                    $this->_appendText(substr($this->_src, $pos, $start - $pos + 2));
                    $end = $start + 1;
                    break;
                case "*": // comment block
                    // append the text before the comment first: it advances $this->_line
                    // to the line the comment opens on
                    $this->_appendText(substr($this->_src, $pos, $start - $pos));
                    // find end of the comment block; not from $start + 1: `{*}` does not close itself
                    $end = strpos($this->_src, '*}', $start + 2);
                    if ($end === false) {
                        throw new CompileException("Unclosed comment block in {$this->_name} line {$this->_line}", 0, 1, $this->_name, $this->_line);
                    }
                    $end++;
                    $comment = substr($this->_src, $start, $end - $start); // read the comment block for processing
                    $this->_line += substr_count($comment, "\n"); // count lines in comments
                    unset($comment); // cleanup
                    break;
                default:
                    $this->_appendText(substr($this->_src, $pos, $start - $pos));
                    $end      = $start + 1;
                    $attempts = 0;
                    if ($end + 1 >= strlen($this->_src)) { // `{` is the last character of the template
                        throw new CompileException("Unclosed tag in {$this->_name} line {$this->_line}", 0, 1, $this->_name, $this->_line);
                    }
                    do {
                        if (++$attempts > self::MAX_TAG_END_ATTEMPTS) {
                            throw new CompileException("Unclosed string in tag in {$this->_name} line {$this->_line} (not closed within " . self::MAX_TAG_END_ATTEMPTS . " '}')", 0, 1, $this->_name, $this->_line);
                        }
                        $need_more = false;
                        $end       = strpos($this->_src, '}', $end + 1); // search close-symbol of the tag
                        if ($end === false) { // if unexpected end of template
                            throw new CompileException("Unclosed tag in {$this->_name} line {$this->_line}", 0, 1, $this->_name, $this->_line);
                        }
                        $tag = substr(
                            $this->_src,
                            $start + 1, // skip '{'
                            $end - $start - 1 // skip '}'
                        );

                        if ($this->_tag_filters) {
                            foreach ($this->_tag_filters as $filter) {
                                $tag = call_user_func($filter, $tag, $this);
                            }
                        }
                        $tokens = new Tokenizer($tag); // tokenize the tag
                        if ($tokens->isIncomplete()) { // all strings finished?
                            $need_more = true;
                        } else {
                            $this->_appendCode($this->parseTag($tokens), '{' . $tag . '}'); // start the tag lexer
                            if ($tokens->key()) { // if tokenizer have tokens - throws exceptions
                                throw new CompileException("Unexpected token '" . $tokens->current() . "' in {$this} line {$this->_line}, near '{" . $tokens->getSnippetAsString(0, 0) . "' <- there", 0, E_ERROR, $this->_name, $this->_line);
                            }
                        }
                    } while ($need_more);
                    unset($tag); // cleanup
                    break;
            }
            $pos = $end + 1; // move search-pointer to end of the tag
        }
        $this->_compile_stage = self::COMPILE_STAGE_PARSED;

        $this->_appendText(substr($this->_src, $end ? $end + 1 : 0)); // append tail of the template
        if ($this->_stack) {
            $_names = array();
            foreach ($this->_stack as $scope) {
                $_names[] = '{' . $scope->name . '} opened on line ' . $scope->line;
            }
            /* @var Tag $scope */
            if (count($_names) > 1) {
                $message = "Unclosed tags in {$this->_name}: " . implode(", ", $_names);
            } else {
                $message = "Unclosed tag: {{$scope->name}} opened in {$this->_name} line {$scope->line}";
            }
            throw new CompileException($message, 0, 1, $this->_name, $scope->line);
        }
        $this->_src = ""; // cleanup
        if ($this->_post) {
            // post-compile callbacks take the body by reference as a plain string
            $body = $original = $this->getBody();
            foreach ($this->_post as $cb) {
                call_user_func_array($cb, array($this, &$body));
            }
            // a callback may instead replace $this->_body itself (see Compiler::extendBody),
            // so only write back when it actually rewrote the string it was handed
            if ($body !== $original) {
                $this->_body = [$body];
            }
        }
        // whatever {parent} placeholders survived had no parent block to receive
        $body = $this->getBody();
        $stripped = Compiler::stripParentMarkers($body);
        if ($stripped !== $body) {
            $this->_body = [$stripped];
        }
        $this->_compile_stage = self::COMPILE_STAGE_PROCESSED;
        $this->addDepend($this); // for 'verify' performance
        foreach ($this->_fenom->getPostFilters() as $filter) {
            $this->_body = [call_user_func($filter, $this, $this->getBody())];
        }
        $this->_compile_stage = self::COMPILE_STAGE_POST_FILTERED;
    }

    public function isStageDone(int $stage_no): bool
    {
        return $this->_compile_stage >= $stage_no;
    }

    /**
     * Options this template was requested with on top of the storage's own, see
     * pbFenom::getTemplate(). Code that looks a template up at render time passes them
     * on, so the nested template is compiled under the same restrictions.
     *
     * @return int
     */
    public function getExtraOptions(): int
    {
        return $this->_extra_options;
    }

    /**
     * ", $options" for a generated getTemplate() call, or nothing when there are none
     *
     * @return string
     */
    public function getExtraOptionsArg(): string
    {
        return $this->_extra_options ? ', ' . $this->_extra_options : '';
    }

    /**
     * Set or unset the option
     * @param int $option
     * @param bool $value
     */
    public function setOption(int $option, bool $value)
    {
        if ($value) {
            $this->_options |= $option;
        } else {
            $this->_options &= ~$option;
        }
    }

    /**
     * Execute some code at loading cache
     * @param string $code
     * @return void
     */
    public function before(string $code): void
    {
        $this->_before[] = $code;
    }

    /**
     * Generate name of temporary internal template variable (maybe random)
     * @return string
     */
    public function tmpVar(): string
    {
        return sprintf('$t%x_%x', $this->_crc ?: mt_rand(0, 0x7FFFFFFF), $this->i++);
    }

    /**
     * Append plain text to template body
     *
     * @param string $text
     */
    private function _appendText(string $text)
    {
        if ($text === '') { // between adjacent tags, or after a tag that ends the template
            return;
        }
        $this->_line += substr_count($text, "\n");
        $strip = $this->_options & pbFenom::AUTO_STRIP;
        if ($this->_filters) {
            if (!str_contains($text, "<?")) {
                foreach ($this->_filters as $filter) {
                    $text = call_user_func($filter, $this, $text);
                }
            } else {
                $fragments = explode("<?", $text);
                foreach ($fragments as &$fragment) {
                    if ($fragment) {
                        foreach ($this->_filters as $filter) {
                            $fragment = call_user_func($filter, $this, $fragment);
                        }
                    }
                }
                $text = implode('<?php echo "<?"; ?>' . ($strip ? '' : PHP_EOL), $fragments);
            }
        } else {
            $text = str_replace("<?", '<?php echo "<?"; ?>' . ($strip ? '' : PHP_EOL), $text);
        }
        if ($strip) {
            $flat    = str_replace(array("\r", "\n"), " ", $text);
            $stripped = preg_replace('/\s+/uS', ' ', $flat);
            if ($stripped === null) { // not valid UTF-8: fall back instead of dropping the text
                $stripped = preg_replace('/\s+/S', ' ', $flat);
            }
            $text = str_replace("> <", "><", $stripped ?? $flat);
        }
        $this->_growBody(strlen($text));
        $this->_body[] = $text;
    }

    /**
     * Append PHP code to template body
     *
     * @param string $code
     * @param string $source
     */
    private function _appendCode(string $code, string $source)
    {
        if (!$code) {
            return;
        } else {
            $this->_line += substr_count($source, "\n");
            if ($this->_options & pbFenom::DEBUG_COMMENTS) {
                // `*/` anywhere in the tag source would close this comment early and turn
                // the remainder of the tag into executable PHP, regardless of any DENY_* option
                $comment = str_replace('*/', '*\\/', "{$this->_name}:{$this->_line}: {$source}");
                $chunk   = "<?php\n/* {$comment} */\n $code ?>";
            } else {
                $chunk = "<?php\n $code ?>";
            }
            $this->_growBody(strlen($chunk));
            $this->_body[] = $chunk;
        }
    }

    /**
     * Refuse to grow the compiled code by $bytes more when that would exceed
     * pbFenom::$max_compiled_size. Called before something big is built: an inlined
     * macro, {insert}, an {include} under FORCE_INCLUDE.
     *
     * @throws InvalidUsageException
     */
    public function checkBodySize(int $bytes): void
    {
        $limit = \pbFenom::$max_compiled_size;
        if ($limit > 0 && $bytes > 0 && $this->_body_bytes + $bytes > $limit) {
            throw new InvalidUsageException(
                "Compiled template exceeds maximum size (" . ($this->_body_bytes + $bytes)
                . " bytes, pbFenom::\$max_compiled_size is $limit)"
            );
        }
    }

    /**
     * Account for compiled code added to (positive $bytes) or taken out of the body other
     * than through the template's own appends: Tag::cutContent(), Tag::replaceContent()
     * and a macro definition kept after {/macro}.
     *
     * @internal
     * @throws InvalidUsageException when the compiled code would exceed pbFenom::$max_compiled_size
     */
    public function trackBodySize(int $bytes): void
    {
        $this->checkBodySize($bytes);
        $this->_body_bytes += $bytes;
    }

    /**
     * checkBodySize() for an append: compile() calls it outside parseTag(), so the error
     * names the template and line itself.
     *
     * @throws CompileException
     */
    private function _growBody(int $bytes): void
    {
        try {
            $this->checkBodySize($bytes);
        } catch (InvalidUsageException $e) {
            throw new CompileException($e->getMessage() . " in {$this->_name} line {$this->_line}", 0, E_ERROR, $this->_name, $this->_line, $e);
        }
        $this->_body_bytes += $bytes;
    }

    /**
     * @param string|null $tag_name
     */
    public function ignore(?string $tag_name): void
    {
        $this->_ignore = $tag_name;
    }

    /**
     * @param callable $cb
     */
    public function addPostCompile(callable $cb)
    {
        $this->_post[] = $cb;
    }

    /**
     * Return PHP code of template
     *
     * @return string
     */
    public function getBody(): string
    {
        return implode('', $this->_body);
    }

    /**
     * Return PHP code for saving to file
     *
     * @return string
     */
    public function getTemplateCode(): string
    {
        $before = $this->_before ? implode("\n", $this->_before) . "\n" : "";
        return "<?php \n" .
        // no template name here: a name with `*/` would close the comment and run as PHP;
        // the name is in the properties below, through var_export()
        "/** pbFenom template compiled at " . date('Y-m-d H:i:s') . " */\n" .
        $before . // some code 'before' template
        "return new pbFenom\\Render(\$fenom, " . $this->_getClosureSource() . ", array(\n" .
        "\t'options' => {$this->_options},\n" .
        "\t'scm' => " . var_export($this->_scm, true) . ",\n" .
        "\t'name' => " . var_export($this->_name, true) . ",\n" .
        "\t'base_name' => " . var_export($this->_base_name, true) . ",\n" .
        "\t'time' => " . var_export($this->_time, true) . ",\n" .
        "\t'depends' => " . var_export($this->_depends, true) . ",\n" .
        "\t'macros' => " . $this->_getMacrosArray() . ",\n
        ));\n";
    }

    /**
     * Make array with macros code
     * @return string
     */
    private function _getMacrosArray(): string
    {
        if ($this->macros) {
            $macros = array();
            foreach ($this->macros as $name => $m) {
                if ($m["recursive"]) {
                    $macros[] = "\t\t'" . $name . "' => function (\$var, \$tpl) {\n?>" . $m["body"] . "<?php\n}";
                }
            }
            return "array(\n" . implode(",\n", $macros) . ")";
        } else {
            return 'array()';
        }
    }

    /**
     * Return closure code
     * @return string
     */
    private function _getClosureSource(): string
    {
        return "function (mixed \$var, mixed \$tpl) {\n?>" . $this->getBody() . "<?php\n}";
    }

    /**
     * Runtime execute template.
     *
     * @param array $values input values
     * @throws CompileException
     * @return array
     */
    public function display(array $values): array
    {
        if (!$this->_code) {
            // Rendering a template that was never written to disk (DISABLE_CACHE, or
            // compileCode()). Loaded through a stream wrapper rather than eval() so the
            // template name reaches the error message and the stack trace.
            [$code, $macros] = CodeStream::evaluate(
                'return [' . $this->_getClosureSource() . ', ' . $this->_getMacrosArray() . '];',
                $this->_name
            );
            $this->_code   = $code;
            $this->_macros = $macros;
            if (!$this->_code) {
                throw new CompileException("Fatal error while creating the template");
            }
        }
        return parent::display($values);

    }

    /**
     * Add depends: the template itself and, transitively, every template it depends on.
     * $tpl is compiled by now ({import}, {use}, {insert}, a parent of {extends}, an
     * {include} under FORCE_INCLUDE), so its own list already holds what it compiled in
     * from further templates; without them an edit two levels down was never seen under
     * AUTO_RELOAD. Keyed by scheme and name, so a template reached twice is listed once.
     * @param Render $tpl
     */
    public function addDepend(Render $tpl)
    {
        $this->_depends[$tpl->getScm()][$tpl->getBaseName()] = $tpl->getTime();
        if ($tpl !== $this) {
            foreach ($tpl->getDepends() as $scm => $templates) {
                $this->_depends[$scm] = ($this->_depends[$scm] ?? []) + $templates;
            }
        }
    }

    /**
     * Output the value
     *
     * @param string $data
     * @param bool|null $escape
     * @return string
     */
    public function out(string $data, ?bool $escape = null): string
    {
        if ($escape === null) {
            $escape = $this->_options & pbFenom::AUTO_ESCAPE;
        }
        if ($escape) {
            // Flags come from Modifier so the inlined escape and the |escape modifier
            // can never drift apart. See Modifier::HTML_ESCAPE_FLAGS for why not ENT_COMPAT.
            // Passing the charset makes PHP parse the encoding name on every call.
            // When it already matches default_charset the argument is pure overhead;
            // the charset is part of the compile-cache signature, so this stays correct.
            $args = strcasecmp(pbFenom::$charset, (string)ini_get('default_charset')) === 0
                ? ""
                : ", " . var_export(pbFenom::$charset, true);
            // Markup::escape() prints a string some template rendered under auto_escape as
            // it is ({$bids_html} holding a fetch() result) and escapes everything else.
            // Its cast keeps null quiet and turns an array into "Array" with the same
            // warning as unescaped output, instead of a TypeError.
            return "echo \\pbFenom\\Markup::escape($data, " . Modifier::HTML_ESCAPE_FLAGS . "$args);";
        } else {
            return "echo $data;";
        }
    }

    /**
     * Output the expression of a tag: {$a}, {$a|upper}, {func($a)}.
     *
     * auto_escape is left out only when the last operation of the whole expression is
     * the built-in Modifier::escape applied as a modifier with a strategy written in the
     * template and safe in HTML text and in a quoted attribute alike — the default html,
     * attr, href, url, query ({$a|escape}, {$a|lower|e:'href'}). The expression's code is
     * then the very call parseOneModifier() compiled, so nothing — another modifier, ~, an
     * operator, ?:, ??, brackets — touches the modifier's result, and escaping it again
     * only broke it (`&amp;amp;`). js and a strategy in a variable stay under auto_escape:
     * a JS literal's bare quotes would close a quoted attribute. Decided here, at compile
     * time, from how the expression was built; the value is never inspected.
     *
     * @param Tokenizer $tokens
     * @return string
     */
    private function outExpr(Tokenizer $tokens): string
    {
        $this->_escape_call = null;
        $code = $this->parseExpr($tokens);
        return $this->out($code, $code === $this->_escape_call ? false : null);
    }

    /**
     * Import block from another template
     * @param string $tpl
     * @throws CompileException
     */
    public function importBlocks(string $tpl)
    {
        $donor = $this->_fenom->compile($tpl, false);
        foreach ($donor->blocks as $name => $block) {
            if (!isset($this->blocks[$name])) {
                $block['import']     = $this->getName();
                $this->blocks[$name] = $block;
            }
        }
        $this->addDepend($donor);
    }

    /**
     * Extends the template
     * @param string $tpl
     * @return \pbFenom\Template parent
     * @throws CompileException
     */
    public function extend(string $tpl): Template
    {
        if (!$this->isStageDone(self::COMPILE_STAGE_PARSED)) {
            $this->compile();
        }
        $parent           = $this->_fenom->getRawTemplate()->load($tpl, false);
        $parent->blocks   = &$this->blocks;
        $parent->macros   = &$this->macros;
        $parent->_before  = &$this->_before;
        $parent->extended = $this->getName();
        if (!$this->ext_stack) {
            $this->ext_stack[] = $this->getName();
        }
        $this->ext_stack[] = $parent->getName();
        if (count($this->ext_stack) > \pbFenom::$max_template_depth) {
            throw new CompileException(
                "Template inheritance is too deep (" . count($this->ext_stack) . "), "
                . "probably a cycle: " . implode(' -> ', $this->ext_stack)
            );
        }
        $parent->_options  = $this->_options;
        $parent->ext_stack = $this->ext_stack;
        $parent->compile();
        $this->_body = $parent->_body;
        $this->_body_bytes = $parent->_body_bytes;
        $this->_src  = $parent->_src;
        $this->addDepend($parent);
        return $parent;
    }

    /**
     * Tag router
     * @param Tokenizer $tokens
     *
     * @throws SecurityException
     * @throws CompileException
     * @return string executable PHP code
     */
    public function parseTag(Tokenizer $tokens): string
    {
        try {
            if ($tokens->is(Tokenizer::MACRO_STRING)) {
                return $this->parseAct($tokens);
            } elseif ($tokens->is('/')) {
                return $this->parseEndTag($tokens);
            } else {
                return $this->outExpr($tokens);
            }
        } catch (InvalidUsageException $e) {
            throw new CompileException($e->getMessage() . " in {$this->_name} line {$this->_line}", 0, E_ERROR, $this->_name, $this->_line, $e);
        } catch (ProviderNotFoundException $e) {
            // an unknown provider scheme is an ordinary compile error, not a policy violation
            throw new CompileException($e->getMessage() . " in {$this->_name} line {$this->_line}, near '{" . $tokens->getSnippetAsString(0, 0) . "' <- there", 0, E_ERROR, $this->_name, $this->_line, $e);
        } catch (\LogicException $e) {
            // \LogicException is the idiom for a policy violation, built-in and in
            // third-party tag compilers alike
            throw new SecurityException($e->getMessage() . " in {$this->_name} line {$this->_line}, near '{" . $tokens->getSnippetAsString(0, 0) . "' <- there", 0, E_ERROR, $this->_name, $this->_line, $e);
        } catch (\Throwable $e) {
            throw new CompileException($e->getMessage() . " in {$this->_name} line {$this->_line}, near '{" . $tokens->getSnippetAsString(0, 0) . "' <- there", 0, E_ERROR, $this->_name, $this->_line, $e);
        }
    }

    /**
     * Close tag handler
     *
     * @param Tokenizer $tokens
     * @return string
     * @throws TokenizeException
     */
    public function parseEndTag(Tokenizer $tokens): string
    {
        $name = $tokens->getNext(Tokenizer::MACRO_STRING);
        $tokens->next();
        if (!$this->_stack) {
            throw new TokenizeException("Unexpected closing of the tag '$name', the tag hasn't been opened");
        }
        /** @var Tag $tag */
        $tag = array_pop($this->_stack);
        if ($tag->name !== $name) {
            throw new TokenizeException("Unexpected closing of the tag '$name' (expecting closing of the tag {$tag->name}, opened in line {$tag->line})");
        }
        return $tag->end($tokens);
    }

    /**
     * Parse action {action ...} or {action(...) ...}
     *
     * @static
     * @param Tokenizer $tokens
     * @throws \LogicException
     * @throws \RuntimeException
     * @throws Error\TokenizeException
     * @return string
     */
    public function parseAct(Tokenizer $tokens): string
    {
        $action = $tokens->get(Tokenizer::MACRO_STRING);
        $tokens->next();
        if ($tokens->is("(", T_DOUBLE_COLON, "\\") && !$tokens->isWhiteSpaced()) {
            // just invoke function or static method
            $tokens->back();
            return $this->outExpr($tokens);
        } elseif ($tokens->is('.')) {
            $name = $tokens->skip()->get(Tokenizer::MACRO_STRING);
            if ($action !== "macro") {
                $name = $action . "." . $name;
            }
            return $this->parseMacroCall($tokens, $name);
        }
        if ($info = $this->_fenom->getTag($action, $this)) {
            $tag = new Tag($action, $this, $info, $this->_body);
            if ($tokens->is(':')) { // parse tag options
                do {
                    $tag->tagOption($tokens->next()->need(T_STRING)->getAndNext());
                } while ($tokens->is(':'));
            }
            $code = $tag->start($tokens);
            if ($tag->isClosed()) {
                $tag->restoreAll();
            } else {
                $this->_stack[] = $tag;
            }
            return (string)$code;
        }

        for ($j = $i = count($this->_stack) - 1; $i >= 0; $i--) { // call function's internal tag
            if ($this->_stack[$i]->hasTag($action, $j - $i)) {
                return $this->_stack[$i]->tag($action, $tokens);
            }
        }
        if ($tags = $this->_fenom->getTagOwners($action)) { // unknown template tag
            throw new TokenizeException(
                "Unexpected tag '$action' (this tag can be used with '" . implode(
                    "', '",
                    $tags
                ) . "')"
            );
        } else {
            throw new TokenizeException("Unexpected tag '$action'");
        }
    }

    /**
     * Get current template line
     * @return int
     */
    public function getLine(): int
    {
        return $this->_line;
    }

    /**
     * Parse expressions. The mix of operators and terms.
     *
     * @param Tokenizer $tokens
     * @param bool $is_var
     * @return string
     * @phpstan-impure moves the tokenizer and records the last |escape call (outExpr())
     */
    public function parseExpr(Tokenizer $tokens, ?bool &$is_var = false): string
    {
        $exp  = array();
        $var  = false; // last term was: true - variable, false - mixed
        $nullsafe = false; // last term was a plain path through ?->: checked like a variable, never written
        $op   = false; // last exp was operator
        $cond = false; // was comparison operator
        $coalesce = false; // was ?? since $start
        $start = 0; // first item after the last operator PHP ranks below a ternary
        $cond_start = 0; // first item of a ternary's condition: after the last and, or, xor or assignment
        $check_start = 0; // first item a check operator ($a?, $a!) tests: also after the last &&, ||
        while ($tokens->valid()) {
            // parse term
            $term = $this->parseTerm($tokens, $var, -1, $nullsafe); // term of the expression
            if ($term !== "") {
                // a plain path through ?-> cannot be written to (parseTerm() refuses that),
                // but it is checked like a plain variable: isset($a?->b) and
                // empty($a?->b) are valid PHP and quiet on a missing property
                $var = $var || $nullsafe;
                if ($tokens->is('~') && !$tokens->isNext('=')) {
                    // concatenation takes its operands before any other binary operator
                    $term = $this->parseConcat($tokens, $term);
                    $var  = false;
                }
                // test or containment operator: $a is set, $a in $b, ... It takes the term,
                // and a ternary or a binary operator may follow: {if $a is set && $b}
                while ($tokens->is(T_STRING)) {
                    $operator = $tokens->current();
                    if ($operator == "is") {
                        $term = $this->parseIs($tokens, $term, $var);
                    } elseif ($operator == "in" || ($operator == "not" && $tokens->isNextToken("in"))) {
                        $term = $this->parseIn($tokens, $term);
                    } else {
                        break;
                    }
                    $var = false;
                }
                if ($tokens->is('?', '!')) {
                    if ($coalesce) {
                        // PHP ranks ?? above a ternary: {$a ?? $b ?: "c"} tests ($a ?? $b), not $b.
                        // A ternary tests a plain variable without a notice, so a
                        // trailing one stays quiet too: ($a ?? $b ?? null)
                        if ($var) {
                            $term .= ' ?? null';
                        }
                        $term = '(' . implode(' ', array_splice($exp, $start)) . ' ' . $term . ')';
                        $coalesce = false;
                        $var  = false;
                    } else {
                        // Arithmetic, comparison, bitwise operators, && and || rank above a
                        // ternary, as in PHP: {$a && $b == 1 ? …} tests ($a && $b == 1). A check
                        // operator without branches ($b?, $b!) tests the operand after the last
                        // && or ||, so {if $a && $b!} stays $a && isset($b).
                        $check = !$tokens->isNext(':', '?') && (!$tokens->nextToken()
                                || $tokens->isNext(Tokenizer::MACRO_BINARY, Tokenizer::MACRO_BOOLEAN, Tokenizer::MACRO_MATH));
                        $from  = $check ? $check_start : $cond_start;
                        if (count($exp) > $from) {
                            $term = '(' . implode(' ', array_splice($exp, $from)) . ' ' . $term . ')';
                            $var  = false;
                        }
                    }
                    $term = $this->parseTernary($tokens, $term, $var);
                    $var  = false;
                }
                $exp[] = $term;
                $op    = false;
            } else {
                break;
            }
            if (!$tokens->valid()) {
                break;
            }
            // parse operator
            if ($tokens->is(Tokenizer::MACRO_BINARY)) { // binary operator: $a + $b, $a <= $b, ...
                if ($tokens->is(Tokenizer::MACRO_COND)) { // comparison operator
                    if ($cond) {
                        break;
                    }
                    $cond = true;
                } elseif ($tokens->is(Tokenizer::MACRO_BOOLEAN)) {
                    $cond = false;
                    $check_start = count($exp) + 1;
                }
                if ($tokens->is(T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR)) {
                    $coalesce = false;
                    $start = $cond_start = $check_start = count($exp) + 1;
                }
                $op = $tokens->getAndNext();
            } elseif ($tokens->is(T_COALESCE)) { // null coalescing: $a ?? $b, PHP itself applies associativity and precedence
                $coalesce = true;
                $op = $tokens->getAndNext();
            } elseif ($tokens->is(Tokenizer::MACRO_EQUALS, '[')) { // assignment operator: $a = 4, $a += 3, $a ??= 5, ...
                if (!$var) {
                    break;
                }
                $op = $tokens->getAndNext();
                if ($op == '[') {
                    $tokens->need(']')->next()->need('=')->next();
                    $op = '[]=';
                }
                $coalesce = false;
                $start = $cond_start = $check_start = count($exp) + 1;
            } elseif ($tokens->is('|')) { // bitwise or: $a | $b; a "|" before a name is a modifier, see parseTerm()
                $op = $tokens->getAndNext();
            } elseif ($tokens->is('~') && $tokens->isNext('=')) { // assignment with concatenation: $a ~= 'asd'
                if (!$var) {
                    break;
                }
                $tokens->next()->next();
                $op = ".=";
                $coalesce = false;
                $start = $cond_start = $check_start = count($exp) + 1;
            } else {
                break;
            }
            if ($op) {
                $exp[] = $op;
            }
        }

        if ($op || !$exp) {
            throw new UnexpectedTokenException($tokens);
        }

        if (count($exp) == 1 && $var && !$nullsafe) {
            $is_var = true;
        }
        return implode(' ', $exp);
    }

    /**
     * Parse any term of expression: -2, ++$var, 'adf'
     *
     * @param Tokenizer $tokens
     * @param bool $is_var is parsed term - plain variable
     * @param int $allows
     * @param bool $nullsafe is parsed term a plain variable path through ?-> ({$a?->b}): read-only,
     *                       so $is_var is false, but it may be checked with isset()/empty()
     * @return string
     */
    public function parseTerm(Tokenizer $tokens, ?bool &$is_var = false, int $allows = -1, ?bool &$nullsafe = false): string
    {
        $is_var = false;
        $nullsafe = false;
        if ($tokens->is(Tokenizer::MACRO_UNARY)) {
            $unary = $tokens->getAndNext();
        } else {
            $unary = "";
        }
        switch ($tokens->key()) {
            case T_LNUMBER:
            case T_DNUMBER:
                $code = $unary . $this->parseScalar($tokens);
                break;
            case T_CONSTANT_ENCAPSED_STRING:
            case '"':
            case T_ENCAPSED_AND_WHITESPACE:
                if ($unary) {
                    throw new UnexpectedTokenException($tokens->back());
                }
                $code = $this->parseScalar($tokens);
                break;
            /** @noinspection PhpMissingBreakStatementInspection */
            case '$':
                $code = $this->parseAccessor($tokens, $is_var);
                if (!$is_var) {
                    // an accessor that ends in a ?-> path ({$.probe?->run()}) is not a
                    // variable either, so the call after it is checked here
                    if($tokens->is(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR) || $this->isMethodCallNext($tokens)) {
                        if ($this->_options & pbFenom::DENY_METHODS) {
                            throw new \LogicException("Forbidden to call methods");
                        }
                        $code = $unary . $this->parseChain($tokens, $code);
                    } else {
                        $code = $unary . $code;
                    }
                    break;
                }
            /* no break */
            case T_VARIABLE:
                if (!isset($code)) {
                    $code = $this->parseReadVariable($tokens, null, $nullsafe);
                }
                // a writable accessor (ACCESSOR_VAR, ACCESSOR_PROPERTY) comes here with $is_var
                // set. Only the plain path is a variable: isset() of a call, of ++/--, of the
                // FORCE_VERIFY wrapper or after a unary operator ({-$a is set}) is a fatal
                // error of PHP when it loads the compiled template
                $is_var = false;
                if ($this->isMethodCallNext($tokens)) {
                    if ($this->_options & pbFenom::DENY_METHODS) {
                        throw new \LogicException("Forbidden to call methods");
                    }
                    $nullsafe = false;
                    $code = $unary . $this->parseChain($tokens, $code);
                } elseif ($nullsafe && ($tokens->is(Tokenizer::MACRO_INCDEC, Tokenizer::MACRO_EQUALS)
                        || ($tokens->is('[') && $tokens->isNext(']')) || ($tokens->is('~') && $tokens->isNext('=')))) {
                    // PHP refuses ?-> in a write context when it compiles the template, with a
                    // fatal error: refuse it here in every mode, FORCE_VERIFY included
                    throw new InvalidUsageException(self::NULLSAFE_WRITE);
                } elseif ($tokens->is(Tokenizer::MACRO_INCDEC)) {
                    if ($this->_options & pbFenom::FORCE_VERIFY) {
                        $code = $unary . '(isset(' . $code . ') ? ' . $code . $tokens->getAndNext() . ' : null)';
                    } else {
                        $code = $unary . $code . $tokens->getAndNext();
                    }
                } elseif ($unary === '' && $this->isAssignmentNext($tokens)) {
                    // the target of an assignment ({$a = 1}, {$a.b += 1}, {$a[] = 1},
                    // {$a ~= "x"}) is written, not read: no FORCE_VERIFY wrapper, which
                    // is not a variable and made every assignment "Unexpected token '='"
                    $is_var = true;
                } else {
                    if ($this->_options & pbFenom::FORCE_VERIFY) {
                        $nullsafe = false;
                        $code = $unary . '(isset(' . $code . ') ? ' . $code . ' : null)';
                    } elseif ($nullsafe) {
                        // isset(-$a?->b) is not PHP: a unary operator makes it an expression
                        $nullsafe = $unary === '';
                        $code     = $unary . $code;
                    } else {
                        $is_var = $unary === '';
                        $code   = $unary . $code;
                    }
                }
                break;
            case T_DEC:
            case T_INC:
                if ($this->_options & pbFenom::FORCE_VERIFY) {
                    $op   = $tokens->getAndNext();
                    $var  = $this->parseVariable($tokens);
                    $code = $unary . '(isset(' . $var . ') ? ' . $op . $var . ' : null)';
                } else {
                    $code = $unary . $tokens->getAndNext() . $this->parseVariable($tokens);
                }
                break;
            case '(':
                $tokens->next();
                $code = $unary . "(" . $this->parseExpr($tokens) . ")";
                $tokens->need(")")->next();
                break;
            case T_STRING:
                if ($tokens->isSpecialVal()) {
                    $code = $unary . $tokens->getAndNext();
                } elseif ($tokens->isNext("(") && !$tokens->getWhitespace()) {
                    $func = $this->_fenom->getModifier($modifier = $tokens->current(), $this);
                    if (!$func) {
                        throw new \Exception("Function " . $tokens->getAndNext() . " not found");
                    }
                    if (!is_string($func)) { // dynamic modifier
                        $call = 'call_user_func_array($tpl->getStorage()->getModifier("' . $modifier . '"), array' . $this->parseArgs($tokens->next()) . ')'; // @todo optimize
                    } else {
                        $call = $func . $this->parseArgs($tokens->next());
                    }
                    $code = $unary . $this->parseChain($tokens, $call);
                    // {chunk('card')} is {'card'|chunk}: a safe modifier called as a function
                    if ($code === $call && $this->_fenom->isSafeModifier($modifier)) {
                        $this->_escape_call = $code;
                    }
                } elseif ($tokens->isNext("\\", T_DOUBLE_COLON)) {
                    $method = $this->parseStatic($tokens);
                    $args   = $this->parseArgs($tokens);
                    $code   = $unary . $this->parseChain($tokens, $method . $args);
                } else {
                    return "";
                }
                break;
            case T_ISSET:
            case T_EMPTY:
                $func = $tokens->getAndNext();
                if ($tokens->is("(") && $tokens->isNext(T_VARIABLE)) {
                    $code = $unary . $func . "(" . $this->parseReadVariable($tokens->next()) . ")";
                    $tokens->need(')')->next();
                } else {
                    throw new TokenizeException("Unexpected token " . $tokens->getNext() . ", isset() and empty() accept only variables");
                }
                break;
            case '[':
                if ($unary) {
                    throw new UnexpectedTokenException($tokens->back());
                }
                $code = $this->parseArray($tokens);
                break;
            default:
                if ($unary) {
                    throw new UnexpectedTokenException($tokens->back());
                } else {
                    return "";
                }
        }
        if (($allows & self::TERM_MODS) && $this->isModifierNext($tokens)) {
            $code   = $this->parseModifier($tokens, $code);
            $is_var = false;
            $nullsafe = false;
        }
        if (($allows & self::TERM_RANGE) && $tokens->is('.') && $tokens->isNext('.')) {
            $tokens->next()->next();
            $to = $this->parseTerm($tokens, $to_is_var, 0);
            if ($to === "") {
                throw new UnexpectedTokenException($tokens);
            }
            // modifiers belong to the end of the range ({0..$max|min:10}), up to a |range,
            // which steps the whole range: {1..10|range:3}. Before 1.2.0 that |range got
            // the end number and failed with a TypeError, so no working template changes.
            while ($this->isModifierNext($tokens) && !$tokens->isNextToken('range')) {
                $to = $this->parseOneModifier($tokens, $to);
            }
            $code   = '(new \pbFenom\RangeIterator(' . $code . ', ' . $to . '))';
            if ($this->isModifierNext($tokens)) {
                $code = $this->parseModifier($tokens, $code);
            }
            $is_var = false;
            $nullsafe = false;
        }
        return $code;
    }

    /**
     * Whether the current token is a "|" that starts a modifier: one followed by a name.
     * Any other "|" is the bitwise or operator: {$a | $b}, {($flags | 4)}.
     *
     * @param Tokenizer $tokens
     * @return bool
     */
    private function isModifierNext(Tokenizer $tokens): bool
    {
        return $tokens->is('|') && $tokens->isNext(Tokenizer::MACRO_STRING, '\\');
    }

    /**
     * Whether the current token starts an assignment to the variable before it:
     * =, +=, …, ??=, [] = or ~=, see parseExpr().
     *
     * @param Tokenizer $tokens
     * @return bool
     */
    private function isAssignmentNext(Tokenizer $tokens): bool
    {
        return $tokens->is(Tokenizer::MACRO_EQUALS)
            || ($tokens->is('[') && $tokens->isNext(']'))
            || ($tokens->is('~') && $tokens->isNext('='));
    }

    /**
     * Whether the current token is the "(" of a method call: one after ->name or ?->name.
     *
     * @param Tokenizer $tokens
     * @return bool
     */
    private function isMethodCallNext(Tokenizer $tokens): bool
    {
        return $tokens->is('(') && ($tokens->hasBackList(T_STRING, T_OBJECT_OPERATOR)
                || $tokens->hasBackList(T_STRING, T_NULLSAFE_OBJECT_OPERATOR));
    }

    /**
     * Parse string concatenation: 'asd' ~ $var ~~ $var2 (~~ adds a space).
     * Every operand is a term, so concatenation binds tighter than any binary operator
     * on both sides: {$a + $b ~ "x"} is $a + ($b . "x"), {$a ~ $b + 1} is ($a . $b) + 1.
     *
     * @param Tokenizer $tokens
     * @param string $first the term before the first ~
     * @return string
     */
    private function parseConcat(Tokenizer $tokens, string $first): string
    {
        $concat = array($first);
        while ($tokens->is('~') && !$tokens->isNext('=')) {
            $tokens->next();
            if ($tokens->is(T_LNUMBER, T_DNUMBER)) {
                $concat[] = "strval(" . $this->parseTerm($tokens) . ")";
            } else {
                if ($tokens->is('~')) {
                    $tokens->next();
                    $concat[] = "' '";
                }
                $term = $this->parseTerm($tokens);
                if ($term === "") {
                    throw new UnexpectedTokenException($tokens);
                }
                $concat[] = "strval(" . $term . ")";
            }
        }
        return "(" . implode(".", $concat) . ")";
    }

    /**
     * Parse call-chunks: $var->func()->func()->prop->func()->..., with ?-> as well
     * @param Tokenizer $tokens
     * @param string $code start point (it is $var)
     * @return string
     */
    public function parseChain(Tokenizer $tokens, string $code): string
    {
        do {
            if ($tokens->is('(')) {
                // Every "(" here calls something on the value the chain has reached: a
                // method after ->name, or the value itself (__invoke). DENY_METHODS must
                // hold whatever started the chain — a function, modifier, static method
                // or accessor, not only a template variable.
                if ($this->_options & pbFenom::DENY_METHODS) {
                    throw new \LogicException("Forbidden to call methods");
                }
                $code .= $this->parseArgs($tokens);
            }
            if ($tokens->is(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR)) {
                // the operator must be followed by a name: {mk()->5} used to loop here
                // forever, the loop going on at a "->" it never took
                $code .= $tokens->getAndNext() . $tokens->get(T_STRING);
                $tokens->next();
            }
            if ($tokens->current() === "." || $tokens->current() === "[") {
                $code = substr($code, 0, -strlen($tokens->prevToken()[1]));
                $code .= $this->parseReadVariable($tokens, $tokens->prevToken()[1]);
            }
        } while ($tokens->is('(', T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR));

        return $code;
    }

    /**
     * @var array<string, string[]> template var name => stack of PHP expressions.
     * A {foreach} binds its value to a local reference so the body reads one hash
     * level instead of two; $var[...] stays populated through that reference, so
     * {include}, macros and $.tpl still observe the variable.
     */
    private array $_var_aliases = [];

    /**
     * Alias a template variable to a PHP expression for the current scope.
     */
    public function pushVarAlias(string $name, string $expr): void
    {
        $this->_var_aliases[$name][] = $expr;
    }

    /**
     * Drop the innermost alias of a template variable.
     */
    public function popVarAlias(string $name): void
    {
        array_pop($this->_var_aliases[$name]);
        if (!$this->_var_aliases[$name]) {
            unset($this->_var_aliases[$name]);
        }
    }

    /**
     * Hide every alias while compiling a body that becomes its own PHP scope
     * (a recursive macro closure), where the local temporaries do not exist.
     *
     * @return array<string, string[]> state to hand back to restoreVarAliases()
     */
    public function suspendVarAliases(): array
    {
        $saved = $this->_var_aliases;
        $this->_var_aliases = [];
        return $saved;
    }

    /**
     * @param array<string, string[]> $saved
     */
    public function restoreVarAliases(array $saved): void
    {
        $this->_var_aliases = $saved;
    }

    /**
     * PHP expression that reads a template variable.
     */
    public function getVarAccess(string $name): string
    {
        if (isset($this->_var_aliases[$name])) {
            return end($this->_var_aliases[$name]);
        }
        return '$var["' . $name . '"]';
    }

    /**
     * Active aliases, template var name => PHP local holding the reference.
     *
     * @return array<string, string>
     */
    public function getVarLocals(): array
    {
        $locals = [];
        foreach ($this->_var_aliases as $name => $stack) {
            $locals[(string)$name] = (string)end($stack);
        }
        return $locals;
    }

    /**
     * PHP expression that hands $var to other code by value ({include}, $.fetch(),
     * callbacks). While a {foreach} alias is active $var holds a *reference* to the
     * local, and a copy of $var shares that element, so a write in the callee would
     * reach the parent's loop variable. The active aliases are therefore passed as
     * plain values ahead of $var, which hides the referenced elements. {include}
     * is a statement and unbinds the locals instead (Compiler::includeScope()).
     */
    public function getVarExport(): string
    {
        if (!$this->_var_aliases) {
            return '$var';
        }
        $pairs = [];
        foreach ($this->getVarLocals() as $name => $local) {
            $pairs[] = var_export($name, true) . ' => ' . $local;
        }
        return 'array(' . implode(', ', $pairs) . ') + $var';
    }

    /**
     * Parse variable name: $a, $a.b, $a.b['c'], $a:index
     *
     * The variable may be written to, so the nullsafe operator ?-> is refused in it: PHP
     * refuses $a?->b = 1, $a?->b++, unset($a?->b) and a reference to $a?->b with a fatal
     * error when it compiles the template. A variable that is only read is parsed with
     * parseReadVariable().
     *
     * @param Tokenizer $tokens
     * @param string|null $var
     * @return string|null
     * @throws CompileException
     * @throws InvalidUsageException on ?->
     */
    public function parseVariable(Tokenizer $tokens, ?string $var = null): ?string
    {
        return $this->_parseVariable($tokens, $var, false, $nullsafe);
    }

    /**
     * Parse a variable that is only read: like parseVariable(), and the nullsafe operator
     * ?-> is accepted as well, {$user?->profile?->name}.
     *
     * @param Tokenizer $tokens
     * @param string|null $var
     * @param bool $nullsafe whether the path has a ?-> of its own (one inside [...] does
     *                       not count): the caller must not write to it then
     * @return string|null
     * @throws CompileException
     */
    public function parseReadVariable(Tokenizer $tokens, ?string $var = null, ?bool &$nullsafe = false): ?string
    {
        return $this->_parseVariable($tokens, $var, true, $nullsafe);
    }

    /**
     * @param Tokenizer $tokens
     * @param string|null $var
     * @param bool $read whether ?-> is accepted
     * @param bool|null $nullsafe set to whether the path has a ?->
     * @param-out bool $nullsafe
     * @return string
     */
    private function _parseVariable(Tokenizer $tokens, ?string $var, bool $read, ?bool &$nullsafe): string
    {
        $nullsafe = false;
        if (!$var) {
            if ($tokens->isNext('@')) {
//                $v = $tokens->get(T_VARIABLE);
                $prop = $tokens->next()->next()->get(T_STRING);
                if ($tag = $this->getParentScope("foreach")) {
                    $tokens->next();
                    return Compiler::foreachProp($tag, $prop);
                } else {
                    throw new UnexpectedTokenException($tokens);
                }
            } else {
                $var = $this->getVarAccess(substr($tokens->get(T_VARIABLE), 1));
                $tokens->next();
            }
        }
        while ($t = $tokens->key()) {
            if ($t === ".") {
                $tokens->next();
                if ($tokens->is(T_VARIABLE)) {
                    $key = '[ ' . $this->getVarAccess(substr($tokens->getAndNext(), 1)) . ' ]';
                } elseif ($tokens->is(Tokenizer::MACRO_STRING)) {
                    $key = '["' . $tokens->getAndNext() . '"]';
                } elseif ($tokens->is(Tokenizer::MACRO_SCALAR)) {
                    $key = "[" . $tokens->getAndNext() . "]";
                } elseif ($tokens->is('"')) {
                    $key = "[" . $this->parseQuote($tokens) . "]";
                } elseif ($tokens->is('.')) {
                    $tokens->back();
                    break;
                } else {
                    throw new UnexpectedTokenException($tokens);
                }
                $var .= $key;
            } elseif ($t === "[") {
                if ($tokens->isNext(']')) {
                    break;
                }
                $tokens->next();
                if ($tokens->is(Tokenizer::MACRO_STRING)) {
                    if ($tokens->isNext("(")) {
                        $key = "[" . $this->parseExpr($tokens) . "]";
                    } else {
                        $key = '["' . $tokens->current() . '"]';
                        $tokens->next();
                    }
                } else {
                    $key = "[" . $this->parseExpr($tokens) . "]";
                }
                $tokens->get("]");
                $tokens->next();
                $var .= $key;
            } elseif ($t === T_OBJECT_OPERATOR) {
                $var .= "->" . $tokens->getNext(T_STRING);
                $tokens->next();
            } elseif ($t === T_NULLSAFE_OBJECT_OPERATOR) {
                if (!$read) {
                    throw new InvalidUsageException(self::NULLSAFE_WRITE);
                }
                $var .= "?->" . $tokens->getNext(T_STRING);
                $tokens->next();
                $nullsafe = true;
            } else {
                break;
            }
        }
        return $var;
    }

    /**
     * Parse accessor
     * @param Tokenizer $tokens
     * @param bool $is_var
     * @return string
     */
    public function parseAccessor(Tokenizer $tokens, ?bool &$is_var = false): string
    {
        $accessor = $tokens->need('$')->next()->need('.')->next()->current();
        if (($this->_options & pbFenom::DENY_ACCESSOR)
            && !$this->getStorage()->isAllowedAccessor($accessor)) {
            // DENY_ACCESSOR used to be declared and mapped in setOptions() but never
            // checked anywhere, so `disable_accessor` silently enforced nothing.
            throw new \LogicException("Accessor \$.$accessor is disabled");
        }
        $parser   = $this->getStorage()->getAccessor($accessor);
        $is_var   = false;
        if ($parser) {
            if (is_array($parser)) {
                if (isset($parser['callback'])) {
                    $tokens->next();
                    return 'call_user_func($tpl->getStorage()->getAccessor(' . var_export($accessor, true) .
                    ', "callback"), ' . var_export($accessor, true) . ', $tpl, ' . $this->getVarExport() . ')';
                } else {
                    return call_user_func_array(
                        $parser['parser'], [
                            $parser['accessor'],
                            $tokens->next(),
                            $this,
                            &$is_var
                        ]
                    );
                }
            } else {
                return call_user_func_array($parser, [$tokens->next(), $this, &$is_var]);
            }
        } else {
            throw new \RuntimeException("Unknown accessor '\$.$accessor'");
        }
    }

    /**
     * Parse ternary operator
     *
     * @param Tokenizer $tokens
     * @param $var
     * @param $is_var
     * @return string
     * @throws UnexpectedTokenException
     */
    public function parseTernary(Tokenizer $tokens, $var, $is_var): string
    {
        $empty = $tokens->is('?');
        $tokens->next();
        if ($tokens->is(":", "?")) {
            $tokens->next();
            if ($empty) {
                if ($is_var) {
                    return '(empty(' . $var . ') ? (' . $this->parseExpr($tokens) . ') : ' . $var . ')';
                } else {
                    return '(' . $var . ' ?: (' . $this->parseExpr($tokens) . '))';
                }
            } else {
                if ($is_var) {
                    return '(isset(' . $var . ') ? ' . $var . ' : (' . $this->parseExpr($tokens) . '))';
                } else {
                    return '((' . $var . ' !== null) ? ' . $var . ' : (' . $this->parseExpr($tokens) . '))';
                }
            }
        } elseif ($tokens->is(Tokenizer::MACRO_BINARY, Tokenizer::MACRO_BOOLEAN, Tokenizer::MACRO_MATH ) || !$tokens->valid()) {
            if ($empty) {
                if ($is_var) {
                    return '!empty(' . $var . ')';
                } else {
                    return '(' . $var . ')';
                }
            } else {
                if ($is_var) {
                    return 'isset(' . $var . ')';
                } else {
                    return '(' . $var . ' !== null)';
                }
            }
        } else {
            $expr1 = $this->parseExpr($tokens);
            $tokens->need(':')->skip();
            $expr2 = $this->parseExpr($tokens);
            if ($empty) {
                if ($is_var) {
                    return '(empty(' . $var . ') ? ' . $expr2 . ' : ' . $expr1 . ')';
                } else {
                    return '(' . $var . ' ? ' . $expr1 . ' : ' . $expr2 . ')';
                }
            } else {
                if ($is_var) {
                    return '(isset(' . $var . ') ? ' . $expr1 . ' : ' . $expr2 . ')';
                } else {
                    return '((' . $var . ' !== null) ? ' . $expr1 . ' : ' . $expr2 . ')';
                }
            }
        }
    }

    /**
     * Parse 'is' and 'is not' operators
     * @param Tokenizer $tokens
     * @param string $value
     * @param bool $variable
     * @return string
     * @throws InvalidUsageException
     * @see _tests
     */
    public function parseIs(Tokenizer $tokens, string $value, bool $variable = false): string
    {
        $tokens->next();
        if ($tokens->current() == 'not') {
            $invert = '!';
            $equal  = '!=';
            $tokens->next();
        } else {
            $invert = '';
            $equal  = '==';
        }
        if ($tokens->is(Tokenizer::MACRO_STRING)) {
            $action = $tokens->current();
            if (!$variable && ($action == "set" || $action == "empty")) {
                $action = "_$action";
                $tokens->next();
                return $invert . sprintf($this->_fenom->getTest($action), $value);
            } elseif ($test = $this->_fenom->getTest($action)) {
                $tokens->next();
                return $invert . sprintf($test, $value);
            } elseif ($tokens->isSpecialVal()) {
                $tokens->next();
                return '(' . $value . ' ' . $equal . '= ' . $action . ')';
            }
            return $invert . '(' . $value . ' instanceof \\' . $this->parseName($tokens) . ')';
        } elseif ($tokens->is(T_VARIABLE, '[', Tokenizer::MACRO_SCALAR, '"')) {
            return '(' . $value . ' ' . $equal . '= ' . $this->parseTerm($tokens) . ')';
        } elseif ($tokens->is("\\")) { //
            return $invert . '(' . $value . ' instanceof \\' . $this->parseName($tokens) . ')';
        } else {
            throw new InvalidUsageException("Unknown argument");
        }
    }

    /**
     * Parse 'in' and 'not in' operators
     * @param Tokenizer $tokens
     * @param string $value
     * @return string
     * @throws UnexpectedTokenException
     * @throws InvalidUsageException
     */
    public function parseIn(Tokenizer $tokens, string $value): string
    {
        $checkers = array(
            "string" => 'is_int(strpos(%2$s, %1$s))',
            "list"   => "in_array(%s, %s)",
            "keys"   => "array_key_exists(%s, %s)",
            "auto"   => '\pbFenom\Modifier::in(%s, %s)'
        );
        $checker  = null;
        $invert   = '';
        if ($tokens->current() == 'not') {
            $invert = '!';
            $tokens->next();
        }
        if ($tokens->current() !== "in") {
            throw new UnexpectedTokenException($tokens);
        }
        $tokens->next();
        if ($tokens->is(Tokenizer::MACRO_STRING)) {
            $checker = $tokens->current();
            if (!isset($checkers[$checker])) {
                throw new UnexpectedTokenException($tokens);
            }
            $tokens->next();
        }
        if ($tokens->is('[')) {
            if ($checker == "string") {
                throw new InvalidUsageException("Can not use string operation for array");
            } elseif (!$checker) {
                $checker = "list";
            }
            return $invert . sprintf($checkers[$checker], $value, $this->parseArray($tokens));
        } elseif ($tokens->is('"', T_ENCAPSED_AND_WHITESPACE, T_CONSTANT_ENCAPSED_STRING)) {
            if (!$checker) {
                $checker = "string";
            } elseif ($checker != "string") {
                throw new InvalidUsageException("Can not use array operation for string");
            }
            return $invert . sprintf($checkers[$checker], "strval($value)", $this->parseScalar($tokens));
        } elseif ($tokens->is(T_VARIABLE, Tokenizer::MACRO_INCDEC)) {
            if (!$checker) {
                $checker = "auto";
            }
            return $invert . sprintf($checkers[$checker], $value, $this->parseTerm($tokens));
        } else {
            throw new UnexpectedTokenException($tokens);
        }
    }

    /**
     * Parse method, class or constant name
     *
     * @param Tokenizer $tokens
     * @return string
     */
    public function parseName(Tokenizer $tokens): string
    {
        $tokens->skipIf("\\");
        $name = "";
        if ($tokens->is(T_STRING)) {
            $name .= $tokens->getAndNext();
            while ($tokens->is("\\")) {
                $name .= '\\' . $tokens->next()->get(T_STRING);
                $tokens->next();
            }
        }
        return $name;
    }

    /**
     * Parse scalar values
     *
     * @param Tokenizer $tokens
     * @throws Error\UnexpectedTokenException
     * @return string
     */
    public function parseScalar(Tokenizer $tokens): string
    {
        $token = $tokens->key();
        switch ($token) {
            case T_CONSTANT_ENCAPSED_STRING:
            case T_LNUMBER:
            case T_DNUMBER:
                return $tokens->getAndNext();
            case T_ENCAPSED_AND_WHITESPACE:
            case '"':
                return $this->parseQuote($tokens);
            default:
                throw new UnexpectedTokenException($tokens);
        }
    }


    /**
     * Parse string with or without variable
     *
     * @param Tokenizer $tokens
     * @throws UnexpectedTokenException
     * @return string
     */
    public function parseQuote(Tokenizer $tokens): string
    {
        if ($tokens->is('"')) {
            $stop = $tokens->current();
            $_str = '"';
            $tokens->next();
            while ($t = $tokens->key()) {
                if ($t === T_ENCAPSED_AND_WHITESPACE) {
                    $_str .= $tokens->current();
                    $tokens->next();
                } elseif ($t === T_VARIABLE) {
                    if (strlen($_str) > 1) {
                        $_str .= '".';
                    } else {
                        $_str = "";
                    }
                    // NB: this is spliced into a double-quoted PHP string literal, where
                    // PHP's own interpolation resolves it — a local alias would render as
                    // "Array". Always use the canonical $var[...] form here.
                    $var = '$var["' . substr($tokens->current(), 1) . '"]';
                    if ($this->_options & pbFenom::FORCE_VERIFY) {
                        $_str .= '(isset(' . $var . ') ? ' . $var . ' : null)';
                    } else {
                        $_str .= $var;
                    }
                    $tokens->next();
                    if ($tokens->is($stop)) {
                        $tokens->skip();
                        return $_str;
                    } else {
                        $_str .= '."';
                    }
                } elseif ($t === T_CURLY_OPEN) {
                    if (strlen($_str) > 1) {
                        $_str .= '".';
                    } else {
                        $_str = "";
                    }
                    $tokens->getNext(T_VARIABLE);
                    $_str .= '(' . $this->parseExpr($tokens) . ')';
                    if ($tokens->is($stop)) {
                        $tokens->next();
                        return $_str;
                    } else {
                        $_str .= '."';
                    }
                } elseif ($t === "}") {
                    $tokens->next();
                } elseif ($t === $stop) {
                    $tokens->next();
                    return $_str . '"';
                } else {

                    break;
                }
            }
            throw new UnexpectedTokenException($tokens);
        } elseif ($tokens->is(T_CONSTANT_ENCAPSED_STRING)) {
            return $tokens->getAndNext();
        } elseif ($tokens->is(T_ENCAPSED_AND_WHITESPACE)) {
            throw new UnexpectedTokenException($tokens);
        } else {
            return "";
        }
    }

    /**
     * Parse modifiers
     * |modifier:1:2.3:'string':false:$var:(4+5*$var3)|modifier2:"str {$var+3} ing":$arr.item
     *
     * @param Tokenizer $tokens
     * @param                    $value
     * @return string
     * @throws CompileException
     */
    public function parseModifier(Tokenizer $tokens, $value): string
    {
        while ($this->isModifierNext($tokens)) {
            $value = $this->parseOneModifier($tokens, $value);
        }
        return $value;
    }

    /**
     * Parse one modifier: |modifier:arg1:arg2
     *
     * @param Tokenizer $tokens
     * @param string $value
     * @return string
     * @throws CompileException
     */
    private function parseOneModifier(Tokenizer $tokens, string $value): string
    {
        $escape = false;
        $safe   = false;
        if ($tokens->isNext('\\')) {
            $tokens->next();
            $mods     = $this->parseStatic($tokens);
            $modifier = '';
        } else {
            $modifier = $tokens->getNext(Tokenizer::MACRO_STRING);
            if ($tokens->isNext(T_DOUBLE_COLON, "\\")) {
                $mods = $this->parseStatic($tokens);
            } else {
                $mods = $this->_fenom->getModifier($modifier, $this);
                if (!$mods) {
                    throw new CompileException("Modifier " . $tokens->current() . " not found");
                }
                // the built-in function, under whatever name: an addModifier('escape', …) of
                // something else returns whatever it likes and stays under auto_escape
                $escape = is_string($mods) && strcasecmp(ltrim($mods, '\\'), 'pbFenom\Modifier::escape') === 0;
                $safe = $this->_fenom->isSafeModifier($modifier);
                $tokens->next();
            }
        }

        $args = array();
        while ($tokens->is(":")) {
            $term = $this->parseTerm($tokens->next(), $is_var, 0);
            if ($term === "") {
                throw new UnexpectedTokenException($tokens);
            }
            $args[] = $term;
        }

        if (!is_string($mods)) { // dynamic modifier
            $mods = 'call_user_func($tpl->getStorage()->getModifier("' . $modifier . '"), ';
        } else {
            $mods .= "(";
        }
        if ($args) {
            $value = $mods . $value . ', ' . implode(", ", $args) . ')';
        } else {
            $value = $mods . $value . ')';
        }
        // only a strategy known here whose result is safe both as HTML text and inside a
        // quoted attribute: html, attr, href (htmlspecialchars()) and url, query
        // (percent-encoding leaves no quote, space, <, > or &). Not js: the quotes of its
        // literal are a bare `"`, so onclick="f({$x|escape:'js'})" needs the HTML escape of
        // auto_escape. Not a strategy in a variable, an expression or a string with {$…}.
        // a modifier the host marked as returning markup, see pbFenom::addSafeModifiers()
        if ($safe || ($escape && (!$args || preg_match(self::SAFE_ESCAPE_STRATEGY, $args[0])))) {
            $this->_escape_call = $value;
        }
        return $value;
    }

    /**
     * Parse array
     * [1, 2.3, 5+7/$var, 'string', "str {$var+3} ing", $var2, []]
     *
     * @param Tokenizer $tokens
     * @param int $count number of elements
     * @return string
     * @throws Error\UnexpectedTokenException
     */
    public function parseArray(Tokenizer $tokens, int &$count = 0): string
    {
        if ($tokens->is("[")) {
            $arr = array();
            $tokens->next();
            while ($tokens->valid()) {
                if ($tokens->is(']')) {
                    $tokens->next();
                    return 'array(' . implode(', ', $arr) . ')';
                }
                if ($tokens->is('[')) {
                    $arr[] = $this->parseArray($tokens);
                    $count++;
                } else {
                    $expr = $this->parseExpr($tokens);
                    if ($tokens->is(T_DOUBLE_ARROW)) {
                        $tokens->next();
                        $arr[] = $expr . ' => ' . $this->parseExpr($tokens);
                    } else {
                        $arr[] = $expr;
                    }
                    $count++;
                }
                if ($tokens->is(',')) {
                    $tokens->next();
                }
            }
        }
        throw new UnexpectedTokenException($tokens);
    }

    /**
     * @param Tokenizer $tokens
     * @param $name
     * @return string
     * @throws InvalidUsageException
     */
    public function parseMacroCall(Tokenizer $tokens, $name): string
    {
        $recursive = false;
        $macro     = false;

        if (isset($this->macros[$name])) {
            $macro     = $this->macros[$name];
            $recursive = $macro['recursive'];
        } else {
            foreach ($this->_stack as $scope) {
                if ($scope->name == 'macro' && $scope['name'] == $name) { // invoke recursive
                    $recursive = $scope;
                    $macro     = $scope['macro'];
                    break;
                }
            }
            if (!$macro) {
                throw new InvalidUsageException("Undefined macro '$name'");
            }
        }
        $tokens->next();
        $p    = $this->parseParams($tokens);
        $args = array();
        foreach ($macro['args'] as $arg) {
            if (isset($p[$arg])) {
                $args[$arg] = $p[$arg];
            } elseif (isset($macro['defaults'][$arg])) {
                $args[$arg] = $macro['defaults'][$arg];
            } else {
                throw new InvalidUsageException("Macro '$name' require '$arg' argument");
            }
        }
        if ($recursive) {
            if ($recursive instanceof Tag) {
                $recursive['recursive'] = true;
            }
            // var_export, not naive quoting: the macro name used to be spliced into a
            // double-quoted PHP literal unescaped
            return '$tpl->callMacro(' . var_export($name, true) . ', ' . Compiler::toArray($args) . ');';
        } else {
            // the body is pasted in whole at every call: refuse before building the copy
            $this->checkBodySize(strlen($macro["body"]));
            $vars = $this->tmpVar();
            return $vars . ' = $var; $var = ' . Compiler::toArray($args) . ';' . PHP_EOL . '?>' .
            $macro["body"] . '<?php' . PHP_EOL . '$var = ' . $vars . '; unset(' . $vars . ');';
        }
    }

    /**
     * @param Tokenizer $tokens
     * @throws \LogicException
     * @throws \RuntimeException
     * @return string
     */
    public function parseStatic(Tokenizer $tokens): string
    {
        if ($this->_options & pbFenom::DENY_STATICS) {
            throw new \LogicException("Static methods are disabled");
        }
        $tokens->skipIf("\\");
        $name = "";
        if ($tokens->is(T_STRING)) {
            $name .= $tokens->getAndNext();
            while ($tokens->is("\\")) {
                $name .= '\\' . $tokens->next()->get(T_STRING);
                $tokens->next();
            }
        }
        $tokens->need(T_DOUBLE_COLON)->next()->need(T_STRING);
        $static = $name . "::" . $tokens->getAndNext();
        if (!is_callable($static)) {
            throw new \RuntimeException("Method $static doesn't exist");
        }
        return $static;
    }

    /**
     * Parse argument list
     * (1 + 2.3, 'string', $var, [2,4])
     *
     * @param Tokenizer $tokens
     * @return string
     */
    public function parseArgs(Tokenizer $tokens): string
    {
        $_args = "(";
        $tokens->next();
        $arg = $colon = false;
        while ($tokens->valid()) {
            if (!$arg && $tokens->is(
                    T_VARIABLE,
                    T_STRING,
                    "$",
                    "(",
                    Tokenizer::MACRO_SCALAR,
                    '"',
                    Tokenizer::MACRO_UNARY,
                    Tokenizer::MACRO_INCDEC
                )
            ) {
                $_args .= $this->parseExpr($tokens);
                $arg   = true;
                $colon = false;
            } elseif (!$arg && $tokens->is('[')) {
                $_args .= $this->parseArray($tokens);
                $arg   = true;
                $colon = false;
            } elseif ($arg && $tokens->is(',')) {
                $_args .= $tokens->getAndNext() . ' ';
                $arg   = false;
                $colon = true;
            } elseif (!$colon && $tokens->is(')')) {
                $tokens->next();
                return $_args . ')';
            } else {
                break;
            }
        }

        throw new TokenizeException("Unexpected token '" . $tokens->current() . "' in argument list");
    }

    /**
     * Parse first unnamed argument
     *
     * @param Tokenizer $tokens
     * @param string|null $static
     * @return string
     */
    public function parsePlainArg(Tokenizer $tokens, ?string &$static = null): string
    {
        if ($tokens->is(T_CONSTANT_ENCAPSED_STRING)) {
            // a string followed by a modifier or an operator is the start of an expression:
            // {include "inc_" ~ $name}, {extends $a ? "a.tpl" : "b.tpl"}
            if ($tokens->isNext('|', '~', '?', '!', \T_COALESCE, \T_BOOLEAN_AND, \T_BOOLEAN_OR, Tokenizer::MACRO_MATH, Tokenizer::MACRO_COND)) {
                return $this->parseExpr($tokens);
            } else {
                $str    = $tokens->getAndNext();
                $static = stripslashes(substr($str, 1, -1));
                return $str;
            }
        } else {
            return $this->parseExpr($tokens);
        }
    }


    /**
     * Parse parameters as $key=$value
     * param1=$var param2=3 ...
     *
     * @param Tokenizer $tokens
     * @param array|null $defaults
     * @return array
     */
    public function parseParams(Tokenizer $tokens, ?array $defaults = null)
    {
        $params = array();
        while ($tokens->valid()) {
            if ($tokens->is(Tokenizer::MACRO_STRING)) {
                $key = $tokens->getAndNext();
                if ($defaults && !isset($defaults[$key])) {
                    throw new InvalidUsageException("Unknown parameter '$key'");
                }
                if ($tokens->is("=")) {
                    $tokens->next();
                    $params[$key] = $this->parseExpr($tokens);
                } else {
                    throw new InvalidUsageException("Invalid value for parameter '$key'");
                }
            } elseif ($tokens->is(Tokenizer::MACRO_SCALAR, '"', T_VARIABLE, "[", '(')) {
                $params[] = $this->parseExpr($tokens);
            } else {
                break;
            }
        }
        if ($defaults) {
            $params += $defaults;
        }

        return $params;
    }
}
