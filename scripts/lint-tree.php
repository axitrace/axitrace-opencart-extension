<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/*
 * Content rules 1-10 of scripts/lint-package.sh over one tree (the shipped source or an extracted
 * package), in one process. Prints one line per violation ("rule N: location: message") and exits
 * 1 when there is any. Usage: php scripts/lint-tree.php <root>
 */

$root = rtrim((string) ($argv[1] ?? ''), '/');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "usage: php scripts/lint-tree.php <root>\n");
    exit(2);
}

$violations = [];
$report = static function (int $rule, string $location, string $message) use (&$violations): void {
    $violations[] = sprintf('rule %d: %s: %s', $rule, $location, $message);
};

$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $file): bool {
            $name = $file->getFilename();
            if ($name[0] === '.') {
                return false;
            }

            return !($file->isDir() && in_array($name, ['vendor', 'tests', 'node_modules', 'build'], true));
        }
    )
);
foreach ($iterator as $file) {
    if ($file instanceof SplFileInfo && $file->isFile()) {
        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
}
sort($files);

$cronResponderComparesSafely = false;
foreach ($files as $candidate) {
    if (substr($candidate, -strlen('core/src/Retry/CronResponder.php')) === 'core/src/Retry/CronResponder.php') {
        $cronResponderComparesSafely = strpos((string) file_get_contents($root . '/' . $candidate), 'hash_equals(') !== false;
    }
}

$lines = static function (string $content): array {
    return preg_split('/\r\n|\n|\r/', $content) ?: [];
};

foreach ($files as $rel) {
    $content = (string) file_get_contents($root . '/' . $rel);
    $extension = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    $base = basename($rel);

    if ($extension === 'php') {
        foreach ($lines($content) as $i => $line) {
            $n = $i + 1;
            // 1. dangerous functions, matched as bare calls
            if (preg_match('/(?<![\w>:$])(eval|exec|shell_exec|system|passthru|proc_open|popen|base64_decode)\s*\(/', $line, $m) === 1) {
                $report(1, $rel . ':' . $n, 'forbidden function call: ' . $m[1] . '(');
            }
            // 2. HTTP only through the transport class
            if (substr($rel, -strlen('core/src/Http/CurlTransport.php')) !== 'core/src/Http/CurlTransport.php'
                && preg_match('/(?<![\w>:$])curl_[a-z_]+\s*\(|file_get_contents\s*\(\s*["\']https?:/', $line) === 1) {
                $report(2, $rel . ':' . $n, 'HTTP outside core/src/Http/CurlTransport.php: ' . trim($line));
            }
            // 5. SQL table names through the prefix
            if (preg_match('/\b(?:FROM|INTO|UPDATE|JOIN|TABLE(?:\s+IF\s+(?:NOT\s+)?EXISTS)?)\s+(?:`[A-Za-z]|(?:oc_|axitrace_)[a-z_]*\b)/', $line) === 1) {
                $report(5, $rel . ':' . $n, 'table name without DB_PREFIX: ' . trim($line));
            }
        }
        // 1. backtick shell operator (tokenizer: backticks inside strings are SQL identifiers)
        foreach (token_get_all($content) as $token) {
            if ($token === '`') {
                $report(1, $rel, 'backtick shell operator');
                break;
            }
        }
        // 4. GPL header
        if (strpos(implode("\n", array_slice($lines($content), 0, 5)), 'SPDX-License-Identifier: GPL-3.0-or-later') === false) {
            $report(4, $rel, 'missing the "SPDX-License-Identifier: GPL-3.0-or-later" header line');
        }
        // 6. the cron controller compares the token in constant time
        if ($base === 'cron.php' && strpos('/' . $rel, '/catalog/controller/') !== false && strpos($content, 'hash_equals(') === false) {
            $delegates = strpos($content, '->cron()') !== false && $cronResponderComparesSafely;
            if (!$delegates) {
                $report(6, $rel, 'cron controller without hash_equals() (directly or through the core CronResponder)');
            }
        }
    }

    // 3. hard-coded hosts
    if (in_array($extension, ['php', 'twig', 'js', 'json'], true)) {
        foreach ($lines($content) as $i => $line) {
            if (preg_match_all('#https?://([A-Za-z0-9.-]*[A-Za-z0-9])#', $line, $matches) > 0) {
                foreach ($matches[1] as $host) {
                    $host = strtolower($host);
                    if ($host !== 'axitrace.com' && $host !== 'stat.axitrace.com') {
                        $report(3, $rel . ':' . ($i + 1), 'hard-coded host ' . $host);
                    }
                }
            }
        }
    }

    // 7. long dashes in what merchants read
    if (strpos('/' . $rel, '/language/') !== false || $extension === 'twig' || $base === 'install.json' || $rel === 'README.md') {
        foreach ($lines($content) as $i => $line) {
            if (preg_match('/\xE2\x80[\x93\x94]|&[mn]dash;|&#(?:8211|8212|x201[34]);/', $line) === 1) {
                $report(7, $rel . ':' . ($i + 1), 'em/en dash (use a plain hyphen)');
            }
        }
    }

    if (!in_array($base, ['README.md', 'LICENSE', 'CHANGELOG.md'], true)) {
        foreach ($lines($content) as $i => $line) {
            // 8. English only
            if (preg_match('/\xC4[\x84\x85\x86\x87\x98\x99]|\xC5[\x81\x82\x83\x84\x9A\x9B\xB9\xBA\xBB\xBC]|\xC3[\x93\xB3]/', $line) === 1) {
                $report(8, $rel . ':' . ($i + 1), 'Polish letter (shipped text is English only)');
            }
            // 9. the SDK's Shopware adapter owns axitrace-config
            if (preg_match('/axitrace-config["\']/', $line) === 1) {
                $report(9, $rel . ':' . ($i + 1), 'element id axitrace-config without the -opencart infix');
            }
            // 10. no minified or obfuscated JS
            if ($extension === 'js' && strlen($line) > 400) {
                $report(10, $rel . ':' . ($i + 1), 'line over 400 characters (minified or obfuscated JS)');
            }
        }
    }
}

foreach ($violations as $violation) {
    echo $violation, "\n";
}
exit($violations === [] ? 0 : 1);
