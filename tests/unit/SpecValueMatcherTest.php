<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\SpecValidator;
use App\Libraries\SpecValueMatcher;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Same cases as wex-web src/__tests__/spec-normalize.test.js, plus the validator behaviour built on them.
 *
 * @internal
 */
final class SpecValueMatcherTest extends CIUnitTestCase
{
    private static function gb(array $xs): array
    {
        return array_map(static fn ($v) => ['value' => (string) $v, 'label' => $v >= 1024 ? ($v / 1024) . ' TB' : $v . ' GB'], $xs);
    }

    private static function schema(): array
    {
        return ['fields' => [
            ['key' => 'ram_gb', 'label' => 'حجم الرام', 'type' => 'select', 'required' => true, 'allow_other' => true, 'is_active' => true, 'options' => self::gb([4, 8, 16, 32])],
            ['key' => 'storage_gb', 'label' => 'سعة التخزين', 'type' => 'select', 'required' => false, 'allow_other' => false, 'is_active' => true, 'options' => self::gb([128, 256, 1024])],
        ]];
    }

    public function testSpellingVariantsMapToOption(): void
    {
        $ram = self::gb([4, 8, 16, 32, 64]);
        foreach (['32GB', '32 gb', '32Gb', '32 GB', '٣٢ غيغا', '32g', '32'] as $x) {
            $this->assertSame('32', SpecValueMatcher::match($ram, $x), $x);
        }
        $st = self::gb([128, 256, 512, 1024, 2048]);
        $this->assertSame('1024', SpecValueMatcher::match($st, '1TB'));
        $this->assertSame('2048', SpecValueMatcher::match($st, '2 تيرا'));
        $screen = array_map(static fn ($v) => ['value' => $v, 'label' => $v . ' بوصة'], ['11.6', '14', '15.6']);
        $this->assertSame('15.6', SpecValueMatcher::match($screen, '15.6"'));
        $this->assertSame('15.6', SpecValueMatcher::match($screen, '15,6 inch'));
        $gens = array_map(static fn ($i) => ['value' => (string) $i, 'label' => 'الجيل ' . $i], range(4, 14));
        $this->assertSame('10', SpecValueMatcher::match($gens, '10th gen'));
        $this->assertSame('10', SpecValueMatcher::match($gens, 'الجيل ١٠'));
        $this->assertSame('8', SpecValueMatcher::match($gens, 'G8'));
    }

    public function testUnknownAndAmbiguousReturnNull(): void
    {
        $this->assertNull(SpecValueMatcher::match(self::gb([4, 8]), '24GB'));
        $this->assertNull(SpecValueMatcher::match(self::gb([4, 8]), ''));
        $this->assertNull(SpecValueMatcher::match([['value' => 'a', 'label' => '8 GB'], ['value' => 'b', 'label' => '8GB']], '8gb'));
    }

    public function testValidatorAcceptsTypedValueAndCleansToCanonical(): void
    {
        $data = ['ram_gb' => '32GB', 'storage_gb' => '1 tb'];
        $this->assertSame([], SpecValidator::validate(self::schema(), $data));
        $this->assertSame(['ram_gb' => '32', 'storage_gb' => '1024'], SpecValidator::clean(self::schema(), $data));
    }

    public function testFieldLevelErrorsKeyedByFieldWithFixHint(): void
    {
        $e = SpecValidator::validate(self::schema(), ['ram_gb' => '24GB', 'storage_gb' => '3TB']);
        $this->assertSame(['spec_data.ram_gb', 'spec_data.storage_gb'], array_keys($e));
        $this->assertStringContainsString('أخرى', $e['spec_data.ram_gb']);
        $this->assertStringNotContainsString('أخرى', $e['spec_data.storage_gb']);
    }

    public function testLegacyStoredValueStaysValidUntilChanged(): void
    {
        $legacy = ['ram_gb' => '24 GB'];
        $this->assertSame([], SpecValidator::validate(self::schema(), $legacy, false, $legacy));
        $this->assertArrayHasKey('spec_data.ram_gb', SpecValidator::validate(self::schema(), ['ram_gb' => '48 GB'], false, $legacy));
    }
}
