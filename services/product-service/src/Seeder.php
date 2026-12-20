<?php

declare(strict_types=1);

namespace KedaiMikro\Product;

use KedaiMikro\Product\Domain\Product;
use KedaiMikro\Product\Domain\ProductRepository;

/** Demo catalogue for a small Malaysian online shop. Only runs on an empty table. */
final class Seeder
{
    public static function run(ProductRepository $products): int
    {
        if ($products->all() !== []) {
            return 0;
        }
        $items = [
            ['KOPI-250', 'Kopi Kampung 250g', 'Robusta beans, slow-roasted with butter and sugar.', 1890, 40],
            ['TEH-TARIK', 'Teh Tarik Premix (15 sachets)', 'Creamy 3-in-1 pulled tea, ready in seconds.', 1450, 25],
            ['SAMBAL-200', 'Sambal Bilis 200g', 'Small-batch anchovy sambal, medium heat.', 1200, 12],
            ['KUIH-BANGKIT', 'Kuih Bangkit Tin', 'Melt-in-the-mouth coconut cookies, 50 pieces.', 2800, 8],
            ['DODOL-DURIAN', 'Dodol Durian 500g', 'Seasonal Musang King dodol. Limited stock.', 3500, 2],
            ['MADU-KELULUT', 'Madu Kelulut 330ml', 'Raw stingless-bee honey from Pahang.', 6500, 0],
        ];
        foreach ($items as [$sku, $name, $description, $price, $stock]) {
            $products->add(Product::create($sku, $name, $description, $price, $stock));
        }

        return count($items);
    }
}
