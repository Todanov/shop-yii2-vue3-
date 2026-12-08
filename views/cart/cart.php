<?php

declare(strict_types=1);

/** @var yii\web\View $this */

$catalog = json_decode(
    file_get_contents(\Yii::getAlias('@app/data/catalog.json')),
    true,
);

$this->title = 'Корзина';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Корзина — магазин спортивного питания</title>
    <script src="https://unpkg.com/vue@3/dist/vue.global.prod.js"></script>
    <style>
        * { box-sizing: border-box; }
        body { font-family: system-ui, sans-serif; margin: 0; background: #f4f5f7; color: #222; }
        main { max-width: 960px; margin: 0 auto; padding: 24px; display: grid; grid-template-columns: 1fr 380px; gap: 24px; align-items: start; }
        h1 { grid-column: 1 / -1; margin: 0; font-size: 22px; }
        section { background: #fff; border-radius: 10px; padding: 16px; }
        .product { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid #eee; gap: 8px; }
        .product:last-child { border-bottom: 0; }
        .product small { color: #777; display: block; }
        button { cursor: pointer; border: 0; border-radius: 6px; padding: 6px 12px; background: #2f6fed; color: #fff; }
        button.secondary { background: #e4e8ef; color: #222; }
        .row { display: flex; gap: 8px; margin: 8px 0; align-items: center; }
        .row input, .row select { flex: 1; padding: 6px 8px; border: 1px solid #ccc; border-radius: 6px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        td, th { text-align: left; padding: 4px 6px; border-bottom: 1px solid #eee; }
        td:last-child, th:last-child { text-align: right; }
        .total { font-size: 18px; font-weight: 600; margin-top: 12px; display: flex; justify-content: space-between; }
        .gift { background: #eef9ee; border-radius: 6px; padding: 8px; margin: 8px 0; }
        .error { color: #b3261e; font-size: 13px; margin: 8px 0; }
        .muted { color: #777; font-size: 13px; }
        @media (max-width: 800px) { main { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<main id="app">
    <h1>Магазин спортивного питания и мерча</h1>

    <section>
        <h2>Каталог</h2>
        <div v-for="p in catalog.products" :key="p.id" class="product">
            <div>
                {{ p.name }}
                <small>{{ price(p.price) }} ₽ · продавец: {{ sellerName(p.seller_id) }}</small>
            </div>
            <button @click="add(p)">В корзину</button>
        </div>
    </section>

    <section>
        <h2>Корзина</h2>
        <p v-if="!cart.length" class="muted">Корзина пуста — добавьте товары из каталога.</p>

        <div v-for="row in cart" :key="row.id" class="row">
            <span style="flex:2">{{ row.name }}</span>
            <button class="secondary" @click="changeQty(row, -1)">−</button>
            <span>{{ row.qty }}</span>
            <button class="secondary" @click="changeQty(row, 1)">+</button>
            <button class="secondary" @click="remove(row)">×</button>
        </div>

        <div class="row">
            <label><input type="checkbox" v-model="registered"> Я зарегистрирован (−5%)</label>
        </div>
        <div class="row">
            <input v-model.trim="promocode" placeholder="Промокод (например WELCOME10)">
        </div>
        <div class="row">
            <select v-model="delivery">
                <option value="standard">Обычная доставка</option>
                <option value="express">Экспресс-доставка</option>
            </select>
        </div>

        <button :disabled="!cart.length || loading" @click="calculate" style="width:100%">
            {{ loading ? 'Считаем…' : 'Рассчитать' }}
        </button>
        <p v-if="error" class="error">{{ error }}</p>

        <template v-if="result">
            <h2 style="margin-top:16px">Расчёт</h2>
            <table>
                <tr><th>Товар</th><th>Кол-во</th><th>Скидка</th><th>Сумма</th></tr>
                <tr v-for="i in result.items" :key="i.product_id">
                    <td>{{ i.name }}</td>
                    <td>{{ i.qty }}</td>
                    <td>
                        <template v-if="i.category_discount_percent">акция {{ i.category_discount_percent }}% </template>
                        <template v-if="i.registered_discount_percent">+5% </template>
                        <template v-if="i.promocode_discount_percent">промокод {{ i.promocode_discount_percent }}%</template>
                        <span v-if="!i.category_discount_percent && !i.registered_discount_percent && !i.promocode_discount_percent" class="muted">—</span>
                    </td>
                    <td>{{ price(i.line_total) }} ₽</td>
                </tr>
            </table>

            <div v-if="result.gift" class="gift">🎁 Подарок: {{ result.gift.name }} × {{ result.gift.qty }} — 0 ₽</div>

            <p class="muted" style="margin:8px 0 0">
                Доставка ({{ result.delivery.type === 'express' ? 'экспресс' : 'обычная' }}):
                {{ result.delivery.free ? 'бесплатно' : price(result.delivery.price) + ' ₽' }}
            </p>
            <div class="total"><span>Итого</span><span>{{ price(result.total) }} ₽</span></div>

            <h2 style="margin-top:16px">Оплата</h2>
            <table>
                <tr v-for="p in result.payments" :key="p.seller_id">
                    <td>{{ p.seller_name }}</td>
                    <td class="muted">товары {{ price(p.goods_amount) }} ₽<span v-if="p.delivery_amount"> + доставка {{ price(p.delivery_amount) }} ₽</span></td>
                    <td>{{ price(p.amount) }} ₽</td>
                </tr>
            </table>
        </template>
    </section>
</main>

<script>
const catalog = <?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

Vue.createApp({
    data() {
        return {
            catalog,
            cart: [],
            registered: false,
            promocode: '',
            delivery: 'standard',
            loading: false,
            error: '',
            result: null,
        };
    },
    methods: {
        price(n) { return Number(n).toLocaleString('ru-RU'); },
        sellerName(id) { return this.catalog.sellers.find(s => s.id === id)?.name ?? id; },
        add(p) {
            const row = this.cart.find(r => r.id === p.id);
            if (row) row.qty++;
            else this.cart.push({ id: p.id, name: p.name, qty: 1 });
            this.result = null;
        },
        changeQty(row, delta) {
            row.qty += delta;
            if (row.qty <= 0) this.remove(row);
            this.result = null;
        },
        remove(row) { this.cart = this.cart.filter(r => r.id !== row.id); this.result = null; },
        async calculate() {
            this.loading = true;
            this.error = '';
            this.result = null;
            try {
                const res = await fetch('/api/cart/calculate', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        customer_id: this.registered ? 1 : null,
                        promocode: this.promocode || null,
                        delivery: this.delivery,
                        items: this.cart.map(r => ({ product_id: r.id, qty: r.qty })),
                    }),
                });
                const data = await res.json();
                if (!res.ok) {
                    this.error = data.fields
                        ? Object.values(data.fields).join(' ')
                        : 'Не удалось рассчитать корзину';
                } else {
                    this.result = data;
                }
            } catch {
                this.error = 'Сервер недоступен';
            } finally {
                this.loading = false;
            }
        },
    },
}).mount('#app');
</script>
</body>
</html>
