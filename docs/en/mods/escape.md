Modifier escape
===============

Escapes a string for safe insertion into the output. The strategy depends on the
context you are inserting into; the default is HTML.

```smarty
{$text|escape}
{$text|escape:'html'}
{$text|escape:$type:$charset}
```

`e` is an alias of `escape`.

## Strategies

| Strategy | For | Implementation |
| -------- | --- | -------------- |
| `html` (default) | HTML text and **quoted** attributes | `htmlspecialchars()` with `ENT_QUOTES\|ENT_SUBSTITUTE\|ENT_HTML5` |
| `attr` | the same; a clearer name at a quoted attribute | as above |
| `href` | a URL in a **quoted** `href` / `src` attribute | scheme allowlist, then as `html`; anything else becomes `''` |
| `js` | a JavaScript literal inside `<script>` | `json_encode()` with the `JSON_HEX_*` flags |
| `url` | a URI path segment | `rawurlencode()` — a space becomes `%20` |
| `query` | a form-encoded query value | `urlencode()` — a space becomes `+` |

An **unknown strategy throws** `InvalidArgumentException`. It does not fall back to
returning the string unescaped, which would silently produce no escaping at all.

`$charset` applies to `html` / `attr` / `href` only and defaults to `pbFenom::$charset`.

## Notes

`'` is escaped, so a single-quoted attribute is safe:

```smarty
<a href='{$url|escape}'>          {* &apos; cannot break out *}
```

Invalid UTF-8 is replaced rather than dropped — without `ENT_SUBSTITUTE`,
`htmlspecialchars()` returns an empty string and the value silently vanishes.

`js` returns a **complete literal, quotes included**, so do not add your own:

```smarty
<script>var a = {$text|escape:'js'};</script>    {* correct *}
<script>var a = "{$text|escape:'js'}";</script>  {* wrong: doubled quotes *}
```

The `JSON_HEX_*` flags are what keep `</script>` from closing the surrounding element.

Escaping is **not** context-aware: the modifier does not know where in the document its
result lands, and `auto_escape` applies the `html` strategy everywhere. In particular
`html` / `attr` and `auto_escape` do **not** make a URL safe — `javascript:` in an `href`
passes through untouched. Use `href` for that.

## `href`

```smarty
<a href="{$link|escape:'href'}">…</a>
<img src="{$image|escape:'href'}">
```

Only these pass, and are then HTML-escaped as with `html`:

* `http://…` and `https://…`, `mailto:…`, `tel:…` (the scheme in any case);
* links without a scheme: `#section`, `?a=1`, `/about/page` (one `/`, not `//`),
  `page.html`, `./sub`, `../up`, `path/with:colon` — a `:` is allowed only after the
  first `/`, `?` or `#`.

Everything else returns `''`, so the attribute is empty: `javascript:`, `vbscript:`,
`data:`, `blob:`, `file:`, any other scheme, protocol-relative `//evil.com`, and `/\evil.com`,
`\evil.com` (browsers read `\` as `/`). Before the check the value is cleaned the way the
browser's URL parser does it: tabs and newlines are removed wherever they are, and spaces
and ASCII control characters (`0x00`–`0x20`, `0x7F`) are trimmed at both ends, so
`java<TAB>script:` and `\x01javascript:` are caught. The returned URL is the cleaned one.

HTML entities in the value are escaped, not decoded: `javascript&colon;alert(1)` comes out
as `javascript&amp;colon;alert(1)`, which the browser reads as a harmless relative link.

The strategy checks the scheme only; it does not normalize or percent-encode the URL and
does not check the host. It is meant for a quoted attribute — an unquoted one is not
supported, as with `html`.

## Under `auto_escape`

`auto_escape` HTML-escapes the result of every output tag. A tag whose **last operation** is
the `escape` modifier (or `e`) with the strategy `html` (the default), `attr`, `href`, `url`
or `query` written in the template is the exception: its result is printed as the modifier
returned it, so it is escaped exactly once.

```smarty
{$text|escape}                                 {* escaped once *}
{$text|lower|escape:'attr'}                    {* once: escape is the last modifier *}
<a href="{$link|escape:'href'}">               {* once: & stays &amp; *}
<a href="/search?q={$text|escape:'query'}">    {* the encoded value as it is *}
```

The compiler decides it from the expression, never from the value. These are escaped by
`auto_escape` like any other output, that is twice:

* anything applied after the modifier: another modifier (`{$text|escape|upper}`,
  `{$text|escape|truncate:20}`), `~` (`{$text|escape ~ $b}`), an operator, `?:`, `??`
  (`{$a ?? $b|escape}` — the modifier belongs to `$b` only), brackets (`{($text|escape)}`);
* `escape` called as a function: `{escape($text)}`;
* a value that went through a variable or a parameter: `{set $x = $text|escape}{$x}`,
  `{include 'a.tpl' x=$text|escape}` — there `{$x}` is a string like any other;
* a modifier registered as `escape` or `e` with `addModifier()` that is not the built-in
  `pbFenom\Modifier::escape`: nothing is known about its result. The built-in registered
  under another name counts as `escape`.

These five return text that is safe both as HTML text and inside a quoted attribute:
`html`, `attr` and `href` are HTML-escaped by the modifier itself, and the percent-encoding
of `url` and `query` leaves no quote, space, `<`, `>` or `&` (their output is the same as
with the second escape). The strategy name is case-insensitive (`'HTML'`).

`js` and a strategy that is not a plain string in the template (`{$text|escape:$type}`,
`{$text|escape:"{$type}"}`) are auto-escaped as before. The quotes of a `js` literal are a
bare `"`: printed as they are, `onclick="f({$text|escape:'js'})"` with
`a onmouseover=alert(1) x` would close the attribute and add a handler. So under
`auto_escape` a `js` literal comes out HTML-escaped, which is right in an attribute — the
browser decodes `&quot;` before running the handler — and wrong inside `<script>`, which
does not decode entities. There print it with `{raw}` or in `{autoescape false}`:

```smarty
<b onclick="f({$text|escape:'js'})">                   {* auto_escape: correct as is *}
<script>var a = {raw $text|escape:'js'};</script>      {* auto_escape: raw in <script> *}
{autoescape false}
<script>var a = {$text|escape:'js'};</script>
{/autoescape}
```

Without `auto_escape` it is the other way round: in an attribute write
`{$text|escape:'js'|escape}` — `html` is then the last strategy.

`{raw …}`, `{autoescape false}` and the `:raw` tag option print without auto-escaping as
before, and `{autoescape true}` / `{escape true}` in a template without `auto_escape`
follow the rule above. `|unescape` is an ordinary modifier: its result is auto-escaped.
Before pbFenom 1.3.0 every tag was escaped again, so `{$text|escape}` printed `&amp;amp;`.
