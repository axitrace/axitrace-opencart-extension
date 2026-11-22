<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * Entry point of the AxiTrace library inside OpenCart: loads the platform-neutral core, which the
 * build copies into core/ next to this file. The adapters and the object graph are added on top.
 */
require_once __DIR__ . '/core/autoload.php';
