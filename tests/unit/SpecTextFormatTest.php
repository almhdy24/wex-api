<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\SpecTextFormat;
use App\Libraries\SpecValidator;
use CodeIgniter\Test\CIUnitTestCase;

/** Round C.1 F: spec text format normalizer (unambiguous fixes only, new saves only). @internal */
final class SpecTextFormatTest extends CIUnitTestCase
{
    /** @return array<string, array{string,string}> */
    public static function fixes(): array
    {
        return [
            '8gb'                 => ['8gb', '8 GB'],
            '1tb'                 => ['1tb', '1 TB'],
            '512 Gb'              => ['512 Gb', '512 GB'],
            '16GB DDR4'           => ['16GB DDR4', '16 GB DDR4'],
            '256gb ssd'           => ['256gb ssd', '256 GB ssd'],
            'decimal tb'          => ['1.5tb', '1.5 TB'],
            '12th gen'            => ['12th gen', '12th Gen'],
            '12thgen'             => ['12thgen', '12th Gen'],
            '8TH GEN'             => ['Core i5 8TH GEN', 'Core i5 8th Gen'],
            '11 th Gen'           => ['11 th Gen', '11th Gen'],
            'double spaces'       => ['Intel  Core   i7', 'Intel Core i7'],
            'both in one'         => ['i7 10th gen 16gb', 'i7 10th Gen 16 GB'],
        ];
    }

    /** @dataProvider fixes */
    #[\PHPUnit\Framework\Attributes\DataProvider('fixes')]
    public function testUnambiguousFixes(string $in, string $out): void
    {
        $this->assertSame($out, SpecTextFormat::normalize($in));
        $this->assertSame($out, SpecTextFormat::normalize($out), 'idempotent');
    }

    public function testAmbiguousOrGarbledValuesAreLeftAlone(): void
    {
        foreach (['256SSD', '8th Gem', 'Core i5400 HP', '5 Gbps', '8GBps', 'ddr4-3200', '1 تيرا', 'M2 2tbx'] as $v) {
            $this->assertSame($v, SpecTextFormat::normalize($v), $v);
        }
    }

    public function testRunsOnNewSavesOfHardwareTextFieldsOnly(): void
    {
        $schema = ['fields' => [
            ['key' => 'cpu_model', 'type' => 'text', 'group' => 'cpu', 'label' => 'المعالج'],
            ['key' => 'model', 'type' => 'text', 'group' => 'basic', 'label' => 'الموديل'],
            ['key' => 'serial_note', 'type' => 'text', 'group' => 'cpu', 'label' => 'سري', 'is_private' => true],
        ]];
        $out = SpecValidator::clean($schema, ['cpu_model' => 'i5 8gb 12th gen', 'model' => 'x 8gb', 'serial_note' => '8gb']);
        $this->assertSame('i5 8 GB 12th Gen', $out['cpu_model']);
        $this->assertSame('x 8gb', $out['model'], 'basic group untouched');
        $this->assertSame('8gb', $out['serial_note'], 'private text untouched');
    }
}
