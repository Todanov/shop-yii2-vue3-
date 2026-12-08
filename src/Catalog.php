<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class Catalog
{
    /** @var array<string, mixed> */
    private array $data;

    /** @var array<int, array<string, mixed>> */
    private array $productsById = [];

    /** @var array<string, array<string, mixed>> */
    private array $categoriesById = [];

    public function __construct(string $path)
    {
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException("Не удалось прочитать каталог: {$path}");
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException("Каталог {$path} содержит невалидный JSON");
        }
        $this->data = $data;

        foreach ($data['products'] as $product) {
            $this->productsById[$product['id']] = $product;
        }
        foreach ($data['categories'] as $category) {
            $this->categoriesById[$category['id']] = $category;
        }
    }

    /** @return array<string, mixed>|null */
    public function product(int $id): ?array
    {
        return $this->productsById[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function promo(string $code): ?array
    {
        foreach ($this->data['promocodes'] as $promo) {
            if (strcasecmp($promo['code'], $code) === 0) {
                return $promo;
            }
        }

        return null;
    }

    /**
     * Максимальная скидка среди категорий товара (и их предков),
     * действующая на дату $today. Скидки не суммируются.
     * Скрытая категория отключает акцию для себя и всего своего поддерева.
     */
    public function categoryDiscountPercent(array $product, \DateTimeImmutable $today): int
    {
        $best = 0;
        foreach ($product['category_ids'] as $categoryId) {
            foreach ($this->activeDiscountsForChain((string) $categoryId, $today) as $percent) {
                $best = max($best, $percent);
            }
        }

        return $best;
    }

    /** @return list<int> */
    private function activeDiscountsForChain(string $categoryId, \DateTimeImmutable $today): array
    {
        $chain = [];
        $current = $categoryId;
        while ($current !== null) {
            $category = $this->categoriesById[$current] ?? null;
            if ($category === null) {
                return [];
            }
            $chain[] = $current;
            if ($category['hidden']) {
                return [];
            }
            $current = $category['parent_id'];
        }

        $percents = [];
        foreach ($this->data['category_discounts'] as $discount) {
            if (!in_array($discount['category_id'], $chain, true)) {
                continue;
            }
            if ($this->isDateInRange($today, $discount['from'], $discount['to'])) {
                $percents[] = (int) $discount['percent'];
            }
        }

        return $percents;
    }

    private function isDateInRange(\DateTimeImmutable $today, string $from, string $to): bool
    {
        $day = $today->setTime(0, 0);
        $fromDate = new \DateTimeImmutable($from, $today->getTimezone());
        $toDate = new \DateTimeImmutable($to, $today->getTimezone());

        return $day >= $fromDate && $day <= $toDate;
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return [
            'sellers' => $this->data['sellers'],
            'gift' => $this->data['gift'],
            'delivery' => $this->data['delivery'],
        ];
    }
}
