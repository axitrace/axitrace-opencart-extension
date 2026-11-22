<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * Class loader of the OpenCart glue shared by the OpenCart 3 and OpenCart 4 packages:
 * Axitrace\OpenCart\Platform\Foo is loaded from src/Foo.php next to this file. The glue talks to
 * OpenCart's registry objects (db, config, session, request, log, language, cart, tax, currency),
 * whose methods are the same on both branches; everything else lives in the core.
 */
require_once __DIR__ . '/../core/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Axitrace\\OpenCart\\Platform\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    if ($relative === '' || preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative) !== 1) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
