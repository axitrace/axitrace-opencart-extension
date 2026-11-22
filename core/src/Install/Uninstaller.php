<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Install;

use Axitrace\OpenCart\Core\Adapter\ConfigStoreInterface;
use Axitrace\OpenCart\Core\Config\SecretKeyVault;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * The platform-neutral part of uninstall (T13): the five tables, the settings of EVERY store and
 * the key file directory. Each step runs even when an earlier one failed; the failures are
 * returned so the admin page shows them (the adapter removes events and permissions itself).
 */
final class Uninstaller
{
    private SchemaInstaller $schema;

    private ConfigStoreInterface $config;

    private SecretKeyVault $vault;

    public function __construct(SchemaInstaller $schema, ConfigStoreInterface $config, SecretKeyVault $vault)
    {
        $this->schema = $schema;
        $this->config = $config;
        $this->vault = $vault;
    }

    /**
     * @return list<string> failure messages; empty when everything was removed
     */
    public function uninstall(): array
    {
        $errors = [];
        $steps = [
            'settings' => function (): void {
                foreach ($this->config->storeIds() as $storeId) {
                    $this->config->deleteAll($storeId);
                }
            },
            'tables' => function (): void {
                $this->schema->uninstall();
            },
            'key file' => function (): void {
                $this->vault->deleteKeyFile();
            },
        ];
        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $errors[] = sprintf('Removing the AxiTrace %s failed (%s: %s).', $name, get_class($e), ErrorText::message($e));
            }
        }

        return $errors;
    }
}
