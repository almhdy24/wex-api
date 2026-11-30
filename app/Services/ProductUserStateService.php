<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductAlertModel;
use App\Models\ProductModel;
use App\Models\UserModel;
use App\Models\WishlistItemModel;

/**
 * Per-customer state of one product for the product screen: is it on the wishlist, is there an alert.
 * Guests, unknown products and bad tokens all answer {wishlisted:false, alert:false}: this is a read the app makes
 * on every product open, so it must never produce an error toast.
 */
final class ProductUserStateService
{
    /** @return array{wishlisted:bool,alert:bool} */
    public function forToken(string $idOrSlug, ?string $bearer): array
    {
        $state = ['wishlisted' => false, 'alert' => false];
        $userId = $this->userId($bearer);
        if ($userId === null) {
            return $state;
        }
        $pid = $this->productId($idOrSlug);
        if ($pid === null) {
            return $state;
        }
        $state['wishlisted'] = (new WishlistItemModel())->where(['user_id' => $userId, 'product_id' => $pid])->countAllResults() > 0;
        $state['alert']      = (new ProductAlertModel())->where(['user_id' => $userId, 'product_id' => $pid])->countAllResults() > 0;

        return $state;
    }

    private function productId(string $idOrSlug): ?int
    {
        $m = new ProductModel();
        $p = ctype_digit($idOrSlug) ? $m->select('id')->find((int) $idOrSlug) : $m->select('id')->where('slug', $idOrSlug)->first();

        return $p ? (int) $p->id : null;
    }

    private function userId(?string $header): ?int
    {
        if ($header === null || !preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }
        try {
            $payload = (new TokenService())->decodeAccessToken(trim($m[1]));
            $user    = empty($payload->sub) ? null : (new UserModel())->find($payload->sub);
        } catch (\Throwable) {
            return null;
        }

        return $user && $user->is_active ? (int) $user->id : null;
    }
}
