<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Support;

/**
 * The part of an exception message that may be logged or shown on the admin page. OpenCart's
 * database driver puts the whole SQL statement (with the order's e-mail, phone, address and
 * payload) into its exception message after a "<br />": only the code and the text before it are
 * kept, quoted values are masked, and any text that still looks like SQL is withheld.
 */
final class ErrorText
{
    private const MAX_LENGTH = 120;

    private function __construct()
    {
    }

    public static function message(\Throwable $e): string
    {
        $text = (string) $e->getMessage();
        $cut = stripos($text, '<br');
        if ($cut !== false) {
            $text = (string) substr($text, 0, $cut);
        }
        $text = strip_tags($text);
        $text = (string) preg_replace('/\'[^\']*\'|"[^"]*"|`[^`]*`/', '?', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if (preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|VALUES|FROM|INTO|WHERE|SET)\b/i', $text) === 1) {
            $text = 'database error text withheld';
        }
        if (strlen($text) > self::MAX_LENGTH) {
            $text = (string) substr($text, 0, self::MAX_LENGTH);
        }

        return sprintf('code %s, %s', (string) $e->getCode(), $text === '' ? 'no message' : $text);
    }
}
