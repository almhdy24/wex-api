<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ArabicSearch;
use CodeIgniter\Test\CIUnitTestCase;

/** Round C 4.4: Sudanese search words and Arabic brand spellings reach products indexed with the Latin term. @internal */
final class SearchSynonymsTest extends CIUnitTestCase
{
    private function found(string $productText, string $query): bool
    {
        $index  = ArabicSearch::index($productText);
        $tokens = ArabicSearch::tokens($query);
        if ($tokens === []) {
            return false;
        }
        foreach ($tokens as $t) {
            if (!str_contains($index, ' ' . $t)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string,array{string,string}> product text, query */
    public static function words(): array
    {
        $c = [];
        foreach (['لاب', 'لاب توب', 'لابتوب', 'حاسوب', 'كمبيوتر'] as $q) {
            $c["laptop: $q"] = ['Dell Latitude Laptop 14', $q];
        }
        foreach (['موبايل', 'هاتف', 'تلفون', 'جوال'] as $q) {
            $c["phone: $q"] = ['Samsung Galaxy Phone 128GB', $q];
        }
        foreach (['هارد', 'قرص', 'تخزين'] as $q) {
            $c["storage: $q"] = ['External HDD 1TB storage', $q];
        }
        foreach (['رام', 'ذاكرة'] as $q) {
            $c["ram: $q"] = ['Laptop 16GB RAM DDR4', $q];
        }
        foreach (['كرت', 'بطاقة', 'رسوميات'] as $q) {
            $c["gpu: $q"] = ['Gaming laptop GPU RTX graphics', $q];
        }
        foreach (['شاحن', 'أدابتر', 'محول'] as $q) {
            $c["charger: $q"] = ['Laptop charger 65W', $q];
        }
        foreach (['ماوس', 'فأرة'] as $q) {
            $c["mouse: $q"] = ['Wireless mouse', $q];
        }
        foreach (['كيبورد', 'لوحة مفاتيح'] as $q) {
            $c["keyboard: $q"] = ['Mechanical keyboard', $q];
        }
        foreach (['سماعة', 'هيدفون'] as $q) {
            $c["headphones: $q"] = ['Bluetooth headphones', $q];
        }
        $c['flash'] = ['USB flash drive 64GB', 'فلاش'];
        foreach (['شنطة', 'حقيبة'] as $q) {
            $c["bag: $q"] = ['Laptop backpack bag 15.6', $q];
        }
        foreach (['اتش بي' => 'HP EliteBook 840', 'ديل' => 'Dell XPS 13', 'لينوفو' => 'Lenovo ThinkPad T14', 'ايسر' => 'Acer Aspire 5', 'اسوس' => 'ASUS VivoBook',
                  'ابل' => 'Apple MacBook Air', 'ماك' => 'Apple MacBook Pro', 'سامسونج' => 'Samsung Galaxy S23', 'هواوي' => 'Huawei MateBook', 'شاومي' => 'Xiaomi Redmi Note', 'ايفون' => 'iPhone 13'] as $q => $p) {
            $c["brand: $q"] = [$p, $q];
        }

        return $c;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('words')]
    public function testQueryFindsLatinIndexedProduct(string $product, string $query): void
    {
        $this->assertTrue($this->found($product, $query), "'{$query}' should find '{$product}'");
    }

    public function testArabicIndexedProductFoundByLatinAndOtherSpelling(): void
    {
        $this->assertTrue($this->found('لابتوب ديل ١٤ بوصة', 'laptop'));
        $this->assertTrue($this->found('لابتوب ديل ١٤ بوصة', 'كمبيوتر'));
        $this->assertTrue($this->found('لابتوب ديل ١٤ بوصة', 'dell'));
    }

    public function testNoCrossGroupFalsePositives(): void
    {
        $this->assertFalse($this->found('Wireless mouse', 'كيبورد'));
        $this->assertFalse($this->found('Dell Latitude Laptop', 'سامسونج'));
        $this->assertFalse($this->found('USB flash drive', 'ماوس'));
        $this->assertFalse($this->found('تعديل الجهاز', 'ديل'));
    }
}
