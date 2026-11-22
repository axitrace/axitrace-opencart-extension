<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

/**
 * OpenCart language strings (en-gb files of the extension). The core returns message keys; the
 * adapter resolves them with $this->language->get() and fills `%name%` placeholders.
 */
interface TranslatorInterface
{
    /**
     * @param array<string, string|int> $parameters placeholders without the percent signs
     */
    public function trans(string $key, array $parameters = []): string;
}
