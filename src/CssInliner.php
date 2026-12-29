<?php

declare(strict_types=1);

namespace Parisek\Styleguide;

/**
 * Removes from a stylesheet what a browser would request.
 *
 * Reads the CSS as tokens, the way a browser does. A search for `url(` misses
 * the forms without that name (`@import "…"`, `image-set("…")`) and the ones
 * that spell it with escapes, and a backtracking expression gives up on a data
 * URI of a megabyte.
 *
 * @internal Use the static methods of {@see MaintenanceRenderer}.
 */
final class CssInliner
{
    /**
     * Functions that read a plain string as an address.
     */
    private const IMAGE_FUNCTIONS = ['image-set', '-webkit-image-set', 'image', 'src'];

    /**
     * What an image function may hold beside a gradient and still be read here.
     * The value of any other function is not in the text (`var()`, a function
     * that the stylesheet defines), so it may be an address.
     */
    private const KNOWN_FUNCTIONS = [
        ...self::IMAGE_FUNCTIONS,
        'cross-fade', '-webkit-cross-fade', 'calc', 'min', 'max', 'clamp',
    ];

    private const CLOSERS = ['(' => ')', '[' => ']', '{' => '}'];

    private const WHITESPACE = " \t\n\r\f";

    private readonly int $length;

    private function __construct(private readonly string $css)
    {
        $this->length = strlen($css);
    }

    /**
     * @param list<string> $atRules Names of the at-rules to remove, in lower case.
     * @param bool $addresses Whether external addresses become `none`.
     */
    public static function strip(string $css, array $atRules, bool $addresses): string
    {
        // CSS does the same with a NUL before it reads anything.
        return (new self(str_replace("\0", "\u{FFFD}", $css)))->run($atRules, $addresses);
    }

    /**
     * @param list<string> $atRules
     */
    private function run(array $atRules, bool $addresses): string
    {
        $out = '';
        $copied = 0;
        $i = 0;
        while ($i < $this->length) {
            [$type, $value, $end] = $this->token($i);

            $replacement = null;
            if ($type === 'at' && in_array($value, $atRules, true)) {
                $end = $this->endOfAtRule($end);
                $replacement = '';
            } elseif ($addresses && $type === 'url' && !self::isData($value)) {
                $replacement = 'none';
            } elseif ($addresses && $type === 'function' && in_array($value, self::IMAGE_FUNCTIONS, true)) {
                $close = $this->endOfBlock($end - 1);
                if ($this->readsAddress($end, $close)) {
                    $replacement = 'none';
                }
                $end = $close;
            }

            if ($replacement !== null) {
                // Minified CSS writes `url(x)no-repeat`: the bracket ended the
                // value, and `none` needs a space to do the same.
                if ($replacement !== '' && $end < $this->length && $this->isIdentAt($end)) {
                    $replacement .= ' ';
                }
                $out .= substr($this->css, $copied, $i - $copied);
                if ($replacement === '' && $this->wouldJoin($out, $end)) {
                    $replacement = '/**/';
                }
                $out .= $replacement;
                $copied = $end;
            }
            $i = $end;
        }

        return $out . substr($this->css, $copied);
    }

    /**
     * Whether the text before a removed rule and the text after it would make
     * one name, or start a comment. `u@import;rl(x)` is no address, and must
     * not become one.
     */
    private function wouldJoin(string $before, int $after): bool
    {
        $next = $this->css[$after] ?? '';
        if (str_ends_with($before, '/')) {
            return $next === '*';
        }

        // An escape in hex digits takes one whitespace character with it, which
        // may stand before the rule or after it.
        return $next !== '' && ($this->isIdentAt($after) || strpbrk($next, '(' . self::WHITESPACE) !== false)
            && preg_match('/([\w@#\x80-\xff-]|\\\\[0-9a-f]{1,6}(\r\n|[ \t\n\r\f]))$/iD', substr($before, -10)) === 1;
    }

