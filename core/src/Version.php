<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core;

/**
 * The extension version, reported as `pluginVersion` and in the claim User-Agent. Both packages
 * carry the same version (A23); scripts/build-zip.sh refuses to build when oc4/install.json differs.
 */
final class Version
{
    public const EXTENSION = '1.0.2';

    /** The extension code: OpenCart 4 derives it from the package file name axitrace.ocmod.zip. */
    public const CODE = 'axitrace';
}
