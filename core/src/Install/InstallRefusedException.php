<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

/**
 * Install stopped before touching the database because a requirement is unmet. The adapter shows
 * every language key of {@see unmet()} on the admin page.
 */
final class InstallRefusedException extends \RuntimeException
{
    /** @var array<string, array<string, string>> */
    private array $unmet;

    /**
     * @param array<string, array<string, string>> $unmet language key => placeholders
     */
    public function __construct(array $unmet)
    {
        parent::__construct('AxiTrace cannot be installed: ' . implode(', ', array_keys($unmet)) . '.');
        $this->unmet = $unmet;
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function unmet(): array
    {
        return $this->unmet;
    }
}
