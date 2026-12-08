<?php
declare(strict_types=1);
/*
 * This file is part of pbFenom.
 *
 * (c) 2013 Ivan Shalganov
 *
 * For the full copyright and license information, please view the license.md
 * file that was distributed with this source code.
 */
namespace pbFenom;

/**
 * Collection of modifiers
 * @author     Ivan Shalganov <a.cobest@gmail.com>
 */
class Modifier
{
    /**
     * strftime() conversion specifiers dateFormat() understands (without the `%`) and the
     * date() format each one becomes. Any other `%` sequence is passed to date() as is.
     */
    private const STRFTIME_TO_DATE = [
        // Day - no strf eq : S (created one called %O)
        'O' => 'S', 'd' => 'd', 'a' => 'D', 'e' => 'j', 'A' => 'l', 'u' => 'N', 'w' => 'w', 'j' => 'z',
        // Week - no date eq : %U, %W
        'V' => 'W',
        // Month - no strf eq : n, t
        'B' => 'F', 'm' => 'm', 'b' => 'M', '-m' => 'n',
        // Year - no strf eq : L; no date eq : %C, %g
        'G' => 'o', 'Y' => 'Y', 'y' => 'y',
        // Time - no strf eq : B, G, u; no date eq : %r, %R, %T, %X
        'P' => 'a', 'p' => 'A', 'l' => 'g', 'I' => 'h', 'H' => 'H', 'M' => 'i', 'S' => 's',
        // Timezone - no strf eq : e, I, P, Z
        'z' => 'O', 'Z' => 'T',
        // Full Date / Time - no strf eq : c, r; no date eq : %c, %D, %F, %x
        's' => 'U',
        // a literal percent sign, escaped for date()
        '%' => '\\%',
    ];

    /**
     * A key of STRFTIME_TO_DATE after a `%` that does not follow a backslash
     */
    private const STRFTIME_PATTERN = '/(?<!\\\\)%(-m|[OdaeAuwjVBmbGYyPplIHMSzZs%])/';

    /**
     * Date format
     *
     * @param int|string|\DateTimeInterface $date
     * @param string $format
     * @return string
     */
    public static function dateFormat(mixed $date, string $format = "%b %e, %Y"): string
    {
        if (is_numeric($date)) {
            // a numeric *string* satisfies is_numeric() but date() wants an int
            $date = (int)$date;
        } else {
            if ($date instanceof \DateTimeInterface) {
                $date = $date->getTimestamp();
            } else {
                $date = strtotime((string)$date);
            }
            if (!$date) {
                $date = time();
            }
        }
        if (str_contains($format, "%")) {
            // fallback mode: one pass over the format, left to right, so `%%` is taken as a
            // pair before its second `%` could start a specifier; a `%` after a backslash is
            // left to date(), as before
            $format = preg_replace_callback(
                self::STRFTIME_PATTERN,
                static fn(array $m): string => self::STRFTIME_TO_DATE[$m[1]],
                $format
            );
        }

        return date($format, $date);
    }

    /**
     * @param int|string|\DateTimeInterface|\Stringable|null $date
     * @param string $format
     * @return string
     * @throws \TypeError for an array or an object that is neither a date nor a Stringable
     */
    public static function date(mixed $date, string $format = "Y m d"): string
    {
        if ($date instanceof \DateTimeInterface) {
            return date($format, $date->getTimestamp());
        }
        if (!is_scalar($date) && $date !== null && !$date instanceof \Stringable) {
            // what the old ?string parameter refused, instead of "Array" and the current time
            throw new \TypeError(
                "date: the date must be a timestamp, a string or a DateTimeInterface, " . get_debug_type($date) . " given"
            );
        }
        $date = (string) $date;
        if (is_numeric($date)) {
            $date = (int)$date;
        } else {
            $date = strtotime($date);
            if (!$date) {
                $date = time();
            }
        }
        return date($format, $date);
    }

