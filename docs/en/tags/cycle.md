Tag {cycle}
===========

`{cycle}` is used to alternate a set of values.

```smarty
{foreach 1..10}
    <div class="{cycle ["odd", "even"]}">
{/foreach}


{foreach 1..10}
    <div class="{cycle ["odd", "even"] index=$i}">
{/foreach}
```

With `auto_escape` on, the chosen value is HTML-escaped like any `{$var}` output;
`{autoescape}` applies to it as well. Use `{cycle:raw ...}` to print a value as is, or
`{cycle:escape ...}` to escape it when `auto_escape` is off.

An empty list prints nothing: `{cycle []}` and `{cycle $list}` with an empty `$list` output
an empty string.

`index` wraps around the list in both directions: a negative index counts back from the end,
so with `["a", "b", "c"]` index `-1` gives `c`, `-3` gives `a` and `-4` gives `c` again.
