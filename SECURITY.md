# Security Policy

## Supported versions

| Version | Supported |
| ------- | --------- |
| 1.x     | ✅        |

pbFenom is a fork of [fenom/fenom](https://github.com/fenom-template/fenom); fixes
made here are not automatically present upstream, and vice versa.

## Reporting a vulnerability

Please report privately rather than in a public issue: open a
[security advisory](https://github.com/Boshnik/pbFenom/security/advisories/new),
or write to help@pageblocks.pro.

Expect an acknowledgement within a few days. If the report also affects upstream Fenom,
we will coordinate before publishing details.

## Notes for integrators

Properties of the engine worth knowing when deploying it:

* **The compile directory contains executable PHP.** Compiled templates are `include`d
  unconditionally, so that directory must not be shared with other users and must not be
  reachable over HTTP. pbFenom refuses a compile directory that is not set, is not a
  directory or is world-writable, and writes cache files with mode `0640`.
* **Auto-escaping is HTML-text escaping, not context-aware.** It does not make a URL
  safe: `javascript:` in an `href` passes through untouched, and `|escape:'html'` /
  `|escape:'attr'` do not stop it either. For a URL in a quoted `href` / `src` use
  `{$url|escape:'href'}` (since 1.3.0): only `http(s)://`, `mailto:`, `tel:` and links
  without a scheme pass, anything else becomes `''`. See [the escape modifier](docs/en/mods/escape.md)
  for the available strategies.
* **An explicit `|escape` is not escaped again by `auto_escape`** (since 1.3.0) — only when
  it is the last operation of the tag and its strategy, written in the template, is safe
  both as HTML text and in a quoted attribute: `html` (the default), `attr`, `href`, `url`,
  `query`. `{$x|escape}`, `{$x|lower|e:'attr'}`, `{$url|escape:'href'}` print the
  modifier's result, escaped once. The compiler decides this from the expression, never
  from the value. `|escape:'js'`, a strategy in a variable (`|escape:$type`), anything
  applied after the modifier (another modifier, `~`, an operator, `?:`, `??`, brackets),
  `{escape($x)}` called as a function, a value passed through a variable or an `{include}`
  parameter, and a modifier registered as `escape` / `e` that is not the built-in
  `pbFenom\Modifier::escape` are auto-escaped as before. A `js` literal keeps bare `"`
  quotes that would close a quoted attribute (`onclick="f({$x|escape:'js'})"`), so under
  `auto_escape` it stays HTML-escaped — right in an attribute; inside `<script>` print it
  with `{raw $x|escape:'js'}` or in `{autoescape false}`.

## Untrusted template authors

If templates are authored by users who are not fully trusted, turn on the `sandbox` preset
(`pbFenom::SANDBOX`: `disable_native_funcs`, `disable_methods`, `disable_php_calls`,
`disable_accessor`), for the whole instance or per template through
`getTemplate($name, $options)` / `compileCode($code, $name, $options)` — see
[Sandboxing](docs/en/configuration.md#sandboxing-untrusted-templates). Since 1.3.0 the
sandbox no longer lets a template reach the engine through `{$.tpl.storage}` or read
constants through `constant()`.

The sandbox restricts what a template can call, not everything it can do. Known limits:

* **Loops.** `{for $i = 1 to=1000000000}`, `{while true}` and nested loops run until
  `max_execution_time` or `memory_limit` stops them. Compile-time growth is capped
  (`pbFenom::$max_compiled_size`, and `pbFenom::$max_template_depth` /
  `MAX_MACRO_RECURSIVE` for recursion), render time is not: set PHP limits or render in a
  separate process.
* **Regular expressions.** `ereplace`, `ematch` and `esplit` take the pattern from the
  template; a catastrophic-backtracking pattern burns CPU up to `pcre.backtrack_limit`.
* **Raw output.** `{raw …}`, the `:raw` tag option, `{autoescape false}` and
  `{escape false}` are always available, so a template author can print any HTML or script.
  `auto_escape` protects the values passed to a template, not the page from its author.
* **`is const` / `is callable`.** These tests run `defined()` and `is_callable()` on a name
  the template chooses: they tell whether a constant, function or `'Class::method'` exists
  (not a constant's value) and run the autoloader for that class name, under the sandbox
  too. Keep autoloaders free of side effects.
* **Data and host code.** Public properties of any object passed in are readable, and
  functions, modifiers, tags and accessors the host registers run unchecked. Pass templates
  only the data their authors may see.
* **Template reach.** `{include}`, `{insert}`, `{extends}`, `{use}`, `{import}` and
  `{$.fetch()}` reach every template the provider serves.