    /**
     * Flags used for every HTML escape, here and in the compiled templates.
     * ENT_QUOTES is required: ENT_COMPAT leaves `'` untouched, which is injectable
     * in single-quoted and unquoted attributes. ENT_SUBSTITUTE keeps malformed
     * UTF-8 from silently collapsing the whole value to an empty string.
     */
    const HTML_ESCAPE_FLAGS = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

    /**
     * Escape string
     *
     * @param string $text
     * @param string $type one of: html, attr, href, js, url, query
     * @param string|null $charset
     * @return string
     * @throws \InvalidArgumentException on an unknown strategy
     */
    public static function escape(?string $text, string $type = 'html', ?string $charset = null): string
    {
        // A template variable that is null or unset is ordinary, not an error: before
        // upstream typed these signatures in 3.0.0 it simply escaped to "".
        $text = (string) $text;

        switch (strtolower($type)) {
            case "url":
                // RFC 3986: safe for path segments. Use 'query' for form-encoded values.
                return rawurlencode($text);
            case "query":
                return urlencode($text);
            case "html":
            case "attr": // safe for quoted attributes; unquoted attributes are not supported
                return htmlspecialchars($text, self::HTML_ESCAPE_FLAGS, $charset ?: \pbFenom::$charset);
            case "href":
                // A URL for a quoted href/src attribute: '' unless the scheme is safe.
                return htmlspecialchars(self::safeHref($text), self::HTML_ESCAPE_FLAGS, $charset ?: \pbFenom::$charset);
            case "js":
                // Returns a complete JS literal, quotes included: `var a = {$x|escape:'js'}`.
                // The HEX flags are what stop `</script>` from closing the element.
                $encoded = json_encode(
                    $text,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                    | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                );
                return $encoded === false ? '""' : $encoded;
            default:
                // Never fall through silently: returning $text unescaped is how
                // {$x|escape:'attr'} used to produce zero escaping with no error.
                throw new \InvalidArgumentException(
                    "Unknown escape strategy '$type', expected one of: html, attr, href, js, url, query"
                );
        }
    }

    /**
     * The URL as the browser will read it, or '' when it is not one of: http(s)://,
     * mailto:, tel:, or a link without a scheme that is not protocol-relative.
     * An allowlist: javascript:, vbscript:, data:, blob:, file:, //host and every
     * scheme nobody thought of yet are all ''.
     */
    private static function safeHref(string $url): string
    {
        // The URL parser drops every tab and newline, wherever they are, and trims C0
        // controls and spaces at both ends: "java\tscript:" and "\x01javascript:" are
        // javascript: to the browser, and "/\t/evil.com" is //evil.com.
        $url = trim(str_replace(["\t", "\n", "\r"], '', $url), "\x00..\x20\x7F");
        if ($url === '') {
            return '';
        }
        if (preg_match('~^(?:https?://|(?:mailto|tel):)~i', $url)) {
            return $url;
        }
        $first = $url[0];
        if ($first === '#' || $first === '?') {
            return $url;
        }
        if ($first === '/') {
            // browsers read "\" as "/": "/\evil.com" is protocol-relative like "//evil.com"
            $second = $url[1] ?? '';
            return $second === '/' || $second === '\\' ? '' : $url;
        }
        if ($first === '\\') {
            return '';
        }
        // A relative path: a ':' before the first '/', '?' or '#' would make its first
        // segment a scheme.
        return str_contains(substr($url, 0, strcspn($url, '/?#')), ':') ? '' : $url;
    }

    /**
     * Unescape escaped string
     *
     * @param string $text
     * @param string $type
     * @return string
     */
    public static function unescape(?string $text, string $type = 'html'): string
    {
        $text = (string) $text;
        switch (strtolower($type)) {
            case "url":
                return rawurldecode($text);
            case "query":
                return urldecode($text);
            case "html":
            case "attr":
                // must mirror escape()'s flags, otherwise &#039; survives a round-trip
                return htmlspecialchars_decode($text, self::HTML_ESCAPE_FLAGS);
            default:
                throw new \InvalidArgumentException(
                    "Unknown unescape strategy '$type', expected one of: html, attr, url, query"
                );
        }
    }

