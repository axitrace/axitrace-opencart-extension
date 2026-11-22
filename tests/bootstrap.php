<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The OpenCart constant the platform glue reads; the tests use the OpenCart default prefix.
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', 'oc_');
}
