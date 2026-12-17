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
use pbFenom\Accessor;
use pbFenom\Error\CompileException;
use pbFenom\Error\ProviderNotFoundException;
use pbFenom\ProviderInterface;
use pbFenom\Render;
use pbFenom\Template;

/**
 * pbFenom Template Engine
 *
 *
 * @author     Ivan Shalganov <a.cobest@gmail.com>
 */
class pbFenom
{
    const VERSION = '1.5.0';
    const REV = 0;
    /* Actions */
    const INLINE_COMPILER = 1;
    const BLOCK_COMPILER  = 5;
    const INLINE_FUNCTION = 2;
    const BLOCK_FUNCTION  = 7;

    /* Options */
    const DENY_ACCESSOR     = 0x8;
    const DENY_METHODS      = 0x10;
    const DENY_NATIVE_FUNCS = 0x20;
    const FORCE_INCLUDE     = 0x40;
    const AUTO_RELOAD       = 0x80;
    const FORCE_COMPILE     = 0x100;
    const AUTO_ESCAPE       = 0x200;
    const DISABLE_CACHE     = 0x400;
    const FORCE_VERIFY      = 0x800;
    const DENY_PHP_CALLS    = 0x2000;
    const AUTO_STRIP        = 0x4000;
    /**
     * Emit a `/* name:line: {tag} *\/` comment before every compiled tag.
     * Useful when reading the cache; off by default because it is ~45% of the
     * generated file and costs opcache memory for no runtime benefit.
     */
    const DEBUG_COMMENTS    = 0x8000;
    /**
     * Use DENY_PHP_CALLS
     * @deprecated
     */
    const DENY_STATICS      = 0x2000;
    /**
     * Preset for untrusted templates: the four DENY_* flags together. Option key
     * `sandbox`; turning it off clears all four. Accessors can be let back in one by one
     * with allowAccessors().
     */
    const SANDBOX = self::DENY_NATIVE_FUNCS | self::DENY_METHODS | self::DENY_PHP_CALLS | self::DENY_ACCESSOR;

    /* Default parsers */
    const DEFAULT_CLOSE_COMPILER = 'pbFenom\Compiler::stdClose';
    const DEFAULT_FUNC_PARSER    = 'pbFenom\Compiler::stdFuncParser';
    const DEFAULT_FUNC_OPEN      = 'pbFenom\Compiler::stdFuncOpen';
    const DEFAULT_FUNC_CLOSE     = 'pbFenom\Compiler::stdFuncClose';
    const SMART_FUNC_PARSER      = 'pbFenom\Compiler::smartFuncParser';
    /**
     * Hands the callback the raw ($params, $tpl, $var) triple instead of mapping the
     * tag's arguments onto its signature. An explicit name for DEFAULT_FUNC_PARSER,
     * which addFunction() uses by default; addFunctionSmart() uses SMART_FUNC_PARSER.
     */
    const RAW_FUNC_PARSER        = 'pbFenom\Compiler::stdFuncParser';

    const MAX_MACRO_RECURSIVE = 32;

    /**
     * Bumped whenever the shape of a compiled template changes, so that stale
     * artifacts from an older pbFenom are not loaded. Part of getSignature().
     */
    const CACHE_FORMAT = 5;

    /**
     * @var int maximum depth of {extends}/{include} nesting before compilation aborts.
     * Without it a cyclic or self-referencing {extends} spins forever at 100% CPU,
     * below every PHP limit, and never returns.
     */
    public static int $max_template_depth = 32;

    /**
     * @var int maximum size in bytes of the compiled code a template may hold while it is
     * compiled: its body plus the bodies of the macros it defines; 0 disables the limit.
     * A non-recursive {macro} is inlined at every call, so a few hundred bytes of nested
     * macros used to grow to gigabytes and exhaust memory, under the sandbox too.
     */
    public static int $max_compiled_size = 2_097_152;

    const ACCESSOR_CUSTOM   = null;
    const ACCESSOR_VAR      = 'pbFenom\Accessor::parserVar';
    const ACCESSOR_CALL     = 'pbFenom\Accessor::parserCall';
    const ACCESSOR_PROPERTY = 'pbFenom\Accessor::parserProperty';
    const ACCESSOR_METHOD   = 'pbFenom\Accessor::parserMethod';
    const ACCESSOR_CHAIN    = 'pbFenom\Accessor::parserChain';

    public static string $charset = "UTF-8";

    /**
     * @var int maximum length of the readable template-name part of a compiled filename
     *          (a longer one is replaced by its sha1). The part is shortened further when
     *          the whole name would not fit NAME_MAX, see getCompileName().
     */
    public static int $filename_length = 200;

    /**
     * Longest file name ext4, XFS, APFS, tmpfs and most other filesystems take.
     */
    private const NAME_MAX = 255;

    /**
     * Bytes added to compile ID + readable name: ".<32 hex>.php" from getCompileName()
     * and ".<16 hex>.tmp" for the temporary file _compile() writes first.
     */
    private const COMPILE_NAME_SUFFIX = 58;

    /**
     * @var int[] of possible options, as associative array
     * @see setOptions
     */
    private static array $_options_list = [
        "disable_accessor"     => self::DENY_ACCESSOR,
        "disable_methods"      => self::DENY_METHODS,
        "disable_native_funcs" => self::DENY_NATIVE_FUNCS,
        "disable_cache"        => self::DISABLE_CACHE,
        "force_compile"        => self::FORCE_COMPILE,
        "auto_reload"          => self::AUTO_RELOAD,
        "force_include"        => self::FORCE_INCLUDE,
        "auto_escape"          => self::AUTO_ESCAPE,
        "force_verify"         => self::FORCE_VERIFY,
        "disable_php_calls"    => self::DENY_PHP_CALLS,
        "disable_statics"      => self::DENY_STATICS,
        "strip"                => self::AUTO_STRIP,
        "debug_comments"       => self::DEBUG_COMMENTS,
        "sandbox"              => self::SANDBOX,
    ];

    /**
     * @var array<string, true> accessors still available under DENY_ACCESSOR
     * @see allowAccessors
     */
    protected array $_allowed_accessors = [];

    /**
     * @var callable[]
     */
    protected array $pre_filters = [];

    /**
     * @var callable[]
     */
    protected array $filters = [];

    /**
     * @var callable[]
     */
    protected array $tag_filters = [];

    /**
     * @var string[]
     */
    protected array $call_filters = [];

    /**
     * @var callable[]
     */
    protected array $post_filters = [];

    /**
     * @var pbFenom\Render[] Templates storage
     */
    protected array $_storage = [];

    /**
     * @var string compile directory
     */
    protected string $_compile_dir = "";

    /**
     * @var bool skip the world-writable check on the compile directory
     */
    protected bool $_allow_shared_compile_dir = false;

    /**
     * @var string compile prefix ID template
     */
    protected string $_compile_id = "";

    /**
     * @var string[] compile directory for custom provider
     */
    protected array $_compiles = [];

    /**
     * @var int masked options
     */
    protected int $_options = 0;

    /**
     * @var string|null memoised getSignature() result
     */
    private ?string $_signature = null;

    /**
     * @var string|null pbFenom::$charset the memoised signature and the in-memory cache
     *      belong to; null before the first check. See _checkGlobals().
     */
    private ?string $_global_charset = null;

    /**
     * @var string|false default_charset the memoised signature and the in-memory cache belong to
     */
    private string|false $_global_default_charset = false;

    /**
     * @var array<string, string> pbFenom\Accessor::$vars the memoised signature and the
     *      in-memory cache belong to
     */
    private array $_global_accessor_vars = [];

    /**
     * @var int nesting level of the current render. A cyclic {include} otherwise
     * recurses until PHP exhausts the call stack, which is a *fatal* error:
     * uncatchable, no context, blank 500. Kept as a plain counter rather than a
     * stack of names — this is on the per-{include} hot path.
     */
    private int $_render_depth = 0;

