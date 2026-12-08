Differences from upstream
=========================

pbFenom is a fork of [fenom/fenom](https://github.com/fenom-template/fenom) **3.1.0**.
Template syntax is unchanged apart from the added `??`, `??=` and binary `|` operators; what differs is
engine behaviour, robustness and speed.
Every row below was verified by running code — each has a regression test.

## Security

The first four rows matter when template authors are not fully trusted. In MODX that is
the normal case: editing chunks is not an administrator-only right.

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| `{$.php.f()}` under `DENY_PHP_CALLS` | runs — the option is never checked | blocked |
| `{$.php.f()}` under `DENY_NATIVE_FUNCS` | runs, although `{f()}` is blocked | obeys the same whitelist |
| `disable_accessor` | declared, never checked anywhere | enforced |
| two call filters | combined with AND — nothing passes | any matching filter allows |
| auto-escaping | `ENT_COMPAT` — `'` is left raw | `ENT_QUOTES\|ENT_SUBSTITUTE\|ENT_HTML5` |
| malformed UTF-8 in a value | the value silently becomes empty | replacement character |
| `escape:'js'` | `</script>` passes straight through | hex-escaped, cannot break out |
| `escape:'unknown'` | returns the string unescaped | throws |
| `{strip}` | does not strip; flips escaping and never restores it | strips; leaves escaping alone |
| template-root check | bare prefix — accepts `<root>_backup` | separator-aware; NUL rejected |
| `Provider::clean()` | deletes through symlinks, outside the directory | removes the link only |
| compile directory | defaults to `/tmp`; a planted file is executed | required; world-writable refused; files `0640` |
| cache filename | `crc32` — collides after ~65k names | `sha256` prefix |
| `{include}` / `{insert}` cycle | uncatchable fatal: stack or memory | exception naming the template, instantly |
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
| two instances, one compile dir | serve each other's artifacts | key covers the registries, accessor code, function whitelist and call filters |
| `{for}` tag | fatal: methods deleted in 3.0.0, registration left behind | restored |
| `{use}` + `{paste}` | writes invalid PHP to the cache | works |
| `{foreach ... last=}` over a Generator | fatal on `count()` | works |
| `{$.block}` | Undefined constant — names emitted unquoted | works |
| `{$.tag}` | fatal: the method never existed | removed |
| `{"😀"\|length}` | 3 | 1 |
| `strip` + non-UTF-8 template | the whole output is silently empty | text preserved |
| `addFunctionSmart()` with a closure | TypeError — strings only | any callable |
| `{$x\|escape}` when `$x` is null | TypeError — the 3.0.0 typing made an empty variable fatal | escapes to `""`, as before 3.0.0 |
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

## Added

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| `{$user.name ?? "guest"}`, `{set $limit ??= 10}` | `Unexpected token '??'` | PHP's semantics, no notice on a missing key ([operators](./operators.md#null-coalescing-operators)) |
| `{$flags \| 4}`, `{set $b = 4 \| $f}` | `Unexpected token` — every `\|` started a modifier | bitwise or; a `\|` before a name is still a modifier ([operators](./operators.md#bitwise-operators)) |
| sandbox | combine four `disable_*` flags by hand | `'sandbox' => true` / `pbFenom::SANDBOX` ([configuration](./configuration.md#sandboxing-untrusted-templates)) |
| accessors under `disable_accessor` | all refused | `allowAccessors(['block', 'tpl'])` keeps the named ones |
| warming the compile cache | not available | `compileAll()` ([configuration](./configuration.md#warming-the-cache-on-deploy)) |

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

The two `{foreach}` rows come from different sessions and templates (the second: three
fields per row, pbFenom 1.2.0). In 1.2.0 an `{include}` inside `{foreach}` unbinds the
loop references for the call, so a nested template cannot write into the parent's loop
variable: a loop without `{include}` costs the same as in 1.1.0, one `{include}` per row
costs 3–10% more than in 1.1.0 and stays faster than upstream.

## Code quality

| | upstream 3.1.0 | pbFenom |
|---|---|---|
| tests | 934 | 1654 |
| `declare(strict_types=1)` | in no file | in all 19 |
| static analysis | none | PHPStan level 3, clean |
| CI | one job, no matrix, no coverage | PHP 8.2 / 8.3 / 8.4 + coverage |

Test counts are from `vendor/bin/phpunit` runs: upstream at tag `v3.1.0` (its current
`master` has 937), pbFenom 1.2.0.

## Compatibility

**Unchanged:** the whole template syntax, option names and meanings, modifiers, tags,
accessors, the BSD-3-Clause license.

**Needs a change when migrating:**

* the `pbFenom` namespace instead of `Fenom`;
* `factory()` requires a compile directory — the `/tmp` default is gone;
* `ENT_QUOTES` changes output: `'` becomes `&apos;`;
* `ext-mbstring` is required, and `upper` / `lower` now convert non-ASCII letters;
* the cache format changed — clear the compile directory once.

**Inherited from upstream 3.0.0**, not introduced here: `ProviderInterface` is typed (so
custom providers need matching signatures), PHP 8.2+ is required, `registerAutoload()`
was removed.

## Why the namespace was renamed

In MODX every component loads its own `vendor/` into one PHP process, and classes are
global. Without the rename another component's copy of Fenom could win the autoload race
and silently replace the patched engine with an unpatched one. Composer cannot prevent
this: it knows nothing about a neighbouring component's `vendor/`.
