Modifier date_format
====================

This formats a date and time into the given [strftime()](https://www.php.net/strftime)-like format.
Dates can be passed as unix timestamps, `DateTime` or `DateTimeImmutable` objects (any `DateTimeInterface`) or any string
[strtotime()](https://www.php.net/strtotime) can parse, such as a MySQL date; a string it cannot parse means the current time.

```smarty
{$date|date_format:$format}
```

By default format is: `%b %e, %Y`.

```smarty
{var $ts = 1356523200}

{$ts|date_format:"%Y/%m/%d %H:%M:%S"} outputs 2012/12/26 12:00:00
{"-1 day"|date_format:"%Y/%m/%d"} outputs yesterday's date, e.g. 2012/12/25

{var $date = "2008-12-08"}

{$date|date_format:"%Y/%m/%d %H:%M:%S"} outputs 2008/12/08 00:00:00
```

(The times above are in the UTC time zone; the output follows PHP's default time zone.)

The format is converted to [date()](https://www.php.net/date) characters. These specifiers are converted:

| Specifier | Meaning | `date()` |
|---|---|---|
| `%a` | short day name, `Mon` … `Sun` | `D` |
| `%A` | full day name, `Monday` … `Sunday` | `l` |
| `%d` | day of the month, `01` … `31` | `d` |
| `%e` | day of the month without a leading zero, `1` … `31` | `j` |
| `%O` | English ordinal suffix of the day, `st`, `nd`, `rd`, `th` (pbFenom's own) | `S` |
| `%j` | day of the year **from 0**, `0` … `365` (not `001` … `366` as in `strftime()`) | `z` |
| `%u` | ISO day of the week, `1` (Monday) … `7` | `N` |
| `%w` | day of the week, `0` (Sunday) … `6` | `w` |
| `%V` | ISO-8601 week number, `01` … `53` | `W` |
| `%b` | short month name, `Jan` … `Dec` | `M` |
| `%B` | full month name, `January` … `December` | `F` |
| `%m` | month, `01` … `12` | `m` |
| `%-m` | month without a leading zero, `1` … `12` | `n` |
| `%G` | ISO-8601 week-numbering year | `o` |
| `%Y` | year, `2012` | `Y` |
| `%y` | two-digit year, `12` | `y` |
| `%H` | hour, `00` … `23` | `H` |
| `%I` | hour, `01` … `12` | `h` |
| `%l` | hour without a leading zero, `1` … `12` | `g` |
| `%M` | minutes, `00` … `59` | `i` |
| `%S` | seconds, `00` … `59` | `s` |
| `%p` | `AM` / `PM` | `A` |
| `%P` | `am` / `pm` | `a` |
| `%z` | time zone offset, `+0200` | `O` |
| `%Z` | time zone abbreviation, `EST` | `T` |
| `%s` | Unix timestamp | `U` |
| `%%` | a literal `%` (since 1.3.0; it used to print `%%`) | `\%` |

Names are English: `date()` does not use the locale. Any other `%` sequence (`%c`, `%C`, `%D`, `%h`, `%k`, `%r`,
`%R`, `%T`, `%U`, `%W`, `%x`, `%X` and so on) is passed on as is, and so is every character outside a specifier:
letters there are `date()` characters, escape them with `\`. A format without `%` is a plain `date()` format.
