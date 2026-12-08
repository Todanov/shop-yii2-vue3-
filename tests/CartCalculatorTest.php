<?php

declare(strict_types=1);

namespace App\Tests;

use App\CartCalculator;
use App\Catalog;
use App\ValidationException;
use PHPUnit\Framework\TestCase;

final class CartCalculatorTest extends TestCase
{
    private const CATALOG = __DIR__ . '/../data/catalog.json';

    private function calculator(): CartCalculator
    {
        return new CartCalculator(new Catalog(self::CATALOG));
    }

    private function date(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('Europe/Moscow'));
    }

    /** @param list<array{product_id: int, qty: int}> $items */
    private function request(array $items, array $extra = []): array
    {
        return array_merge(['items' => $items], $extra);
    }

    public function testCartWithoutDiscounts(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 6, 'qty' => 1]]), // шейкер 590 ₽, мерч без акций
            $this->date('2026-12-08'),
        );

        self::assertSame(590, $result['items'][0]['line_total']);
        self::assertSame(590, $result['order_sum']);
        self::assertNull($result['gift']);
        self::assertSame(350, $result['delivery']['price']);
        self::assertSame(940, $result['total']);
    }

    public function testActiveCategoryDiscount(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 4, 'qty' => 1]]), // мультивитамины 1290 ₽, витамины −20%
            $this->date('2026-12-08'),
        );

        self::assertSame(20, $result['items'][0]['category_discount_percent']);
        self::assertSame(258, $result['items'][0]['category_discount_amount']);
        self::assertSame(1032, $result['items'][0]['line_total']);
    }

    public function testDiscountAppliesToNestedCategoryViaParent(): void
    {
        // В декабре у сывороточного протеина своя акция истекла,
        // но действует акция родителя «Протеин» −10%.
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 1, 'qty' => 1]]),
            $this->date('2026-12-08'),
        );
        self::assertSame(10, $result['items'][0]['category_discount_percent']);
        self::assertSame(3141, $result['items'][0]['line_total']);

        // В июне действует собственная акция вложенной категории −15%.
        $june = $this->calculator()->calculate(
            $this->request([['product_id' => 1, 'qty' => 1]]),
            $this->date('2026-06-15'),
        );
        self::assertSame(15, $june['items'][0]['category_discount_percent']);
        self::assertSame(2967, $june['items'][0]['line_total']); // 3490 * 0.85 = 2966.5 → 2967
    }

    public function testHiddenCategoryDisablesItsDiscount(): void
    {
        // Худи лежит в скрытой категории «Распродажа» (−50%), скидка не действует.
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 8, 'qty' => 1]]),
            $this->date('2026-12-08'),
        );

        self::assertSame(0, $result['items'][0]['category_discount_percent']);
        self::assertSame(3490, $result['items'][0]['line_total']);
    }

    public function testDiscountsOfSeveralCategoriesDoNotSum(): void
    {
        // Коллаген в «Протеине» (−10%) и «Витаминах» (−20%): берётся максимум, не сумма.
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 10, 'qty' => 1]]),
            $this->date('2026-12-08'),
        );

        self::assertSame(20, $result['items'][0]['category_discount_percent']);
        self::assertSame(1272, $result['items'][0]['line_total']);
    }

    public function testRegisteredCustomerGetsFivePercentAfterCategoryDiscount(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 4, 'qty' => 1]], ['customer_id' => 42]),
            $this->date('2026-12-08'),
        );

        // 1290 → −20% → 1032 → −5% → 980.4 → 980
        self::assertSame(5, $result['items'][0]['registered_discount_percent']);
        self::assertSame(980, $result['items'][0]['line_total']);
    }

    public function testPromocodeAppliesAfterOtherDiscounts(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 4, 'qty' => 1]], ['promocode' => 'WELCOME10']),
            $this->date('2026-12-08'),
        );

        // 1290 → −20% → 1032 → −10% промокод → 928.8 → 929
        self::assertSame(10, $result['items'][0]['promocode_discount_percent']);
        self::assertSame(103, $result['items'][0]['promocode_discount_amount']);
        self::assertSame(929, $result['items'][0]['line_total']);
        self::assertSame('WELCOME10', $result['promocode']['code']);
    }

    public function testPromocodeWithMinOrderSumFailsBelowThreshold(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 4, 'qty' => 1]], ['promocode' => 'BIGORDER']), // нужно 10000 ₽, есть 1032
            $this->date('2026-12-08'),
        );
    }

    public function testPromocodeWithMinOrderSumAppliesAtThreshold(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([['product_id' => 8, 'qty' => 3]], ['promocode' => 'BIGORDER']), // 10470 ₽ ≥ 10000
            $this->date('2026-12-08'),
        );

        self::assertSame(8899, $result['items'][0]['line_total']); // 10470 * 0.85 = 8899.5 → 8899
        self::assertSame(8899, $result['total']);
        self::assertSame(0, $result['delivery']['price']); // 10470 ≥ 5000
    }

    public function testExpiredPromocodeRejected(): void
    {
        try {
            $this->calculator()->calculate(
                $this->request([['product_id' => 6, 'qty' => 1]], ['promocode' => 'SUMMER']),
                $this->date('2026-12-08'),
            );
            self::fail('Ожидалось исключение ValidationException');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('promocode', $e->errors());
        }
    }

    public function testFuturePromocodeRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 6, 'qty' => 1]], ['promocode' => 'NEWYEAR']),
            $this->date('2026-12-08'),
        );
    }

    public function testGiftAndFreeDeliveryFromThreshold(): void
    {
        // order_sum 5003 ₽ ≥ 5000: подарок и бесплатная обычная доставка.
        $result = $this->calculator()->calculate(
            $this->request([
                ['product_id' => 1, 'qty' => 1],  // 3490 → −10% → 3141
                ['product_id' => 6, 'qty' => 1],  // 590
                ['product_id' => 10, 'qty' => 1], // 1590 → −20% → 1272
            ]),
            $this->date('2026-12-08'),
        );

        self::assertSame(5003, $result['order_sum']);
        self::assertNotNull($result['gift']);
        self::assertSame(3, $result['gift']['product_id']); // протеиновый батончик
        self::assertSame(0, $result['gift']['price']);
        self::assertTrue($result['delivery']['free']);
        self::assertSame(0, $result['delivery']['price']);
        self::assertSame(5003, $result['total']);
    }

    public function testJustBelowThresholdNoGiftPaidDelivery(): void
    {
        // order_sum 4992 ₽ < 5000: подарка нет, доставка платная.
        $result = $this->calculator()->calculate(
            $this->request([
                ['product_id' => 4, 'qty' => 1], // 1032
                ['product_id' => 5, 'qty' => 5], // 990*5=4950 → −20% → 3960
            ]),
            $this->date('2026-12-08'),
        );

        self::assertSame(4992, $result['order_sum']);
        self::assertNull($result['gift']);
        self::assertFalse($result['delivery']['free']);
        self::assertSame(350, $result['delivery']['price']);
        self::assertSame(5342, $result['total']);
    }

    public function testExpressDeliveryIsNeverFree(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([
                ['product_id' => 1, 'qty' => 1],
                ['product_id' => 6, 'qty' => 1],
                ['product_id' => 10, 'qty' => 1],
            ], ['delivery' => 'express']),
            $this->date('2026-12-08'),
        );

        self::assertSame(990, $result['delivery']['price']);
        self::assertSame(5993, $result['total']);
    }

    public function testPaymentsSplitBetweenTwoSellers(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([
                ['product_id' => 1, 'qty' => 1],  // sport: 3141
                ['product_id' => 6, 'qty' => 1],  // merch: 590
                ['product_id' => 7, 'qty' => 1],  // merch: 1490
            ]),
            $this->date('2026-12-08'),
        );

        self::assertSame(5221, $result['total']);
        $bySeller = array_column($result['payments'], 'amount', 'seller_id');
        self::assertSame(3141, $bySeller['sport']);
        self::assertSame(2080, $bySeller['merch']);
        self::assertSame($result['total'], array_sum($bySeller));
    }

    public function testDeliveryAssignedToBiggerSellerAndPaymentsSumToTotal(): void
    {
        $result = $this->calculator()->calculate(
            $this->request([
                ['product_id' => 3, 'qty' => 1], // sport: 171
                ['product_id' => 8, 'qty' => 1], // merch: 3490
            ]),
            $this->date('2026-12-08'),
        );

        // total 4011: доли 187.3 / 3823.7 → округление, остаток у перевозчика (merch)
        self::assertSame(4011, $result['total']);
        $payments = array_column($result['payments'], null, 'seller_id');
        self::assertSame(187, $payments['sport']['amount']);
        self::assertSame(3824, $payments['merch']['amount']);
        self::assertSame(350, $payments['merch']['delivery_amount']);
        self::assertSame(0, $payments['sport']['delivery_amount']);
        self::assertSame($result['total'], $payments['sport']['amount'] + $payments['merch']['amount']);
    }

    public function testUnknownProductRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 999, 'qty' => 1]]),
            $this->date('2026-12-08'),
        );
    }

    public function testInvalidQtyRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 6, 'qty' => 0]]),
            $this->date('2026-12-08'),
        );
    }

    public function testEmptyCartRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate($this->request([]), $this->date('2026-12-08'));
    }

    public function testUnknownDeliveryTypeRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 6, 'qty' => 1]], ['delivery' => 'teleport']),
            $this->date('2026-12-08'),
        );
    }

    public function testUnknownPromocodeRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->calculator()->calculate(
            $this->request([['product_id' => 6, 'qty' => 1]], ['promocode' => 'NOPE10']),
            $this->date('2026-12-08'),
        );
    }
}
