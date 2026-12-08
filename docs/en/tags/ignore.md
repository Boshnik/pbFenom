Tag {ignore}
===========

{ignore} tags allow a block of data to be taken literally.
This is typically used around Javascript or stylesheet blocks where {curly braces} would interfere with the template delimiter syntax.
Anything within {ignore}{/ignore} tags is not interpreted, but displayed as-is.

```smarty
{ignore}
    var data = {"time": obj.ts};
{/ignore}
```

Everything up to the first `{/ignore}` is output as-is, including `{* … *}`, an unclosed `{*`
and a lone `{`. The tags do not nest: an `{ignore}` inside the block is text, and the first
`{/ignore}` ends the block. The same goes for the `:ignore` option and its closing tag.

{ignore} tags are normally not necessary, as pbFenom ignores delimiters that are surrounded by whitespace.
Be sure your javascript and CSS curly braces are surrounded by whitespace:

```smarty
var data = { "time": obj.ts };
```

## Tag option `:ignore`

You can use the `:ignore` option on any block tag to ignore pbFenom syntax inside the block:

```smarty
{if:ignore $cdn}
    var item = {cdn: "//example.com/"};
{/if}
```

This is useful when the content contains text that looks like pbFenom tags but should not be parsed.

### Nested tags with `:ignore`

When using `:ignore` on nested tags (like `foreach:ignore`), the ignore mode is properly restored when the inner tag closes:

```smarty
{foreach $items as $item}
    {foreach:ignore $item.nested as $n}
        {$n.name}
    {/foreach}
    {$item.title}
{/foreach}
```

Inside the inner loop `{$n.name}` is output literally on every iteration (comments `{* … *}` would be output too);
after its `{/foreach}` `{$item.title}` is a tag again.

The `:ignore` option works correctly with all block tags including `{foreach}`, `{if}`, `{for}`, etc.

{ignore} tags are normally not necessary, as pbFenom ignores delimiters that are surrounded by whitespace.
Be sure your javascript and CSS curly braces are surrounded by whitespace:

```smarty
var data = { "time": obj.ts };
```