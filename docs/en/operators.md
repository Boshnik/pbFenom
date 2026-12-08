Operators
=========

### Arithmetic operators

* `$a + $b` - addition
* `$a - $b` - subtraction
* `$a * $b` - multiplication
* `$a / $b` - division
* `$a % $b` - modulus

```smarty
{$a + $b * $c/$d - $e*5 + 1e3}
```

### Logical operators

* `$a || $b` - or
* `$a && $b` - and
* `!$a` - not, unary operator
* `$a and $b` - and
* `$a or $b` - or
* `$a xor $b` - xor

```smarty
{if $b && $c} ... {/if}
```

### Comparison operators

* `$a < $b` - less than
* `$a > $b` - greater than
* `$a <= $b` - less than or equal to
* `$a >= $b` - greater than or equal to
* `$a == $b` - equal
* `$a === $b` - identical
* `$a !== $b` - not identical
* `$a != $b` - not equal
* `$a <> $b` - not equal

```smarty
{if $b >= 5} ... {/if}
```

### Bitwise operators

* `$a | $b` - or (see the note below)
* `$a & $b` - and
* `$a ^ $b` - xor
* `~$a` - not, unary operator
* `$a << $b` - shift left
* `$a >> $b` - shift right

```smarty
{if $a & 1} {set $b = 4} {set $b |= $flags} {/if}
```

Inside a tag `|` always starts a modifier, so the binary `$a | $b` cannot be written in an
expression, parentheses included: `{set $b = 4 | $flags}` fails to compile. Use the
assignment `|=`, as above.

### Assignment operators

* `$a = $b` - assignment
* `$a += $b` - assignment with addition
* `$a -= $b` - assignment with subtraction
* `$a *= $b` - assignment with multiplication
* `$a /= $b` - assignment with division
* `$a %= $b` - assignment with modulus
* `$a &= $b` - assignment with bitwise And
* `$a |= $b` - assignment with bitwise or
* `$a ^= $b` - assignment with bitwise xor
* `$a <<= $b` - assignment with left shift
* `$a >>= $b` - assignment with right shift
* `$a ??= $b` - assignment if `$a` is missing or `null`, see [null coalescing operators](#null-coalescing-operators)


```smarty
{var $b |= $flags}
```

### Incrementing/Decrementing operators

* `++$a` - increment the variable and use it
* `$a++` - use the variable and increment it
* `--$a` - decrement the variable and use it
* `$a--` - use the variable and decrement it

### String operators

* `$a ~ $b`  - return concatenation of variables `$a` and `$b`
* `$a ~~ $b` - return concatenation of variables `$a` and `$b` separated by a space
* `$a ~= $b` - assignment with concatenation

### Ternary operators

* `$a ? $b : $c` - returns `$b` if `$a` is not empty, and `$c` otherwise
* `$a ! $b : $c` - returns `$b` if `$a` is set, and `$c` otherwise
* `$a ?: $c` - returns `$a` if `$a` is not empty, and `$c` otherwise
* `$a !: $c` - returns `$a` if `$a` is set, and `$c` otherwise

```smarty
{var $a = true}
{$a ? 5 : 10} {* outputs 5 *}
{var $a = false}
{$a ? 5 : 10} {* outputs 10 *}
```

### Check operators

* `$a?` - returns `TRUE` if `$a` is not empty
* `$a!` - returns `TRUE` if `$a` is set

```smarty
{if $a?} {* instead of {if !empty($a)} *}
{if $a!} {* instead of {if isset($a)} *}
{$a?:"some text"} {* instead of {if empty($a) ? "some text" : $a} *}
{$a!:"some text"} {* instead of {if isset($a) ? $a : "some text"} *}
```

### Null coalescing operators

* `$a ?? $b` - returns `$a` if it exists and is not `null`, and `$b` otherwise
* `$a ??= $b` - assigns `$b` to `$a` if `$a` is missing or `null`

They work as in PHP. The left operand may be a missing variable or a missing key at any
depth (`$user.profile.name`) without a PHP notice, also inside `{foreach}` and with
`force_verify`. Only `null` counts as missing: `0`, `""` and `false` are returned as they
are (use `?:` to skip empty values too). Several `??` are checked from left to right.

```smarty
{$user.name ?? "guest"}                {* "guest" if there is no $user, no name key, or it is null *}
{$title ?? $page.title ?? "Untitled"}  {* the first value that is set *}
{set $limit ??= 10}                    {* sets $limit only if it is missing or null *}
```

A modifier belongs to the operand it follows, so in `{$name ?? "guest"|upper}` it applies
to `"guest"` only, and a found `$name` is output unchanged. Put the expression in
parentheses to apply the modifier to the result:

```smarty
{$name ?? "guest"|upper}    {* $name as is, or GUEST *}
{($name ?? "guest")|upper}  {* $name or "guest", in upper case *}
```

As in PHP, `??` ranks below arithmetic, comparison, `&&` and `||`, so
`{if $count ?? 0 > 5}` means `$count ?? (0 > 5)`. Use parentheses:

```smarty
{if ($count ?? 0) > 5} many {/if}
```

A ternary operator after `??` tests the whole `??` expression, as in PHP:
`{$a ?? $b ?: "empty"}` outputs `"empty"` when `$a ?? $b` is empty, even if `$a` is set to `0`.

Only the operand itself is checked quietly. A dynamic key is read as usual, so in
`{$list[$key] ?? "none"}` a missing `$key` still raises a notice.

### Test operator

Tests can be negated by using the `is not` operator.

* `$a is $b` - $a identical $b
* `$a is integer` - test variable type. Type may be int/integer, bool/boolean, float/double/decimal, array, object, scalar, string, callback/callable, number/numeric.
* `$a is iterable` - test variable for iteration.
* `$a is template` - variable `$a` contain existing template name.
* `$a is empty` - checks if a variable is empty.
* `$a is set` - checks if a variable is set.
* `$a is even` - variable `$a` is even.
* `$a is odd` - variable `$a` is odd.
* `$a is MyClass` or `$a is \MyClass` - variable `$a` instance of `MyClass` class

### Containment operator

Tests can be negated by using the `not in` operator.

* `$a in $b` - variable `$a` contains in `$b`, $b may be string, plain or assoc array.
* `$a in list $b` - variable `$a` contains in array `$b` as value
* `$a in keys $b` - array `$b` contain key `$a`
* `$a in string $b` - variable `$a` contains in string `$b` as substring

```smarty
{'df' in 'abcdefg'}
{5 in [1, 5, 25, 125]}
{99 in keys [1, 5, 25, 99 => 125]}
```