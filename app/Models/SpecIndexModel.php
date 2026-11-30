<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/** spec_index (product_id, field_key, value, num): derived filter index, rebuilt from products.spec_data. */
class SpecIndexModel extends Model
{
    protected $table            = 'spec_index';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['product_id', 'field_key', 'value', 'num'];
    protected $useTimestamps    = false;

    /**
     * Replaces the index rows of the given products (caller wraps this in a transaction).
     *
     * @param list<int> $productIds
     * @param list<array{product_id:int,field_key:string,value:string,num:?float}> $rows
     */
    public function replaceFor(array $productIds, array $rows): void
    {
        if ($productIds === []) {
            return;
        }
        $this->builder()->whereIn('product_id', $productIds)->delete();
        foreach (array_chunk($rows, 200) as $chunk) {
            $this->builder()->insertBatch($chunk);
        }
    }

    /** Sub-query builder: product ids having one of $values for $fieldKey. */
    public function productsWithValues(BaseBuilder $b, string $fieldKey, array $values): BaseBuilder
    {
        return $b->select('product_id')->from($this->table)->where('field_key', $fieldKey)->whereIn('value', $values);
    }

    /** Sub-query builder: product ids whose numeric value for $fieldKey lies in [min, max]. */
    public function productsInRange(BaseBuilder $b, string $fieldKey, ?float $min, ?float $max): BaseBuilder
    {
        $b->select('product_id')->from($this->table)->where('field_key', $fieldKey)->where('num IS NOT NULL', null, false);
        if ($min !== null) {
            $b->where('num >=', $min);
        }
        if ($max !== null) {
            $b->where('num <=', $max);
        }
        return $b;
    }
}