    /**
     * @var int nesting level of compile(), for cyclic {insert}
     */
    private int $_compile_depth = 0;

    /**
     * @var int options of the getTemplate()/compile() call being compiled that the
     *      instance itself does not have; templates compiled inside it inherit them
     */
    private int $_compile_options = 0;

    /**
     * @var ProviderInterface
     */
    private ProviderInterface $_provider;
    /**
     * @var pbFenom\ProviderInterface[]
     */
    protected array $_providers = [];

    /**
     * @var string[] list of modifiers [modifier_name => callable]
     */
    protected array $_modifiers = [
        "upper"       => 'pbFenom\Modifier::upper',
        "up"          => 'pbFenom\Modifier::upper', // alias of upper
        "lower"       => 'pbFenom\Modifier::lower',
        "low"         => 'pbFenom\Modifier::lower', // alias of lower
        "date_format" => 'pbFenom\Modifier::dateFormat',
        "date"        => 'pbFenom\Modifier::date',
        "truncate"    => 'pbFenom\Modifier::truncate',
        "escape"      => 'pbFenom\Modifier::escape',
        "e"           => 'pbFenom\Modifier::escape', // alias of escape
        "unescape"    => 'pbFenom\Modifier::unescape',
        "strip"       => 'pbFenom\Modifier::strip',
        "length"      => 'pbFenom\Modifier::length',
        "iterable"    => 'pbFenom\Modifier::isIterable',
        "replace"     => 'pbFenom\Modifier::replace',
        "ereplace"    => 'pbFenom\Modifier::ereplace',
        "match"       => 'pbFenom\Modifier::match',
        "ematch"      => 'pbFenom\Modifier::ematch',
        "split"       => 'pbFenom\Modifier::split',
        "esplit"      => 'pbFenom\Modifier::esplit',
        "join"        => 'pbFenom\Modifier::join',
        "in"          => 'pbFenom\Modifier::in',
        "range"       => 'pbFenom\Modifier::range',
    ];

    /**
     * @var array<string, true> modifiers whose result is markup the template prints as is
     *      under auto_escape, see addSafeModifiers()
     */
    protected array $_safe_modifiers = [];

    /**
     * @var array<string, true> inline and block functions whose output is markup the
     *      template prints as is under auto_escape, see addSafeFunctions()
     */
    protected array $_safe_functions = [];

    /**
     * @var array of allowed PHP functions
     */
    protected array $_allowed_funcs = [
        "count"       => 1,
        "is_string"   => 1,
        "is_array"    => 1,
        "is_numeric"  => 1,
        "is_int"      => 1,
        "is_object"   => 1,
        "strtotime"   => 1,
        "gettype"     => 1,
        "is_double"   => 1,
        "json_encode" => 1,
        "json_decode" => 1,
        "ip2long"     => 1,
        "long2ip"     => 1,
        "strip_tags"  => 1,
        "nl2br"       => 1,
        "explode"     => 1,
        "implode"     => 1
    ];

    /**
     * @var array[] of compilers and functions
     */
    protected array $_actions = [
        'foreach'    => [ // {foreach ...} {break} {continue} {foreachelse} {/foreach}
            'type'       => self::BLOCK_COMPILER,
            'open'       => 'pbFenom\Compiler::foreachOpen',
            'close'      => 'pbFenom\Compiler::foreachClose',
            'tags'       => [
                'foreachelse' => 'pbFenom\Compiler::foreachElse',
                'break'       => 'pbFenom\Compiler::tagBreak',
                'continue'    => 'pbFenom\Compiler::tagContinue',
            ],
            'float_tags' => ['break' => 1, 'continue' => 1]
        ],
        'if'         => [ // {if ...} {elseif ...} {else} {/if}
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::ifOpen',
            'close' => 'pbFenom\Compiler::stdClose',
            'tags'  => [
                'elseif' => 'pbFenom\Compiler::tagElseIf',
                'else'   => 'pbFenom\Compiler::tagElse'
            ]
        ],
        'switch'     => [ // {switch ...} {case ..., ...}  {default} {/switch}
            'type'       => self::BLOCK_COMPILER,
            'open'       => 'pbFenom\Compiler::switchOpen',
            'close'      => 'pbFenom\Compiler::switchClose',
            'tags'       => [
                'case'    => 'pbFenom\Compiler::tagCase',
                'default' => 'pbFenom\Compiler::tagDefault'
            ],
        ],
        'for'        => [ // {for ...} {break} {continue} {/for}
            'type'       => self::BLOCK_COMPILER,
            'open'       => 'pbFenom\Compiler::forOpen',
            'close'      => 'pbFenom\Compiler::forClose',
            'tags'       => [
                'forelse'  => 'pbFenom\Compiler::forElse',
                'break'    => 'pbFenom\Compiler::tagBreak',
                'continue' => 'pbFenom\Compiler::tagContinue',
            ],
            'float_tags' => ['break' => 1, 'continue' => 1]
        ],
        'while'      => [ // {while ...} {break} {continue} {/while}
            'type'       => self::BLOCK_COMPILER,
            'open'       => 'pbFenom\Compiler::whileOpen',
            'close'      => 'pbFenom\Compiler::stdClose',
            'tags'       => [
                'break'    => 'pbFenom\Compiler::tagBreak',
                'continue' => 'pbFenom\Compiler::tagContinue',
            ],
            'float_tags' => ['break' => 1, 'continue' => 1]
        ],
        'include'    => [ // {include ...}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagInclude'
        ],
        'insert'     => [ // {include ...}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagInsert'
        ],
        'var'       => [ // {var ...}
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::setOpen',
            'close' => 'pbFenom\Compiler::setClose'
        ],
        'set'       => [ // {set ...}
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::setOpen',
            'close' => 'pbFenom\Compiler::setClose'
        ],
        'add'       => [ // {add ...}
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::setOpen',
            'close' => 'pbFenom\Compiler::setClose'
        ],
        'do'     => [ // {do ...}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagDo'
        ],
        'block'      => [ // {block ...} {parent} {/block}
            'type'       => self::BLOCK_COMPILER,
            'open'       => 'pbFenom\Compiler::tagBlockOpen',
            'close'      => 'pbFenom\Compiler::tagBlockClose',
            'tags'       => ['parent' => 'pbFenom\Compiler::tagParent'],
            'float_tags' => ['parent' => 1]
        ],
        'extends'    => [ // {extends ...}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagExtends'
        ],
        'use'        => [ // {use}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagUse'
        ],
        'filter'     => [ // {filter} ... {/filter}
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::filterOpen',
            'close' => 'pbFenom\Compiler::filterClose'
        ],
        'macro'      => [
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::macroOpen',
            'close' => 'pbFenom\Compiler::macroClose'
        ],
        'import'     => [
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagImport'
        ],
        'cycle'      => [
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagCycle'
        ],
        'raw'        => [
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagRaw'
        ],
        'autoescape' => [ // deprecated
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::escapeOpen',
            'close' => 'pbFenom\Compiler::nope'
        ],
        'escape' => [
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::escapeOpen',
            'close' => 'pbFenom\Compiler::nope'
        ],
        'strip' => [
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::stripOpen',
            'close' => 'pbFenom\Compiler::nope'
        ],
        'ignore' => [
            'type'  => self::BLOCK_COMPILER,
            'open'  => 'pbFenom\Compiler::ignoreOpen',
            'close' => 'pbFenom\Compiler::nope'
        ],
        'unset'  => [
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagUnset'
        ],
        'paste'  => [ // {include ...}
            'type'   => self::INLINE_COMPILER,
            'parser' => 'pbFenom\Compiler::tagPaste'
        ],
    ];

