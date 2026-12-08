pbFenom — hardened Fenom for PageBlocks
=======================================

A fork of [fenom/fenom](https://github.com/fenom-template/fenom) 3.1.0, isolated under
its own namespace so it cannot be displaced by another component's copy.

* **Template syntax:** Smarty-like, fully compatible with upstream Fenom; 1.2.0 adds `??`, `??=` and the binary `|`.
* **PHP:** 8.2+
* **Differences from upstream:** [English](./docs/en/upstream-diff.md) · [Русский](./docs/ru/upstream-diff.md)

## Why a fork

Upstream is maintained sporadically (one burst of activity in April 2026, nothing since),
has no working security contact, and no external code contribution has ever been merged.
The fixes below change behaviour, so they were unlikely to land upstream quickly.

## Why a renamed namespace

MODX extras each load their own vendor tree into the same PHP process, and PHP has one
global class namespace. If another component ships `fenom/fenom`, whichever autoloader
resolves `Fenom\Template` first wins — silently. Composer's `replace` cannot help,
because that component is not in this project's dependency graph.

Renaming to `pbFenom` makes the two coexist. Verified: with the original Fenom loaded
first in the same process, `Fenom` keeps its own behaviour and `pbFenom` keeps ours.

No `class_alias` is provided on purpose — it would reintroduce the collision.

## Usage

```php
require __DIR__ . '/vendor/autoload.php';

$fenom = pbFenom::factory($templateDir, $compileDir, [
    'auto_escape' => true,
    'auto_reload' => true,
]);

echo $fenom->fetch('page.tpl', ['user' => $user]);
```

Migrating existing code: replace `Fenom` with `pbFenom` and `Fenom\` with `pbFenom\`.
Templates need no changes at all.

## Differences from upstream 3.1.0

### Security

| | upstream | pbFenom |
|---|---|---|
| `{$.php.f()}` under `DENY_PHP_CALLS` | runs | blocked |
| `{$.php.f()}` under `DENY_NATIVE_FUNCS` | runs | follows the whitelist, like a plain call |
| `disable_accessor` | no-op | enforced |
| two call filters registered | blocks everything (AND) | any match allows (OR) |
| `{strip}` | doesn't strip; permanently flips escaping | strips; leaves escaping alone |
| auto-escape flags | `ENT_COMPAT` — `'` stays raw | `ENT_QUOTES\|ENT_SUBSTITUTE\|ENT_HTML5` |
| malformed UTF-8 in a value | becomes `""` | substituted |
| `escape:'js'` | `</script>` passes through | hex-escaped |
| `escape:'unknown'` | returns input unescaped | throws |
| template root check | bare prefix — accepts `<root>_backup` | separator-aware, rejects NUL |
| `Provider::clean()` | deletes through symlinks | removes the link only |
| compile dir default | `/tmp` | required; world-writable rejected; files `0640` |
| cache filename | `crc32` — collides | `sha256` prefix |
| `{extends}` cycle | OOM, or an endless CPU spin | aborts at `pbFenom::$max_template_depth` |
| `{include}` / `{insert}` cycle | uncatchable fatal (stack or memory) | catchable exception, named template |
| runaway `{macro}` | PHP's bare "max call stack" | enforces `MAX_MACRO_RECURSIVE` |
| `AUTO_RELOAD` after a template edit | throws until the cache is cleared by hand | recompiles |
| two instances, one compile dir | serve each other's artifacts | keyed by `getSignature()`, which covers accessor code, the function whitelist and call filters |
| `eval()` | used for `force_compile`, `disable_cache`, `compileCode()` | **none anywhere** |
| block name with `*/`, plus `{parent}` | closes a PHP comment — runs code | name hashed, never in the code |
| template name with `*/` or `'` | runs code from the artifact header / a dynamic `{extends}` | written with `var_export()` |
| `disable_methods` | checked only on chains that start at a variable: `{mk()->run()}` runs | every call in a chain |
| `{cycle}` under `auto_escape` | printed raw | escaped like `{$var}` |
| `getTemplate($name, $options)` | `$options` only rename the artifact: a per-template sandbox is not applied | compiled in, inherited by nested templates |
| `addProvider()` compile dir | not checked | same rules as `setCompileDir()` |
| `clearAllCompiles()` | deletes the compile dir recursively | removes only pbFenom's artifacts |
| temporary artifact name | `mt_rand(0, 100000)` | `random_bytes(8)` |

Note the compile directory holds PHP that is `include()`d unconditionally: it must not be
shared or reachable over HTTP.

### Correctness

`{foreach ... last=}` works on Generators · `{$.block}` emits quoted names ·
`Modifier::length()` counts astral characters · `*/` in a tag no longer breaks the
generated PHP · `AUTO_STRIP` no longer blanks non-UTF-8 templates ·
`getModifier()`/`getTag()` accept their own default argument · removed the dead
`$.tag` accessor · a recompiled template is invalidated in opcache · an exception
inside `{set}`, `{filter}` or a block function no longer leaves output buffers open ·
the bitwise `&` and reserved words as keys (`{$i.static}`) compile on PHP 8.1+ ·
`upper`/`lower` convert non-ASCII letters (`ext-mbstring` is required) ·
`{foreach ... last=}` over a stepped `range()` marks the right element ·
`ereplace`/`esplit` with an invalid pattern return the value instead of a `TypeError` ·
a tag with an unclosed string fails in milliseconds instead of quadratic time ·
printing a range with a step (`{range(1..10, -3)}`), `{$s|split:""}` and `{cycle []}`
no longer end the render with a PHP engine error · a negative `{cycle}` index counts from
the end · `range(1..1, 0)` no longer loops forever · `{extends}` with an unknown provider
or a missing parent is a `CompileException` naming the template and line, and so are the
messages for unclosed tags · `compileAll()` drops the instance's stale in-memory templates.

### Added in 1.2.0

* `??` and `??=` with PHP's semantics: `{$user.name ?? "guest"}`, `{set $limit ??= 10}`
  ([operators](./docs/en/operators.md)).
* The bitwise or `{$flags | 4}`: a `|` before a name is a modifier, any other `|` is the
  operator. `{foreach 1..10|range:3}` steps the range; after `~`, `is` and `in` any operator
  may follow (`{$a ~ $b == "x"}`).
* The `sandbox` preset (`pbFenom::SANDBOX`) and `allowAccessors()`, a whitelist of
  accessors kept under `disable_accessor`.
* `compileAll()` warms the compile cache on deploy, so production can run without
  `auto_reload` ([configuration](./docs/en/configuration.md)).

### Performance

Compilation was O(n²) in block-tag count: `Tag::cutContent()` copied the whole
accumulated body on every `{/foreach}`, `{/block}` and `{/macro}`.

| template | upstream | pbFenom |
|---:|---:|---:|
| 256 KB | 183 ms | 103 ms |
| 512 KB | 4 771 ms | 170 ms |
| 1 MB | 35 844 ms | 340 ms |

Compilation is now linear; the fix itself does not change the generated code.

Rendering: `{include}` in a loop is 1.64x faster (a static name is resolved once per
render); a page under `AUTO_RELOAD` is 3.3x faster (25.3 -> 7.6 us); `{foreach}` binds
its loop variable to a local reference, which is ~7% on a 1000-row table. Per-tag debug
comments moved behind the `debug_comments` option — they were ~45% of a generated file.

In 1.2.0 an `{include}` inside `{foreach}` unbinds those references for the call, so the
nested template cannot write into the parent's loop variable. On a 1000-row table a loop
without `{include}` costs the same as in 1.1.0; one `{include}` per row costs 3–10% more
than in 1.1.0 (3–6% and 7–10% in two sessions of measurements) and is still faster than
upstream (by 16–24% in two measurements on different templates).

## Tests

```
composer install && vendor/bin/phpunit
```

1654 tests, 3456 assertions in the last full run.

## License

BSD-3-Clause, unchanged. Copyright (c) 2013 Ivan Shalganov; fork modifications
copyright (c) 2026 PageBlocks contributors. See [license.md](license.md).
