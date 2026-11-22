<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Adapter;

interface ClockInterface
{
    /** The current time; the core converts to UTC itself where a payload needs it. */
    public function now(): \DateTimeImmutable;
}