    /**
     * List of tests
     * @see https://github.com/bzick/fenom/blob/develop/docs/operators.md#test-operator
     * @var array
     */
    protected array $_tests = [
        'integer'  => 'is_int(%s)',
        'int'      => 'is_int(%s)',
        'float'    => 'is_float(%s)',
        'double'   => 'is_float(%s)',
        'decimal'  => 'is_float(%s)',
        'string'   => 'is_string(%s)',
        'bool'     => 'is_bool(%s)',
        'boolean'  => 'is_bool(%s)',
        'number'   => 'is_numeric(%s)',
        'numeric'  => 'is_numeric(%s)',
        'scalar'   => 'is_scalar(%s)',
        'object'   => 'is_object(%s)',
        'callable' => 'is_callable(%s)',
        'callback' => 'is_callable(%s)',
        'array'    => 'is_array(%s)',
        'iterable' => '\pbFenom\Modifier::isIterable(%s)',
        'const'    => 'defined(%s)',
        'template' => '$tpl->getStorage()->templateExists(%s)',
        'empty'    => 'empty(%s)',
        'set'      => 'isset(%s)',
        '_empty'   => '!%s', // for none variable
        '_set'     => '(%s !== null)', // for none variable
        // (int): `&` and `%` on a non-numeric string or an array are a TypeError in PHP 8
        'odd'      => '((int)(%s) & 1)',
        'even'     => '!((int)(%s) %% 2)',
        'third'    => '!((int)(%s) %% 3)'
    ];

    protected array $_accessors = [
        'get'     => 'pbFenom\Accessor::getVar',
        'env'     => 'pbFenom\Accessor::getVar',
        'post'    => 'pbFenom\Accessor::getVar',
        'request' => 'pbFenom\Accessor::getVar',
        'cookie'  => 'pbFenom\Accessor::getVar',
        'globals' => 'pbFenom\Accessor::getVar',
        'server'  => 'pbFenom\Accessor::getVar',
        'session' => 'pbFenom\Accessor::getVar',
        'files'   => 'pbFenom\Accessor::getVar',
        'tpl'     => 'pbFenom\Accessor::tpl',
        'version' => 'pbFenom\Accessor::version',
        'const'   => 'pbFenom\Accessor::constant',
        'php'     => 'pbFenom\Accessor::call',
        'call'    => 'pbFenom\Accessor::call',
        'fetch'   => 'pbFenom\Accessor::fetch',
        'block'   => 'pbFenom\Accessor::block',
    ];

    /**
     * Just factory
     *
     * @param string|pbFenom\ProviderInterface $source path to templates or custom provider
     * @param string $compile_dir path to compiled files
     * @param int|array $options
     * @throws InvalidArgumentException
     * @return static
     */
    public static function factory(
        string|pbFenom\ProviderInterface $source,
        string $compile_dir,
        int|array $options = 0
    ): static
    {
        if (is_string($source)) {
            $provider = new pbFenom\Provider($source);
        } else {
            $provider = $source;
        }
        $fenom = new static($provider);
        $fenom->setCompileDir($compile_dir);
        if ($options) {
            $fenom->setOptions($options);
        }
        return $fenom;
    }

    /**
     * Subclasses may add behaviour but must keep this signature: factory() calls
     * new static() and cannot know about a widened constructor.
     *
     * @final
     * @param pbFenom\ProviderInterface $provider
     */
    public function __construct(pbFenom\ProviderInterface $provider)
    {
        $this->_provider = $provider;
    }

    /**
     * Set compile directory
     *
     * @param string $dir directory to store compiled templates in
     * @throws LogicException
     * @return $this
     */
    public function setCompileDir(string $dir): static
    {
        $this->_checkCompileDir($dir);
        $this->_compile_dir = $dir;
        return $this;
    }

    /**
     * Refuse a compile directory that is not a writable directory or, unless
     * allowSharedCompileDir() was called, is world-writable.
     *
     * @throws LogicException
     */
    private function _checkCompileDir(string $dir): void
    {
        if (!is_writable($dir)) {
            throw new LogicException("Cache directory $dir is not writable");
        }
        // is_writable() is true for a writable regular file too
        if (!is_dir($dir)) {
            throw new LogicException("Cache directory $dir is not a directory");
        }
        // Compiled templates are PHP that gets include()d unconditionally, so the
        // compile dir is executable code. A world-writable one (the old '/tmp'
        // default) lets any local user drop in a file under a fully predictable
        // name and have it run as the web user.
        if (!$this->_allow_shared_compile_dir
            && ($perms = @fileperms($dir)) !== false && ($perms & 0002)) {
            throw new LogicException(
                "Cache directory $dir is world-writable; compiled templates are executed as PHP. "
                . "Use a private directory, or call allowSharedCompileDir() if this is intentional."
            );
        }
    }

    /**
     * Opt out of the world-writable compile-directory check.
     */
    public function allowSharedCompileDir(bool $allow = true): static
    {
        $this->_allow_shared_compile_dir = $allow;
        return $this;
    }

