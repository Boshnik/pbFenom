Setup
=====

## Configure

### Template cache

```php
$fenom->setCompileDir($dir);
```

Sets the directory where compiled templates are stored. There is **no default** — it
must be passed to `pbFenom::factory()` or set explicitly, and it must be a writable
directory (a regular file is refused with `LogicException`). Without one, loading a
template throws `LogicException("Compile directory is not set")`; only what stores nothing
works then — `compileCode()`, `compile($name, false)` and the `disable_cache` option.

Compiled templates are PHP files that are `include`d unconditionally, so the compile
directory is executable code. It must not be shared with other users and must not be
reachable over HTTP. A world-writable directory is refused:

```php
$fenom->setCompileDir('/tmp');
// LogicException: Cache directory /tmp is world-writable; compiled templates are
// executed as PHP.
```

If that is genuinely intended, opt out explicitly:

```php
$fenom->allowSharedCompileDir()->setCompileDir('/tmp');
```

`setCompileId()` prefixes compiled filenames, which is occasionally useful for keeping
several applications apart inside one directory:

```php
$fenom->setCompileId('admin_');
```

A compiled filename is the compile ID, a readable part made from the template name, and
`.<32 hex>.php`; while it is written the temporary file adds `.<16 hex>.tmp`. All of it is
kept within 255 bytes (`NAME_MAX` of ext4, XFS, APFS, tmpfs): a template name that does not
fit (`pbFenom::$filename_length`, 200 bytes, or less when the compile ID is long) is
replaced by its sha1, and a compile ID longer than 197 bytes is refused with
`InvalidArgumentException`.

You rarely need it — the cache key already includes a fingerprint of the registered
modifiers, tags, accessors, tests, function whitelist, call filters, source filters, the
charset and the `pbFenom\Accessor::$vars` table (see `getSignature()` below). A closure filter counts there only as "a closure", so
two instances that differ only in *which* closure filters they added need different compile
ids or directories.

### Template settings

```php
// via the factory
$fenom = pbFenom::factory($tpl_dir, $compile_dir, $options);
// or later
$fenom->setOptions($options);
```

Options are either an associative array (`'option_name' => true`) or a bitmask.
An unknown option name throws — it is never silently ignored.

All options are **off** by default.

