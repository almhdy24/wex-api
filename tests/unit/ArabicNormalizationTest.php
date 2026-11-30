<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ArabicSearch;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ArabicNormalizationTest extends CIUnitTestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function corpus(): array
    {
        return [
            'alef hamza above'      => ['أحمد', 'احمد'],
            'alef hamza below'      => ['إسلام', 'اسلام'],
            'alef madda'            => ['آلة', 'اله'],
            'alef wasla'            => ['ٱلكتاب', 'الكتاب'],
            'ta marbuta'            => ['لابتوب جديدة', 'لابتوب جديده'],
            'alef maqsura'          => ['موسى', 'موسي'],
            'hamza on ya / waw'     => ['شائع مؤقت', 'شايع موقت'],
            'diacritics'            => ['مُحَمَّد', 'محمد'],
            'tatweel'               => ['مـــوبايل', 'موبايل'],
            'arabic-indic digits'   => ['ذاكرة ١٦ جيجا', 'ذاكره 16 جيجا'],
            'persian digits'        => ['۱۲۸ GB', '128 gb'],
            'persian letters'       => ['کیبورد', 'كيبورد'],
            'zero-width stripped'   => ["لاب\u{200B}توب", 'لابتوب'],
            'latin case'            => ['MacBook PRO', 'macbook pro'],
            'punctuation + spaces'  => ["  i5 -  8GB،  SSD ", 'i5 8gb ssd'],
            'empty'                 => ['', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corpus')]
    public function testCorpus(string $in, string $out): void
    {
        $this->assertSame($out, ArabicSearch::normalize($in));
    }

    public function testQueryMatchesIndexAcrossForms(): void
    {
        $index = ArabicSearch::index('Dell Latitude ٧٤٢٠', 'ذاكرة 16 جيجا');
        foreach (['ديل', 'دِيل', 'dell', 'لاتيتيود', 'ذاكره', 'ذاكرة', '7420'] as $q) {
            $this->assertNotEmpty(ArabicSearch::tokens($q), "'{$q}' must produce tokens (no vacuous pass)");
            foreach (ArabicSearch::tokens($q) as $tok) {
                $this->assertStringContainsString(' ' . $tok, $index, "query '{$q}' token '{$tok}'");
            }
        }
        $this->assertStringNotContainsString(' ' . ArabicSearch::normalize('ديل') . ' ', ArabicSearch::index('تعديل'));
    }

    public function testTokensCapAndDedupe(): void
    {
        $this->assertSame(['اب', 'جد'], ArabicSearch::tokens('اب أب جد'));
        $this->assertCount(6, ArabicSearch::tokens('aa bb cc dd ee ff gg hh'));
    }
}