    /**
     * Crop string to specific length (support unicode)
     *
     * @param string $string text witch will be truncate
     * @param int $length maximum symbols of result string
     * @param string $etc placeholder truncated symbols
     * @param bool $by_words
     * @param bool $middle
     * @return string
     */
    public static function truncate(?string $string, int $length = 80, string $etc = '...', bool $by_words = false, bool $middle = false): string
    {
        $string  = (string) $string;
        $charset = \pbFenom::$charset;
        if (!mb_check_encoding($string, $charset)) {
            // the PCRE /u version left a malformed string whole; mb_substr() would put "?" in it
            return $string;
        }
        // Nothing of the string fits: only $etc is left. 0 always gave that; a negative
        // length is not "count from the end" here.
        $length = max($length, 0);
        $size   = mb_strlen($string, $charset);
        // $etc is added once the string has $length characters (with $middle, 2 × $length),
        // also when it has exactly that many, as the PCRE version did
        if ($middle) {
            if ($size - $length < $length) {
                return $string;
            }
            $head = mb_substr($string, 0, $length, $charset);
            $tail = mb_substr($string, $size - $length, $length, $charset);
            if ($by_words) {
                $u    = self::pcreUtf8($charset);
                $head = preg_replace('#\s\S*$#' . $u . 'sS', "", $head) ?? $head;
                $tail = preg_replace('#\S*\s#' . $u . 'sS', "", $tail) ?? $tail;
            }
            return $head . $etc . $tail;
        }
        if ($size < $length) {
            return $string;
        }
        $head = mb_substr($string, 0, $length, $charset);
        if ($by_words) {
            $head = preg_replace('#\s\S*$#' . self::pcreUtf8($charset) . 'sS', "", $head) ?? $head;
        }
        return $head . $etc;
    }

    /**
     * The /u modifier for a string in $charset. A string in another charset is usually not
     * valid UTF-8 and /u would fail on it; there \s and \S match bytes, which is right for
     * a single-byte charset.
     */
    private static function pcreUtf8(string $charset): string
    {
        return strcasecmp($charset, 'UTF-8') === 0 || strcasecmp($charset, 'UTF8') === 0 ? 'u' : '';
    }

    /**
     * Strip spaces symbols on edge of string end multiple spaces in the string
     *
     * @param string $str
     * @param bool $to_line strip line ends
     * @return string
     */
    public static function strip(?string $str, bool $to_line = false): string
    {
        $str = (string) $str;
        $str = trim($str);
        // preg_replace() is null on a PCRE error (a backtrack or JIT limit): keep the string
        if ($to_line) {
            return preg_replace('#\s+#ms', ' ', $str) ?? $str;
        } else {
            return preg_replace('#[ \t]{2,}#', ' ', $str) ?? $str;
        }
    }

    /**
     * Uppercase a string in pbFenom::$charset; null is an empty string
     *
     * @param string|null $string
     * @return string
     */
    public static function upper(?string $string): string
    {
        return mb_strtoupper((string) $string, \pbFenom::$charset);
    }

    /**
     * Lowercase a string in pbFenom::$charset; null is an empty string
     *
     * @param string|null $string
     * @return string
     */
    public static function lower(?string $string): string
    {
        return mb_strtolower((string) $string, \pbFenom::$charset);
    }

    /**
     * Return length of UTF8 string, array, countable object
     * @param mixed $item
     * @return int
     */
    public static function length(mixed $item): int
    {
        if (is_string($item)) {
            // the hand-rolled counter had no case for 4-byte sequences, so an emoji counted as 3
            return mb_strlen($item, \pbFenom::$charset);
        } elseif (is_array($item)) {
            return count($item);
        } elseif ($item instanceof \Countable) {
            return $item->count();
        } else {
            return 0;
        }
    }

