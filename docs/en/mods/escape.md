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

Under `auto_escape` the tag's result is escaped again, so `{$link|escape:'href'}` is escaped
twice: a rejected URL is still `''`, but `&` in an accepted one becomes `&amp;amp;` and the
link breaks. Write `{raw $link|escape:'href'}` (or use `{autoescape false}`) there.

Under `auto_escape` an explicit `{$x|escape}` escapes twice. Use `{raw $x}` for a value
you have already escaped yourself.
