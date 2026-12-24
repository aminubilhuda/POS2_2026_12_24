<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;

class StockService
{
    public function adjustStock(
        Product $product,
        int $deltaQty,
        string $type,
        User $user,
        ?string $reference = null,
        ?string $note = null
    ): StockMovement {
        $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $newStock = $locked->stock + $deltaQty;
        $locked->stock = $newStock;
        $locked->save();

        $product->stock = $newStock;

        return StockMovement::create([
            'product_id' => $locked->id,
            'type' => $type,
            'qty' => $deltaQty,
            'stock_after' => $newStock,
            'reference' => $reference,
            'note' => $note,
            'user_id' => $user->id,
        ]);
    }
}