    /**
     *
     * @param mixed $value
     * @param mixed $haystack
     * @return bool
     */
    public static function in(mixed $value, mixed $haystack): bool
    {
        if(is_scalar($value)) {
            if (is_array($haystack)) {
                // only an int or a string is a key: a float or a bool would be cast to one,
                // so `1.5 in $list` and `true in $list` found key 1
                return in_array($value, $haystack)
                    || ((is_int($value) || is_string($value)) && array_key_exists($value, $haystack));
            } elseif (is_string($haystack)) {
                // this file is strict_types: `5 in "12345"` must not become a TypeError
                return str_contains($haystack, (string)$value);
            }
        }
        return false;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    public static function isIterable(mixed $value): bool
    {
        // what {foreach} walks: arrays and every \Traversable (\ArrayObject, \IteratorAggregate)
        return is_iterable($value);
    }

    /**
     * Replace all occurrences of the search string with the replacement string
     * @param string $value The string being searched and replaced on, otherwise known as the haystack.
     * @param string $search The value being searched for, otherwise known as the needle.
     * @param string $replace The replacement value that replaces found search
     * @return string
     */
    public static function replace(?string $value, string $search, string $replace): string
    {
        $value = (string) $value;
        return str_replace($search, $replace, $value);
    }

    /**
     * @param string $value
     * @param string $pattern
     * @param string $replacement
     * @return string
     */
    public static function ereplace(?string $value, string $pattern, string $replacement): string
    {
        $value = (string) $value;
        // an invalid pattern yields null (PHP warns about it): keep the value as is
        return preg_replace($pattern, $replacement, $value) ?? $value;
    }

    /**
     * @param string $string
     * @param string $pattern
     * @return bool
     */
    public static function match(?string $string, string $pattern): bool
    {
        $string = (string) $string;
        return fnmatch($pattern, $string);
    }

    /**
     * @param string $string
     * @param string $pattern
     * @return int
     */
    public static function ematch(?string $string, string $pattern): int
    {
        $string = (string) $string;
        // an invalid pattern yields false (PHP warns about it): treat as no match
        return preg_match($pattern, $string) ?: 0;
    }

    /**
     * @param string $value
     * @param string $delimiter an empty delimiter has nothing to split on: [$value]
     * @return array
     */
    public static function split(mixed $value, string $delimiter = ","): array
    {
        if(is_string($value)) {
            // explode() throws ValueError on an empty separator
            return $delimiter === "" ? [$value] : explode($delimiter, $value);
        } elseif(is_array($value)) {
            return $value;
        } else {
            return [];
        }
    }

    /**
     * @param mixed $value
     * @param string $pattern
     * @return array
     */
    public static function esplit(mixed $value, string $pattern = '/,\s*/S'): array
    {
        if(is_string($value)) {
            // an invalid pattern yields false (PHP warns about it): nothing to split on
            return preg_split($pattern, $value) ?: array($value);
        } elseif(is_array($value)) {
            return $value;
        } else {
            return array();
        }
    }

    /**
     * @param mixed $value
     * @param string $glue
     * @return string
     */
    public static function join(mixed $value, string $glue = ","): string
    {
        if(is_array($value)) {
            return implode($glue, $value);
        } elseif(is_string($value)) {
            return $value;
        } else {
            return "";
        }
    }

    /**
     * @param int $from
     * @param int $to
     * @param int $step
     * @return RangeIterator
     */
    public static function range(mixed $from, int $to, int $step = 1): RangeIterator
    {
        if($from instanceof RangeIterator) {
            return $from->setStep($to);
        } elseif (is_int($from) || is_float($from) || is_bool($from) || is_numeric($from)) {
            // this file is strict_types, so the "1" a template passes is cast here,
            // the way upstream's weak-mode call to the constructor did
            return new RangeIterator((int)$from, $to, $step);
        } else {
            throw new \InvalidArgumentException(
                "range: the start must be a number or a range, " . get_debug_type($from) . " given"
            );
        }
    }
}
