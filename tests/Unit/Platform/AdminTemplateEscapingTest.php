<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Platform;

use PHPUnit\Framework\TestCase;

/**
 * OpenCart renders admin templates with Twig autoescape OFF (OC3 system/library/template/twig.php,
 * OC4 the same class): every output must escape itself, or a failure message, a status name or a
 * delivery log error carrying `<script>` runs in the merchant's admin. Allowed raw outputs: the
 * header, column_left and footer OpenCart renders, and JSON inside a script element encoded with
 * the HEX flags (no `</script>` breakout).
 *
 * @coversNothing
 */
final class AdminTemplateEscapingTest extends TestCase
{
    private const RAW_ALLOWED = ['header', 'column_left', 'footer'];
    private const SAFE_JSON = "|json_encode(constant('JSON_HEX_TAG') b-or constant('JSON_HEX_AMP') b-or constant('JSON_HEX_APOS') b-or constant('JSON_HEX_QUOT'))|raw";

    /**
     * @return array<string, array{string}>
     */
    public function templates(): array
    {
        return [
            'OpenCart 3' => [__DIR__ . '/../../../oc3/upload/admin/view/template/extension/analytics/axitrace.twig'],
            'OpenCart 4' => [__DIR__ . '/../../../oc4/admin/view/template/analytics/axitrace.twig'],
        ];
    }

    /**
     * @dataProvider templates
     */
    public function testEveryOutputIsEscapedForItsContext(string $path): void
    {
        $source = (string) file_get_contents($path);
        preg_match_all('/\{\{\s*(.*?)\s*\}\}/s', $source, $matches, PREG_OFFSET_CAPTURE);
        self::assertGreaterThan(50, count($matches[1]));

        foreach ($matches[1] as $match) {
            [$expression, $offset] = $match;
            $before = substr($source, 0, $offset);
            $inScript = strrpos($before, '<script') > (int) strrpos($before, '</script>');
            $inTag = strrpos($before, '<') > (int) strrpos($before, '>');

            if (in_array($expression, self::RAW_ALLOWED, true)) {
                continue;
            }
            if ($inScript) {
                self::assertStringEndsWith(self::SAFE_JSON, $expression, 'script data must be HEX-escaped JSON: ' . $expression);
                continue;
            }
            $expected = $inTag ? "|e('html_attr')" : '|e';
            self::assertStringEndsWith($expected, $expression, 'unescaped output: {{ ' . $expression . ' }}');
        }
    }

    /**
     * What the escaping filters do to a hostile failure message, as Twig's escaper defines them.
     */
    public function testAHostileMessageIsInertOnceEscaped(): void
    {
        $message = '<script>alert(1)</script>"onmouseover="x';

        self::assertStringNotContainsString('<script>', htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        self::assertStringNotContainsString('"', htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $json = (string) json_encode($message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        self::assertStringNotContainsString('</script>', $json);
    }

    /**
     * @return array<string, array{string}>
     */
    public function controllers(): array
    {
        return [
            'OpenCart 3' => [__DIR__ . '/../../../oc3/upload/admin/controller/extension/analytics/axitrace.php'],
            'OpenCart 4' => [__DIR__ . '/../../../oc4/admin/controller/analytics/axitrace.php'],
        ];
    }

    /**
     * Url::link() already returns `&amp;`: escaped once more by the template, the settings form posted
     * `&amp;user_token=` and OpenCart 3 logged the merchant out on Save (T21 E2E). Every link the
     * controller builds goes through plainLink(), which decodes it.
     *
     * @dataProvider controllers
     */
    public function testLinksReachTheTemplateDecodedOnce(string $path): void
    {
        $source = (string) file_get_contents($path);
        self::assertSame(1, substr_count($source, '$this->url->link('), 'only plainLink() may call Url::link()');
        self::assertMatchesRegularExpression('/function plainLink\([^)]*\)[^{]*\{\s*return html_entity_decode\(\$this->url->link\(/', $source);
    }
}