    /**
     * Set compile prefix ID template
     *
     * @param string $id prefix ID to store compiled templates, at most 197 bytes
     * @throws InvalidArgumentException if the ID leaves no room for the rest of the
     *         compiled file name within NAME_MAX (255 bytes)
     * @return $this
     */
    public function setCompileId(string $id): static
    {
        self::_checkCompileId($id);
        $this->_compile_id = $id;
        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function _checkCompileId(string $id): void
    {
        $max = self::NAME_MAX - self::COMPILE_NAME_SUFFIX;
        if (strlen($id) > $max) {
            throw new InvalidArgumentException(
                "Compile ID is too long (" . strlen($id) . " bytes, at most $max): "
                . "compiled file names would exceed " . self::NAME_MAX . " bytes"
            );
        }
    }

    /**
     *
     * @param callable $cb
     * @return $this
     */
    public function addPreFilter(callable $cb): static
    {
        $this->_resetSignature();
        $this->pre_filters[] = $cb;
        return $this;
    }

    /**
     * @return callable[]
     */
    public function getPreFilters(): array
    {
        return $this->pre_filters;
    }

    /**
     *
     * @param callable $cb
     * @return $this
     */
    public function addPostFilter(callable $cb): static
    {
        $this->_resetSignature();
        $this->post_filters[] = $cb;
        return $this;
    }

    /**
     * @return callable[]
     */
    public function getPostFilters(): array
    {
        return $this->post_filters;
    }

    /**
     * @param callable $cb
     * @return static
     */
    public function addFilter(callable $cb): static
    {
        $this->_resetSignature();
        $this->filters[] = $cb;
        return $this;
    }


    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * @param callable $cb
     * @return static
     */
    public function addTagFilter(callable $cb): static
    {
        $this->_resetSignature();
        $this->tag_filters[] = $cb;
        return $this;
    }


    public function getTagFilters(): array
    {
        return $this->tag_filters;
    }

    /**
     * Add modifier
     *
     * @param string $modifier the modifier name
     * @param callable $callback the modifier callback
     * @return static
     */
    public function addModifier(string $modifier, callable $callback): static
    {
        $this->_resetSignature();
        $this->_modifiers[$modifier] = $callback;
        return $this;
    }

    /**
     * Add inline tag compiler
     *
     * @param string $compiler
     * @param callable $parser
     * @return static
     */
    public function addCompiler(string $compiler, callable $parser): static
    {
        $this->_resetSignature();
        $this->_actions[$compiler] = array(
            'type'   => self::INLINE_COMPILER,
            'parser' => $parser
        );
        return $this;
    }

    /**
     * @param string $compiler
     * @param string|object $storage
     * @return $this
     */
    public function addCompilerSmart(string $compiler, string|object $storage): static
    {
        if (method_exists($storage, "tag" . $compiler)) {
            $this->_resetSignature();
            $this->_actions[$compiler] = array(
                'type'   => self::INLINE_COMPILER,
                'parser' => array($storage, "tag" . $compiler)
            );
        }
        return $this;
    }

    /**
     * Add block compiler
     *
     * @param string $compiler
     * @param callable $open_parser
     * @param callable $close_parser
     * @param array $tags
     * @return static
     */
    public function addBlockCompiler(
        string $compiler,
        callable $open_parser,
        callable $close_parser = self::DEFAULT_CLOSE_COMPILER,
        array $tags = []
    ): static
    {
        $this->_resetSignature();
        $this->_actions[$compiler] = array(
            'type'  => self::BLOCK_COMPILER,
            'open'  => $open_parser,
            'close' => $close_parser,
            'tags'  => $tags,
        );
        return $this;
    }

    /**
     * @param string $compiler
     * @param string|object $storage
     * @param array $tags
     * @param array $floats
     * @throws LogicException
     * @return static
     */
    public function addBlockCompilerSmart(
        string $compiler,
        string|object $storage,
        array $tags,
        array $floats = []
    ): static
    {
        $c = array(
            'type'       => self::BLOCK_COMPILER,
            "tags"       => array(),
            "float_tags" => array()
        );
        if (method_exists($storage, $compiler . "Open")) {
            $c["open"] = array($storage, $compiler . "Open");
        } else {
            throw new \LogicException("Open compiler {$compiler}Open not found");
        }
        if (method_exists($storage, $compiler . "Close")) {
            $c["close"] = array($storage, $compiler . "Close");
        } else {
            throw new \LogicException("Close compiler {$compiler}Close not found");
        }
        foreach ($tags as $tag) {
            if (method_exists($storage, "tag" . $tag)) {
                $c["tags"][$tag] = array($storage, "tag" . $tag);
                if ($floats && in_array($tag, $floats)) {
                    $c['float_tags'][$tag] = 1;
                }
            } else {
                throw new \LogicException("Tag compiler $tag (tag{$compiler}) not found");
            }
        }
        $this->_resetSignature();
        $this->_actions[$compiler] = $c;
        return $this;
    }

    /**
     * @param string $function
     * @param callable $callback
     * @param callable $parser
     * @return static
     */
    public function addFunction(string $function, callable $callback, ?callable $parser = null): static
    {
        $this->_resetSignature();
        $this->_actions[$function] = array(
            'type'     => self::INLINE_FUNCTION,
            // The callback receives ($params, $tpl, $var). This has been the contract
            // since 1.x and consumers pass user-supplied callbacks straight through to
            // here, so changing it breaks third-party code silently — which it did.
            // For "the signature is the template API", use addFunctionSmart().
            'parser'   => $parser ?? self::DEFAULT_FUNC_PARSER,
            'function' => $callback,
        );
        return $this;
    }

    /**
     * @param string $function
     * @param callable $callback
     * @return static
     */
    public function addFunctionSmart(string $function, callable $callback): static
    {
        $this->_resetSignature();
        $this->_actions[$function] = array(
            'type'     => self::INLINE_FUNCTION,
            'parser'   => self::SMART_FUNC_PARSER,
            'function' => $callback,
        );
        return $this;
    }

    /**
     * @param string $function
     * @param callable $callback
     * @param callable $parser_open
     * @param callable $parser_close
     * @return static
     */
    public function addBlockFunction(
        string $function,
        callable $callback,
        callable $parser_open = self::DEFAULT_FUNC_OPEN,
        callable $parser_close = self::DEFAULT_FUNC_CLOSE
    ): static
    {
        $this->_resetSignature();
        $this->_actions[$function] = array(
            'type'     => self::BLOCK_FUNCTION,
            'open'     => $parser_open,
            'close'    => $parser_close,
            'function' => $callback,
        );
        return $this;
    }

    /**
     * @param array $funcs
     * @return static
     */
    public function addAllowedFunctions(array $funcs): static
    {
        $this->_resetSignature();
        $this->_allowed_funcs = $this->_allowed_funcs + array_flip($funcs);
        return $this;
    }

    /**
     * Replace the DENY_NATIVE_FUNCS whitelist with exactly these functions.
     *
     * @param string[] $funcs function names; keys are ignored
     * @return static
     * @throws \InvalidArgumentException on a name that is not a string
     */
    public function setAllowedFunctions(array $funcs): static
    {
        self::_assertFunctionNames($funcs);
        $this->_resetSignature();
        $this->_allowed_funcs = array_fill_keys(array_values($funcs), 1);
        return $this;
    }

    /**
     * Take functions off the DENY_NATIVE_FUNCS whitelist. Names that are not on it are
     * ignored.
     *
     * @param string[] $funcs function names
     * @return static
     * @throws \InvalidArgumentException on a name that is not a string
     */
    public function removeAllowedFunctions(array $funcs): static
    {
        self::_assertFunctionNames($funcs);
        $this->_resetSignature();
        $this->_allowed_funcs = array_diff_key($this->_allowed_funcs, array_flip($funcs));
        return $this;
    }

    /**
     * The DENY_NATIVE_FUNCS whitelist, sorted
     *
     * @return string[]
     */
    public function getAllowedFunctions(): array
    {
        return self::_sortedSet(array_map('strval', array_keys($this->_allowed_funcs)));
    }

    /**
     * @param array<mixed> $funcs
     * @throws \InvalidArgumentException on a name that is not a string
     */
    private static function _assertFunctionNames(array $funcs): void
    {
        foreach ($funcs as $func) {
            if (!is_string($func)) {
                throw new \InvalidArgumentException('Function names must be strings, ' . get_debug_type($func) . ' given');
            }
        }
    }

    /**
     * Add custom test
     * @param string $name test name
     * @param string $code test PHP code. Code may contain placeholder %s, which will be replaced by test-value. For example: is_callable(%s)
     */
    public function addTest(string $name, string $code): static
    {
        $this->_resetSignature();
        $this->_tests[$name] = $code;
        return $this;
    }

    /**
     * Get test code by name
     * @param string $name
     * @return string
     */
    public function getTest(string $name): string
    {
        return $this->_tests[$name] ?? "";
    }

    /**
     * Return modifier function
     *
     * @param string $modifier
     * @param Template|null $template
     * @return callable|null
     */
    public function getModifier(string $modifier, ?pbFenom\Template $template = null): ?callable
    {
        if (isset($this->_modifiers[$modifier])) {
            return $this->_modifiers[$modifier];
        } elseif ($template ? $this->isAllowedFunctionIn($modifier, $template) : $this->isAllowedFunction($modifier)) {
            return $modifier;
        } else {
            return $this->_loadModifier($modifier, $template);
        }
    }

    /**
     * Modifier autoloader
     * @param string $modifier
     * @param Template $template
     * @return string|null
     */
    protected function _loadModifier(string $modifier, ?pbFenom\Template $template): ?string
    {
        return null;
    }

    /**
     * Returns tag info
     *
     * @param string $tag
     * @param Template|null $template
     * @return array|null
     */
    public function getTag(string $tag, ?Template $template = null): ?array
    {
        if (isset($this->_actions[$tag])) {
            return $this->_actions[$tag];
        } else {
            return $this->_loadTag($tag, $template);
        }
    }

    /**
     * Mark modifiers as returning markup: under auto_escape a tag whose last operation
     * is one of them prints the result as is, {$card|chunk} like {raw $card|chunk}.
     *
     * The decision is taken at compile time from how the expression is built, the same
     * rule as for a trailing |escape: the modifier call has to be the whole expression.
     * {$a|chunk|upper}, {$a|chunk ~ $b}, {$a|chunk ?: $b} are escaped as usual. A name
     * is matched however the modifier resolves (registered or an allowed PHP function),
     * a static call written in the template (|\Class::method) never is. Without
     * auto_escape the list changes nothing.
     *
     * A safe modifier vouches for its whole result. One that wraps its argument into
     * markup must escape the argument itself, or user input passes through unescaped.
     *
     * @param string[] $modifiers modifier names; keys are ignored
     * @return static
     */
    public function addSafeModifiers(array $modifiers): static
    {
        $this->_resetSignature();
        foreach ($modifiers as $modifier) {
            $this->_safe_modifiers[(string)$modifier] = true;
        }
        return $this;
    }

    /**
     * @param string $modifier
     * @return bool
     */
    public function isSafeModifier(string $modifier): bool
    {
        return isset($this->_safe_modifiers[$modifier]);
    }

    /**
     * Mark inline and block functions as returning markup: under auto_escape their
     * output is printed as is, as if every call carried :raw. {csrf}, {pbList ...}.
     *
     * The body of a safe block function stays under the template's escaping, unlike
     * the body of an ordinary one: {auth}{$user.name}{/auth} escapes the name and prints
     * the markup the function returns. An ordinary block function gets its body raw and
     * has its result escaped instead, which escapes the template's own markup too.
     * :escape on the call still escapes the output. Without auto_escape the list
     * changes nothing.
     *
     * @param string[] $functions function names; keys are ignored
     * @return static
     */
    public function addSafeFunctions(array $functions): static
    {
        $this->_resetSignature();
        foreach ($functions as $function) {
            $this->_safe_functions[(string)$function] = true;
        }
        return $this;
    }

    /**
     * @param string $function
     * @return bool
     */
    public function isSafeFunction(string $function): bool
    {
        return isset($this->_safe_functions[$function]);
    }

    /**
     * Tags autoloader
     * @param string $tag
     * @param pbFenom\Template $template
     * @return array|null
     */
    protected function _loadTag(string $tag, ?Template $template): ?array
    {
        return null;
    }

    /**
     * Checks if is allowed PHP function for using in templates.
     *
     * @param string $function the function name
     * @return bool
     */
    public function isAllowedFunction(string $function): bool
    {
        return ($this->_options & self::DENY_NATIVE_FUNCS)
            ? isset($this->_allowed_funcs[$function])
            : function_exists($function);
    }

    /**
     * isAllowedFunction() for a template being compiled. A template may carry
     * DENY_NATIVE_FUNCS that the instance does not have, when it was requested with
     * getTemplate($name, $options); the whitelist then applies to it alone.
     *
     * @param string $function the function name
     * @param Template $template
     * @return bool
     */
    public function isAllowedFunctionIn(string $function, Template $template): bool
    {
        if ($template->getOptions() & ~$this->_options & self::DENY_NATIVE_FUNCS) {
            return isset($this->_allowed_funcs[$function]);
        }
        return $this->isAllowedFunction($function);
    }

    /**
     * @param string $tag
     * @return array
     */
    public function getTagOwners(string $tag): array
    {
        $tags = [];
        foreach ($this->_actions as $owner => $params) {
            if (isset($params["tags"][$tag])) {
                $tags[] = $owner;
            }
        }
        return $tags;
    }

    /**
     * Add source template provider by scheme
     *
     * @param string $scm scheme name
     * @param pbFenom\ProviderInterface $provider provider object
     * @param string|null $compile_path compile directory for this provider, checked like setCompileDir()
     * @throws LogicException
     * @return $this
     */
    public function addProvider(string $scm, ProviderInterface $provider, ?string $compile_path = null): static
    {
        if ($compile_path) {
            // same executable-code directory as the main one, so the same checks
            $this->_checkCompileDir($compile_path);
        }
        $this->_providers[$scm] = $provider;
        if ($compile_path) {
            $this->_compiles[$scm] = $compile_path;
        }
        return $this;
    }

    /**
     * Set options
     * @param int|array $options
     * @return $this
     */
    public function setOptions(int|array $options): static
    {
        if (is_array($options)) {
            $options = self::_makeMask($options, self::$_options_list, $this->_options);
        }
        $this->_storage = array();
        $this->_options = $options;
        return $this;
    }

    /**
     * Get options as bits
     * @return int
     */
    public function getOptions(): int
    {
        return $this->_options;
    }

    /**
     * Add global accessor ($.)
     * @param string $name
     * @param callable $parser
     * @return static
     */
    public function addAccessor(string $name, callable $parser): static
    {
        $this->_resetSignature();
        $this->_accessors[$name] = $parser;
        return $this;
    }

    /**
     * Add global accessor as PHP code ($.)
     * @param string $name
     * @param mixed $accessor
     * @param string $parser
     * @return static
     */
    public function addAccessorSmart(string $name, mixed $accessor, string $parser = self::ACCESSOR_VAR): static
    {
        $this->_resetSignature();
        $this->_accessors[$name] = array(
            "accessor" => $accessor,
            "parser" => $parser,
        );
        return $this;
    }

    /**
     * Add global accessor handler as callback ($.X)
     * @param string $name
     * @param callable $callback
     * @return static
     */
    public function addAccessorCallback(string $name, callable $callback): static
    {
        $this->_resetSignature();
        $this->_accessors[$name] = array(
            "callback" => $callback
        );
        return $this;
    }

    /**
     * Remove accessor
     * @param string $name
     * @return static
     */
    public function removeAccessor(string $name): static
    {
        $this->_resetSignature();
        unset($this->_accessors[$name]);
        return $this;
    }

    /**
     * Keep these accessors available while DENY_ACCESSOR (`disable_accessor`, part of
     * `sandbox`) refuses the rest. Cumulative. Lifts DENY_ACCESSOR only: {$.php} and
     * {$.call} still answer to DENY_PHP_CALLS, DENY_NATIVE_FUNCS and the call filters, and
     * whatever an accessor returns still answers to DENY_METHODS.
     *
     * @param string[] $names accessor names without the `$.` prefix, e.g. ['block', 'tpl']
     * @return static
     * @throws \InvalidArgumentException on a name that is not a string
     */
    public function allowAccessors(array $names): static
    {
        foreach ($names as $name) {
            if (!is_string($name)) {
                throw new \InvalidArgumentException('Accessor names must be strings, ' . get_debug_type($name) . ' given');
            }
        }
        $this->_resetSignature();
        $this->_allowed_accessors += array_fill_keys($names, true);
        return $this;
    }

    /**
     * Accessors whitelisted by allowAccessors(), sorted
     *
     * @return string[]
     */
    public function getAllowedAccessors(): array
    {
        return self::_sortedSet(array_map('strval', array_keys($this->_allowed_accessors)));
    }

    /**
     * Whether allowAccessors() whitelisted the accessor, i.e. it stays available under
     * DENY_ACCESSOR. Case-sensitive, like the accessor names.
     *
     * @param string $name accessor name without the `$.` prefix
     * @return bool
     */
    public function isAllowedAccessor(string $name): bool
    {
        return isset($this->_allowed_accessors[$name]);
    }

    /**
     * Get an accessor
     * @param string $name
     * @param string|null $key
     * @return callable|array|null
     */
    public function getAccessor(string $name, ?string $key = null): mixed
    {
        if(isset($this->_accessors[$name])) {
            if($key) {
                return $this->_accessors[$name][$key];
            } else {
                return $this->_accessors[$name];
            }
        } else {
            return null;
        }
    }

    /**
     * Add filter for $.php accessor.
     * Uses glob syntax.
     * @param string $pattern
     * @return $this
     */
    public function addCallFilter(string $pattern): static
    {
        $this->_resetSignature();
        $this->call_filters[] = $pattern;
        return $this;
    }

    /**
     * @param string|null $scm
     * @return ProviderInterface
     * @throws ProviderNotFoundException (an \InvalidArgumentException)
     */
    public function getProvider(?string $scm = null): pbFenom\ProviderInterface
    {
        if ($scm) {
            if (isset($this->_providers[$scm])) {
                return $this->_providers[$scm];
            } else {
                throw new ProviderNotFoundException("Provider for '$scm' not found");
            }
        } else {
            return $this->_provider;
        }
    }

    /**
     * Return empty template
     *
     * @return pbFenom\Template
     */
    public function getRawTemplate(?Template $parent = null): Template
    {
        return new Template($this, $this->_options | $this->_compile_options, $parent);
    }

    /**
     * Execute template and write result into stdout
     *
     * @param string|array $template name of template.
     * An array of names is a chain: each template extends the next one, the last is the base.
     * @param array $vars array of data for template
     * @return array
     * @throws CompileException
     */
    public function display(string|array $template, array $vars = array()): array
    {
        return $this->getTemplate($template)->display($vars);
    }

    /**
     *
     * @param array|string $template name of template.
     * An array of names is a chain: each template extends the next one, the last is the base.
     * @param array $vars array of data for template
     * @return mixed
     * @throws Exception
     */
    public function fetch(array|string $template, array $vars = array()): mixed
    {
        return $this->getTemplate($template)->fetch($vars);
    }

    /**
     * Creates pipe-line of template's data to callback
     * @param array|string $template name of the template.
     * An array of names is a chain: each template extends the next one, the last is the base.
     * @param callable $callback template's data handler
     * @param array $vars
     * @param int $chunk amount of bytes of chunk
     * @return array
     * @throws CompileException
     */
    public function pipe(array|string $template, callable $callback, array $vars = array(), int $chunk = 1_000_000): array
    {
        $level = ob_get_level();
        ob_start($callback, $chunk, PHP_OUTPUT_HANDLER_STDFLAGS);
        $done = false;
        try {
            $data = $this->getTemplate($template)->display($vars);
            $done = true;
        } finally {
            if ($done) {
                ob_end_flush();
            } else {
                // The callback still sees what was buffered; its return value is
                // dropped, so a half-rendered page does not reach the enclosing output.
                while (ob_get_level() > $level && ob_end_clean()) {
                }
            }
        }
        return $data;
    }

    /**
     * Get template by name
     *
     * $options are added to the instance's options for this template: it is compiled
     * with them into an artifact of its own, and so is every template it reaches
     * through {include}, {insert}, {extends}, {use}, {import} and {$.fetch()}. Options
     * can only be added, not removed. AUTO_RELOAD, FORCE_COMPILE and DISABLE_CACHE
     * describe how the instance handles its cache and are read from the instance only.
     *
     * @param string|array $template template name with schema
     * @param int $options additional options and flags
     * @return pbFenom\Render
     * @throws CompileException
     */
    public function getTemplate(string|array $template, int $options = 0): Render
    {
        // _checkGlobals(), with its condition inlined: this is the hot path of every
        // fetch() and {include}, and the condition is all it does while nothing changes
        if ($this->_global_charset !== self::$charset
            || $this->_global_default_charset !== ini_get('default_charset')
            || $this->_global_accessor_vars !== Accessor::$vars
        ) {
            $this->_checkGlobals();
        }
        $options |= $this->_options;
        if (is_array($template)) {
            // {extends $name} puts a template value here. Everything below is typed
            // string and this file is strict_types, so cast scalars the way upstream's
            // weak-mode calls did (`{extends $id}` with an int id).
            foreach ($template as &$name) {
                if (is_scalar($name)) {
                    $name = (string)$name;
                }
            }
            unset($name);
            // joined with "," the chain ['a', 'b'] shared a slot with the template 'a,b'
            $key = $options . "@a:" . serialize(array_values($template));
        } else {
            $key = $options . "@s:" . $template;
        }
        if (isset($this->_storage[$key])) {
            /** @var pbFenom\Template $tpl */
            $tpl = $this->_storage[$key];
            if (($this->_options & self::AUTO_RELOAD) && !$tpl->isValid()) {
                $compiled = $this->_compileRoot($template, true, $options);
                return $this->_storage[$key] = $this->_load($template, $options, $compiled);
            } else {
                return $tpl;
            }
        } elseif ($this->_options & (self::FORCE_COMPILE | self::DISABLE_CACHE)) {
            $store    = !($this->_options & self::DISABLE_CACHE);
            $compiled = $this->_compileRoot($template, $store, $options);
            if ($store) {
                // FORCE_COMPILE writes the artifact and then used to ignore it, rendering
                // through eval() instead. Including the file we just wrote skips the eval
                // and lets opcache keep the compiled opcodes. Only DISABLE_CACHE, which
                // by definition has no file, still needs eval().
                return $this->_load($template, $options, $compiled);
            }
            return $compiled;
        } else {
            return $this->_storage[$key] = $this->_load($template, $options);
        }
    }

    /**
     * Check if template exists
     * @param string $template
     * @return bool
     */
    public function templateExists(string $template): bool
    {
        $key = $this->_options . "@s:" . $template; // as getTemplate() keys a name
        if (isset($this->_storage[$key])) { // already loaded
            return true;
        }
        if ($provider = strstr($template, ":", true)) {
            if (isset($this->_providers[$provider])) {
                return $this->_providers[$provider]->templateExists(substr($template, strlen($provider) + 1));
            }
        } else {
            return $this->_provider->templateExists($template);
        }
        return false;
    }

    /**
     * Load template from cache or create cache if it doesn't exists.
     *
     * @param string[]|string $template
     * @param int $opts
     * @return pbFenom\Render
     * @throws CompileException
     */
    protected function _load(array|string $template, int $opts, ?Template $compiled = null): Render
    {
        $scm = null;
        if (is_string($template)) {
            if ($provider = strstr($template, ':', true)) {
                $scm = $provider;
            }
        } elseif ($provider = strstr($template[0], ':', true)) {
            $scm = $provider;
        }
        $compile_dir = $this->getCompileDir($scm);
        self::_requireCompileDir($compile_dir);
        $file_name   = $this->getCompileName($template, $opts);
        $path        = $compile_dir . "/" . $file_name;
        $auto_reload = (bool)($this->_options & self::AUTO_RELOAD);

        if (is_file($path)) {
            $fenom = $this; // used in template
            $_tpl  = include($path);
            /* @var pbFenom\Render $_tpl */
            if ($_tpl instanceof pbFenom\Render && (!$auto_reload || $_tpl->isValid())) {
                return $_tpl;
            }
            // Stale (or unreadable) cache. This used to fall through to the exception
            // below unless the caller happened to pass an already-compiled template,
            // so under AUTO_RELOAD the first request after a template edit died with
            // "failed to store cache" and kept dying until the cache was cleared.
            if ($compiled) {
                return $compiled;
            }
        }

        $tpl = $this->_compileRoot($template, true, $opts);
        if (is_file($path)) {
            $fenom = $this;
            $_tpl  = include($path);
            if ($_tpl instanceof pbFenom\Render) {
                return $_tpl;
            }
        }
        return $tpl;
    }

    /**
     * compile() for a template requested by name. Such a request may arrive while
     * another template is being compiled (a tag compiler calling fetch()): it is a
     * template of its own, not a part of that one, and must not inherit its options.
     *
     * @param string[]|string $template
     * @throws CompileException
     */
    private function _compileRoot(array|string $template, bool $store, int $options): Template
    {
        $outer = $this->_compile_options;
        $this->_compile_options = 0;
        try {
            return $this->compile($template, $store, $options);
        } finally {
            $this->_compile_options = $outer;
        }
    }

    /**
     * Enter a template at render time, refusing to nest deeper than
     * pbFenom::$max_template_depth.
     *
     * @throws pbFenom\Error\TemplateException
     */
    public function enterRender(string $name): void
    {
        if (++$this->_render_depth > self::$max_template_depth) {
            // undo only this level: the levels still open are left by their own
            // leaveRender(), and code that catches the exception keeps counting right
            $this->_render_depth--;
            throw new pbFenom\Error\TemplateException(
                "Template nesting is too deep (" . self::$max_template_depth . ") at `$name`, "
                . "probably a cyclic {include}"
            );
        }
    }

    /**
     * Leave the innermost template entered by enterRender().
     */
    public function leaveRender(): void
    {
        if ($this->_render_depth > 0) {
            $this->_render_depth--;
        }
    }

    /**
     * Fingerprint of everything that can change generated code.
     *
     * The compile cache used to be keyed on name + option mask only, so two Fenom
     * instances sharing a compile directory but configured with different modifiers,
     * tags, accessors or charset silently served each other's compiled templates.
     * Memoised: it is read for every compiled name. Registry setters reset it; the
     * global settings in it (the charset, default_charset, Accessor::$vars) are checked
     * here and by getTemplate(), see _checkGlobals().
     *
     * @return string
     */
    public function getSignature(): string
    {
        $this->_checkGlobals();
        if ($this->_signature === null) {
            $parts = $this->_signatureParts();
            ksort($parts);
            $this->_signature = substr(hash('sha256', serialize($parts)), 0, 12);
        }
        return $this->_signature;
    }

    /**
     * The global settings in the signature are a static property or an ini value, and
     * nothing announces their change: the values the memoised signature and the in-memory
     * cache belong to are kept, and a change drops both (_resetSignature()), so the next
     * fetch() of a loaded template compiles it under the new value or loads the artifact
     * compiled under it. This runs on every getTemplate(), so it is kept cheap: an
     * unchanged string or array is the very value kept here and compares by identity,
     * nothing is serialised.
     */
    private function _checkGlobals(): void
    {
        $default = ini_get('default_charset');
        if ($this->_global_charset !== self::$charset
            || $this->_global_default_charset !== $default
            || $this->_global_accessor_vars !== Accessor::$vars
        ) {
            $this->_resetSignature();
            $this->_global_charset = self::$charset;
            $this->_global_default_charset = $default;
            $this->_global_accessor_vars = Accessor::$vars;
        }
    }

    /**
     * What getSignature() hashes: everything that is pasted into an artifact or decides
     * at compile time whether a template compiles at all. Every entry must be stable
     * between processes and independent of registration order. A subclass, or a new
     * registry, adds its entries here and calls _resetSignature() from its setters; a
     * global setting is checked by _checkGlobals() instead. The limits ($max_template_depth,
     * $max_compiled_size, $filename_length) are not here: they guard the compilation, and
     * a template compiles to the same code under any of them.
     *
     * @return array<string, mixed>
     */
    protected function _signatureParts(): array
    {
        return [
            'format'             => self::CACHE_FORMAT,
            // Template::out() leaves the charset out of htmlspecialchars() when it
            // matches default_charset
            'charset'            => self::$charset,
            'charset_is_default' => strcasecmp(self::$charset, (string)ini_get('default_charset')) === 0,
            // the PHP code {$.get}, {$.server}... compile to, and which of them compile
            'accessor_vars'      => self::_signatureOf(Accessor::$vars),
            '_modifiers'         => self::_signatureOf($this->_modifiers),
            '_tests'             => self::_signatureOf($this->_tests),
            // type, string callbacks pasted as direct calls, nested and float tags
            '_actions'           => self::_signatureOf($this->_actions),
            // string callbacks, and the code + parser pair of a smart accessor
            '_accessors'         => self::_signatureOf($this->_accessors),
            // checked at compile time only, so a call compiled where it is allowed would
            // otherwise run where it is not
            '_allowed_funcs'     => self::_sortedSet(array_map('strval', array_keys($this->_allowed_funcs))),
            'call_filters'       => self::_sortedSet($this->call_filters),
            // decide at compile time whether auto_escape wraps the output
            '_safe_modifiers'    => self::_sortedSet(array_map('strval', array_keys($this->_safe_modifiers))),
            '_safe_functions'    => self::_sortedSet(array_map('strval', array_keys($this->_safe_functions))),
            // checked at compile time only, like _allowed_funcs
            '_allowed_accessors' => $this->getAllowedAccessors(),
            // source filters rewrite the code; each is an ordered list, kept in order
            // (ksort() of a list is a no-op). A closure filter counts as a marker, so
            // instances that differ only in which closure they added still share.
            'pre_filters'        => self::_signatureOf($this->pre_filters),
            'filters'            => self::_signatureOf($this->filters),
            'tag_filters'        => self::_signatureOf($this->tag_filters),
            'post_filters'       => self::_signatureOf($this->post_filters),
        ];
    }

    /**
     * A registry entry as the signature sees it: keys sorted, strings and scalars as
     * they are, objects by class. Closures become a marker: they compile to a runtime
     * call_user_func() and never reach the artifact, and could not be hashed stably
     * across processes anyway.
     */
    private static function _signatureOf(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);
            return array_map(self::_signatureOf(...), $value);
        }
        if ($value instanceof \Closure) {
            return '~closure~';
        }
        if (is_object($value)) {
            return get_class($value);
        }
        return $value;
    }

    /**
     * @param string[] $set
     * @return string[]
     */
    private static function _sortedSet(array $set): array
    {
        $set = array_values(array_unique($set));
        sort($set, SORT_STRING);
        return $set;
    }

    /**
     * Drop the memoised signature after a registry change, and the in-memory cache with
     * it: its keys do not carry the signature, so a template loaded before the change
     * would keep being served. Only the instance's references go — a Render the caller
     * holds, or one being rendered, keeps working with the code it was compiled with.
     */
    protected function _resetSignature(): void
    {
        $this->_signature = null;
        $this->_storage = [];
    }

    /**
     * Generate unique name of compiled template
     *
     * @param string|string[] $tpl
     * @param int $options additional options
     * @return string
     */
    public function getCompileName(array|string $tpl, int $options = 0): string
    {
        $options = $this->_options | $options;
        // the two forms are tagged and an array is serialized whole: joined with "." it
        // gave ['a', 'b'] the digest of 'a.b', and ['a.b', 'c'] that of ['a', 'b.c']
        if (is_array($tpl)) {
            $hash = "arr:" . serialize(array_values($tpl)) . ":" . $options . ":" . $this->getSignature();
            foreach ($tpl as &$t) {
                $t = urlencode(str_replace(":", "_", basename($t)));
            }
            $tpl = implode("~", $tpl);
        } else {
            $hash = "str:" . $tpl . ":" . $options . ":" . $this->getSignature();
            $tpl = urlencode(str_replace(":", "_", basename($tpl)));
        }
        // The temporary file is compile ID + this part + 58 bytes, and must fit NAME_MAX:
        // a name that does not fit becomes its sha1, cut further only when a long compile
        // ID leaves less than 40 bytes. The digest below keeps the names unique.
        self::_checkCompileId($this->_compile_id);
        $room = self::NAME_MAX - self::COMPILE_NAME_SUFFIX - strlen($this->_compile_id);
        if (strlen($tpl) > min(self::$filename_length, $room)) { // was `$tpl > ...`: a string/int compare
            $tpl = substr(sha1($tpl), 0, $room);
        }
        // crc32 is 32 bits, so two template names collide after ~65k tries and one
        // compiled template gets served for the other. The readable prefix is kept
        // for debuggability; uniqueness comes from the digest.
        return $this->_compile_id . $tpl . "." . substr(hash('sha256', $hash), 0, 32) . ".php";
    }

    /**
     * Without setCompileDir() the directory is "", and an artifact would go to
     * "/<name>" in the filesystem root. Only storing needs it: DISABLE_CACHE,
     * compile($name, false) and compileCode() work without one.
     *
     * @throws LogicException
     */
    private static function _requireCompileDir(string $dir): void
    {
        if ($dir === '') {
            throw new LogicException("Compile directory is not set");
        }
    }

    /**
     * Get compile directory for a provider or default
     *
     * @param string|null $scm provider schema, null for default
     * @return string compile directory path
     */
    public function getCompileDir(?string $scm = null): string
    {
        if ($scm && isset($this->_compiles[$scm])) {
            return $this->_compiles[$scm];
        }
        return $this->_compile_dir;
    }

    /**
     * Compile and save template
     *
     * @param array|string $tpl
     * @param bool $store store template on disk
     * @param int $options
     * @return Template
     * @throws CompileException
     */
    public function compile(array|string $tpl, bool $store = true, int $options = 0): Template
    {
        $scm = null;
        if (is_string($tpl)) {
            if ($provider = strstr($tpl, ':', true)) {
                $scm = $provider;
            }
        } elseif ($provider = strstr($tpl[0], ':', true)) {
            $scm = $provider;
        }
        $compile_dir = $this->getCompileDir($scm);

        if ($this->_compile_depth >= self::$max_template_depth) {
            throw new CompileException(
                "Template nesting is too deep (" . self::$max_template_depth . "), probably a cyclic "
                . "{insert} or {import} at " . var_export($tpl, true)
            );
        }
        $this->_compile_depth++;
        // {insert}, {use}, {import} and an inlined {include} compile through here or
        // through getRawTemplate() with no options of their own: keep the outer ones
        $outer = $this->_compile_options;
        $this->_compile_options |= $options & ~$this->_options;
        try {
            return $this->_compile($tpl, $store, $options, $compile_dir);
        } finally {
            $this->_compile_options = $outer;
            $this->_compile_depth--;
        }
    }

    /**
     * Compile every template of a provider into the compile directory, e.g. on deploy,
     * so that production can run without AUTO_RELOAD and never compiles on a request.
     *
     * Templates are compiled with this instance's options, into the same artifacts a
     * later fetch() of the same name loads. A template that fails is reported and does
     * not stop the others. With DISABLE_CACHE nothing is written: the templates are
     * only checked.
     *
     * @param string|null $scm provider scheme, null for the default provider
     * @param string $extension passed to the built-in Provider::getList() (and to a
     *        subclass of it); a custom ProviderInterface::getList() takes no arguments,
     *        so every name it lists is compiled
     * @return array{compiled: string[], failed: array<string, string>} template names
     *         as fetch() takes them ("scm:name" for a non-default provider); failed maps
     *         a name to the error message
     * @throws ProviderNotFoundException if no provider is registered for $scm
     */
    public function compileAll(?string $scm = null, string $extension = 'tpl'): array
    {
        $provider = $this->getProvider($scm);
        $list     = $provider instanceof pbFenom\Provider ? $provider->getList($extension) : $provider->getList();
        $prefix   = $scm ? $scm . ':' : '';
        $store    = !($this->_options & self::DISABLE_CACHE);
        $result   = ['compiled' => [], 'failed' => []];
        foreach ($list as $name) {
            $name = $prefix . $name;
            try {
                // options 0: getCompileName() adds the instance options, as getTemplate() does
                $this->compile($name, $store);
                $result['compiled'][] = $name;
            } catch (\Throwable $e) {
                $result['failed'][$name] = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
            }
        }
        if ($store && $result['compiled']) {
            // Renders this instance already holds in memory were loaded from the artifacts
            // just replaced; without AUTO_RELOAD nothing would ever look at the disk again.
            // An {include}/{extends} inlines other templates, and getTemplate() keys carry
            // per-call options, so drop them all: each reloads from its artifact once.
            $this->flush();
        }
        return $result;
    }

    /**
     * @param array|string $tpl
     * @param bool $store
     * @param int $options
     * @param string $compile_dir
     * @return Template
     * @throws CompileException
     */
    private function _compile(array|string $tpl, bool $store, int $options, string $compile_dir): Template
    {
        if (is_string($tpl)) {
            $template = $this->getRawTemplate()->load($tpl);
        } else {
            $template = $this->getRawTemplate()->load($tpl[0], false);
            for($i = 1; $i < count($tpl); $i++) {
                $template->extend($tpl[ $i ]);
            }
        }
        if ($store) {
            self::_requireCompileDir($compile_dir);
            $cache_name   = $this->getCompileName($tpl, $options);
            // 8 random bytes: ".<16 hex>.tmp" is counted in COMPILE_NAME_SUFFIX
            $compile_path = $compile_dir . "/" . $cache_name . "." . bin2hex(random_bytes(8)) . ".tmp";
            if(!file_put_contents($compile_path, $template->getTemplateCode())) {
                throw new CompileException("Can't to write to the file $compile_path. Directory " . $compile_dir . " is writable?");
            }
            @chmod($compile_path, 0640);
            $cache_path = $compile_dir . "/" . $cache_name;
            if (!rename($compile_path, $cache_path)) {
                unlink($compile_path);
                throw new CompileException("Can't to move the file $compile_path -> $cache_path");
            }
            // rename() gives the path a new file, but an opcache that does not revalidate
            // (validate_timestamps=0, a long revalidate_freq) keeps the old opcodes for
            // it: auto_reload would serve the old template and recompile on every request.
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($cache_path, true);
            }
        }
        return $template;
    }

    /**
     * Flush internal template in-memory-cache
     */
    public function flush(): void
    {
        $this->_storage = [];
    }

    /**
     * Remove all compiled templates
     *
     * Only pbFenom's own artifacts in the top level of each compile directory are
     * removed: files named like getCompileName() output (ending in `.<32 hex>.php`) and
     * the `.tmp` files an interrupted compile leaves next to them. Other files and
     * subdirectories are left alone, so the directory may be shared with other data.
     */
    public function clearAllCompiles(): void
    {
        $dirs = $this->_compiles;
        $dirs[] = $this->_compile_dir;
        foreach (array_unique($dirs) as $compile_dir) {
            $this->_clearCompileDir($compile_dir);
        }
        $this->flush();
    }

    /**
     * @param string $dir compile directory
     */
    private function _clearCompileDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || ($names = scandir($dir)) === false) {
            return;
        }
        foreach ($names as $name) {
            if (!preg_match('~\.[0-9a-f]{32}\.php(?:\.[0-9a-f]+\.tmp)?$~D', $name)) {
                continue;
            }
            $path = $dir . '/' . $name;
            // is_file() follows links; unlink() removes the link, never its target
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Compile code to template
     *
     * $options are added to the instance's options for this template, as with
     * getTemplate($name, $options), and every template it reaches through {include},
     * {insert}, {extends}, {use}, {import} and {$.fetch()} is compiled with them too
     * (a named one into an artifact of its own). The instance keeps none of them.
     *
     * @param string $code
     * @param string $name
     * @param int $options additional options and flags
     * @return pbFenom\Template
     * @throws CompileException
     */
    public function compileCode(string $code, string $name = 'Runtime compile', int $options = 0): Template
    {
        // the mechanism of compile(): getRawTemplate() and the templates compiled while
        // this one is (inlined, or nested at compile time) read $_compile_options; what
        // is looked up at render time gets them from Template::getExtraOptionsArg()
        $outer = $this->_compile_options;
        $this->_compile_options |= $options & ~$this->_options;
        try {
            return $this->getRawTemplate()->source($name, $code);
        } finally {
            $this->_compile_options = $outer;
        }
    }


    /**
     * Create bit-mask from associative array use fully associative array possible keys with bit values
     * @static
     * @param array $values custom assoc array, ["a" => true, "b" => false]
     * @param array $options possible values, ["a" => 0b001, "b" => 0b010, "c" => 0b100]
     * @param int $mask the initial value of the mask
     * @return int result, ( $mask | a ) & ~b
     * @throws \RuntimeException if key from custom assoc doesn't exist into possible values
     */
    private static function _makeMask(array $values, array $options, int $mask = 0): int
    {
        foreach ($values as $key => $value) {
            if (isset($options[$key])) {
                if ($value) {
                    $mask |= $options[$key];
                } else {
                    $mask &= ~$options[$key];
                }
            } else {
                throw new \RuntimeException("Undefined option '$key'");
            }
        }
        return $mask;
    }

    /**
     * @return array
     */
    public function getCallFilters(): array
    {
        return $this->call_filters;
    }
}