| Option name            | Constant                     | Description | Affect |
| ---------------------- | ---------------------------- | ----------- | ------ |
| *auto_escape*          | `pbFenom::AUTO_ESCAPE`       | HTML-escape every variable output | decreases performance |
| *auto_reload*          | `pbFenom::AUTO_RELOAD`       | recompile when the source changes | decreases performance |
| *force_compile*        | `pbFenom::FORCE_COMPILE`     | recompile on every render | greatly decreases performance |
| *disable_cache*        | `pbFenom::DISABLE_CACHE`     | never write a compiled file | greatly decreases performance |
| *force_include*        | `pbFenom::FORCE_INCLUDE`     | inline `{include}` bodies instead of calling out | increases performance, increases cache size |
| *force_verify*         | `pbFenom::FORCE_VERIFY`      | check that every variable used exists | decreases performance |
| *strip*                | `pbFenom::AUTO_STRIP`        | collapse whitespace in the template text | decreases cache size |
| *debug_comments*       | `pbFenom::DEBUG_COMMENTS`    | emit a `/* name:line: {tag} */` comment before each compiled tag | ~45% larger cache files |
| *disable_methods*      | `pbFenom::DENY_METHODS`      | forbid calling methods on objects | |
| *disable_native_funcs* | `pbFenom::DENY_NATIVE_FUNCS` | forbid native functions except the allowed list | |
| *disable_php_calls*    | `pbFenom::DENY_PHP_CALLS`    | forbid `{$.php}` and `{$.call}` | |
| *disable_accessor*     | `pbFenom::DENY_ACCESSOR`     | forbid every `{$.…}` accessor except those passed to `allowAccessors()` | |
| *disable_statics*      | `pbFenom::DENY_STATICS`      | deprecated alias of *disable_php_calls* (same value) | |
| *sandbox*              | `pbFenom::SANDBOX`           | *disable_native_funcs*, *disable_methods*, *disable_php_calls* and *disable_accessor* together: see [sandboxing](#sandboxing-untrusted-templates) | |

```php
$fenom->setOptions(array(
    "auto_escape"   => true,
    "force_include" => true,
));
// equivalent
$fenom->setOptions(pbFenom::AUTO_ESCAPE | pbFenom::FORCE_INCLUDE);
```

### Warming the cache on deploy

Without *auto_reload* a compiled template is never checked against its source, which is
the fast setting for production, but then an edited template is only picked up once its
artifact is rewritten. `compileAll()` compiles every template of a provider into the
compile directory, so a deploy step can refresh the cache before traffic arrives and no
request has to compile:

```php
// bin/warm-cache.php, run after the new templates are in place
$fenom = createFenom(); // the same setup as the application: options, modifiers, providers
$result = $fenom->compileAll();                  // default provider, *.tpl
// $fenom->compileAll('mail', 'html');           // a provider added with addProvider()
foreach ($result['failed'] as $name => $message) {
    fwrite(STDERR, "$name: $message\n");
}
exit($result['failed'] ? 1 : 0);
```

`compileAll(?string $scm = null, string $extension = 'tpl')` returns
`['compiled' => [names], 'failed' => [name => message]]`, with names as `fetch()` takes
them (`'mail:welcome.html'` for a provider other than the default). A template that fails
to compile is reported and does not stop the others; an unknown `$scm` throws
`ProviderNotFoundException`. `$extension` is applied by the built-in provider; a custom
`ProviderInterface::getList()` takes no arguments, so every name it lists is compiled.

Templates are compiled with the instance's options and configuration, into the same files
a later `fetch()` loads. Build the warming instance exactly like the application's (one
shared factory function): different options, modifiers, tags or accessors give a
different [cache signature](#cache-signature) and the application would not find the
warmed files. Each artifact is replaced atomically, so warming a live directory is safe;
artifacts of deleted templates stay until `clearAllCompiles()`. With *disable_cache*
nothing is written and `compileAll()` only checks that the templates compile.

Once it has written artifacts, `compileAll()` also flushes the instance's in-memory
cache (`flush()`), so an instance that warms its own cache renders the new versions
right away, even without *auto_reload*. Other processes and instances keep the templates
they have already loaded until they are restarted or flushed. A template requested with
extra options, `getTemplate($name, $options)`, has an artifact of its own, which
`compileAll()` does not write.

### Sandboxing untrusted templates

If template authors are not fully trusted, turn on the `sandbox` preset:

```php
$fenom = pbFenom::factory($tpl_dir, $compile_dir, ['sandbox' => true]);
// or later, the same thing
$fenom->setOptions(pbFenom::SANDBOX);
```

`pbFenom::SANDBOX` is the four `disable_*` flags together —
`DENY_NATIVE_FUNCS | DENY_METHODS | DENY_PHP_CALLS | DENY_ACCESSOR` — and `getOptions()`
reports exactly those four bits. `'sandbox' => false` clears all four, including any of
them set on its own. Array keys are applied in order, so a single flag can be lifted after
the preset:

```php
$fenom->setOptions(['sandbox' => true, 'disable_methods' => false]);
```

The sandbox can also be set for one template instead of the whole instance, with the
`$options` argument of `getTemplate()`:

```php
$fenom->getTemplate('user.tpl', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE)->display($vars);
```

The options are added to the instance's own (they cannot remove any), the template gets an
artifact of its own, and everything it reaches is compiled under the same options:
`{include}`, `{insert}`, `{extends}`, `{use}`, `{import}` and `{$.fetch()}`. The other
templates of the instance are not affected. `auto_reload`, `force_compile` and
`disable_cache` are read from the instance only.

A template compiled from a string takes the same options as the third argument of
`compileCode()`, with the same inheritance; the templates it reaches by name get artifacts
of their own, and the instance keeps none of the options, also when the compile fails:

```php
$fenom->compileCode($code, 'chunk:42', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE)->fetch($vars);
```

Under the sandbox a template cannot:

* call PHP functions outside the allowed list (`{phpversion()}` fails as an unknown
  function). `getAllowedFunctions()` returns the list; extend it with
  `addAllowedFunctions()`, shrink it with `removeAllowedFunctions()` or replace it with
  `setAllowedFunctions()`. Since 1.3.0 it does not include `constant()`, which read any
  global or class constant (`{constant('MODX_CORE_PATH')}`) with `{$.const}` refused;
  `addAllowedFunctions(['constant'])` brings it back;
* call a method on any object, wherever the chain starts: `{$user->delete()}`,
  `{make()->run()}`, `{$.app->run()}` (an accessor the host registered);
* call static methods (`{App::boot()}`) or reach PHP through `{$.php}` / `{$.call}`;
* use any `{$.…}` accessor except those whitelisted with `allowAccessors()`.

The checks are consistent: a call blocked as `{phpversion()}` is also blocked as
`{$.php.phpversion()}`. A violation is reported at compile time as
`pbFenom\Error\SecurityException`, except a function outside the allowed list, which is a
`CompileException` ("Function … not found").

For `{$.php}` / `{$.call}` every policy — `disable_php_calls`, the allowed-function list
under `disable_native_funcs` and the call filters — is decided by the name before the
callable is looked up, so a refused `{$.php.Some.Class::run()}` never wakes the autoloader
and does not tell whether the class exists. Only a call every policy allows can be reported
as missing ("PHP method … does not exists").

To let a narrow set of callables through `{$.php}` / `{$.call}` once `disable_php_calls`
is lifted, register call filters; **any** matching filter allows the call:

```php
$fenom->addCallFilter('App\Helper\*');
$fenom->addCallFilter('App\Format\*::*');
```

#### Accessor whitelist

`disable_accessor` alone refuses every accessor, harmless ones included. Keep the ones the
templates need:

```php
$fenom->setOptions(['sandbox' => true]);
$fenom->allowAccessors(['block', 'tpl']);
// {$.block.sidebar} and {$.tpl.name} compile, {$.server.PATH} is refused
```

The whitelist is cumulative, `getAllowedAccessors()` returns it, `isAllowedAccessor($name)` checks one name, it matters only while
`disable_accessor` is on, and it is part of the [cache signature](#cache-signature). It
lifts `disable_accessor` and nothing else: a whitelisted `{$.php}` / `{$.call}` is still
refused by `disable_php_calls` (and, with that lifted, still obeys the allowed-function list
and the call filters), and nothing returned by an accessor can have a method called on it
while `disable_methods` is on.

What a whitelisted built-in accessor gives the template:

| Accessor | Exposes |
| -------- | ------- |
| `block`, `version` | whether a block is defined; the pbFenom version. Harmless. |
| `tpl` | metadata of the current template: `name`, `basename`, `scm`, `options`, `time`, `depends`. Harmless. Nothing else compiles: since 1.3.0 `$.tpl.storage` (the engine), `$.tpl.provider` and every other property are a `CompileException` in every mode, sandbox or not. |
| `const` | the value of any constant, class constants included. |
| `get`, `post`, `request`, `cookie`, `files`, `session`, `server`, `env`, `globals` | read access to the superglobal: secrets in `$_SERVER` / `$_ENV`, session data, every global variable. |
| `fetch` | any template the provider serves, by a name computed at render time. It is compiled under the same options, sandbox included — the reach of `{include}`. |
| `php`, `call` | nothing while `disable_php_calls` is on. |

**Do not lift `disable_methods` while `globals`, `session` or another accessor that can
return an object is whitelisted:** with methods allowed, the template calls any public
method of whatever object it reaches through them. Before 1.3.0 `$.tpl.storage` handed out
the engine itself, and `{set $x = $.tpl.storage->setOptions(0)}` switched the sandbox off
for everything compiled after it; `$.tpl` now hands out no object at all.

Accessors the host registers with `addAccessor()`, `addAccessorSmart()` or
`addAccessorCallback()` run host code; whitelisting one gives the template whatever that
code does, and the other flags do not look inside it.

#### What the sandbox does not restrict

* **Public properties.** Any public property of an object the template can reach is
  readable, through chains too: `{$user->password_hash}`, `{make()->config->dsn}`. So are
  array elements. Pass templates only the data they may see.
* **Host-registered callables.** Functions, modifiers, tags and accessors you register run
  their PHP unchecked; the `disable_*` flags only stop a method being called on what they
  return. A function put on the allowed list is not checked either:
  after `addAllowedFunctions(['constant'])`, `{constant('DB_PASSWORD')}` reads any constant
  even with `{$.const}` refused.
* **Regular expressions.** `ereplace`, `ematch` and `esplit` take the pattern from the
  template, so a catastrophic-backtracking pattern burns CPU up to `pcre.backtrack_limit`.
* **Templates.** `{include}`, `{insert}`, `{extends}`, `{use}` and `{$.fetch}` reach every
  template the provider serves, by a name the template chooses. Point the provider only at
  templates the authors may read.
* **`is const` and `is callable`.** These tests are PHP's `defined()` and `is_callable()`,
  outside the allowed-function list and the accessor whitelist. `{if 'App\Secret::KEY' is const}`
  tells whether a global or class constant exists (not its value), `{if $name is callable}`
  whether a function or a `'Class::method'` exists, and both run the autoloader for a class
  name the template chooses — under the sandbox too. Keep autoloaders free of side effects.
* **Time and memory.** There is no protection against denial of service:
  `{for $i = 1 to=1000000000}`, `{while true}`, nested loops and huge strings run until
  `max_execution_time` or `memory_limit` stops them. The [recursion limit](#recursion-limit)
  only stops infinite `{include}` / `{insert}` / `{import}` / `{macro}` recursion, and the
  compiled size limit there only stops a template that compiles to too much code (a
  "macro bomb"), not what it does at render time. Use PHP limits or a separate process.
* **Output escaping.** The sandbox does not turn on `auto_escape`, and a template can always
  print raw output: `{raw …}`, the `:raw` tag option, `{autoescape false}` and
  `{escape false}` are not restricted, nor are modifiers and functions the host marked safe
  (`addSafeModifiers()`, `addSafeFunctions()`, see [extend](./ext/extend.md)). Auto-escaping
  protects values passed to a template, not against its author. Even with it on, a URL needs `|escape:'href'`, see
  [escape](./mods/escape.md).

### About eval()

pbFenom does not call `eval()` anywhere — a test asserts this using the tokenizer, so it
cannot creep back in.

Templates normally compile to PHP files that are `include`d. Where there is no file by
design — `disable_cache`, and `compileCode()` for a template built from a string at
runtime — the generated code is served through a private stream wrapper and `include`d
from memory. This needs no `allow_url_include`, costs a few microseconds more per load than
`eval()` did (less than compiling even a one-line template, which both modes do anyway),
and gives errors that name the template instead of reporting `eval()'d code on line N`.

Note that neither of those two modes can benefit from opcache: there is no file to cache.
`disable_cache` is for tests, not production.

### Recursion limit

Cyclic `{include}`, `{insert}`, `{import}` and `{extends}`, and runaway `{macro}` recursion,
abort with an ordinary exception instead of exhausting the PHP stack or memory.

```php
pbFenom::$max_template_depth = 32;          // templates, a static property: may be changed
pbFenom::MAX_MACRO_RECURSIVE;               // macros, a class constant: 32
pbFenom::$max_compiled_size  = 2_097_152;   // compiled code per template, bytes; 0 = no limit
```

A cyclic `{insert}`, `{import}` or `{extends}` is caught while compiling and throws
`pbFenom\Error\CompileException`; a cyclic `{include}` and a runaway macro are caught while
rendering and throw `pbFenom\Error\TemplateException`. The limit counts nesting, not
cycles, so legitimate nesting deeper than `$max_template_depth` is refused too: raise the
property if your templates need it.

A non-recursive macro is pasted into the compiled template at every call, so a few hundred
bytes of macros calling macros (8 levels of 10 calls each) would compile to gigabytes.
`$max_compiled_size` caps the compiled code one template holds while it is compiled: its
text, the code of its tags, the macros it defines (a macro definition counts once, and
again at every call) and whatever `{insert}` or `{include}` under `force_include` pastes
in. A template over the limit throws `pbFenom\Error\CompileException` ("Compiled template
exceeds maximum size") naming the template and line, before the code is built and before
anything is written to the compile directory. Every template is counted on its own: an
included or inserted template has a limit of its own. Raise the property for unusually
large templates, or set it to `0` to switch the check off.

### Charset

```php
pbFenom::$charset = 'UTF-8';
```

Used by HTML escaping of output (*auto_escape*, the `{escape}` block, the `:escape` tag option)
and by the `escape` (`html` and `attr` strategies), `upper`, `lower` and `length`
modifiers; `unescape` does not depend on it. Output escaping writes the charset into the
compiled template when it differs from PHP's `default_charset`, while the modifiers read
it at render time. The charset, and whether it matches `default_charset`, are part of the
[cache signature](#cache-signature), so after a change templates are compiled again
under new file names, templates an instance has already loaded included: the next `fetch()`
sees the change.

## Extends

### Template providers

Templates need not live on a filesystem — they may come from a database or any other
store. A provider tells pbFenom whether a template exists, how to read it, when it was
last changed and which templates it has (for `compileAll()`). A provider implements
`pbFenom\ProviderInterface`; the bundled `pbFenom\Provider` reads from a directory. Where
a provider's templates are compiled is not up to the provider: it is the third argument of
`addProvider()`, checked like `setCompileDir()`, and the main compile directory without
it. See [template providers](./ext/provider.md) for a complete provider.

```php
$fenom = new pbFenom(new pbFenom\Provider($tpl_dir));
$fenom->setCompileDir($compile_dir);

// extra providers are addressed by schema: {include "db:page.tpl"}
$fenom->addProvider('db', new MyDbProvider($pdo));

// ...optionally with their own compile directory
$fenom->addProvider('db', new MyDbProvider($pdo), $other_compile_dir);
```

### Cache signature

```php
$fenom->getSignature(); // e.g. "91447a6622bb"
```

A digest of everything that can change generated code or decide whether a template
compiles: the registered modifiers and tests; each tag's type, string callbacks and nested
tags; each accessor's string callback, or the PHP code and parser of an
`addAccessorSmart()` accessor; the allowed-function whitelist (`addAllowedFunctions()`,
`setAllowedFunctions()`, `removeAllowedFunctions()`); the
`allowAccessors()` whitelist; the `addCallFilter()` patterns; the
[source filters](#callbacks-and-filters), in the order they were added; the charset and
whether it matches `default_charset`; the `pbFenom\Accessor::$vars` table, the PHP code
`{$.get}`, `{$.server}` and the like compile to; and the cache format version. It is folded into every compiled
filename, so two differently configured instances can safely share one compile directory,
while identically configured ones share artifacts whatever order they registered things
in. Closure callables are replaced by a marker on purpose — they compile to a runtime
`call_user_func()` and never reach the artifact, so including them would only
destabilise the key between processes. Other objects count by class.

The value is memoised. Every registering method resets it, and a change of
`pbFenom::$charset`, `default_charset` or `pbFenom\Accessor::$vars` is picked up by the next
`getSignature()` or `fetch()`. Resetting it also
empties the instance's in-memory template cache (as `flush()` does), so the next `fetch()`
after `addModifier()`, `addFilter()`, `allowAccessors()` and the like on a live instance
uses the new configuration; a `Render` you already hold keeps the code it was compiled
with. Tags and modifiers supplied by a `_loadTag()` / `_loadModifier()` override are not
part of it, nor are the limits `$max_template_depth`, `$max_compiled_size` and
`$filename_length`: they guard the compilation, and a template compiles to the same code
under any of them (the depth of `{include}` is checked at render time anyway).

### Callbacks and filters

Filters change the template while it is compiled; they run in the order they were added
and are not called at render time. They are part of the
[cache signature](#cache-signature) in order: a string or array callable by its name, a
closure only as a marker. Adding a filter therefore compiles templates anew, but after
changing the code of a closure filter remove the compiled templates with
`clearAllCompiles()` (or turn on *force_compile* while developing), otherwise artifacts
compiled with the old closure keep being served.

#### Before compile callback

Runs on the raw template source before it is parsed. This one turns
`<!--# note #-->` into the template comment `{* note *}`:

```php
$fenom->addPreFilter(function (pbFenom\Template $tpl, string $src): string {
    return str_replace(['<!--#', '#-->'], ['{*', '*}'], $src);
});
```

#### Tag filter callback

Runs on the text of every tag, before it is tokenised.

```php
$fenom->addTagFilter(function (string $tag, pbFenom\Template $tpl): string {
    return $tag;
});
```

#### Filter callback

Runs on each chunk of plain (non-tag) text.

```php
$fenom->addFilter(function (pbFenom\Template $tpl, string $text): string {
    return $text;
});
```

#### After compile callback

Runs on the finished PHP body of the template.

```php
$fenom->addPostFilter(function (pbFenom\Template $tpl, string $body): string {
    return $body;
});
```

### Custom tests

`{$x is <name>}` is table-driven; a test is a `sprintf` format applied to the operand.

```php
$fenom->addTest('email', 'filter_var(%s, FILTER_VALIDATE_EMAIL) !== false');
// {if $addr is email} ... {/if}, {if $addr is not email} ... {/if}
```

The format is PHP code written into the compiled template as it is: the `disable_*`
options do not check it, so `filter_var()` above works under the sandbox too. Tests are
part of the [cache signature](#cache-signature).
