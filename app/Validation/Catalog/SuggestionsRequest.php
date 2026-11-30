<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

use App\Libraries\ArabicSearch;

/** GET /search/suggestions?q= : 2..60 characters. */
final class SuggestionsRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $q = $this->scalar($query, 'q');
        if ($q === null || mb_strlen(ArabicSearch::normalize($q)) < 2) {
            $this->errors['q'] = lang('Catalog.q_short');
            return ['q' => ''];
        }
        return ['q' => mb_substr($q, 0, 60)];
    }
}
