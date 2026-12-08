Modifier lower
==============

Modifier is used to lowercase a variable or string. Have short alias `low`
This is equivalent to the PHP [mb_strtolower()](https://www.php.net/manual/en/function.mb-strtolower.php) function
called with `pbFenom::$charset` (`UTF-8` by default), so non-ASCII letters are converted too.
`null` gives an empty string.

```smarty
{var $name = "Bzick"}

{$name}         output Bzick
{$name|lower}   output bzick
{$name|low}      output bzick too

{"Привет Мир"|lower}   output привет мир
```

Bytes that are not valid in `pbFenom::$charset` are replaced with `?`.
