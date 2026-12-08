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
{if $a & 1} {set $b = 4 | $flags} {set $b |= 8} {/if}
```

Inside a tag `|` also starts a [modifier](./syntax.md#modifiers). The two are told apart by
what follows: a `|` followed by a name is a modifier, any other `|` is the bitwise or.

```smarty
{$flags | 4}         {* bitwise or *}
{$flags|$mask}       {* bitwise or, spaces do not matter *}
{$name | upper}      {* modifier *}
{$name|length | 4}   {* length($name) | 4 *}
```

So an operand that starts with a name cannot follow a bitwise `|`: `{$a | true}` looks for a
modifier `true`. Put such an operand in parentheses: `{$a | (true)}`. Before 1.2.0 every
`|` started a modifier and the binary `|` could not be written at all.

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

The operands of `~` are the terms next to it, so `~` binds tighter than any other binary
operator, on both sides. For comparisons, logical operators and `??` this is what PHP's `.`
does too, but unlike `.` in PHP 8, `~` also binds tighter than `+`, `-`, `*`, `/` and `%`:

```smarty
{$a + $b ~ "0"}    {* $a + ($b ~ "0"): with $a = 1, $b = 2 outputs 21 *}
{$a ~ $b * 2}      {* ($a ~ $b) * 2: outputs 24 *}
{($a + $b) ~ "0"}  {* 30 *}
{$a ~ ($b * 2)}    {* 14 *}
{$a ~ $b == "12"}  {* ($a ~ $b) == "12", as in PHP *}
```

This is upstream Fenom's behaviour and it is kept, so existing templates render as before.
Put arithmetic in parentheses when it meets `~`.

### Range operator

`$from..$to` is an iterator over the integers from `$from` to `$to`:
`{foreach 1..5 as $i}` iterates 1, 2, 3, 4, 5. A modifier after `$to` applies to `$to`,
except `|range:$step`, which sets the step of the whole range (a negative step iterates
backwards); modifiers after it apply to the range as well:

```smarty
{foreach 0..$count|max:5 as $i} ... {/foreach}   {* from 0 to max($count, 5) *}
{foreach 1..10|range:3 as $i} ... {/foreach}     {* 1, 4, 7, 10 *}
{foreach 1..10|range:-3 as $i} ... {/foreach}    {* 10, 7, 4, 1 *}
{1..10|range:3|length}                           {* 4 *}
```

`range(1..10, 3)` and `(1..10)|range:3` do the same. Before 1.2.0, `1..10|range:3` passed
the step to the end of the range and failed with a `TypeError`.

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

Arithmetic, comparison, bitwise operators, `&&` and `||` rank above a ternary operator, as in
PHP, so the ternary tests everything back to the last `and`, `or`, `xor` or assignment:
`{$a + 1 >= $b * 2 ? "yes" : "no"}` tests `$a + 1 >= $b * 2`, and `{$a && $b == 1 ? "y" : "n"}`
tests `$a && $b == 1`. A check operator without branches (`$a?`, `$a!`, see below) tests only
its own operand: `{if $a && $b!}` means `$a && isset($b)`.

### Check operators

* `$a?` - returns `TRUE` if `$a` is not empty
* `$a!` - returns `TRUE` if `$a` is set

```smarty
{if $a?}...{/if} {* instead of {if !empty($a)}...{/if} *}
{if $a!}...{/if} {* instead of {if isset($a)}...{/if} *}
{$a?:"some text"} {* instead of {if empty($a) ? "some text" : $a} *}
{$a!:"some text"} {* instead of {if isset($a) ? $a : "some text"} *}
```

Only a variable (`$a`, `$a.b`, `$a->b`, `$a?->b`) is checked with `isset()`/`empty()`, quietly
when it is missing. Anything else is an expression whose value is checked, and this includes
a variable after `-`, `!` or `~`: `{-$a!}` and `{-$a is set}` test `-$a !== null`,
`{-$a is empty}` tests `!-$a`, and `{-$a?}` returns the value of `-$a` the way
`{$a + 1?}` returns the value of `$a + 1`. To check the variable first, use brackets:
`{!($a is set)}`.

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

### Nullsafe operator

* `$a?->b` - the property `b` of `$a`, or `null` if `$a` is `null`
* `$a?->b()` - calls the method `b()` of `$a`, or gives `null` if `$a` is `null`

As in PHP, a `null` on the left skips the rest of the chain, method arguments included.
It pairs with `??` for a default:

```smarty
{$user?->profile?->name ?? "guest"}  {* "guest" if $user, its profile or the name is null *}
{$page?->getParent()?->title}
```

A nullsafe path is read-only: an assignment (`=`, `+=`, `??=`, `~=`, `[]=`), `++`/`--`,
`{set}`, `{unset}` or a loop variable through `?->` is a `CompileException`. A call through
`?->` is refused by `disable_methods`, like one through `->`; see [syntax](./syntax.md#variable).

### Test operator

Tests can be negated by using the `is not` operator.

* `$a is $b` - $a identical $b
* `$a is integer` - test variable type. Type may be int/integer, bool/boolean, float/double/decimal, array, object, scalar, string, callback/callable, number/numeric.
* `$a is iterable` - test variable for iteration: an array or any `Traversable` (`ArrayObject`, `IteratorAggregate`, a generator), what `{foreach}` walks.
* `$a is template` - variable `$a` contain existing template name.
* `$a is empty` - checks if a variable is empty.
* `$a is set` - checks if a variable is set.
* `$a is even` - variable `$a` is even.
* `$a is odd` - variable `$a` is odd.
  Both cast the value to an integer first, so `"abc"`, `""` and `null` are even.
* `$a is MyClass` or `$a is \MyClass` - variable `$a` instance of `MyClass` class

### Containment operator

Tests can be negated by using the `not in` operator.

* `$a in $b` - variable `$a` contains in `$b`, $b may be string, plain or assoc array.
  In an array `$a` is looked for among the values and, if it is an int or a string, among the keys:
  `1 in $b` is true for `$b = ['a', 'b']`, while `1.5 in $b` and `true in $b` are not.
* `$a in list $b` - variable `$a` contains in array `$b` as value
* `$a in keys $b` - array `$b` contain key `$a`
* `$a in string $b` - variable `$a` contains in string `$b` as substring

```smarty
{'cd' in 'abcdefg'}
{5 in [1, 5, 25, 125]}
{99 in keys [1, 5, 25, 99 => 125]}
```

A test or containment operator takes the term before it, and any operator may follow it:
`{if $a is set && $b in $list}`, `{$item in $list ? "yes" : "no"}`.
