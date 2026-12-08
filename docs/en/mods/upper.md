Modifier upper
==============

Modifier is used to uppercase a variable or string. Has short alias `up`.
This is equivalent to the PHP [mb_strtoupper()](https://www.php.net/manual/en/function.mb-strtoupper.php) function
called with `pbFenom::$charset` (`UTF-8` by default), so non-ASCII letters are converted too.
`null` gives an empty string.

```smarty
{var $name = "Bzick"}

{$name}         outputs Bzick
{$name|upper}   outputs BZICK
{$name|up}      outputs BZICK too

{"Привет Мир"|upper}   outputs ПРИВЕТ МИР
```

The mapping is Unicode's full case mapping: `straße` becomes `STRASSE`. Bytes that are not
valid in `pbFenom::$charset` are replaced with `?`.