    /**
     * Whether the arguments of an image function hold an external address.
     */
    private function readsAddress(int $from, int $to): bool
    {
        $gradientEnd = $from;
        for ($i = $from; $i < $to;) {
            [$type, $value, $end] = $this->token($i);
            if ($type === 'function' && $value === 'type') {
                // `type("image/avif")` names a format.
                $end = $this->endOfBlock($end - 1);
            } elseif ($type === 'function' && $i >= $gradientEnd) {
                if (preg_match('/^(-(webkit|moz|o)-)?(repeating-)?(linear|radial|conic)-gradient$/', $value) === 1) {
                    // Holds colours and lengths, so a variable is one of them.
                    $gradientEnd = $this->endOfBlock($end - 1);
                } elseif (!in_array($value, self::KNOWN_FUNCTIONS, true)) {
                    return true;
                }
            } elseif (($type === 'url' || $type === 'string') && !self::isData($value)) {
                return true;
            }
            $i = $end;
        }

        return false;
    }

    private static function isData(string $address): bool
    {
        return strncasecmp(ltrim($address, "\x01..\x20"), 'data:', 5) === 0;
    }

    /**
     * Offset after an at-rule: its semicolon, its block, or the end of the
     * block around it. A rule cut off by the end of the file reaches that end,
     * because a browser closes it there and uses it.
     */
    private function endOfAtRule(int $i): int
    {
        while ($i < $this->length) {
            [$type, $value, $end] = $this->token($i);
            if ($type === 'char' && $value === '}') {
                return $i;
            }
            if ($type === 'char' && $value === ';') {
                return $end;
            }
            if ($type === 'char' && $value === '{') {
                return $this->endOfBlock($i);
            }
            $i = $type === 'function' || isset(self::CLOSERS[$value]) && $type === 'char'
                ? $this->endOfBlock($end - 1)
                : $end;
        }

        return $this->length;
    }

    /**
     * Offset after the bracket that closes the one at `$open`.
     */
    private function endOfBlock(int $open): int
    {
        $expected = [];
        for ($i = $open; $i < $this->length;) {
            [$type, $value, $end] = $this->token($i);
            if ($type === 'function') {
                $expected[] = ')';
            } elseif ($type === 'char' && isset(self::CLOSERS[$value])) {
                $expected[] = self::CLOSERS[$value];
            } elseif ($type === 'char' && $value === end($expected)) {
                array_pop($expected);
                if ($expected === []) {
                    return $end;
                }
            }
            $i = $end;
        }

        return $this->length;
    }

    /**
     * The token at an offset: type, value and the offset after it.
     *
     * Names are decoded and in lower case, addresses and strings are decoded.
     * `url` covers the quoted form too. `text` is what no caller looks at.
     *
     * @param bool $isInsideUrl For {@see self::url()}, which counts brackets.
     *
     * @return array{string, string, int}
     */
    private function token(int $i, bool $isInsideUrl = false): array
    {
        $char = $this->css[$i];

        // Before the quotes: an apostrophe in a comment is prose.
        if ($char === '/' && ($this->css[$i + 1] ?? '') === '*') {
            $close = strpos($this->css, '*/', $i + 2);

            return ['text', '', $close === false ? $this->length : $close + 2];
        }
        if ($char === '"' || $char === "'") {
            return ['string', ...$this->string($i)];
        }
        if ($char === '@' && $this->isIdentAt($i + 1)) {
            [$name, $end] = $this->ident($i + 1);

            return ['at', $name, $end];
        }
        // One token to a browser, which reads what follows as a new one.
        if (substr($this->css, $i, 4) === '<!--') {
            return ['text', '', $i + 4];
        }
        // A number runs into its unit here, so `1url(` is no `url(`, which is
        // how a browser reads it as well.
        if ($this->isIdentAt($i)) {
            [$name, $end] = $this->ident($i);
            if (($this->css[$end] ?? '') !== '(') {
                return ['text', '', $end];
            }

            return $name === 'url' ? $this->url($end + 1, $isInsideUrl) : ['function', $name, $end + 1];
        }

        return ['char', $char, $i + 1];
    }

