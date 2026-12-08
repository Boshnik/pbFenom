Modifier truncate
=================

Modifier truncates a variable to a character length.

```smarty
{$long_string|truncate:$length:$etc:$by_words:$middle}
```

* `$length`, by default 80. Parameter determines how many characters to truncate to.
* `$etc`, by default `...`. This is a text string that replaces the truncated text; its length is not counted in `$length`.
* `$by_words`, by default **FALSE**. This determines whether or not to truncate at a word boundary with TRUE, or at the exact character with FALSE.
* `$middle`, by default **FALSE**. This determines whether the truncation happens at the end of the string with FALSE, or in the middle of the string with TRUE: up to `$length` characters are kept at each end.

```smarty
{var $str = "very very long string"}

{$str|truncate:10} output: very very ...
{$str|truncate:9:" read more..."} output: very very read more...
{$str|truncate:12:"...":true} output: very very...
{$str|truncate:7:" ... ":true:true} output: very ... string
```

Characters are counted with `mbstring` in `pbFenom::$charset` (`UTF-8` by default), so a
multi-byte letter or an emoji is one character. `$etc` is added whenever the string has at
least `$length` characters (with `$middle`, at least twice `$length`), even exactly that
many; a shorter string is returned as is. A `$length` of 0 or less keeps nothing of the
string, the result is `$etc` alone. A string that is not valid in the charset is returned
unchanged.