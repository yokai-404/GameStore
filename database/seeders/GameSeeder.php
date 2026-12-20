<?php

namespace Database\Seeders;

use App\Models\Game;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use Illuminate\Database\Seeder;

class GameSeeder extends Seeder
{
    public const STARTING_CASH = 1_000_000; // 10 000 ₽ в копейках

    public function run(): void
    {
        $game = Game::create([
            'current_day' => 1,
            'stage' => 'kiosk',
            'owner_wallet' => 0,
            'starting_cash' => self::STARTING_CASH,
        ]);

        $store = Store::create([
            'game_id' => $game->id,
            'name' => 'Мой ларёк',
            'type' => 'kiosk',
            'cash' => self::STARTING_CASH,
            'opened_day' => 1,
        ]);

        // название, emoji, закупка ₽, продажа ₽, спрос шт/день, этап
        $catalog = [
            ['Хлеб', '🍞', 25, 40, 30, 'kiosk'],
            ['Молоко', '🥛', 60, 85, 20, 'kiosk'],
            ['Яйца (десяток)', '🥚', 80, 115, 15, 'kiosk'],
            ['Сахар, 1 кг', '🍬', 55, 75, 10, 'kiosk'],
            ['Гречка, 1 кг', '🌾', 70, 95, 10, 'kiosk'],
            ['Макароны', '🍝', 45, 65, 12, 'shop'],
            ['Масло подсолнечное', '🫒', 110, 150, 8, 'shop'],
            ['Сыр', '🧀', 220, 310, 6, 'shop'],
            ['Колбаса', '🥩', 250, 350, 6, 'shop'],
            ['Вода', '💧', 25, 40, 25, 'shop'],
        ];

        foreach ($catalog as [$name, $emoji, $purchase, $sale, $demand, $stage]) {
            $product = Product::create([
                'name' => $name,
                'emoji' => $emoji,
                'base_purchase_price' => $purchase * 100,
                'base_sale_price' => $sale * 100,
                'base_demand' => $demand,
                'unlock_stage' => $stage,
            ]);

            if ($stage === 'kiosk') {
                Stock::create([
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                    'quantity' => 0,
                    'purchase_price' => $product->base_purchase_price,
                    'sale_price' => $product->base_sale_price,
                ]);
            }
        }
    }
}
