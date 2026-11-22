<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * Class loader of the platform-neutral AxiTrace core: Axitrace\OpenCart\Core\Foo\Bar is loaded from
 * src/Foo/Bar.php next to this file. The OpenCart 3 and OpenCart 4 adapters require this file once from
 * their bootstrap; the core never depends on Composer, which OpenCart extensions cannot ship reliably.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Axitrace\\OpenCart\\Core\\';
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
