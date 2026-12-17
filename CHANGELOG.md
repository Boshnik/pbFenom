Changelog
=========
## pbFenom 1.5.0 (2026-12-17)

Added

- `pbFenom\Markup`: under `auto_escape` a string some template rendered under
  `auto_escape` is printed as it is when a template prints it from a variable. Host code
  passes rendered HTML around as a plain string (`$data['bids_html'] = $fenom->fetch(…)`,
  `{$.fetch(…)}`), and a wrapper object would not survive `: string` return types and
  `(string)` casts, so `Render::fetch()` remembers the string itself (`Markup::mark()`) and
  the escaping `auto_escape` compiles to (`Markup::escape()`) skips a value equal to a
  remembered one. Only the exact bytes count: a concatenation or any other new string is
  escaped again unless the host marks it with `Markup::mark()`. Output of a template
  rendered without `auto_escape` is never remembered. A remembered string is printed with
  the quotes of its text as entities (`Markup::textQuotes()`), so an equal string in an
  attribute value cannot close it. The registry keeps 8 MiB of strings, oldest dropped
  first. Without `auto_escape` nothing changes.

Output change

- Under `auto_escape`, `{$.fetch(…)}` and a variable holding a `fetch()` result are no
  longer escaped a second time.

Changed

- `CACHE_FORMAT` 5: the compiled escaping calls `Markup::escape()` instead of
  `htmlspecialchars()`.

## pbFenom 1.4.0 (2026-12-17)

Added

- `addSafeModifiers()` and `addSafeFunctions()`: modifiers and functions the host marks as
  returning markup. Under `auto_escape` a tag whose last operation is a safe modifier
  (`{$card|chunk}`, `{chunk($card)}`) prints the result as is, decided at compile time by the
  rule of a trailing `|escape`; `{$card|chunk|upper}`, `{$card|chunk ~ $x}` and a value that
  went through a variable stay escaped. A safe inline or block function prints its output
  as is (`:escape` on the call still escapes it), and the body of a safe block function
  keeps the template's escaping instead of being taken raw. Both lists are part of the
  compile-cache signature; `isSafeModifier()` and `isSafeFunction()` read them. Without
  `auto_escape` nothing changes.

## pbFenom 1.3.0 (2026-12-08)

Items marked **Breaking** need a change in templates or host code; items marked **Output
change** make a template that rendered before print something else (the old output was a
bug). "Upgrading from pbFenom 1.2" in `docs/*/upstream-diff.md` sums both up.

Security

- `{$.tpl}` exposes template metadata only: `name`, `basename`, `scm`, `options`, `time`
  and `depends` (case-insensitive, so `{$.tpl.baseName}` still works). It used to reach
  any `Render::get*()` method, so `{$.tpl.storage}` handed out the engine itself and
  `{$.tpl.provider}` the template provider, also under the `sandbox` preset with `tpl`
  whitelisted. With `disable_php_calls` and `disable_native_funcs` on but methods allowed,
  `{do $.tpl.storage->setOptions(0)}{$.tpl.storage->compileCode("{strrev('PWNED')}")->fetch([])}`
  switched every restriction off and ran arbitrary PHP. `{$.tpl.storage}`,
  `{$.tpl.provider}`, `{$.tpl.macro}`, the `\ArrayObject` getters (`iterator`, `flags`,
  `arrayCopy`, `iteratorClass`) and any other name are now a `CompileException`
  ("Unexpected token") in every mode. **Breaking** for templates that used
  `$.tpl.storage` or `$.tpl.provider`; register a custom accessor if a template really
  needs an object.
