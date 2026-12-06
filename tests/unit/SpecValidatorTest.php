<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\SpecSchema;
use App\Libraries\SpecSeedData;
use App\Libraries\SpecValidator;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Pure (DB-free) coverage of SpecValidator, the seed data vs the legacy schema, and the normalizer.
 *
 * @internal
 */
final class SpecValidatorTest extends CIUnitTestCase
{
/** Seed definitions -> internal schema (same shape SpecSchemaService::schemaFor builds). */
    private static function schemaFrom(array $defs): array
    {
        $fields = [];
        foreach ($defs as $f) {
            $fields[] = [
                'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'],
                'required' => !empty($f['required']), 'allow_other' => !empty($f['other']), 'is_active' => true,
                'group' => $f['group'] ?? 'extra', 'type_' => 1, 'min' => $f['min'] ?? null, 'max' => $f['max'] ?? null, 'max_length' => $f['len'] ?? null,
                'when' => $f['when'] ?? null, 'is_private' => !empty($f['private']),
                'options' => array_map(static fn ($v, $l) => ['value' => (string) $v, 'label' => (string) $l], array_keys($f['o'] ?? []), array_values($f['o'] ?? [])),
            ];
        }
        return ['fields' => $fields];
    }
    
    
    public function testSpecEngineRules(): void
    {
        $failures = [];
        $check = static function (string $name, bool $ok) use (&$failures): void {
            if (!$ok) {
                $failures[] = $name;
            }
        };
        $seed = SpecSeedData::all();
        $laptop = self::schemaFrom($seed['laptops']['fields']);
        $phone = self::schemaFrom($seed['phones']['fields']);
        $mouse = self::schemaFrom(array_merge($seed['accessories']['fields'], $seed['accessories']['types']['mouse']['fields']));

        // ---- seed superset of legacy: nothing lost
        foreach (['laptop' => $laptop, 'phone' => $phone] as $type => $sch) {
            $keys = array_column($sch['fields'], 'key');
            $legacy = SpecSchema::forType($type);
            $missing = array_diff(array_column($legacy['fields'], 'key'), $keys);
            $check("legacy $type keys kept", $missing === []);
            $bad = [];
            foreach ($legacy['fields'] as $lf) {
                if (empty($lf['options'])) {
                    continue;
                }
                $nf = SpecValidator::fieldMap($sch)[$lf['key']];
                $new = array_column($nf['options'] ?? [], 'value');
                if (!empty($nf['allow_other'])) {
                    $new[] = 'other'; // legacy "other" option is now the virtual allow_other value
                }
                if (array_diff(array_column($lf['options'], 'value'), $new) !== []) {
                    $bad[] = $lf['key'];
                }
            }
            $check("legacy $type option values kept (" . implode(',', $bad) . ')', $bad === []);
        }
        $accKeys = array_column(self::schemaFrom(array_merge($seed['accessories']['fields'], $seed['accessories']['types']['mouse']['fields']))['fields'], 'key');
        $check('legacy accessory keys reachable (model,compat,connection,color)', array_diff(['model', 'compat', 'connection', 'color'], $accKeys) === []);
        $wantTypes = ['mouse', 'keyboard', 'headphones', 'speaker', 'charger', 'cable', 'power_bank', 'flash_drive', 'bag_case', 'phone_case', 'screen_protector', 'webcam', 'router', 'monitor', 'printer', 'other'];
        $check('all accessory types seeded', array_diff($wantTypes, array_keys($seed['accessories']['types'])) === []);

        // ---- laptop validation
        $ok = ['model' => 'ProBook', 'cpu_family' => 'i5', 'ram_gb' => '8', 'storage_gb' => '256', 'storage_type' => ['NVMe', 'HDD'], 'screen_inch' => '14', 'gpu_kind' => 'integrated'];
        $check('valid laptop passes (multiselect storage)', SpecValidator::validate($laptop, $ok) === []);
        $check('legacy scalar storage_type accepted', SpecValidator::validate($laptop, ['storage_type' => 'SSD'] + $ok) === []);
        $check('legacy scalar storage_type cleaned to array', SpecValidator::clean($laptop, ['storage_type' => 'SSD'] + $ok)['storage_type'] === ['SSD']);
        $check('bad multiselect option rejected', isset(SpecValidator::validate($laptop, ['storage_type' => ['ZIP']] + $ok)['spec_data.storage_type']));
        $check('multiselect object rejected', isset(SpecValidator::validate($laptop, ['storage_type' => ['a' => 'SSD']] + $ok)['spec_data.storage_type']));
        $check('required missing', isset(SpecValidator::validate($laptop, ['model' => 'x'])['spec_data.cpu_family']));
        $check('draft skips required', !isset(SpecValidator::validate($laptop, ['model' => 'x'], true)['spec_data.cpu_family']));
        $check('unknown key rejected', isset(SpecValidator::validate($laptop, ['nope' => 1] + $ok)['spec_data.nope']));
        $check('select with array rejected', isset(SpecValidator::validate($laptop, ['ram_gb' => ['8']] + $ok)['spec_data.ram_gb']));
        $check('number range low', isset(SpecValidator::validate($laptop, ['battery_health' => 0] + $ok)['spec_data.battery_health']));
        $check('number range high', isset(SpecValidator::validate($laptop, ['battery_health' => 101] + $ok)['spec_data.battery_health']));
        $check('number range ok', !isset(SpecValidator::validate($laptop, ['battery_health' => 87] + $ok)['spec_data.battery_health']));
        $check('number not numeric', isset(SpecValidator::validate($laptop, ['weight_kg' => 'heavy'] + $ok)['spec_data.weight_kg']));
        $check('boolean ok/bad', SpecValidator::validate($laptop, ['touch' => true] + $ok) === [] && isset(SpecValidator::validate($laptop, ['touch' => 'maybe'] + $ok)['spec_data.touch']));
        $check('boolean false kept by clean', SpecValidator::clean($laptop, ['touch' => false] + $ok)['touch'] === false);
        $check('gpu_model kept for integrated graphics (round C.7)', (SpecValidator::clean($laptop, ['gpu_model' => 'Iris Xe'] + $ok)['gpu_model'] ?? null) === 'Iris Xe');
        $check('conditional parent array does not throw', is_array(SpecValidator::validate($laptop, ['cpu_family' => ['i5']] + $ok)));

        // ---- 'other'
        $o1 = ['ram_gb' => 'other'] + $ok;
        $check("'other' needs free text", isset(SpecValidator::validate($laptop, $o1)['spec_data.ram_gb_other']));
        $check("'other' with text passes", SpecValidator::validate($laptop, $o1 + ['ram_gb_other' => '128 GB']) === []);
        $check("'other' text kept by clean", SpecValidator::clean($laptop, $o1 + ['ram_gb_other' => '128 GB'])['ram_gb_other'] === '128 GB');
        $check("stray _other dropped when not selected", !isset(SpecValidator::clean($laptop, $ok + ['ram_gb_other' => 'x'])['ram_gb_other']));
        $check("'other' in multiselect", SpecValidator::validate($laptop, ['ports' => ['usb_c', 'other'], 'ports_other' => 'Thunderbolt'] + $ok) === []);
        $check("'other' rejected where allow_other is off", isset(SpecValidator::validate($laptop, ['gpu_kind' => 'other'] + $ok)['spec_data.gpu_kind']));
        $check('_other key unknown without allow_other', isset(SpecValidator::validate($laptop, ['gpu_kind_other' => 'x'] + $ok)['spec_data.gpu_kind_other']));

        // ---- mouse + phone
        $check('mouse multi connection', SpecValidator::validate($mouse, ['connection' => ['bluetooth', 'wireless_24'], 'dpi' => 1600, 'gaming' => true]) === []);
        $check('mouse connection required', isset(SpecValidator::validate($mouse, ['dpi' => 800])['spec_data.connection']));
        $check('mouse dpi range', isset(SpecValidator::validate($mouse, ['connection' => ['wired'], 'dpi' => 50])['spec_data.dpi']));
        $check('phone imei is private field', SpecValidator::fieldMap($phone)['imei']['is_private'] === true);
        $check('phone valid', SpecValidator::validate($phone, ['model' => 'S21', 'storage_gb' => '128', 'ram_gb' => '8', 'network' => '5g', 'imei' => '356938035643809', 'sim_count' => '2']) === []);

        // ---- normalizer (kept + extended)
        $check('normalizer قيقا/دسديارفور', SpecSchema::normalizeText('8 قيقا دسديارفور') === '8 GB DDR4');
        $check('normalizer اس اسدي', SpecSchema::normalizeText('256 اس اسدي') === '256 SSD');
        $check('normalizer arabic digits', SpecSchema::normalizeText('٨ قيقا') === '8 GB');
        $check('normalizer NVMe', SpecSchema::normalizeText('ان في ام اي') === 'NVMe');
        // (superseded by group-scoped normalizer cases below)

                // ---- review r1 additions
                $check('normalizer not applied to model (basic group)', SpecValidator::clean($laptop, ['model' => 'ديل ٤٤٠'] + $ok)['model'] === 'ديل ٤٤٠');
                $check('normalizer applied to cpu_model (cpu group)', SpecValidator::clean($laptop, ['cpu_model' => '٨٣٥٠U'] + $ok)['cpu_model'] === '8350U');
                $check('private text never normalized', SpecValidator::clean($phone, ['imei' => '٣٥٦'] + ['model' => 'S', 'storage_gb' => '128', 'ram_gb' => '8', 'network' => '5g'])['imei'] === '٣٥٦');
                foreach ([' 5', '1e3', '5 ', '0x1A', 'NaN'] as $bad) {
                    $check("number rejects '$bad'", isset(SpecValidator::validate($laptop, ['battery_health' => $bad] + $ok)['spec_data.battery_health']));
                }
                $check('number accepts "55.5" string', !isset(SpecValidator::validate($laptop, ['weight_kg' => '2.5'] + $ok)['spec_data.weight_kg']));
                $check('multiselect duplicates rejected', isset(SpecValidator::validate($laptop, ['ports' => ['usb_c', 'usb_c']] + $ok)['spec_data.ports']));
                // inactive field: not writable, stored value tolerated
                $inactive = $laptop;
                foreach ($inactive['fields'] as &$f) {
                    if ($f['key'] === 'os') {
                        $f['is_active'] = false;
                    }
                }
                unset($f);
                $check('inactive field write rejected', isset(SpecValidator::validate($inactive, ['os' => 'win10'] + $ok)['spec_data.os']));
                $check('inactive field unchanged stored value tolerated', !isset(SpecValidator::validate($inactive, ['os' => 'win10'] + $ok, false, ['os' => 'win10'])['spec_data.os']));
                // child hidden when its own parent is hidden (grand-parent chain)
                $chain = ['fields' => [
                    ['key' => 'a', 'label' => 'A', 'type' => 'select', 'options' => [['value' => 'x', 'label' => 'x'], ['value' => 'y', 'label' => 'y']]],
                    ['key' => 'b', 'label' => 'B', 'type' => 'select', 'options' => [['value' => 'p', 'label' => 'p']], 'when' => ['field' => 'a', 'in' => ['x']]],
                    ['key' => 'c', 'label' => 'C', 'type' => 'text', 'when' => ['field' => 'b', 'in' => ['p']]],
                ]];
                $check('child of hidden parent is dropped', !isset(SpecValidator::clean($chain, ['a' => 'y', 'b' => 'p', 'c' => 'z'])['c']));
                $check('child of visible parent kept', (SpecValidator::clean($chain, ['a' => 'x', 'b' => 'p', 'c' => 'z'])['c'] ?? null) === 'z');
                $cycle = ['fields' => [
                    ['key' => 'a', 'label' => 'A', 'type' => 'text', 'when' => ['field' => 'b', 'in' => ['1']]],
                    ['key' => 'b', 'label' => 'B', 'type' => 'text', 'when' => ['field' => 'a', 'in' => ['1']]],
                ]];
                $check('visible_when cycle terminates (hidden)', SpecValidator::clean($cycle, ['a' => '1', 'b' => '1']) === []);
                // range type
                $range = ['fields' => [['key' => 'r', 'label' => 'R', 'type' => 'range', 'min' => 0, 'max' => 100]]];
                $check('range ok', SpecValidator::validate($range, ['r' => ['min' => 10, 'max' => 20]]) === []);
                $check('range inverted rejected', isset(SpecValidator::validate($range, ['r' => ['min' => 30, 'max' => 20]])['spec_data.r']));
                $check('range out of bounds rejected', isset(SpecValidator::validate($range, ['r' => ['min' => -1, 'max' => 20]])['spec_data.r']));
                $check('range legacyInput = range', \App\Enums\SpecFieldType::Range->legacyInput() === 'range');

        $check('number rejects trailing newline', isset(SpecValidator::validate($laptop, ['battery_health' => "55\n"] + $ok)['spec_data.battery_health']));
        $this->assertSame([], $failures, 'failed checks: ' . implode(' | ', $failures));
    }

    public function testOptionLabelSanitizing(): void
    {
        $this->assertSame('أحمر داكن', \App\Services\SpecOptionService::cleanLabel("أحمر\nداكن"));
        $this->assertSame('أحمر داكن', \App\Services\SpecOptionService::cleanLabel("<i>أحمر</i>\t\u{200B}داكن"));
        $this->assertSame("می\u{200C}خواهم", \App\Services\SpecOptionService::cleanLabel("می\u{200C}خواهم"), 'ZWNJ kept');
    }
}
