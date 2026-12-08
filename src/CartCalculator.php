<?php

declare(strict_types=1);

namespace App;

/**
 * Порядок применения скидок (мультипликативно):
 *   1. акция категории (максимальная из применимых, без суммирования),
 *   2. −5% зарегистрированному покупателю,
 *   3. промокод.
 * «Сумма заказа» для минимальной суммы промокода, подарка и бесплатной
 * доставки — сумма после скидок 1–2, до применения промокода.
 * Оплата делится на два платежа пропорционально сумме товаров каждого
 * продавца; стоимость доставки относится на платёж продавца с большей
 * суммой (при равенстве — первого в конфиге); ошибки округления в рублях
 * тоже достаются ему, чтобы платежи сходились с итогом.
 */
final class CartCalculator
{
    private const REGISTERED_DISCOUNT_PERCENT = 5;

    public function __construct(private Catalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function calculate(array $request, \DateTimeImmutable $today): array
    {
        $items = $this->validateItems($request['items'] ?? null);
        $deliveryType = $this->validateDelivery($request['delivery'] ?? 'standard');
        $registered = isset($request['customer_id']) && (int) $request['customer_id'] > 0;
        $promo = $this->resolvePromo(isset($request['promocode']) ? (string) $request['promocode'] : null);

        $lines = [];
        foreach ($items as $position => $item) {
            $product = $this->catalog->product((int) $item['product_id']);
            if ($product === null) {
                throw new ValidationException(["items[{$position}].product_id" => "Товар {$item['product_id']} не найден"]);
            }

            $qty = (int) $item['qty'];
            $gross = $product['price'] * $qty;

            $categoryPercent = $this->catalog->categoryDiscountPercent($product, $today);
            $afterCategory = $this->rub($gross * (100 - $categoryPercent) / 100);

            $registeredPercent = $registered ? self::REGISTERED_DISCOUNT_PERCENT : 0;
            $afterRegistered = $this->rub($afterCategory * (100 - $registeredPercent) / 100);

            $lines[] = [
                'product_id' => $product['id'],
                'name' => $product['name'],
                'seller_id' => $product['seller_id'],
                'qty' => $qty,
                'unit_price' => $product['price'],
                'line_gross' => $gross,
                'category_discount_percent' => $categoryPercent,
                'category_discount_amount' => $gross - $afterCategory,
                'registered_discount_percent' => $registeredPercent,
                'registered_discount_amount' => $afterCategory - $afterRegistered,
                'line_total' => $afterRegistered,
            ];
        }

        // База для промокода, подарка и доставки — после скидок категории и регистрации.
        $orderSum = array_sum(array_column($lines, 'line_total'));

        $promoPercent = 0;
        if ($promo !== null) {
            $this->assertPromoApplicable($promo, $orderSum, $today);
            $promoPercent = (int) $promo['percent'];
        }

        $promoDiscountTotal = 0;
        foreach ($lines as $i => $line) {
            $amount = $this->rub($line['line_total'] * $promoPercent / 100);
            $lines[$i]['promocode_discount_percent'] = $promoPercent;
            $lines[$i]['promocode_discount_amount'] = $amount;
            $lines[$i]['line_total'] -= $amount;
            $promoDiscountTotal += $amount;
        }

        $goodsTotal = array_sum(array_column($lines, 'line_total'));

        $config = $this->catalog->config();
        $gift = $config['gift'];
        $giftLine = null;
        if ($orderSum >= $gift['threshold']) {
            $giftProduct = $this->catalog->product((int) $gift['product_id']);
            if ($giftProduct === null) {
                throw new \LogicException("Подарочный товар {$gift['product_id']} не найден в каталоге");
            }
            $giftLine = [
                'product_id' => $giftProduct['id'],
                'name' => $giftProduct['name'],
                'qty' => (int) $gift['qty'],
                'price' => 0,
            ];
        }

        $deliveryPrice = $deliveryType === 'express'
            ? (int) $config['delivery']['express_price']
            : ($orderSum >= $config['delivery']['free_threshold'] ? 0 : (int) $config['delivery']['standard_price']);

        $total = $goodsTotal + $deliveryPrice;
        $payments = $this->splitPayments($lines, $deliveryPrice, $total, $config['sellers']);

        return [
            'date' => $today->setTime(0, 0)->format('Y-m-d'),
            'customer' => ['registered' => $registered],
            'items' => $lines,
            'gift' => $giftLine,
            'promocode' => $promo !== null
                ? ['code' => $promo['code'], 'percent' => (int) $promo['percent']]
                : null,
            'order_sum' => $orderSum,
            'goods_total' => $goodsTotal,
            'promocode_discount_total' => $promoDiscountTotal,
            'delivery' => [
                'type' => $deliveryType,
                'price' => $deliveryPrice,
                'free' => $deliveryPrice === 0,
            ],
            'total' => $total,
            'payments' => $payments,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $sellers
     * @return list<array<string, mixed>>
     */
    private function splitPayments(array $lines, int $deliveryPrice, int $total, array $sellers): array
    {
        $bySeller = [];
        foreach ($sellers as $seller) {
            $bySeller[$seller['id']] = 0;
        }
        foreach ($lines as $line) {
            $bySeller[$line['seller_id']] += $line['line_total'];
        }

        $goodsTotal = array_sum($bySeller);
        $carrierId = $sellers[0]['id'];
        foreach ($sellers as $seller) {
            if ($bySeller[$seller['id']] > $bySeller[$carrierId]) {
                $carrierId = $seller['id'];
            }
        }

        // Остальные продавцы получают округлённую долю от итога, перевозчик — остаток,
        // чтобы сумма платежей всегда сходилась с итогом заказа.
        $amounts = [];
        $othersSum = 0;
        foreach ($sellers as $seller) {
            if ($seller['id'] === $carrierId) {
                continue;
            }
            $amount = $goodsTotal > 0
                ? (int) round($total * $bySeller[$seller['id']] / $goodsTotal)
                : 0;
            $amounts[$seller['id']] = $amount;
            $othersSum += $amount;
        }
        $amounts[$carrierId] = $total - $othersSum;

        $payments = [];
        foreach ($sellers as $seller) {
            $payments[] = [
                'seller_id' => $seller['id'],
                'seller_name' => $seller['name'],
                'goods_amount' => $bySeller[$seller['id']],
                'delivery_amount' => $seller['id'] === $carrierId ? $deliveryPrice : 0,
                'amount' => $amounts[$seller['id']],
            ];
        }

        return $payments;
    }

    /** @return list<array{product_id: int, qty: int}> */
    private function validateItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw new ValidationException(['items' => 'Корзина пуста или отсутствует']);
        }

        $result = [];
        foreach ($items as $position => $item) {
            if (!is_array($item) || !isset($item['product_id']) || !isset($item['qty'])) {
                throw new ValidationException(["items[{$position}]" => 'Нужны поля product_id и qty']);
            }
            $qty = filter_var($item['qty'], FILTER_VALIDATE_INT);
            if ($qty === false || $qty < 1) {
                throw new ValidationException(["items[{$position}].qty" => 'Количество должно быть целым числом от 1']);
            }
            $result[] = ['product_id' => (int) $item['product_id'], 'qty' => $qty];
        }

        return $result;
    }

    private function validateDelivery(mixed $delivery): string
    {
        $delivery = (string) $delivery;
        if (!in_array($delivery, ['standard', 'express'], true)) {
            throw new ValidationException(['delivery' => 'Тип доставки: standard или express']);
        }

        return $delivery;
    }

    /** @return array<string, mixed>|null */
    private function resolvePromo(?string $code): ?array
    {
        if ($code === null || trim($code) === '') {
            return null;
        }
        $promo = $this->catalog->promo($code);
        if ($promo === null) {
            throw new ValidationException(['promocode' => "Промокод «{$code}» не найден"]);
        }

        return $promo;
    }

    /** @param array<string, mixed> $promo */
    private function assertPromoApplicable(array $promo, int $orderSum, \DateTimeImmutable $today): void
    {
        $day = $today->setTime(0, 0);
        $from = new \DateTimeImmutable($promo['from'], $today->getTimezone());
        $to = new \DateTimeImmutable($promo['to'], $today->getTimezone());
        if ($day < $from || $day > $to) {
            throw new ValidationException(['promocode' => "Промокод «{$promo['code']}» недействителен на {$day->format('d.m.Y')}"]);
        }
        if ($orderSum < (int) $promo['min_order_sum']) {
            throw new ValidationException([
                'promocode' => "Промокод «{$promo['code']}» действует от {$promo['min_order_sum']} ₽, а сумма заказа {$orderSum} ₽",
            ]);
        }
    }

    private function rub(float $amount): int
    {
        return (int) round($amount);
    }
}
