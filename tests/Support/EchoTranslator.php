<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Support;

use Axitrace\OpenCart\Core\Adapter\TranslatorInterface;

/** "key" or "key{a=1,b=2}": tests assert on keys and parameters. */
final class EchoTranslator implements TranslatorInterface
{
    public function trans(string $key, array $parameters = []): string
    {
        if ($parameters === []) {
            return $key;
        }
        $pairs = [];
        foreach ($parameters as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }

        return $key . '{' . implode(',', $pairs) . '}';
    }
}