- `constant` is no longer on the default allowed-function list (`disable_native_funcs`,
  part of the `sandbox` preset). Under the sandbox, with `{$.const}`, `{$.env}`,
  `{$.server}`, `{$.globals}` and `Class::CONST` all refused, `{constant("MODX_CORE_PATH")}`
  or `{constant("SomeClass::SECRET")}` still read any global or class constant (and woke the
  autoloader for the class). While `disable_native_funcs` is on, `{constant(…)}` and
  `{…|constant}` are now a `CompileException` ("Function constant not found", "Modifier
  constant not found") and `{$.php.constant(…)}` is a `SecurityException`. **Breaking** for
  templates that relied on it: call `$fenom->addAllowedFunctions(['constant'])` to get it
  back.
- Compile-time denial of service. A non-recursive `{macro}` is pasted into the compiled
  template at every call, so a few hundred bytes of macros calling macros grew without
  bound: 8 levels of 10 calls each wanted more than a gigabyte and killed PHP with
  "Allowed memory size exhausted", under the `sandbox` preset too. The new
  `pbFenom::$max_compiled_size` (2 MB by default, `0` = no limit) caps the compiled code a
  template holds while it is compiled — its body, the macros it defines, what `{insert}` and
  an `{include}` under `force_include` paste in. Over it the template is a
  `CompileException` ("Compiled template exceeds maximum size", with the template and line),
  raised before the code is built and before anything is written to disk; the 8 × 10 case
  now fails in about 15 ms. A macro definition counts once, and again at every call.
  **Breaking** for templates that really compile to more than 2 MB (or call a macro of more
  than about 1 MB): raise the property.
- `{import}` loaded its donor around `pbFenom::compile()` and its nesting counter, so a
  cyclic (`a.tpl` → `b.tpl` → `a.tpl`) or self `{import}` ended in "Maximum call stack size
  reached", a fatal error nothing can catch. It now aborts at `pbFenom::$max_template_depth`
  with a `CompileException` ("Template nesting is too deep"), like a cyclic `{insert}`.
- Source filters (`addPreFilter()`, `addFilter()`, `addTagFilter()`, `addPostFilter()`)
  rewrite the generated code but were not part of the cache signature, so two instances
  sharing a compile directory, one with a filter and one without, served each other's
  compiled template. They are now part of it, in order (a closure filter by a marker), and
  adding one resets the signature.
- A registry change on a live instance (`addModifier()`, `addAllowedFunctions()`,
  `allowAccessors()`, `addPreFilter()`…) did not reach a template it had already loaded:
  the in-memory cache is keyed without the signature, so the next `fetch()` served the old
  `Render`, e.g. one compiled while a function was still whitelisted. Resetting the
  signature now empties the in-memory cache too; a `Render` the caller holds keeps working.
- Cache keys of template chains: `getCompileName()` joined an array name with `.`, so
  `['a', 'b']` got the digest of `'a.b'` and `['a.b', 'c']` that of `['a', 'b.c']`; the
  in-memory cache joined it with `,`, so the chain `['a', 'b']` and the template `'a,b'`
  shared a slot (and `templateExists('a,b')` answered true from it). Both keys now tell a
  name from a chain and serialize the chain whole. Every compiled filename changes digest
  once; the readable part and the `.<32 hex>.php` tail `clearAllCompiles()` looks for stay.
- `{$.php.X()}` / `{$.call.X()}` looked the callable up with `is_callable()` before any
  policy, so with `disable_php_calls` on `{$.php.Some.Class::run()}` still ran the
  autoloader and told from the error ("does not exists" or "is disabled") whether the class
  exists; a call filter or the allowed-function list did the same. `disable_php_calls`, the
  allowed-function list and the call filters are now checked first, by name. Under
  `disable_native_funcs` a function off the list is a `SecurityException` ("is not allowed")
  even when it does not exist (it was a `CompileException` "does not exists").
- The compile directory must be a directory: `setCompileDir()`, `pbFenom::factory()` and
  `addProvider()` accepted any writable path, a regular file included. Without
  `setCompileDir()` the directory was `""` and an artifact went to
  `/<name>.<digest>.php` in the filesystem root (a "Can't to write" error, or a file there
  for a process allowed to write to `/`); loading a template now throws
  `LogicException("Compile directory is not set")` (`compileCode()`, `compile($name, false)`
  and `disable_cache` still work without one).
- `|escape:'href'`: a URL strategy for a quoted `href` / `src`. `auto_escape`,
  `|escape:'html'` and `|escape:'attr'` leave `href="{$url}"` working for
  `javascript:alert(1)`, `vbscript:` and `data:text/html,…`, and in PageBlocks/MODX links in
  blocks are typed by editors. `href` lets through only `http://`, `https://`, `mailto:`,
  `tel:` (any case) and links without a scheme (`#…`, `?…`, `/path` but not `//host` or
  `/\host`, `page.html`, `../up`, `path/with:colon`), and HTML-escapes them; anything else
  is `''`. Tabs and newlines anywhere and spaces/ASCII controls at the ends are removed
  first, as the browser does, so `java<TAB>script:` and `\x01javascript:` are caught too.
  Under `auto_escape` `{$url|escape:'href'}` is escaped once, like any tag that ends in
  `|escape` (see Fixed).

Fixed

- Compiling a template with a long name died with "File name too long": the readable part
  of the compiled filename was capped at `pbFenom::$filename_length` (200 bytes), but the
  compile ID, `.<32 hex>.php` and the temporary `.<16 hex>.tmp` (58 bytes) came on top, past
  the 255-byte `NAME_MAX` of ext4, XFS, APFS and tmpfs — 32 Cyrillic letters plus `ab.tpl`
  (198 bytes URL-encoded) were enough. The readable part is now cut to what fits next to
  the compile ID (a longer one becomes its sha1), so the temporary name never exceeds 255
  bytes. Names that fitted before keep their filename.
- A nested template no longer writes into the parent's `{foreach}` `index=`, `first=` and
  `last=` variables. 1.2.0 isolated the loop key and value, but these three stayed bound
  to the loop's counters by reference, so with `child.tpl` doing
  `{set $idx = 99}{set $f = true}{set $l = true}`,
  `{foreach $list as $row index=$idx first=$f last=$l}{include "child.tpl"}[{$idx},{$f ? 1 : 0},{$l ? 1 : 0}]{/foreach}`
  printed `[99,1,1][99,1,1][99,1,1]` instead of `[0,1,0][1,0,0][2,0,1]`, and the leak
  outlived the loop. The same went for `force_include`, `{$.fetch()}`, accessor callbacks
  and functions registered by name. They are now handled like the key and the value:
  aliased to the counter in the loop body, unbound around `{include}`, passed by value to
  the rest, and released after the loop (also in `{foreachelse}`); an array element such
  as `index=$meta.idx` is released after the loop. An inner loop that binds a name an
  enclosing loop already uses (`index=$i` in both) hands it back when it ends, so the outer
  loop sees its own `$i` again instead of the inner loop's last value. What the parent
  writes to the variable still moves the counter, as upstream. **Output change** for
  templates whose nested templates set these variables, for nested loops that share a name,
  and when `index=` names the loop's own value or key (`as $row index=$row`): the later
  binding wins, so the variable holds the index (the loop used to write its values into
  the counter).
- `>=` was not a comparison operator for the ternary, so `{$a >= 5 ? "yes" : "no"}` compiled
  to `$a >= (5 ? "yes" : "no")` and printed nothing; `<<` and `>>` were taken for one, so
  `{$a << 1 == 2}` was refused. `{$a >= 5 <= 10}` is now a `CompileException` instead of a
  `ParseError` in the compiled template, and the shifts combine with comparisons.
  **Output change:** a ternary after `>=` prints its branch.
- A ternary took only the operand right before it: `{$a + 1 == 2 ? "yes" : "no"}` compiled to
  `$a + (1 == 2 ? "yes" : "no")` and failed with "Unsupported operand types: int + string".
  Arithmetic, comparison, bitwise operators, `&&` and `||` now rank above a ternary, as in
  PHP: it tests everything back to the last `and`, `or`, `xor` or assignment. A check
  operator without branches (`$b?`, `$b!`) still tests its own operand, so `{if $a && $b!}`
  stays `$a && isset($b)`. **Output change:** expressions that used to render without an
  error can print something else: `{$a - 1 ?: "none"}` with `$a = 1` printed `0` and now
  prints `none`; `{$a && $b == 1 ? "y" : "n"}` meant `$a && ($b == 1 ? "y" : "n")` and printed the value of
  `&&` (`1` or nothing), it now prints `y` or `n`.
- `{"a" ~= "b"}` compiled to `"a" .= "b"`, a PHP `ParseError` that was written to the
  compile directory; `~=` now needs a variable on the left, like `=`, and anything else is
  a `CompileException`.
- `{++$a}` and `{--$a}` always failed under `force_verify` ("Unexpected token '++'"). They
  now change a variable that is set and give `null` without a notice for a missing one.
- A float after a variable, `{$a 1e5}`, compiled to `$a[e5]` ("Undefined constant") and
  is now a `CompileException`. Numeric keys (`{$a.0}`, `{$a.1.2}`) work as before.
- A `{` as the last character of a template (`hello {`, `{`) was an uncaught `ValueError`
  from `strpos()`; it is now a `CompileException` ("Unclosed tag").
- `{*}` closed itself, so `{*}hello` silently dropped `{*}` instead of reporting
  "Unclosed comment block".
- The body of `{ignore}` (and of a block tag with `:ignore`) is now copied as text up to
  the first closing tag. Comments were still cut out of it (`{ignore}a {* b *} c{/ignore}`
  printed `a  c`), an unclosed `{*` inside it was "Unclosed comment block", and a lone `{`
  swallowed the closing tag. Line numbers after the block, `auto_strip` and text filters
  are as before; tag filters, as before, do not see the ignored tags, and no longer see the
  closing `/ignore` either. `{ignore}` does not nest: the first `{/ignore}` ends it.
  **Output change:** comments inside `{ignore}` are printed.
- A tag filter that returned an empty string (or a blank tag) raised "Undefined array key
  -1" warnings in the tokenizer; the tag is now reported as an incomplete expression.
- `{include "inc_" ~ $name}`, `{extends "base_" ~ $name}` and `{$.fetch("a_" ~ $b)}` took the
  leading string for a static template name ("Template inc_ not found", "Unexpected token
  '~'"). A string followed by `~`, `?`, `!`, `??`, `&&`, `||`, an arithmetic operator or a
  comparison now starts an expression, as `|` did; a lone string is still resolved at
  compile time (and inlined under `force_include`).
- `Provider::getSource()` wrote `null` into the template's float mtime (a `TypeError`)
  when `filemtime()` failed and failed with a `TypeError` when the file could not be read;
  the mtime is now `0.0` and an unreadable template is a `RuntimeException` ("Failed to
  read template …"), without PHP warnings. `Provider::verify()` took a template that
  vanished or became unreachable after it was resolved for an unchanged one when the
  recorded mtime was `0.0` (`false == 0.0`); it now reports it as changed.
- `{for $i=1 to=3 step=$s last=$l}`: with a step that is only known at run time the
  `last=` test was inverted, so `$l` was true on every iteration but the last (`1:L 2:L 3:L`
  instead of `1:- 2:- 3:L`, and false for a loop of one pass). Numeric steps were right.
  **Output change.**
- `{for}` `first=`, `last=` and `index=` must be variables (`$f`, `$a.b`, `$a[$k]`, a
  `{foreach}` value). `{for $i=1 to=2 first=1}` compiled to `1 = true;`, a PHP `ParseError`
  that was written to the compile directory; a number, a string or an expression there is
  now a `CompileException` ("Parameter 'first' of {for} must be a variable", or
  "Unexpected token" after the variable).
- `{macro m($x = -1, $y = -2.5)}` failed with "Macro parameters may have only scalar
  defaults": a signed number (`-` or `+` before an integer or a float) is now a scalar
  default.
- `{import}` of a recursive macro under another name: `{import "rec.tpl" as r}{r.cnt n=3}`
  compiled, but the macro kept calling itself (and other imported macros kept calling it)
  by the donor's name and the render failed with "macro cnt not found". The calls compiled
  into the imported bodies are renamed by the exact name literal (`cnt` never touches
  `cnt2`; template text is left alone).
- `{import}` of macros the donor imported itself under a namespace (`imp2.tpl` with
  `{import "imp3.tpl" as a}`, then `{import "imp2.tpl" as b}`) kept a leading dot in the
  name: `b..hi` instead of `b.hi` ("Undefined macro 'b.hi'"), and `[hi] from` skipped it.
  The donor's namespace is now replaced by the alias (or dropped without one).
- `{import}` of a template without macros did not record it as a dependency, so under
  `auto_reload` adding a macro to that template later did not recompile the importer.
- `addFunctionSmart()`: a parameter that accepts `null` and has no default was skipped
  when the tag left it out, so the next argument took its place: `fn(?string $a, string $b)`
  with `{f b="ok"}` called `f("ok")` (`ArgumentCountError`). It now gets `null`, and a
  default after it is no longer passed in its place. An untyped required parameter accepts
  `null` too, so leaving it out passes `null` instead of failing at render time.
  **Output change:** with `fn(?string $a, string $b = 'd')`, `{g}` passed `'d'` as `$a`
  and now passes `null`.
- `addFunctionSmart()` with a variadic parameter (`fn(string $a, string ...$rest)`,
  `sprintf`): a call without extra arguments failed to compile with "Failed to retrieve the
  default value", and of several extra arguments only the first was passed. The variadic
  parameter now takes every remaining positional argument, or none. **Output change** for
  calls with more than one extra argument.
- The render and macro depth counters were set to 0 when the limit
  (`pbFenom::$max_template_depth`, `pbFenom::MAX_MACRO_RECURSIVE`) was hit, although the
  levels still open count themselves down on the way out. Code that caught the
  `TemplateException` at an intermediate depth (a function rendering a template or
  calling a macro) went on with the open template levels forgotten, or with a negative
  macro counter that a failing render left on the `Render` for good, so the next nesting
  went past the limit. Only the level that failed is undone now.
- `|date_format` checked for `\DateTime`, so a `\DateTimeImmutable` was cast to a string
  (`Error`), and `|date` took a string only (`TypeError` for any date object). Both take any
  `\DateTimeInterface` now. `|date` still refuses an array or an object that is not
  `Stringable` with a `TypeError`.
- `is iterable` and `|iterable` were true only for an array or an `\Iterator`: an
  `\ArrayObject` or any `\IteratorAggregate`, which `{foreach}` walks, was not iterable.
  They are `is_iterable()` now. **Output change** for such values.
- `in` and `|in` with an array on the right looked the value up as a key whatever its type,
  and PHP casts a float or a bool key to an int: `1.5 in $list` (with a deprecation notice)
  and `true in $list` found key 1 in any list of two values. Only an int or a string is
  looked up as a key now; values are compared as before (`1 in ['a', 'b']` and
  `'x' in ['x' => 1]` stay true). **Output change:** `1.5 in ['x', 'y']`,
  `true in [false, 0]` are false now.
- `{cycle}` over an associative array (`['x' => 'foo', 'y' => 'bar']`) read keys 0, 1…:
  "Undefined array key 0" and empty output. It cycles through the values now. A value that
  is not an array (`null`, a string) prints nothing instead of a `TypeError`.
- `|truncate` built the length into a PCRE quantifier: over 65535 it warned ("number too big
  in {} quantifier") and never cut, and a negative length was read as text, so nothing was
  cut either. It counts characters with `mb_strlen()`/`mb_substr()` in `pbFenom::$charset`
  now (a Windows-1251 string used to fail the `/u` pattern and came back whole). A length
  of 0 or less keeps nothing of the string: the result is `$etc`, as 0 always gave. Ordinary
  lengths, `$by_words` and `$middle` give what they gave, except that with `$middle` a final
  newline is now part of the tail (`"abcd\n"` with 2 gave `ab...cd`, now `ab...d\n`); a string
  that is not valid in the charset is returned whole, as before. **Output change** for a
  negative length (the whole string before, `$etc` now) and for the `$middle` case above.
- `|strip` returned `preg_replace()`'s `null` on a PCRE error (a backtrack or JIT limit), a
  `TypeError` from a `string` method; the trimmed string is returned instead.
- `is odd`, `is even` and `is third` applied `&` / `%` to the value as is: `{"abc" is odd}`
  or an array was a `TypeError` ("Unsupported operand types"), a float a deprecation
  notice. The value is cast to an int first (`"abc"`, `""` and `null` are even).
- `|date_format`: `%%` printed two percent signs (it reached `date()` as `%%`); it is a
  literal `%` now (`{$ts|date_format:"%d%%"}` gives `26%`). The format was converted in 25
  passes, one per specifier, so `%-%m` became `%-m` and then the month without a leading
  zero; it is the unknown `%-` and the month now (`%-07`). Every other format converts as
  before. **Output change** for formats with `%%`.
- A chain after a call with `->` not followed by a name, `{mk()->5}` or
  `{Foo::make()->$x}`, hung the compiler in an endless loop (at 100% CPU until
  `max_execution_time`, under the `sandbox` preset too). It is a `CompileException`
  ("Unexpected token") now.
- A range that starts with `++`/`--` under `force_verify`, `{++$a..4}` or
  `{foreach --$i..$n as $x}`, was a `CompileException` with an internal `TypeError`
  ("parseTerm(): Argument #2 ($is_var) must be of type ?bool, string given"): the range end
  was parsed into a variable that the `++`/`--` branch had just set to a string. It compiles
  now, as it did without `force_verify`.
- A check of a variable after a unary operator, `{-$a!}`, `{!$a is set}`, `{~$a is not set}`,
  `{-$a !: "d"}`, `{if -$a.b is set}` or `{!$o->p ! "y" : "n"}`, compiled to `isset(-$a)`:
  PHP refused the compiled template with an uncatchable fatal error ("Cannot use isset() on
  the result of an expression") every time it loaded it. So did a check of a writable
  accessor (`addAccessorSmart()` with `ACCESSOR_VAR` or `ACCESSOR_PROPERTY`) under
  `force_verify` (`{$.acc.x!}`), or followed by `++`/`--` or a method call. Only a plain
  variable is checked with `isset()`/`empty()` now; anything else is an expression whose value
  is checked (`-$a !== null`, `!-$a`, `-$a ?: …`), as under `force_verify` already.
  **Output change:** `{-$a?}` and `{~$a?}` print the value of the expression, like
  `{$a + 1?}`, instead of `1` (in a condition nothing changes); `{$.acc.x++ ?: "d"}` and
  `{foreach $.acc.list->items() as …}` evaluate the expression once instead of two to four
  times. **Breaking** for an assignment to a variable after a unary operator: `{-$a = 5}`
  (PHP's `-($a = 5)`), `{!$a += 1}` are a `CompileException` ("Unexpected token '='"), as
  they were under `force_verify`; write `{-($a = 5)}`. `{for -$i = 1 to=3}` compiled to an
  endless loop and is a `CompileException` too.
- Under `force_verify` the target of a write was read like any variable, through
  `(isset($a) ? $a : null)`, and stopped being a variable: `{for $i = 1 to=3}` was a
  `CompileException` ("Unexpected token '='") with any parameters, and so was every inline
  assignment: `{$a = 1}`, `{$a.b += 1}`, `{$a ~= "x"}`, `{$a ??= 1}`, `{$a[] = 1}`,
  `{if $a = …}`, `{strlen($a = …)}`. The counter of `{for}` is parsed like the target of
  `{set}` now, and the variable on the left of an assignment is written as it is; what is read
  (the right side, the bounds and the step of `{for}`) is still verified, quietly on a missing
  variable. A compound assignment to a missing variable (`{$a += 1}`, `{$a ~= "x"}`) gives
  PHP's "Undefined array key" warning, as `{set $a += 1}` always did. A write through `?->`
  and after a unary operator stays a `CompileException`.
- `{continue}` skipped the code at the end of the loop body that advanced `index=` and
  `first=` (and `$value@index`, `$value@first`): `{foreach [1, 2, 3] as $v index=$i}{if $v == 2}{continue}{/if}{$i}{/foreach}`
  printed `01` instead of `02`, and after a `{continue}` on the first iteration `first=`
  stayed true on the next one, in `{foreach}` and in `{for}`. `{for … first=$f}` with
  `{forelse}` never reset `$f` at all (`{for $i = 1 to=5 step=2 first=$f}` printed `111`
  for `{$f}`). `{foreach}` now advances them at the start of the next iteration, `{for}` in
  its header, so `{continue}` ends an iteration like the end of the body does. After the
  loop the values are as before: a loop that ran to its end leaves `index` = the number of
  iterations, `first` false and `last` true; `{break}` leaves the values of the iteration it
  left. `last=` was not affected. **Output change** for loops with `{continue}` and
  `index=`/`first=`, and for `{for}` with `first=` and `{forelse}`.
- Dependencies were not transitive. A template that compiles in code of another one
  (`{import}`, `{use}`, `{extends}`, `{insert}`, `{include}` under `force_include`, a
  template chain) recorded that template only, not the templates it compiled in itself: with
  `a.tpl` `{import "b.tpl"}` and `b.tpl` `{import "c.tpl"}`, or a three-level `{extends}`,
  an edit of `c.tpl` under `auto_reload` never recompiled `a.tpl` — neither in the instance
  that held it nor in a new one loading it from the compile directory. The dependencies of
  each such template are now added as well, through every level and across providers
  (`scm:`), each template once; `{$.tpl.depends}` and `Render::getDepends()` list them too.
  `{include}` without `force_include` and `{$.fetch()}` stay run-time calls that check the
  included template when it renders. Artifacts keep their format.
- A change of `pbFenom::$charset` or `default_charset` did not reach a template the
  instance had already loaded: the signature noticed it, but `getTemplate()` kept serving
  the template from memory, so `{$a}` under `auto_escape` escaped in the old charset until
  `flush()`. A change of `pbFenom\Accessor::$vars` (the PHP code `{$.get}`, `{$.server}`…
  compile to) was not noticed at all: instances before and after it shared an artifact, and
  an entry removed from the table kept compiling from the cache. The table is now part of
  the cache signature, and `getTemplate()` compares the three values with those its
  memoised signature and in-memory cache belong to: a change drops both, so the next
  `fetch()` compiles the template under the new value, or loads the artifact compiled under
  it earlier. The limits `$max_template_depth`, `$max_compiled_size` and `$filename_length`
  stay out of the signature: they guard the compilation (or shape the filename), a template
  that compiles under one limit compiles to the same code under another, and the depth of
  `{include}` is checked against the current value when it renders. Compiled filenames
  change once.
- Under `auto_escape` an explicit `|escape` was escaped a second time: every output tag went
  through `htmlspecialchars()` whatever its expression, so `{$a|escape}` printed `a&amp;amp;b`
  for `a&b` and `{$url|escape:'href'}` broke the `&` of every accepted link. Auto-escaping
  is now left out when the last operation of the tag's expression is the built-in
  `pbFenom\Modifier::escape` applied as a modifier with a strategy written in the template
  whose result is safe both as HTML text and in a quoted attribute: `html` (the default),
  `attr`, `href`, `url`, `query`, in any case (`{$a|escape}`, `{$a|e}`,
  `{$a|lower|escape:'attr'}`). The compiler decides this from the expression; the value is
  never inspected. Everything else is auto-escaped as before: `|escape:'js'` (the bare `"`
  of its literal would close `onclick="…"`; inside `<script>` print it with `{raw}` or in
  `{autoescape false}`), a strategy in a variable or an expression (`|escape:$type`), a
  modifier after `|escape` (`{$a|escape|upper}`), `~`, an operator, `?:`, `??` or
  brackets (`{$a|escape ~ $b}`, `{$a ?? $b|escape}`, `{($a|escape)}`), `{escape($a)}` called as
  a function, a value that went through a variable (`{set $x = $a|escape}{$x}`, an
  `{include}` parameter), and a callable other than the built-in registered as `escape` /
  `e` with `addModifier()` (the built-in under another name counts). `{autoescape true}` and
  `{escape true}` follow the same rule; `{raw}`, `{autoescape false}`, `:raw` and
  `|unescape` are unchanged, and without `auto_escape` nothing changes. **Output change**
  under `auto_escape` for tags that end in `|escape` with one of those five strategies: the
  modifier's result, escaped once.
- Double-quoted string interpolation `"$var"` now honours `force_verify` the same way
  `"{$var}"` does, wrapping the lookup in `isset()` instead of raising an "Undefined array
  key" warning on a missing variable.
- `{paste}` now parses its block name through `parsePlainArg()` like `{block}` does, so
  block names containing quotes (`{block "a'b"}…{/block}{paste "a'b"}`) match instead of
  stripping the inner quote, dynamic names are refused as `CompileException`, and the pasted
  body is checked against `pbFenom::$max_compiled_size` before allocating.
- `Compiler::cycle()` now accepts any `mixed` `$index` and coerces scalars/`null` to `int`
  (non-scalars default to `0`), so `{cycle $a index=$idx}` with `null` or a non-numeric
  string no longer throws a `TypeError` under `strict_types`.
- Fully-qualified static modifiers with a leading backslash (`{"abc"|\pbFenom\Modifier::upper}`)
  now compile through `parseStatic()` (still subject to `DENY_PHP_CALLS` / `SANDBOX`)
  instead of failing with "Unexpected token '\'".

Changed

- `pbFenom::CACHE_FORMAT` is 4: templates compiled by an earlier version are recompiled,
  so an artifact compiled with a `{$.tpl.storage}` call before the fix above is not loaded.
  `clearAllCompiles()` removes the old files.
- `setCompileId()` refuses an ID longer than 197 bytes (`InvalidArgumentException`): longer
  ones leave no room for the rest of a compiled filename within 255 bytes.
- `Tokenizer`: `is()`, `isNext()`, `isPrev()`, `get()`, `skipIf()`, `need()` and
  `hasBackList()` take their extra tokens as a variadic (`$token1, mixed ...$tokens`), and
  `getNext()`, `skip()`, `getAndNext()` as `mixed ...$tokens`, instead of reading
  `func_get_args()`. Calls are unchanged (the first token is still required where it was).
  **Breaking** for a subclass that overrides one of them: it must add the variadic to its
  signature. `currToken()`, `prevToken()` and `nextToken()` no longer cache the tokens until
  `next()`/`back()`/`seek()`/`end()`: they read `$tokens` at the cursor, so moving the public
  `$p` directly is seen at once, and a cursor before the first token (`seek(-1)`, `end()` of an
  empty tag) reads `null` without an "Undefined array key" warning. `cleanTokenCache()` is kept
  as a deprecated no-op.
- `Template::parseVariable()` still parses a variable that may be written to and refuses
  `?->` ("Can't use the nullsafe operator ?-> in write context"); the new
  `Template::parseReadVariable()` accepts it, and `Template::parseTerm()` takes an optional
  fourth by-reference argument that tells a plain nullsafe path. **Breaking** for a
  `Template` subclass that overrides `parseTerm()` (it must declare the fourth parameter);
  a custom tag that reads a variable with `parseVariable()` gets the error above on `?->`
  and should switch to `parseReadVariable()`.
- `pbFenom::VERSION`, and with it `{$.version}`, is `1.3.0`.
- PHPStan runs at level 5 (was 3), still with an empty baseline. The `Tokenizer` methods that
  read or move the cursor are marked `@phpstan-impure`, so the analyser no longer takes what
  `is()` or `current()` returned before the cursor moved for what they return after it. The
  test suite passes under `umask 0000` too: the tests create their directories `0700`, not
  `0777`, which the world-writable compile-directory check refused.

Added

- `setAllowedFunctions(array $funcs)` replaces the allowed-function list,
  `removeAllowedFunctions(array $funcs)` takes functions off it (until now it could only grow
  through `addAllowedFunctions()`), and `getAllowedFunctions()` returns it sorted. A name that is
  not a string is an `\InvalidArgumentException`. Every change is part of the cache signature,
  so instances with different lists do not share compiled templates.
- From the Security entries above: `pbFenom::$max_compiled_size`, and the `href` strategy of
  `|escape` (an unknown strategy still throws `\InvalidArgumentException`; its message now
  lists `href`).
- `isAllowedAccessor(string $name)`: whether `allowAccessors()` whitelisted the accessor. The
  compiler asks it for every `{$.name}` under `disable_accessor`.
- `compileCode(string $code, string $name = 'Runtime compile', int $options = 0)`: per-call
  options for an inline template (MODX / PageBlocks compile templates kept in the database
  this way), as `getTemplate($name, $options)` has them since 1.2.0.
  `compileCode($code, 'chunk', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE)` compiles the code
  with them, and so is every template it reaches: `{include}` (also inlined by
  `force_include`), `{insert}`, `{extends}`, `{use}`, `{import}` and `{$.fetch()}`; a named
  one gets an artifact of its own, apart from the same template without the options. The
  options are added to the instance's own, never kept on it — also when the compile
  throws — and the third argument is optional, so existing calls are unchanged.
- The nullsafe operator `?->` of PHP 8: `{$user?->profile?->name}`, `{$obj?->getName()}`,
  `{mk()?->name}`, `{$.probe?->prop}`, mixed with `->`, `.` and `[]` at any point of the
  chain (it was "Unexpected token '?->'"). On `null` the rest of the chain is skipped and
  the result is `null`; `??`, `?:`, `is set`, `isset()`/`empty()` and `{if}` check it as
  quietly as `->`, `force_verify` included. A method call through `?->` answers to
  `disable_methods` (and `sandbox`) wherever the chain starts — a variable, an accessor, a
  function or modifier, a static method, after `[...]` or another call —
  `SecurityException` "Forbidden to call methods"; reading a property stays allowed. A
  nullsafe path is read-only, as in PHP, where a write through it is a fatal compile error:
  `{set $a?->b = 1}`, `{$a?->b = 1}` (and `+=`, `??=`, `~=`, `[]=`), `{$a?->b++}`,
  `{++$a?->b}`, `{unset $a?->b}`, `{foreach $l as $a?->b}`, `{for $a?->b = 1 …}` and
  `index=`/`first=`/`last=$a?->b` are a `CompileException` ("Can't use the nullsafe
  operator ?-> in write context"), and nothing is written to the compile directory. A `?->`
  inside a key (`{set $m[$a?->b] = 1}`) is a read and works. For tag compilers see
  `Template::parseReadVariable()` under Changed.

Performance

Medians on PHP 8.3.6, before -> after:

- `Tag::cutContent()` and `Tag::replaceContent()` take a block's content with one
  `array_splice()` instead of popping and prepending chunk by chunk, which copied the content
  again for every chunk. Compiling a `{macro}` of 2000 `{$a}`: 4.86 -> 3.83 ms; of 10000:
  39.0 -> 19.2 ms.
- `Template::compile()` no longer calls `gc_collect_cycles()` after every template (PHP still
  collects cycles on its own); 200 compiles of a small template: 3.07 -> 2.59 ms.
- The empty text between adjacent tags (and after a final tag) is no longer appended to the
  compiled body, stripped or handed to the `addFilter()` text filters: 500 adjacent `{$a}`
  with `strip`: 1.09 -> 0.95 ms. A text filter is no longer called with `''`, so one that
  produced text from an empty string does not run there.
- Under `disable_accessor` the whitelist is checked with `isset()` instead of being copied
  and sorted for every `{$.name}`: 500 `{$.tpl.name}`: 1.92 -> 1.65 ms.
- `|date_format` converts the format in one `preg_replace_callback()` over a constant table
  instead of 25 `preg_replace()` passes: 10 000 calls with `%Y-%m-%d %H:%M:%S`:
  16.5 -> 6.2 ms.
- `Tokenizer` checks a single expected token inline instead of collecting `func_get_args()`
  and looping over it, and reads the tokens at the cursor straight from the array instead of
  caching three of them and clearing the cache on every move. Compiling a template of 820 varied
  tags: 7.6 -> 6.6 ms; 200 compiles of a small template: 2.65 -> 2.19 ms.

Removed

- `float_tags => ['break' => 1]` of `{switch}` in `pbFenom::$_actions` (as returned by
  `getTag('switch')`). `{switch}` has no `{break}` tag, so the entry never took effect:
  `{break}` and `{continue}` inside a `{switch}` act on the enclosing loop, as before and as
  now documented in `docs/*/tags/switch.md`.

Documentation

- `README.md`, `SECURITY.md` and `docs/*/upstream-diff.md` list the 1.3.0 changes; the
  upstream diff gained "Upgrading from pbFenom 1.2". `SECURITY.md` names the sandbox's
  limits: loops, regular expressions, raw output (`{raw}`, `{autoescape false}`,
  `{escape false}`) and `is const` / `is callable`.
- `configuration.md`: the sandbox section covers the function-whitelist methods,
  `isAllowedAccessor()`, `compileCode()` options, the order of the `{$.php}` checks and the
  compiled size limit; "What the sandbox does not restrict" adds `is const` / `is callable`
  (PHP's `defined()` / `is_callable()`, which run the autoloader for a class name the
  template chooses) and the ways a template prints raw output. The cache sections describe
  the compile-directory rules, the compiled filename length and source filters in the
  signature.
- `syntax.md`: the nullsafe operator; the English page listed a `$.tpl.schema` that never
  existed and only one other `$.tpl` property, it now lists the six. `operators.md`: the
  ternary condition, the nullsafe operator, `is iterable`, `odd`/`even` and `in` with keys;
  the example `{'df' in 'abcdefg'}` (false) is `{'cd' in 'abcdefg'}`.
- `readme.md`: the allowed-function list lacked `explode` and `implode`, which are allowed by
  default; it is the current default list now and says it applies under
  `disable_native_funcs`.
- `mods/truncate.md`: `{$str|truncate:5:" ... ":true:true}` prints `very ... tring`, not
  `very ... string`; the examples are replaced with checked ones, and the Russian page no
  longer says it cuts at word boundaries by default. `mods/date_format.md`: a table of the
  specifiers that are converted; the Russian page listed fifteen that never were, and the
  examples passed `"-1 day"` as the format. `mods/date.md`, `mods/escape.md`, `start.md`
  (`compileCode()` options, template chains), `tags/ignore.md`, `tags/switch.md`,
  `tags/for.md`, `tags/macro.md`, `tags/cycle.md` and `ext/extend.md` describe the changes
  above.

## pbFenom 1.2.0 (2026-12-08)

Security

- `{parent}` no longer writes the block name into the compiled PHP. It used to leave a
  `/* %%parent#NAME%% */` placeholder, so a block name containing `*/` closed the
  comment: `{block "a*/echo 'PWNED';/*"}x{parent}y{/block}` printed `xPWNEDy` with every
  `disable_*` option on, through `compileCode()` and through files alike. The placeholder
  now carries an MD5 of the name, and placeholders that never met a parent block are
  removed from the artifact instead of being left behind as comments.
- Template names no longer reach the compiled PHP unescaped. The artifact header
  `/** pbFenom template 'NAME' compiled at ... */` let a name containing `*/` run code
  when the artifact was loaded, and a dynamic `{extends $parent}` pasted the names of the
  chain between bare quotes, so a name like `c'.strval(touch('/tmp/flag')).'` ran too.
  Either needs only control over a name, which a custom provider serving templates from a
  database hands to whoever edits the rows. The header no longer carries the name (it
  stays in the artifact's properties, written with `var_export()`), and the `{extends}`
  list is built with `var_export()`.
- `disable_methods` now holds for every method call in a chain, not only for chains that
  start at a template variable. `{$o->run()}` was refused, but `{mk()->run()}`,
  `{Foo::make()->run()}`, `{mk()->prop->run()}` and the same through a registered
  modifier returning an object compiled and ran, even with every `disable_*` option on.
  Calling the value a chain has reached, `{mk()()}`, is refused too, since on an object
  it runs `__invoke()`. Reading a property, `{mk()->prop}`, stays allowed.
- `addProvider()` now checks its `$compile_path` the same way `setCompileDir()` checks the
  main compile directory: one that is not writable, or is world-writable without
  `allowSharedCompileDir()`, throws `LogicException`. Before, a provider could be pointed
  at `/tmp` and have its templates compiled to, and `include`d from, a directory any local
  user can write to.
- The temporary file an artifact is written to before the final `rename()` is named with
  `bin2hex(random_bytes(8))` instead of `mt_rand(0, 100000)`, which was guessable and
  could collide between concurrent compiles.
- `clearAllCompiles()` removes only pbFenom's own artifacts from the top level of each
  compile directory: files ending in `.<32 hex>.php` and the `.tmp` files an interrupted
  compile leaves beside them. It used to delete everything in the directory recursively,
  other applications' files and subdirectories included. `Provider::clean()` and
  `Provider::rm()` are unchanged.
- The cache signature now covers everything that reaches the artifact or decides whether
  a template compiles. It used to take only the names of tags and accessors, so two
  instances sharing a compile directory served each other's artifacts when they differed
  in the PHP code of an `addAccessorSmart()` accessor (both printed the first one's
  value), in a string callback of `addFunction()`, or in the `addAllowedFunctions()`
  whitelist and `addCallFilter()` patterns — an instance with `disable_native_funcs` ran
  `{strrev("abc")}` compiled by a neighbour that allows `strrev`. The signature now also
  includes each tag's type and string callbacks, each accessor's callback or code and
  parser, the sorted whitelist, the call filters and whether the charset matches
  `default_charset`. Registration order no longer matters.
  `addAccessorSmart()`, `addAccessorCallback()`, `addAllowedFunctions()` and
  `addCallFilter()` now reset the memoised signature, and a change of `pbFenom::$charset`
  or `default_charset` after it was computed is noticed.
- `{cycle}` now goes through the same output path as `{$var}`, so `auto_escape`,
  `{autoescape}`, `{cycle:raw}` and `{cycle:escape}` apply to it. It used to `echo` the
  value directly: with `auto_escape` on, `{cycle $a}` printed `<b>x</b>` from
  `['<b>x</b>']` unescaped.
- The `$options` argument of `getTemplate($name, $options)` is applied. It used to reach
  the artifact's file name and nothing else (in upstream too): the template was compiled
  with the instance's options, so
  `getTemplate('user.tpl', pbFenom::SANDBOX | pbFenom::AUTO_ESCAPE)` ran `{"abc"|strrev}`
  and printed `<b>` unescaped. The template is now compiled with the instance's options
  plus `$options`, and so is everything it reaches: `{insert}`, `{use}`, `{import}`,
  `{extends}` (static and dynamic), an inlined `{include}`, and the templates a runtime
  `{include}` or `{$.fetch()}` loads — a sandboxed template cannot step out through an
  unsandboxed one. Each option set keeps its own artifact. Options can only be added;
  `auto_reload`, `force_compile` and `disable_cache` are still read from the instance.
  Code generated without `$options` is unchanged. New: `Template::getExtraOptions()`,
  `pbFenom::isAllowedFunctionIn()`.

Fixed

- Under `auto_escape`, `{$n}` with `$n === null` prints an empty string without the
  `htmlspecialchars(): Passing null to parameter #1` deprecation on every output, and
  `{$arr}` with an array prints `Array` with the same "Array to string conversion"
  warning as without `auto_escape`, instead of a fatal `TypeError`. The escaped value is
  now cast to string before `htmlspecialchars()`.
- A nested template no longer writes into the parent's `{foreach}` variable, which 1.1.0
  broke when it bound the loop key and value to local PHP references: a copy of `$var`
  shares a referenced element, so with `child.tpl` doing `{set $row = "LEAK"}`,
  `{foreach $list as $row}{include "child.tpl"}[{$row}]{/foreach}` printed
  `[LEAK][LEAK]` instead of `[a][b]`, and the leak outlived the loop. The same went for
  the key, `FORCE_INCLUDE`, `{$.fetch()}`, accessor callbacks and functions registered
  by name, which receive `$var` by value. The optimisation stays: the locals are now
  unset after the loop (also in `{foreachelse}`), `{include}` unbinds them for the
  duration of the call and binds them again afterwards, and the other consumers get
  the loop variables as plain values ahead of `$var`. Behaviour is upstream's again:
  what the parent writes to the loop variable is still seen by a later `{include}`,
  `{insert}` still shares the parent's scope, and a closure registered with
  `addFunction()` still gets `$var` by reference. On a 1000-row table a loop without
  `{include}` costs the same; one `{include}` per row costs 3–10% (3–6% in one session
  of measurements, 7–10% in another), still faster than upstream.
- Template values that upstream's weak-mode calls coerced no longer turn into a
  `TypeError` inside the `strict_types` source: `{if $n in $s}` (and `$n|in:$s`) with
  `$n = 5`, `$s = "12345"` prints `yes` again, `{foreach $a|range:3 as $i}` with
  `$a = "1"` iterates `1,2,3` (a non-numeric start now throws `InvalidArgumentException`
  instead of a `TypeError`), and a dynamic `{extends $p}` with an int `$p`, or
  `fetch(['child.tpl', 5])`, finds template `5` again instead of failing in
  `basename()`.
- `ereplace`, `ematch` and `esplit` with an invalid pattern return the value unchanged,
  `0` and `[value]` respectively, with PHP's warning about the pattern, instead of
  `Return value must be of type string, null returned` (`ereplace` and `esplit` failed
  the same way in upstream).
- `RangeIterator::count()` returns the number of elements the range actually yields. It
  used to compute `(max - min + 1) / step`, so `range(1..10, 3)` counted 3 of its four
  elements and a negative step counted below zero, and `{foreach ... last=$l}` marked
  `7` as last in `1,4,7,10` (and `10` too). `5..1` still counts 0 and iterates nothing.
- A range of one element with a zero step no longer loops forever:
  `{foreach range(1..1, 0) as $i}` never ended (in upstream too), because a zero step
  means "one jump from min to max" and that jump was zero. It now yields its one element.
- A recompiled template is no longer served stale from opcache. The artifact is replaced
  with `rename()`, and an opcache that does not revalidate files
  (`opcache.validate_timestamps=0`, or a long `revalidate_freq`) kept the old opcodes for
  the path, so under `auto_reload` an edited template went on printing its old text and
  was recompiled on every request. The artifact is now passed to `opcache_invalidate()`
  after the `rename()`, when the function exists; a failure there does not fail the
  compile.
- An exception inside `{set}...{/set}`, `{add}`, `{filter}` or a block function no longer
  leaves output buffers open: `fetch()` and `display()` returned with `ob_get_level()`
  one or more levels above where they started, and `pipe()` also left its own buffer,
  so the rest of the caller's output went into it. A render now discards the buffers it
  opened above its starting level before rethrowing, each nested `{include}` the same,
  and buffers the caller opened are left alone. A failing `pipe()` closes its buffer
  with `ob_end_clean()`: the callback still receives the buffered text, but its return
  value no longer reaches the enclosing output.
- The bitwise `&` operator compiles again: `{$a & 1}`, `{if $a & 2}` and `{$a & $b}` failed
  with `Unexpected token '&'`, because since PHP 8.1 `token_get_all()` returns `&` as
  `T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG` / `T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG`
  instead of the string `&`. The tokenizer turns both back into `&`.
- Every PHP reserved word works as an array key and as a tag parameter name:
  `{$i.static}`, `{$i.fn}`, `{$i.readonly}`, `{$i.callable}`, `{$i.finally}` and
  `{fx static=1}` failed with `Unexpected token`, since their tokens were missing from the
  tokenizer's list of names. `enum` and, on PHP 8.4, `__PROPERTY__` are on the list now
  as well.
  `{fx __halt_compiler=1 b=2}` failed with `Invalid value for parameter 'b'`, because
  `token_get_all()` stops lexing three tokens after `__halt_compiler`; the rest of the tag
  is now lexed as well, up to `Tokenizer::MAX_HALT_PASSES` (64) times per tag, so a tag
  that repeats the word thousands of times cannot make the compiler lex its tail over and
  over.
- `upper` / `up` and `lower` / `low` convert non-ASCII letters: `{$s|upper}` with
  `$s = "Привет Мир"` printed `Привет Мир` unchanged, because the modifiers were
  `strtoupper()` / `strtolower()`, which touch only ASCII. They are now
  `Modifier::upper()` / `Modifier::lower()` on `mb_strtoupper()` / `mb_strtolower()` in
  `pbFenom::$charset`, and print `ПРИВЕТ МИР` / `привет мир`. `null` prints an empty
  string without the `Passing null to parameter #1` deprecation. ASCII output is the same.
- `{for $i=1}` without `to=` is a `CompileException` ("Tag {for} requires the 'to'
  parameter") instead of compiling into invalid PHP: the broken artifact was written to
  the compile directory and every render failed with a `ParseError`. Nothing is written
  now; `{for $i=1 to=3}` prints `123` as before.
- A tag with an unclosed string no longer takes quadratic time to fail. While a string in
  the tag is still open, the compiler takes the next `}` as the end of the tag and
  tokenizes it again, so `{"` followed by 100 000 `}` took about 11 seconds (our machine)
  before reporting `Unclosed tag`. It now gives up after
  `Template::MAX_TAG_END_ATTEMPTS` (1000) tries with
  `Unclosed string in tag in NAME line N (not closed within 1000 '}')`, in a few
  milliseconds. A `}` inside a string still works as before
  (`{fx data='{"a":{"b":{}}}'}`), up to 999 of them in one tag.
- Compile errors that are not policy violations are reported as `CompileException`
  instead of `SecurityException`: `{include "nope.tpl"}` ("Template nope.tpl not found"),
  an unknown provider scheme in `{include}` under `FORCE_INCLUDE`, `{import}` or `{use}`
  ("Provider for 'x' not found"), and the nesting errors of `Tag::tag()` and
  `Tag::end()` ("The block tag X no have tag Y", "Tag X already closed"), which now throw
  `CompileException` themselves instead of `LogicException`. `SecurityException` extends
  `CompileException`, so only code that caught `SecurityException` for these sees a
  difference. `pbFenom::getProvider()` now throws `pbFenom\Error\ProviderNotFoundException`,
  a subclass of the `InvalidArgumentException` it threw before. Any other
  `\LogicException` thrown from a tag compiler, `InvalidArgumentException` included, is
  still reported as `SecurityException`.
- Three ordinary template values no longer end the render with a PHP engine error:
  - Printing a range builds its string from the iteration itself instead of `range()`.
    `{range(1..10, -3)}` and `{range(1..10, 100)}` threw `ValueError` and now print
    `[10, 7, 4, 1]` and `[1]`; `{5..1}` printed `[5, 4, 3, 2, 1]` although
    `{foreach 5..1}` runs no iteration, and now prints `[]`. A range ending at
    `PHP_INT_MAX` (or starting at `PHP_INT_MIN` with a negative step) threw `TypeError`
    when the step past the last integer overflowed to a float; the iteration now ends
    there.
  - `{$s|split:""}` threw `ValueError` from `explode()`. An empty delimiter has nothing
    to split on, so it returns `[$s]`, the way `esplit` returns the value whole for a
    pattern it cannot use.
  - `{cycle []}`, or `{cycle $list}` with an empty `$list`, threw `DivisionByZeroError`
    and now prints nothing.
- `{cycle ... index=$i}` with a negative `$i` raised "Undefined array key" and printed
  nothing, because PHP's `%` keeps the sign of the dividend. The index now wraps around
  from the end: with `["a", "b", "c"]`, `index=-1` prints `c`.
- After a concatenation no binary operator was parsed: `{$s ~ $s + 1}`,
  `{$a ~ $b == "x"}`, `{$a ~ $b ?? "x"}`, `{$a ~ $b ? 1 : 2}` failed with
  `Unexpected token`, in upstream too. They compile now, and `~` keeps upstream's
  precedence on both sides: its operands are the terms next to it, so it binds tighter than
  every binary operator. That matches PHP's `.` for comparisons, logical operators and
  `??`, but not for arithmetic: `{$a + $b ~ "0"}` is `$a + ($b ~ "0")` as before, and
  `{$a ~ $b * 2}` is `($a ~ $b) * 2`. Changing the left side would change the output of
  existing templates, so it is documented in `docs/*/operators.md` instead. A trailing
  `{$a ~}` or `{$a ~=}` is now a compile error instead of PHP code that failed at run time.
- After a test or containment operator no binary operator or ternary was parsed either:
  `{if $a is set && $b}`, `{if 1 in $list && $a}`, `{$a in $list ? 1 : 0}` failed with
  `Unexpected token`. `is` and `in` now take the term before them and any operator may
  follow.
- `{foreach 1..10|range:3 as $i}` failed with a `TypeError`: the parser gave `|range:3`
  to the end of the range, `1..(10|range:3)`. A `|range` after a range now steps the whole
  range, and modifiers after it apply to the range too; other modifiers still belong to
  the end (`{0..$n|max:4}`), as the existing tests require. No working template changes:
  `|range` on the end always produced the `TypeError`.
- `{extends "x:parent.tpl"}` with an unknown provider scheme is a `CompileException`
  naming the template and the line of the tag ("Provider for 'x' not found in
  child.tpl line 2, near ..."), with the `ProviderNotFoundException` as its previous
  exception. The parent is only loaded after the whole template is parsed, so the raw
  `ProviderNotFoundException` used to escape without either. A top-level
  `fetch('x:page.tpl')` still throws `ProviderNotFoundException`; a dynamic
  `{extends $name}` fails the render with a `TemplateException`, as `{include $name}` does.
  The same goes for a parent that does not exist: `{extends "nope.tpl"}` is a
  `CompileException` ("Template nope.tpl not found in child.tpl line 2") with the
  provider's `RuntimeException` as previous, instead of that `RuntimeException` itself; a
  top-level `fetch('nope.tpl')` is unchanged. Any other failure while loading the parent
  is reported at the `{extends}` tag the same way (a `\LogicException` as
  `SecurityException`, as in `parseTag()`); compile errors inside the parent still name
  the parent. Code that caught `RuntimeException` around a child with a missing parent
  should catch `CompileException`.
- The messages for unclosed constructs name the template, like the other compile errors:
  `Unclosed tag: {if} opened in page.tpl line 2` (several:
  `Unclosed tags in page.tpl: {if} opened on line 1, {foreach} opened on line 2`),
  `Unclosed tag in page.tpl line 3`, `Unclosed comment block in page.tpl line 4` and
  `Unclosed string in tag in page.tpl line 2 (...)`; they used to say only `in line N`.
  An unclosed comment is now reported on the line it opens on: it used to be the line of
  the previous tag. Code matching the old text of these messages needs updating.
- `compileAll()` flushes the instance's in-memory template cache once it has written
  artifacts. Without `auto_reload` an instance keeps every template it has loaded, so the
  same instance went on rendering the old version of a warmed template until `flush()`.
  `getTemplate()` is unchanged.

Changed

- `ext-mbstring` is now declared in `composer.json` (`Modifier::length()` already used
  `mb_strlen()`, and `upper` / `lower` now need it too).
- `upper` and `lower` use Unicode's full case mapping (`straße|upper` is `STRASSE`), and
  bytes that are not valid in `pbFenom::$charset` come out as `?`; `strtoupper()` passed
  them through unchanged.
- `pbFenom::VERSION`, and with it `{$.version}`, is `1.2.0`. It was `3.1`, the version of
  upstream Fenom.
- `pbFenom::CACHE_FORMAT` is now `3`; artifacts compiled by 1.1.x are recompiled.

Added

- The null coalescing operators `??` and `??=` with PHP's semantics:
  `{$user.name ?? "guest"}`, `{$a ?? $b ?? "c"}`, `{set $limit ??= 10}`. They used to
  fail with `Unexpected token '??'`. The left operand may be a missing variable or key at
  any depth, a `{foreach}` variable included, without a PHP notice, with or without
  `force_verify`. Precedence and associativity are PHP's, so `{$count ?? 0 > 5}` is
  `$count ?? (0 > 5)`; a modifier binds to the operand it follows, so
  `{$name ?? "guest"|upper}` upper-cases only `"guest"`; and a `?:`, `!:`, `?` or `!`
  after `??` tests the whole `??` expression, as PHP's `?:` does. See `docs/*/operators.md`.
- The `sandbox` preset: `pbFenom::SANDBOX` and the option key `sandbox` stand for
  `DENY_NATIVE_FUNCS | DENY_METHODS | DENY_PHP_CALLS | DENY_ACCESSOR`; `'sandbox' => false`
  clears all four.
- `pbFenom::allowAccessors(array $names)` and `getAllowedAccessors()`: accessors that stay
  available under `disable_accessor`, e.g. `allowAccessors(['block', 'tpl'])`. Cumulative;
  part of the cache signature. It lifts `disable_accessor` only, so a whitelisted `{$.php}`
  is still refused by `disable_php_calls`. The sandbox section of `docs/*/configuration.md`
  is rewritten: the preset, what each whitelisted built-in accessor exposes, and what the
  sandbox does not restrict (public properties, host-registered callables, `constant()`,
  regular expressions, template reach, time and memory).
- `pbFenom::compileAll(?string $scm = null, string $extension = 'tpl')` warms the compile
  cache, e.g. on deploy, so production can run without `auto_reload`: every template of
  the provider is compiled with the instance's options into the artifact a later
  `fetch()` loads. Returns `['compiled' => [names], 'failed' => [name => message]]` with
  names as `fetch()` takes them; one failing template does not stop the others, an
  unknown `$scm` throws `ProviderNotFoundException`. `$extension` is applied by the
  built-in provider; a custom `ProviderInterface::getList()` is called without arguments,
  as the interface declares it. Under `disable_cache` nothing is written. See "Warming the
  cache on deploy" in `docs/*/configuration.md`.
- The bitwise or `|` in expressions: `{$flags | 4}`, `{set $b = 4 | $f}`, `{($a | $b)}`.
  A `|` followed by a name (or `\`) is a modifier, as before; any other `|` is the
  operator. Every such `|` used to be a compile error, so no working template changes. An
  operand that starts with a name needs parentheses: `{$a | (true)}`.

Removed

- The protected `pbFenom::$_disabled_funcs` property and `pbFenom::_getDisabledFuncs()`.
  Nothing filled the list, so `isAllowedFunction()` and the cache signature no longer
  consult it.
- `.coveralls.yml`, which pointed at Travis CI, and the `sandbox/` directory, an upstream
  scratch script and templates that loaded the long-gone `src/Fenom.php`.

Documentation

- `README.md` and `docs/*/upstream-diff.md` list the 1.2.0 changes against upstream, and
  the Performance notes state the cost of the `{foreach}` fix above.
- `operators.md`: the bitwise example `{var $b = 4 | $flags}` did not compile, since `|`
  in a tag always started a modifier. It compiles now (see Added), and the page says how
  `|` is told apart from a modifier. New sections: the precedence of `~` and the range
  operator with `|range`. The Russian range section claimed `'a'..'f'` and `1..'f'` work;
  bounds are integers and those throw `TypeError`.
- `mods/length.md` said the modifier works without `mbstring`; it counts with
  `mb_strlen()` in `pbFenom::$charset`, and gives 0 for values that are neither strings,
  arrays nor `Countable`.
- `ext/extend.md`: a tag compiler that hands the whole `$var` to other code must use
  `$tag->tpl->getVarExport()` inside `{foreach}`, see the `{foreach}` fix above.
- `configuration.md`: the cache-signature section no longer mentions disabled functions
  (removed above). The Russian page's option table listed `disable_call` /
  `pbFenom::DENY_CALL`, which do not exist, and lacked `disable_accessor` and
  `debug_comments`; it also said the compile directory defaults to `/tmp`, and its
  bitmask example did not match the array next to it. The Russian `syntax.md` named
  `disable_call` for `disable_php_calls`.
- `configuration.md`: the Russian page caught up with the English one. It lacked
  `setCompileId()` and the sections About eval(), Recursion limit, Charset, Template
  providers, Callbacks and filters and Custom tests, kept the cache signature in another
  place, and its option section carried a stray `addCallFilter()` example; the headings of
  both pages now match one to one. Checked against the code, the English page was
  corrected in both languages: the charset is used by output escaping and the `escape`,
  `upper`, `lower` and `length` modifiers, not by `unescape`, and only output escaping
  writes it into the artifact; a provider does not choose its compile directory, the third
  argument of `addProvider()` does; the pre-filter example turned `<!--#` into `{*` with no
  matching closer, so `<!--# note #-->` failed with "Unclosed comment block"; loading
  through the stream wrapper costs a few microseconds more than `eval()` did, not the same.
  New notes: source filters are not part of the cache signature (clear the compiled
  templates after changing one); which exception each recursion limit throws and that
  legitimate nesting deeper than `$max_template_depth` is refused too; custom test code is
  not checked by the `disable_*` options.

## pbFenom 1.1.0

Changed

- **`eval()` is gone entirely**, and a tokenizer-based test keeps it that way.
  `FORCE_COMPILE` always wrote the artifact to disk and then ignored it, rendering
  through `eval()`; it now includes the file it just wrote, which also lets opcache keep
  the opcodes. The two modes that have no file by design — `DISABLE_CACHE` and
  `compileCode()` — now `include` from a private stream wrapper instead. That needs no
  `allow_url_include`, measured the same as `eval()`, and makes runtime errors name the
  template rather than reporting `eval()'d code on line N`.
- Modifiers accept `null` again. Upstream typed these signatures in 3.0.0, which turned
  an ordinary null template variable into a fatal on `{$x|escape}` — while plain `{$x}`
  kept working, since `htmlspecialchars(null)` merely warns. `escape`, `unescape`,
  `truncate`, `strip`, `replace`, `ereplace`, `match`, `ematch` and `date` treat null as
  `""`, the way they did before 3.0.0.
- `addFunction()` keeps its long-standing contract: the callback receives
  `($params, $tpl, $var)`. An earlier revision of this release changed the default to
  the smart parser, which broke every function registered the usual way — including
  user-supplied callbacks that frameworks built on the engine pass straight through.
  Use `addFunctionSmart()`, now fixed to accept any callable, when you want the
  callable's signature to be the template API.

Fixed

- `addFunctionSmart()` only ever worked with **string** callables: the parser called
  `strpos()` on the callback, so a closure, an array callable or an invokable object
  was a `TypeError`. Every callable form now works.
- A missing required argument to a smart function is reported at compile time
  ("Function excerpt requires the 'text' argument") instead of surfacing as an
  `ArgumentCountError` while rendering.
- `addFunction()`, `addFunctionSmart()`, `addBlockFunction()` and `addCompilerSmart()`
  did not invalidate the compile-cache signature, so two instances differing only in a
  registered *function* could still serve each other's artifacts. (Regression from the
  signature work earlier in this release.)

Note

- To make one callable usable both ways, register it twice — `addModifier()` and
  `addFunctionSmart()` with the same name. This stays two explicit calls on purpose: the
  second one claims a **tag** name, and tag names collide (`escape` and `strip` are
  both a built-in modifier and a built-in block tag), so hiding it behind one call
  would let `{strip}...{/strip}` be overwritten without a word.

Documentation

- All 102 pages now describe pbFenom rather than upstream Fenom: 308 renamed
  references, install instructions pointing at this fork, and the links pinned to
  `bzick/fenom@1.2.2` (a two-major-old tag whose paths had moved) removed.
- Deleted `tags/autotrim.md`. `{autotrim}` and the `:trim` / `:ltrim` / `:rtrim` tag
  options had been documented for a decade and never implemented.
- `configuration.md` rewritten: the option table was missing `disable_accessor`,
  `disable_php_calls` and `debug_comments`; the providers section was untranslated
  Russian inside the English docs; three callback headings had no content. Added
  sections on sandboxing, the recursion limit, the compile-directory rules and
  `getSignature()`. Every one of its 14 code examples is executed and passes.
- `mods/escape.md` rewritten for the strategies this fork actually implements, with
  the sharp edges spelled out: `js` returns a quoted literal, escaping is not
  context-aware and does not make a URL safe, and `|escape` under `auto_escape`
  escapes twice. All ten of its claims are verified by an executable check.
- Added the missing `mods/date.md` (both languages) — the index had linked to it all
  along. Fixed five broken internal links.
- New `DocsTest` guards all of this: no broken internal links, no docs for
  unimplemented features, no links to stale upstream revisions, and every modifier
  the index advertises is actually registered.

Removed

- The `auto_trim` option / `pbFenom::AUTO_TRIM` constant, reserved and inert since
  2013. Passing it now throws `Undefined option 'auto_trim'` rather than being
  silently accepted and ignored. `Tag::LTRIM` / `Tag::RTRIM` are gone too.
- Fixed the option-error message, which printed the *value* instead of the key
  ("Undefined parameter 1").

Types

- `declare(strict_types=1)` in all 17 source files. It exposed four latent bugs,
  each of which had been silently papered over by weak-mode coercion:
  `strstr()` returns `false` rather than `null` when a template name carries no
  schema, so `getProvider()` was handed a bool on *every* template load;
  `{include}` seeded its by-ref out-parameter with `false` against a `?string`;
  and both date modifiers let a numeric *string* past `is_numeric()` straight
  into `date()`, which wants an int.
- Compiled artifacts deliberately do **not** declare strict types — template data
  is arbitrary, and coercing an int handed to a string-typed modifier is the
  documented behaviour.

Fixed

- The compiled artifact wrote `provider` and `options` while `Render::__construct()`
  read `scm` and ignored `options`, so `getScm()` always returned `""` and
  `getOptions()` always `0` for a cache-loaded template — and `$.tpl.scm` /
  `$.tpl.options` lied accordingly.
- Added `pbFenom::CACHE_FORMAT` to the cache signature so artifacts from an older
  codegen are not reused.

Security / robustness

- Recursion is bounded everywhere. A cyclic or self-referencing `{include}` used to
  recurse until PHP exhausted the call stack, and a cyclic `{insert}` until it
  exhausted memory — both *fatal*, therefore uncatchable, with no context and a
  blank 500. All of them now raise a normal exception in milliseconds, naming the
  template. `pbFenom::MAX_MACRO_RECURSIVE` — declared and unused since 2013 — is
  enforced, so a runaway macro reports its own name instead of PHP's bare
  "Maximum call stack size reached". The limit is `pbFenom::$max_template_depth`
  (32) for templates. Cost on the hot path: 1.8% on a loop of 1000 `{include}`s.
- Render errors are no longer re-wrapped once per `{include}` level; the message
  used to read "unhandled exception in `a`: unhandled exception in `b`: ...".
- The macro name is emitted with `var_export()` instead of being spliced into a
  double-quoted PHP literal.

Performance

- `{foreach}` binds its key and value to local PHP references and the compiler
  resolves the loop variable to that local while parsing the body, so `{$row.n}`
  costs one hash lookup instead of two. Because the local is a *reference*,
  `$var["row"]` stays in sync and `{include}`, macros and `$.tpl` are unaffected.
  Measured same-session A/B on a 1000-row table: 454 -> 422 us (7%). Aliases are
  suspended while compiling a macro body, which becomes its own PHP scope.

Fixed

- `AUTO_RELOAD`: the first request after a template edit died with
  `CompileException: failed to store cache` and kept dying until the compile
  directory was cleared by hand. `_load()` now recompiles a stale artifact
  instead of falling through to the error. Present in upstream 3.1.0.

Performance

- `{include}` with a static name is resolved once per render instead of on every
  iteration of an enclosing loop: 1000 includes 385 -> 235 us (1.64x).
- `Render::isValid()` no longer takes the slow path for the common
  single-dependency case, and `Provider` memoises resolved paths, so `realpath()`
  leaves the hot path. A page with `{extends}` + 20 `{include}` under
  `AUTO_RELOAD`: 25.3 -> 7.6 us (3.3x). Without `AUTO_RELOAD`: 7.2 -> 4.5 us.
- Per-tag debug comments are now opt-in (`debug_comments`); they were roughly 45%
  of a generated file, costing disk and opcache memory for no runtime benefit.
- The charset argument is omitted from `htmlspecialchars()` when it already matches
  `default_charset`. Measured separately, this is ~2% - and the stronger escape
  flags adopted in 1.0.0 turned out to be *faster* than `ENT_COMPAT` (202 vs 279 ns),
  so hardening the escaping cost nothing.

Changed

- The compile-cache key now includes `pbFenom::getSignature()` - a digest of the
  registered modifiers, tags, accessors, tests and the charset. Two instances
  sharing a compile directory but configured differently used to serve each
  other's compiled templates. Closure callables are excluded on purpose: they
  compile to a runtime `call_user_func()` and are not baked into the artifact.

## pbFenom 1.0.0 (fork of fenom/fenom 3.1.0)

Security

- `{$.php}`/`{$.call}` now honour `DENY_PHP_CALLS` and the `DENY_NATIVE_FUNCS` whitelist;
  they previously reached `call_user_func_array()` with no checks at all.
- `DENY_ACCESSOR` is enforced (it was declared, mapped in `setOptions()`, never checked).
- Call filters combine with OR; two filters used to block every callback. `fnmatch()`
  uses `FNM_NOESCAPE` instead of `addslashes()`.
- `Tag::setOption()` writes the option it was given. `{strip}` did not strip and instead
  flipped auto-escaping permanently.
- Escaping uses `ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5`; `ENT_COMPAT` left `'` raw and
  dropped malformed UTF-8 values entirely.
- `escape:'js'` hex-escapes, so `</script>` can no longer close the element.
  `escape`/`unescape` throw on an unknown strategy; `'url'` is RFC 3986, `'query'` is form encoding.
- Provider containment is separator-aware and rejects NUL; `verify()` no longer
  concatenates paths directly; `Provider::clean()` does not delete through symlinks.
- No `/tmp` compile-dir default; world-writable compile dirs are refused; cache files are 0640.
- Cache names use a sha256 prefix (crc32 collided) and the length guard actually
  measures length (`$tpl > 200` compared a string to an int).
- `{extends}` cycles abort at `pbFenom::$max_template_depth`; the dynamic form used to
  spin forever at full CPU.

Fixed

- Restored `{for}`: its compiler methods were deleted by the 3.0 PHP-8 migration while the
  registration remained, so the documented tag fatalled from 3.0.0 on.
- `{use}`+`{paste}` emitted a syntax error and cached it.
- `{$.fetch("x",)}` left a variable undefined and produced invalid PHP.
- `{foreach ... last=}` fatalled on Generators.
- `{$.block}` emitted unquoted block names.
- `Modifier::length()` counted an emoji as 3.
- `AUTO_STRIP` blanked non-UTF-8 templates.
- `getModifier()`/`getTag()` TypeErrored on their own default argument.
- Removed `$.tag`, registered to a method that never existed.
- `parseStatic()` was declared `callable` but returns a string.
- `Template::$extended` had no default; `Provider::getSource()` could leak `false` into a float.

Performance

- Compilation is linear again: `Tag::cutContent()` copied the whole accumulated body on
  every block-tag close. 1 MB of `{foreach}` went from 35.8 s to 0.34 s. Generated code
  is byte-for-byte identical.

Changed

- Namespace renamed to `pbFenom` so the fork cannot be displaced by another component's
  copy of Fenom in the same process. Template syntax is unchanged.
- `factory()` requires an explicit compile directory.

Tooling

- CI runs PHP 8.2/8.3/8.4 with coverage, plus PHPStan level 3 (clean).
- Removed `.travis.yml`; `composer.lock` is no longer tracked.

## 3.0.0 (2023-02-23)

- Fenom supported php8+
- Remove `eval` from template compiler
- `strftime` -> `date` with fallback support.
- update tokenizer
- bugfixes and optimizations 

## 2.11.0 (2016-06-09)

- Added method to get the name of the cache template `$fenom->getCacheName($template_name)`(#231)
- Fix bug with before-code in template inheritance (#229)
- Added `??` operator.
- Improve compile mechanism
- ++Docs
- ++Test

## 2.10.0 (2016-05-08)

- Add tag `{do ...}`
- ++Docs
- ++Tests

## 2.9.0 (2016-05-08)

- Add `$.block`
- Refactory range
- Refactory blocks
- Docs

...

## 2.6.0 (2015-02-22)

- Add range operator (`1..3`)
- Tag `for` now is deprecated, use tag `foreach` with range
- Internal improves

### 2.5.4 (2015-02-19)

- Fix bug #152
- Add composer.lock to git

### 2.5.3 (2015-02-19)

- Fix bug #147

### 2.5.2 (2015-02-10)

- Fix bug: unexpected array conversion when object given to {foreach} with force verify option (pull #148)

### 2.5.1 (2015-02-10)

- Fix bugs #144, #135


## 2.5.0 (2015-02-01)

- Internal improvement: functions accept array of template variables 
- Improve `in` operator
- Fix bug #142

### 2.4.6 (2015-01-30)

- Fix bug #138

### 2.4.5 (2015-01-30)

Move project to organization `fenom-template`

### 2.4.4 (2015-01-22)

- Fix: parse error then modifier's argument converts to false

### 2.4.3 (2015-01-08)

- Fix #132

### 2.4.2 (2015-01-07)

- Internal improvements and code cleaning

### 2.4.2 (2015-01-07)

- Fix bug #128

## 2.4.0 (2015-01-02)

- Fix bugs #120, #104, #119
- Add `~~` operator. Concatenation with space. 
- Improve #126. Disable clearcachestats() by default in Fenom\Provider. clearcachestats() may be enabled.
- Improve accessors (unnamed system variable). Now possible add, redefine yours accessors.
- ++Docs
- ++Tests

### 2.3.1 (2014-11-06)

- Fix #122

### 2.3.1 (2014-08-27)

- Fix #105
- ++Tests

## 2.3.0 (2014-08-08)

- Add tags {set} and {add}
- Fix bug #97
- ++Docs
- --Bugs
- ++Tests

### 2.2.1 (2014-07-29)

- ++Docs
- --Bugs

## 2.2.0 (2014-07-11)
- Add new modifiers: match, ematch, replace, ereplace, split, esplit, join
- ++Docs
- ++Tests

### 2.1.2 (2014-07-03)

- Add test for bug #86 
- Fix bug #90 
- --Bugs
- ++Tests

### 2.1.1 (2014-06-30)

- Fix bug #86: mismatch semicolon separator when value for foreach got from method  (by nekufa)

## 2.1.0 (2014-06-29)

- Check variable before using in {foreach} (#83)
- Add tag {unset} (#80)
- Refactory array parser
- --Bugs
- ++Tests
- ++Docs

### 2.0.1 (2014-06-09)

- Fix string concatenation. If `~` in the end of expression Fenom generates broken template.
- Fix `~=` operator. Operator was not working.
- ++Tests
- ++Docs

## 2.0.0

- Add tag the {filter}
- Redesign `extends` algorithm:
    - Blocks don't support dynamic names
    - Blocks can't be nested
- Add tag options support
- Improve Fenom API
- Move benchmark to another project
- Internal improvements
- Add `Fenom::STRIP` option
- Add tags {escape} and {strip}
- Method addProvider accept compile path which will saved the template's PHP cache. If compile path is not specified, will be taken global compile path.

### 1.4.9 (2013-04-09)

- Fix #75
- Docs++

### 1.4.8 (2013-12-01)

- Fix #52
- Tests++

### 1.4.7 (2013-09-21)

- Bug fixes
- Tests++

### 1.4.6 (2013-09-19)

- Bug fixes
- Tests++

### 1.4.5 (2013-09-15)

- Bug fixes
- Tests++

### 1.4.4 (2013-09-13)

- Bug fixes
- Tests++

### 1.4.3 (2013-09-10)

- Bug fixes

### 1.4.2 (2013-09-06)

- Added check the cache directory to record

### 1.4.1 (2013-09-05)

- Fix equating for {case} in {switch}
- Fix ternary operator when option `force_verify` is enabled
- Docs++

## 1.4.0 (2013-09-02)

- Redesign tag {switch}
- Add tag {insert}
- Add variable verification before using (option `Fenom::FORCE_VERIFY`)
- Improve internal parsers
- Fix #45: intersection of names of tmp vars
- Fix #44: invalid `_depend` format in template
- Docs++
- Tests++

### 1.3.1 (2013-08-29)

- Fix: accessor don't work in modifier
- Removed too many EOLs in template code
- Tests++

## 1.3.0 (2013-08-23)

- Feature #41: Add system variable `$`.
- Fix bug when recursive macros doesn't work in `Fenom\Template`
- Recognize variable parser
- Recognize macros parser
- Fix `auto_reload` option
- Tests++
- Docs++

### 1.2.2 (2013-08-07)

- Fix bug in setOptions method

### 1.2.1 (2013-08-06)

- Fix #39: compile error with boolean operators

## 1.2.0 (2013-08-05)

- Feature #28: macros may be called recursively
- Feature #29: add {unset} tag
- Add hook for loading modifiers and tags
- Feature #3: Add string operator '~'
- Improve parsers: parserExp, parserVar, parserVariable, parserMacro
- Fix ternary bug
- Bugs--
- Tests++
- Docs++

### 1.1.1 (2013-07-24)

- Bug fixes

## 1.1.0 (2013-07-22)

- Bug #19: Bug with "if" expressions starting with "("
- Bug #16: Allow modifiers for function calls
- Bug #25: Invalid option flag for `auto_reload`
- Bug: Invalid options for cached templates
- Bug: Removed memory leak after render
- Fix nested bracket pull #10
- Fix bugs with provider
- Improve providers' performance
- Improve #1: Add `is` and `in` operator
- Remove Fenom::addTemplate(). Use providers for adding custom templates.
- Big refractory: parsers, providers, storage
- Improve tokenizer
- Internal optimization
- Add options for benchmark
- Add stress test (thanks to @klkvsk)
- Bugs--
- Comments++
- Docs++
- Test++

### 1.0.8 (2013-07-07)

- Perform auto_escape options
- Fix bugs
- Update documentation

### 1.0.7 (2013-07-07)

- Perform auto_escape options
- Fix bugs

### 1.0.6 (2013-07-04)

- Fix modifiers insertions

### 1.0.5 (2013-07-04)

- Add `Fenom::AUTO_ESCAPE` support (feature #2)
- Update documentation

### 1.0.4 (2013-06-27)

- Add nested level for {extends} and {use}
- Small bug fix
- Update documentation

### 1.0.3 (2013-06-20)

- Allow any callable for modifier (instead string)
- Bug fix
- Update documentation

### 1.0.2 (2013-06-18)

- Optimize extends
- Bug fix
- Update documentation

### 1.0.1 (2013-05-30)

- Bug fix
- comments don't work

## 1.0.0 (2013-05-30)

- First release
