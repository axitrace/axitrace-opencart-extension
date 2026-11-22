<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Cost;

use Axitrace\OpenCart\Core\Cost\CostFormRenderer;
use Axitrace\OpenCart\Core\Cost\CostInput;
use Axitrace\OpenCart\Core\Cost\ProductCostRepository;
use Axitrace\OpenCart\Core\Cost\UnitCostResolver;
use Axitrace\OpenCart\Core\Purchase\OrderLine;
use Axitrace\OpenCart\Tests\Support\EchoTranslator;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\SqliteDb;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Cost\ProductCostRepository
 * @covers \Axitrace\OpenCart\Core\Cost\UnitCostResolver
 * @covers \Axitrace\OpenCart\Core\Cost\CostInput
 * @covers \Axitrace\OpenCart\Core\Cost\CostFormRenderer
 */
final class CostTest extends TestCase
{
    public function testSaveStoresProductAndOptionRowsAndReplacesThem(): void
    {
        $costs = new ProductCostRepository(SqliteDb::withSchema());

        $costs->save(42, 12.5, [40 => 2.0, 31 => 0.0]);
        self::assertSame([0 => 12.5, 40 => 2.0], $costs->forProduct(42), 'a zero adjustment is not stored');

        $costs->save(42, null, [40 => -1.5]);
        self::assertSame([40 => -1.5], $costs->forProduct(42));

        $costs->delete(42);
        self::assertSame([], $costs->forProduct(42));
        self::assertSame([], $costs->forProducts([]));
    }

    public function testAFailedSaveKeepsTheCostsTheProductHad(): void
    {
        $db = SqliteDb::withSchema();
        $costs = new ProductCostRepository($db);
        $costs->save(42, 12.5, [40 => 2.0]);
        $db->failOn = 'REPLACE INTO `oc_axitrace_product_cost`';

        try {
            $costs->save(42, 9.0, []);
            self::fail('the write fails');
        } catch (\Exception $e) {
            self::assertSame([0 => 12.5, 40 => 2.0], $costs->forProduct(42));
        }
    }

    public function testTheErrorAlertIsEscaped(): void
    {
        $html = (new CostFormRenderer(new EchoTranslator()))->renderError('<script>alert(1)</script>', CostFormRenderer::BOOTSTRAP_5);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('id="axitrace-cost-card-error"', $html);
        self::assertSame(1, substr_count(CostFormRenderer::inject('<form></form>', $html), 'axitrace-cost-card-error'));
    }

    public function testUnitCostInASecondCurrency(): void
    {
        $line = new OrderLine(1, 42, 'M', 'Chair', 1, 100.0, 0.0, [40]);
        $resolver = new UnitCostResolver();

        self::assertSame(17.4, $resolver->unitCost($line, [0 => 12.5, 40 => 2.0], 1.2));
        self::assertNull($resolver->unitCost($line, [40 => 2.0], 1.2), 'no product-level cost: no cost at all');
        self::assertNull($resolver->unitCost($line, [0 => 0.0], 1.0));
        self::assertNull($resolver->unitCost($line, [0 => 1.0, 40 => -3.0], 1.0), 'negative result');
    }

    public function testCapturedOptionOrderGetsItsAdjustment(): void
    {
        $line = OcFixtures::order('4.1.0.4', 'f-two-option-values')->lines()[0];

        self::assertSame(14.5, (new UnitCostResolver())->unitCost($line, [0 => 12.5, 40 => 2.0, 99 => 50.0], 1.0));
    }

    public function testInputValidation(): void
    {
        $ok = CostInput::fromPost([CostInput::FIELD => ['product' => '12,50', 'option' => ['40' => '+2', '31' => '', '32' => '-1.25']]]);
        self::assertTrue($ok->isPresent());
        self::assertTrue($ok->isValid());
        self::assertSame(12.5, $ok->productCost());
        self::assertSame([40 => 2.0, 32 => -1.25], $ok->adjustments());

        $bad = CostInput::fromPost([CostInput::FIELD => ['product' => '-1', 'option' => ['40' => 'abc', 'x' => '1']]]);
        self::assertSame([CostInput::ERROR_PRODUCT_COST, CostInput::ERROR_ADJUSTMENT], $bad->errors());

        self::assertFalse(CostInput::fromPost(['name' => 'x'])->isPresent(), 'another admin tool saved the product');
        self::assertNull(CostInput::fromPost([CostInput::FIELD => ['product' => '']])->productCost());
    }

    /**
     * @return array<string, array{string, int}>
     */
    public function forms(): array
    {
        return ['3.0.3.8' => ['3.0.3.8', CostFormRenderer::BOOTSTRAP_3], '4.1.0.4' => ['4.1.0.4', CostFormRenderer::BOOTSTRAP_5]];
    }

    /**
     * @dataProvider forms
     */
    public function testTheCardGoesInsideTheProductFormOnTheCapturedMarkup(string $tag, int $bootstrap): void
    {
        $html = (string) file_get_contents(__DIR__ . '/../../fixtures/oc/' . $tag . '/admin-product-form.html');
        $card = (new CostFormRenderer(new EchoTranslator()))->render([['id' => 40, 'label' => 'Select: Blue <b>']], [0 => 12.5, 40 => 2.0], $bootstrap);

        $page = CostFormRenderer::inject($html, $card);

        self::assertSame(1, substr_count($page, 'id="' . CostFormRenderer::CARD_ID . '"'));
        $form = strpos($page, 'id="form-product"');
        $cardAt = strpos($page, CostFormRenderer::CARD_ID);
        self::assertNotFalse($form);
        self::assertGreaterThan($form, $cardAt);
        self::assertLessThan(strripos($page, '</form>'), $cardAt);
        self::assertStringContainsString('name="axitrace_cost[product]" id="axitrace-cost-product" value="12.5"', $page);
        self::assertStringContainsString('name="axitrace_cost[option][40]"', $page);
        self::assertStringContainsString('Select: Blue &lt;b&gt;', $page, 'labels are escaped');
        self::assertSame($page, CostFormRenderer::inject($page, $card), 'idempotent');
    }
}
