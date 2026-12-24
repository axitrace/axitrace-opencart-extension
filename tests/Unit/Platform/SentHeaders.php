<?php

declare(strict_types=1);

// PHP's header functions as the platform code calls them: the command line has no response headers to look at.

namespace Axitrace\OpenCart\Tests\Unit\Platform {
    final class SentHeaders
    {
        /** @var list<string> */
        public static array $removed = [];
    }
}

namespace Axitrace\OpenCart\Platform {
    use Axitrace\OpenCart\Tests\Unit\Platform\SentHeaders;

    function headers_sent(): bool
    {
        return false;
    }

    function header_remove(string $name): void
    {
        SentHeaders::$removed[] = $name;
    }
}
