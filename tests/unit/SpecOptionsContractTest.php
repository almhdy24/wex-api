<?php

namespace Tests\Unit;

use App\Libraries\SpecSeedData;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The options payload behind the admin product form: every select/multiselect field must ship options (the web form
 * renders chips, a native select or a search sheet from them and never falls back to a text input), and
 * docs/contracts/spec-schema.json (read by the wex-web contract tests) must describe the same fields and options.
 *
 * @internal
 */
final class SpecOptionsContractTest extends CIUnitTestCase
{
    /** @return array<string,array> field key per category/type => field */
    private function seedFields(): array
    {
        $out = [];
        foreach (SpecSeedData::all() as $slug => $c) {
            foreach ($c['fields'] as $f) {
                $out["{$slug}.{$f['key']}"] = $f;
            }
            foreach ($c['types'] as $key => $t) {
                foreach ($t['fields'] as $f) {
                    $out["{$slug}/{$key}.{$f['key']}"] = $f;
                }
            }
        }
        return $out;
    }

    public function testEveryChoiceFieldHasOptionsWithUniqueNonEmptyValues(): void
    {
        $n = 0;
        foreach ($this->seedFields() as $id => $f) {
            if (!in_array($f['type'], ['select', 'multiselect'], true)) {
                $this->assertEmpty($f['o'] ?? [], "{$id} is not a choice field but has options");
                continue;
            }
            $n++;
            $o = $f['o'] ?? [];
            $this->assertNotEmpty($o, "{$id} has no options");
            $values = array_map('strval', array_keys($o));
            $this->assertSame($values, array_values(array_unique($values)), "{$id} duplicate option values");
            foreach ($o as $v => $label) {
                $this->assertNotSame('', (string) $v, "{$id} empty option value");
                $this->assertNotSame('', trim((string) $label), "{$id} empty option label");
            }
        }
        $this->assertGreaterThan(30, $n);
    }

    public function testContractFixtureMatchesTheSeed(): void
    {
        $json = json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/spec-schema.json'), true);
        $this->assertIsArray($json['data'] ?? null);
        $fixture = [];
        foreach ($json['data'] as $c) {
            foreach ($c['fields'] as $f) {
                $fixture["{$c['category']}.{$f['key']}"] = $f;
            }
            foreach ($c['types'] as $t) {
                foreach ($t['fields'] as $f) {
                    $fixture["{$c['category']}/{$t['key']}.{$f['key']}"] = $f;
                }
            }
        }
        $seed = $this->seedFields();
        $this->assertSame(array_keys($seed), array_keys($fixture), 'regenerate docs/contracts/spec-schema.json from SpecSeedData');
        foreach ($seed as $id => $f) {
            $this->assertSame($f['type'], $fixture[$id]['type'], "{$id} type");
            $this->assertSame(array_map('strval', array_keys($f['o'] ?? [])), array_column($fixture[$id]['options'], 'value'), "{$id} options");
        }
    }

    /** The shape GET /admin/spec-schema returns while the spec engine is empty: `input` (no `type`) and options per field. */
    public function testLegacyFallbackShapeFixtureMatchesTheLegacySchema(): void
    {
        $json = json_decode((string) file_get_contents(ROOTPATH . 'docs/contracts/spec-schema-legacy.json'), true);
        foreach ($json['data'] as $item) {
            $legacy = \App\Libraries\SpecSchema::forType($item['type']);
            $this->assertSame(array_column($legacy['fields'], 'key'), array_column($item['fields'], 'key'), "{$item['type']} keys");
            foreach ($item['fields'] as $f) {
                $this->assertArrayHasKey('input', $f);
                $this->assertArrayNotHasKey('type', $f, 'the web form must derive the type from input');
                if (in_array($f['input'], ['select', 'segmented', 'multi'], true)) {
                    $this->assertNotEmpty($f['options'], "{$item['type']}.{$f['key']}");
                }
            }
        }
    }
}
