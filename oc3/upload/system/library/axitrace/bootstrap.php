<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * Entry point of the AxiTrace library inside OpenCart: loads the platform-neutral core and the
 * OpenCart glue (core/ and platform/ next to this file, copied there by scripts/build-zip.sh).
 */
require_once __DIR__ . '/platform/autoload.php';
