Differences from upstream
=========================

pbFenom is a fork of [fenom/fenom](https://github.com/fenom-template/fenom) **3.1.0**.
Template syntax is unchanged apart from the added `??`, `??=`, binary `|` and nullsafe `?->` operators;
what differs is engine behaviour, robustness and speed.
Every row below was verified by running code — each has a regression test.

## Security

The first seven rows matter when template authors are not fully trusted. In MODX that is
the normal case: editing chunks is not an administrator-only right.

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| `{$.php.f()}` under `DENY_PHP_CALLS` | runs — the option is never checked | blocked |
| `{$.php.f()}` under `DENY_NATIVE_FUNCS` | runs, although `{f()}` is blocked | obeys the same whitelist |
| `disable_accessor` | declared, never checked anywhere | enforced |
| `{$.tpl.storage}`, `{$.tpl.provider}` | hand out the engine and the provider: with methods allowed, `{$.tpl.storage->setOptions(0)}` switches every `disable_*` off | only `name`, `basename`, `scm`, `options`, `time`, `depends` compile |
| `{constant("X")}` under `DENY_NATIVE_FUNCS` | on the default whitelist: reads any global or class constant, with `{$.const}` refused | off the list; `addAllowedFunctions(['constant'])` brings it back |
| a refused `{$.php.Some.Class::run()}` | looked up first: runs the autoloader, the error tells whether the class exists | every policy decided by the name, before the lookup |
| two call filters | combined with AND — nothing passes | any matching filter allows |
| auto-escaping | `ENT_COMPAT` — `'` is left raw | `ENT_QUOTES\|ENT_SUBSTITUTE\|ENT_HTML5` |
| malformed UTF-8 in a value | the value silently becomes empty | replacement character |
| `escape:'js'` | `</script>` passes straight through | hex-escaped, cannot break out |
| `escape:'unknown'` | returns the string unescaped | throws |
| `{strip}` | does not strip; flips escaping and never restores it | strips; leaves escaping alone |
| template-root check | bare prefix — accepts `<root>_backup` | separator-aware; NUL rejected |
| `Provider::clean()` | deletes through symlinks, outside the directory | removes the link only |
| compile directory | defaults to `/tmp`; a planted file is executed | required (`LogicException` when not set); must be a directory; world-writable refused; files `0640` |
| cache filename | `crc32` — collides after ~65k names | `sha256` prefix |
| `{include}` / `{insert}` cycle | uncatchable fatal: stack or memory | exception naming the template, instantly |
| `{import}` cycle | uncatchable fatal: memory | exception at `pbFenom::$max_template_depth` |
| macros calling macros ("macro bomb") | the compiled code grows until PHP runs out of memory | `pbFenom::$max_compiled_size` (2 MB): `CompileException` in milliseconds |
| `{mk()->5}` | the compiler loops forever | `CompileException` |
| runaway `{macro}` | PHP's stack guard, naming no macro | `MAX_MACRO_RECURSIVE` |
| `eval()` | used in three modes | none anywhere |
| block name with `*/`, plus `{parent}` | the name closes a PHP comment in the artifact — runs code, every `disable_*` on | an MD5 of the name, never the name |
| template name with `*/` or `'` | runs code from the artifact header or a dynamic `{extends}` | written with `var_export()` |
| `disable_methods` | checked only on chains that start at a variable: `{mk()->run()}`, `{Foo::make()->run()}` run | every call in a chain |
| `{cycle}` under `auto_escape` | printed raw | escaped like `{$var}` |
| `addProvider()` compile directory | not checked | same rules as `setCompileDir()` |
| `clearAllCompiles()` | deletes everything in the compile directory, recursively | removes only pbFenom's own artifacts |
| temporary artifact name | `mt_rand(0, 100000)` — guessable | `bin2hex(random_bytes(8))` |

## Correctness

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| `AUTO_RELOAD` after a template edit | throws until the cache is cleared by hand | recompiles |
| `AUTO_RELOAD` and an edit two levels down (`{import}`, `{extends}`, `{insert}`… of a template that does the same) | not seen: only the direct donor is a dependency | recompiles: dependencies are transitive |
| two instances, one compile dir | serve each other's artifacts | key covers the registries, accessor code, function whitelist, call filters and source filters |
| `addModifier()` and other registry changes on a live instance | a template already loaded keeps the old one | the next `fetch()` recompiles |
| `{for}` tag | fatal: methods deleted in 3.0.0, registration left behind | restored |
| `{use}` + `{paste}` | writes invalid PHP to the cache | works |
| `{foreach ... last=}` over a Generator | fatal on `count()` | works |
| `{$.block}` | Undefined constant — names emitted unquoted | works |
| `{$.tag}` | fatal: the method never existed | removed |
| `{"😀"\|length}` | 3 | 1 |
| `strip` + non-UTF-8 template | the whole output is silently empty | text preserved |
| `addFunctionSmart()` with a closure | TypeError — strings only | any callable |
| `{$x\|escape}` when `$x` is null | TypeError — the 3.0.0 typing made an empty variable fatal | escapes to `""`, as before 3.0.0 |
| `{$x\|escape}` under `auto_escape` | escaped twice: `a&b` → `a&amp;amp;b`, `\|escape:'js'` → `&quot;…&quot;` | escaped once: a tag that ends in the built-in `\|escape` is not escaped again ([escape](./mods/escape.md#under-auto_escape)) |
| `getModifier('x')` with one argument | TypeError on its own default | works |
| recompiled template, opcache without revalidation | no `opcache_invalidate()` — the old opcodes can be served | invalidated after the write |
| exception inside `{set}`, `{filter}`, a block function | output buffers left open | buffers the render opened are closed |
| `{$a & 1}` on PHP 8.1+ | `Unexpected token '&'` | works |
| reserved word as a key, `{$i.static}` | `Unexpected token` | works |
| `{"Привет"\|upper}` | `Привет` — ASCII only | `ПРИВЕТ` (`ext-mbstring` required) |
| `{foreach range(1,10,3) as $i last=$l}` | marks `7` and `10` as last | marks `10` |
| `ereplace` / `esplit` with an invalid pattern | TypeError | the value, with PHP's warning |
| `{range(1..10, -3)}`, `{range(1..10, 100)}` printed | ValueError from `range()` | `[10, 7, 4, 1]`, `[1]` |
| `{5..1}` printed | `[5, 4, 3, 2, 1]`, though `{foreach 5..1}` is empty | `[]`, what the loop yields |
| `{foreach $max\|range:$max}` at `PHP_INT_MAX` | TypeError on the step past the last int | yields `PHP_INT_MAX` |
| `{$s\|split:""}` | ValueError from `explode()` | `[$s]` |
| `{cycle []}` | DivisionByZeroError | empty output |
| `{cycle ["a", "b", "c"] index=-1}` | "Undefined array key -1" warning, empty output | `c` |
| `{$a ~ $b * 2}`, `{$a ~ $b == "x"}`, `{$a ~ $b ?? "x"}` | `Unexpected token` after the concatenation | works; `~` binds tighter than every binary operator ([operators](./operators.md#string-operators)) |
| `{if $a is set && $b}`, `{$a in $list ? 1 : 0}` | `Unexpected token` after `is` / `in` | works |
| `{foreach 1..10\|range:3 as $i}` | TypeError: the step went to the end of the range | steps the range: 1, 4, 7, 10 ([operators](./operators.md#range-operator)) |
| `{"` followed by 20 000 `}` | 0.55 s to fail, quadratic in the number of `}` | fails after 1000 tries, in milliseconds |
| `{include "child.tpl"}` in `{foreach … index=$i}`, the child sets `$i` | overwrites the loop's `index=`, `first=`, `last=` | isolated, like the key and the value |
| `{$a >= 5 ? "yes" : "no"}`, `{$a << 1 == 2}` | prints nothing: `$a >= (5 ? …)`; `Unexpected token '=='` | `yes`; works |
| `{$a + 1 == 2 ? "y" : "n"}`, `{$a && $b == 1 ? "y" : "n"}` | TypeError; prints the value of `&&` | the ternary tests the whole condition, as in PHP ([operators](./operators.md#ternary-operators)) |
| `{"a" ~= "b"}` | ParseError written to the compile directory | `CompileException` |
| `{++$a}` under `FORCE_VERIFY` | `Unexpected token '++'` | works |
| `{$a = 1}`, `{$a += 1}`, `{$a[] = 1}` under `FORCE_VERIFY` | `Unexpected token '='` | works |
| `{$a 1e5}` | "Undefined constant" at render time | `CompileException` |
| `hello {` / `{*}hello` | ValueError / `{*}` silently swallowed | "Unclosed tag" / "Unclosed comment block" |
| `{ignore}a {* b *} c{/ignore}` | `a  c` | `a {* b *} c`: the body is copied up to `{/ignore}` |
| `{include "inc_" ~ $name}` | "Template inc_ not found" | the expression is evaluated |
| `{macro m($x = -1)}` | "Macro parameters may have only scalar defaults" | works |
| `addFunctionSmart()`, `fn(?string $a, string $b)` called as `{f b="ok"}` | ArgumentCountError | `$a` is `null` |
| `addFunctionSmart()`, `fn($a, ...$rest)` called as `{v "x"}` / `{v "x" "y" "z"}` | "Failed to retrieve the default value" / `$rest = ["y"]` | `[]` / `["y", "z"]` |
| `\DateTimeImmutable` in `date_format` | TypeError | any `\DateTimeInterface` |
| `{$ts\|date_format:"%d%%"}` | `26%%` | `26%` |
| `\ArrayObject` and `is iterable` | false | true |
| `{1.5 in $list}` with `$list = ["x", "y"]` | true: `1.5` found as key 1 | false |
| `{cycle}` over an associative array | "Undefined array key 0", empty | cycles through the values |
| `{"abc" is odd}` | TypeError | cast to int first |
| `{$s\|truncate:-2}`, a length over 65535 | the whole string; a PCRE warning | `...`; cut with `mb_*` |

## Added

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| `{$user.name ?? "guest"}`, `{set $limit ??= 10}` | `Unexpected token '??'` | PHP's semantics, no notice on a missing key ([operators](./operators.md#null-coalescing-operators)) |
| `{$flags \| 4}`, `{set $b = 4 \| $f}` | `Unexpected token` — every `\|` started a modifier | bitwise or; a `\|` before a name is still a modifier ([operators](./operators.md#bitwise-operators)) |
| sandbox | combine four `disable_*` flags by hand | `'sandbox' => true` / `pbFenom::SANDBOX` ([configuration](./configuration.md#sandboxing-untrusted-templates)) |
| accessors under `disable_accessor` | all refused | `allowAccessors(['block', 'tpl'])` keeps the named ones |
| warming the compile cache | not available | `compileAll()` ([configuration](./configuration.md#warming-the-cache-on-deploy)) |
| `{$user?->profile?->name}` | `Unexpected token '?->'` | PHP's nullsafe operator; a call through it obeys `disable_methods` ([operators](./operators.md#nullsafe-operator)) |
| `<a href="{$url\|escape:'href'}">` | an unknown strategy: `javascript:alert(1)` is printed as is | only `http(s)://`, `mailto:`, `tel:` and links without a scheme pass ([escape](./mods/escape.md)) |
| options for a template compiled from a string | not available | `compileCode($code, $name, pbFenom::SANDBOX)` ([start](./start.md)) |
| the function whitelist | can only grow (`addAllowedFunctions()`) | also `setAllowedFunctions()`, `removeAllowedFunctions()`, `getAllowedFunctions()` |

## Performance

Measured on PHP 8.3, identical templates, warm cache. The compilation speedup does not
come from changing the output: the fix leaves the generated code as it was.

| Scenario | upstream | pbFenom | |
|---|---:|---:|---:|
| compiling a 256 KB template | 183 ms | 103 ms | 1.8× |
| compiling a 512 KB template | 4,771 ms | 170 ms | 28× |
| compiling a 1 MB template | 35,844 ms | 340 ms | 106× |
| `{include}` ×1000 in a loop | 385 µs | 235 µs | 1.6× |
| a page under `AUTO_RELOAD` | 25.3 µs | 7.6 µs | 3.3× |
| `{foreach}` over a 1000-row table | 454 µs | 422 µs | −7% |
| the same with an `{include}` in every row | 689 µs | 580 µs | −16% |
| artifact size | 45% is comments | behind an option | −45% |

Compilation was quadratic in block-tag count: every `{/foreach}`, `{/block}` and
`{/macro}` copied the whole accumulated template body. Hence 35 seconds on a megabyte —
and linear time once fixed.

1.3.0 compiles faster than 1.2.0 again (PHP 8.3, medians): a `{macro}` of 10 000 tags in
19 ms instead of 39 (`Tag::cutContent()` takes the content with one `array_splice()`),
820 varied tags in 6.6 ms instead of 7.6 (`Tokenizer` without `func_get_args()` and token
caching), 10 000 `|date_format` calls in 6.2 ms instead of 16.5.

The two `{foreach}` rows come from different sessions and templates (the second: three
fields per row, pbFenom 1.2.0). In 1.2.0 an `{include}` inside `{foreach}` unbinds the
loop references for the call, so a nested template cannot write into the parent's loop
variable: a loop without `{include}` costs the same as in 1.1.0, one `{include}` per row
costs 3–10% more than in 1.1.0 and stays faster than upstream.

## Code quality

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| tests | 934 | 2944 |
| `declare(strict_types=1)` | in no file | in all 19 |
| static analysis | none | PHPStan level 5, clean, empty baseline |
| CI | one job, no matrix, no coverage | PHP 8.2 / 8.3 / 8.4 + coverage |

Test counts are from `vendor/bin/phpunit` runs: upstream at tag `v3.1.0` (its current
`master` has 937), pbFenom 1.3.0.

## Compatibility

**Unchanged:** the whole template syntax, option names and meanings, modifiers, tags,
accessors, the BSD-3-Clause license.

**Needs a change when migrating:**

* the `pbFenom` namespace instead of `Fenom`;
* `factory()` requires a compile directory — the `/tmp` default is gone;
* `ENT_QUOTES` changes output: `'` becomes `&apos;`;
* `ext-mbstring` is required, and `upper` / `lower` now convert non-ASCII letters;
* the cache format changed — clear the compile directory once.

**Upgrading from pbFenom 1.2** (details in [CHANGELOG.md](../../CHANGELOG.md)):

* `{$.tpl}` exposes `name`, `basename`, `scm`, `options`, `time` and `depends` only;
  `{$.tpl.storage}`, `{$.tpl.provider}` and any other name no longer compile;
* `constant()` is off the default allowed-function list (`disable_native_funcs`, the sandbox):
  `addAllowedFunctions(['constant'])` brings it back;
* a template that compiles to more than 2 MB needs a larger `pbFenom::$max_compiled_size`;
* without `setCompileDir()` loading a template is a `LogicException`, and `setCompileId()`
  refuses an ID over 197 bytes;
* a `Tokenizer` subclass overriding `is()`, `get()` and the like needs their new variadic
  signatures, a `Template` subclass overriding `parseTerm()` its fourth parameter, and a
  custom tag that reads a variable through `?->` must use `parseReadVariable()`;
* a variable after a unary operator cannot be assigned to: `{-$a = 5}` is a
  `CompileException`, write `{-($a = 5)}`;
* under `auto_escape`, `{$x|escape:'js'}` inside a quoted attribute (`onclick="…"`) relied on
  the second escape for its quotes: write `{$x|escape:'js'|escape}` there;
* some templates print something else, because the old output was a bug: a ternary after
  arithmetic, a comparison, `&&` or `||` tests the whole condition; `in` no longer finds a
  float or a bool among the keys; `is odd`/`is even` cast to an integer; `is iterable` is
  true for any `Traversable`; `|truncate` with a length of 0 or less gives `$etc`;
  `|date_format` prints `%%` as `%`; comments inside `{ignore}` are printed; a nested
  template no longer changes `{foreach}` `index=`/`first=`/`last=`; a smart function's
  skipped nullable parameter gets `null`; text filters no longer receive empty strings;
  `{-$a?}` prints the value of `-$a`, like `{$a + 1?}`; `{continue}` advances `index=` and
  `first=` of `{foreach}` and `{for}`; under `auto_escape` a tag that ends in `|escape` is
  escaped once;
* the cache format is 4: everything is recompiled once, `clearAllCompiles()` removes the
  old files.

**Inherited from upstream 3.0.0**, not introduced here: `ProviderInterface` is typed (so
custom providers need matching signatures), PHP 8.2+ is required, `registerAutoload()`
was removed.

## Why the namespace was renamed

In MODX every component loads its own `vendor/` into one PHP process, and classes are
global. Without the rename another component's copy of Fenom could win the autoload race
and silently replace the patched engine with an unpatched one. Composer cannot prevent
this: it knows nothing about a neighbouring component's `vendor/`.
