<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Platform;

use Axitrace\OpenCart\Core\Adapter\TranslatorInterface;

/**
 * The extension's strings (platform/language/en-gb.php, the single source both branches' en-gb
 * language files return), with `%name%` placeholders filled. A missing key is returned as the key
 * itself, so a gap shows up on the page instead of an empty label.
 */
final class ArrayTranslator implements TranslatorInterface
{
    /** @var array<string, string> */
    private array $strings;

    /**
     * @param array<string, string> $strings
     */
    public function __construct(array $strings)
    {
        $this->strings = $strings;
    }

    public static function english(): self
    {
        return new self(self::englishStrings());
    }

    /**
     * @return array<string, string>
     */
    public static function englishStrings(): array
    {
        $strings = require __DIR__ . '/../language/en-gb.php';

        return is_array($strings) ? $strings : [];
    }

    public function trans(string $key, array $parameters = []): string
    {
        $text = $this->strings[$key] ?? $key;
        foreach ($parameters as $name => $value) {
            $text = str_replace('%' . $name . '%', (string) $value, $text);
        }

        return $text;
    }
}
