Modifier length
===============

The modifier returns the number of items of an array or a `Countable` object, or the number of characters in a string,
counted with `mb_strlen()` in `pbFenom::$charset` (UTF-8 by default, so `{"😀"|length}` is 1). Anything else gives 0.

```smarty
{if $images|length > 5}
 to many images
{/if}
```