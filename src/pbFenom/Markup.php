<?php
declare(strict_types=1);
/*
 * This file is part of pbFenom.
 *
 * For the full copyright and license information, please view the license.md
 * file that was distributed with this source code.
 */
namespace pbFenom;

/**
 * Strings known to be finished markup, so auto_escape prints them as they are.
 *
 * A template rendered under auto_escape produces HTML that is safe by construction:
 * every value in it was escaped or deliberately left raw by the template. Application
 * code then passes that string around as a plain string ({$bids_html}, {$items}) and,
 * under auto_escape, the next template would escape it again and print the markup as
 * text. A wrapper object cannot survive the trip: the string goes through `: string`
 * return types and `(string)` casts. So the string itself is remembered instead:
 * Render::fetch() marks its result, and the escaping that Template::out() compiles
 * skips a value that is byte for byte a marked string.
 *
 * Only exact strings count. Anything built from them (concatenation, trim(),
 * str_replace()) is a new string and is escaped again, unless whoever built it marks
 * it with mark(), which is for concatenating marked strings and literal markup only.
 *
 * Strings without a character htmlspecialchars() changes are not kept: they print the
 * same either way. The registry is bounded by size, oldest first, so a long CLI run that
 * renders thousands of letters does not keep them all alive; a string is looked up while
 * the template that prints it renders, normally right after it was produced.
 */
final class Markup
{
    /** Bytes of strings kept at most. */
    public const BUDGET = 8 * 1024 * 1024;

    /** @var array<string, int> string => its length */
    private static array $strings = [];

    private static int $bytes = 0;

    /**
     * Remember a string as finished markup and return it unchanged.
     */
    public static function mark(string $html): string
    {
        if ($html === '' || strpbrk($html, '&<>"\'') === false) {
            return $html;
        }
        if (isset(self::$strings[$html])) {
            unset(self::$strings[$html]);
        } else {
            self::$bytes += strlen($html);
        }
        self::$strings[$html] = strlen($html);
        while (self::$bytes > self::BUDGET && count(self::$strings) > 1) {
            $oldest = array_key_first(self::$strings);
            self::$bytes -= self::$strings[$oldest];
            unset(self::$strings[$oldest]);
        }

        return $html;
    }

    public static function isMarked(string $value): bool
    {
        return isset(self::$strings[$value]);
    }

    /**
     * The escaping auto_escape compiles to: a marked string as it is, only with the
     * quotes of its text as entities (textQuotes()), anything else through
     * htmlspecialchars(). The cast keeps the old behaviour for null (''),
     * arrays ("Array" with the usual warning) and objects with __toString().
     */
    public static function escape(mixed $value, int $flags = Modifier::HTML_ESCAPE_FLAGS, ?string $charset = null): string
    {
        $value = (string) $value;
        if (isset(self::$strings[$value])) {
            return self::textQuotes($value);
        }

        return $charset === null ? htmlspecialchars($value, $flags) : htmlspecialchars($value, $flags, $charset);
    }

    /**
     * Tags, comments and the content of script and style; everything between is text.
     * A quoted attribute value may hold `>`, so it is matched as a whole.
     */
    private const TAG = '~(<(?:script|style)\b[^>]*>.*?</(?:script|style)\s*>|<!--.*?-->|<[a-zA-Z/!?][^>"\']*(?:(?:"[^"]*"|\'[^\']*\')[^>"\']*)*>)~is';

    /**
     * Quotes in the text of a marked string as entities, tags untouched.
     *
     * A marked string is printed where the template asked for escaping, and that may be
     * an attribute value. Text that came through a sanitizer may hold a bare `"` (DOM
     * serialisation does not escape it in text), and an equal string printed in an
     * attribute would close it. With the quotes of the text as entities the only bare
     * quotes left are those of tags, which the templates wrote. The text reads the same.
     * If the string cannot be split, it is escaped whole: wrong-looking, never unsafe.
     */
    public static function textQuotes(string $html): string
    {
        if (strpbrk($html, '"\'') === false) {
            return $html;
        }
        $parts = preg_split(self::TAG, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return htmlspecialchars($html, Modifier::HTML_ESCAPE_FLAGS);
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 && $part !== '') {
                $parts[$i] = strtr($part, ['"' => '&quot;', "'" => '&#039;']);
            }
        }

        return implode('', $parts);
    }

    /** Forget every marked string. */
    public static function forget(): void
    {
        self::$strings = [];
        self::$bytes = 0;
    }
}
