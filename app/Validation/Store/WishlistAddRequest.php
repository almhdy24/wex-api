<?php

declare(strict_types=1);

namespace App\Validation\Store;

/** POST /wishlist {product_id} */
final class WishlistAddRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        return ['product_id' => $this->positiveInt($body, 'product_id', 'Store.product_id_invalid')];
    }
}