    /**
     * @return array{string, string, int}
     */
    private function url(int $i, bool $isInsideUrl): array
    {
        $i += strspn($this->css, self::WHITESPACE, $i);
        $quote = $this->css[$i] ?? '';
        if ($quote === '"' || $quote === "'") {
            if ($isInsideUrl) {
                // Only its bracket counts there. To read it whole would call
                // this method once more for each level, until PHP crashes.
                return ['function', 'url', $i];
            }
            [$address, $end] = $this->string($i);

            // Modifiers may follow the string: `url("x" crossorigin(…))`.
            for ($depth = 1; $end < $this->length && $depth > 0;) {
                [$type, $value, $end] = $this->token($end, true);
                if ($type === 'function' || $type === 'char' && $value === '(') {
                    $depth++;
                } elseif ($type === 'char' && $value === ')') {
                    $depth--;
                }
            }

            return ['url', $address, $end];
        }

        // Without quotes everything up to the bracket is the address, a slash
        // with a star and a quote as well.
        [$address, $end] = $this->until($i, ')');

        return ['url', $address, min($end + 1, $this->length)];
    }

    /**
     * @return array{string, int}
     */
    private function string(int $i): array
    {
        $quote = $this->css[$i];
        // A string ends at a line break too: a browser drops the declaration
        // and reads on, so what follows is no text.
        [$value, $end] = $this->until($i + 1, $quote . "\n\r\f");

        return [$value, ($this->css[$end] ?? '') === $quote ? $end + 1 : $end];
    }

    /**
     * Reads up to one of the characters, decodes the escapes, and stops on it.
     *
     * @return array{string, int}
     */
    private function until(int $i, string $stop): array
    {
        $value = '';
        while ($i < $this->length) {
            $run = strcspn($this->css, $stop . '\\', $i);
            $value .= substr($this->css, $i, $run);
            $i += $run;
            if (($this->css[$i] ?? '') !== '\\') {
                break;
            }
            [$char, $i] = $this->escape($i);
            $value .= $char;
        }

        return [$value, $i];
    }

    private function isIdentAt(int $i): bool
    {
        $char = $this->css[$i] ?? '';
        if ($char === '\\') {
            return strspn($this->css, "\n\r\f", $i + 1, 1) === 0;
        }

        return $char !== '' && (ctype_alnum($char) || $char === '-' || $char === '_' || $char >= "\x80");
    }

    /**
     * @return array{string, int}
     */
    private function ident(int $i): array
    {
        $name = '';
        while ($this->isIdentAt($i)) {
            if ($this->css[$i] === '\\') {
                [$char, $i] = $this->escape($i);
                $name .= $char;
                continue;
            }
            $name .= $this->css[$i++];
        }

        return [strtolower($name), $i];
    }

    /**
     * @return array{string, int} The character and the offset after the escape.
     */
    private function escape(int $i): array
    {
        $i++;
        $digits = strspn($this->css, '0123456789abcdefABCDEF', $i, 6);
        if ($digits > 0) {
            $code = (int) hexdec(substr($this->css, $i, $digits));
            $i += $digits;
            // One whitespace character belongs to the escape.
            if (substr($this->css, $i, 2) === "\r\n") {
                $i += 2;
            } elseif ($i < $this->length) {
                $i += strspn($this->css, self::WHITESPACE, $i, 1);
            }

            // Every name and scheme to compare with is ASCII.
            return [$code > 0 && $code < 0x80 ? chr($code) : "\u{FFFD}", $i];
        }
        if (substr($this->css, $i, 2) === "\r\n") {
            return ['', $i + 2];
        }
        $char = $this->css[$i] ?? '';

        return [strspn($char, "\n\r\f") === 1 ? '' : $char, min($i + 1, $this->length)];
    }
}
