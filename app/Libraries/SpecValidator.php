<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\SpecFieldType;

/**
 * Pure, schema-driven validation and cleaning of product `spec_data` (no DB access).
 * Works on the v2 schema array produced by SpecSchemaService::schemaFor():
 *   fields[]: key,label,type(SpecFieldType value),options[{value,label}],min,max,max_length,
 *             required,allow_other,is_active,when{field,in}
 *
 * Rules: unknown keys rejected; select = one allowed value; multiselect = array of allowed values
 * (a scalar is accepted for legacy rows and wrapped); number/range within min/max; boolean;
 * text length-bounded; when allow_other the virtual value "other" is allowed and then requires
 * the sibling free-text key `<key>_other`.
 */
final class SpecValidator
{
    public const OTHER = 'other';
    public const OTHER_SUFFIX = '_other';
    private const MAX_OTHER_LEN = 80;
    private const MAX_MULTI = 30;
    /** Field groups whose free text is hardware wording (RAM/CPU/GPU/screen) and gets normalized. */
    private const NORMALIZE_GROUPS = ['cpu', 'memory', 'screen', 'gpu'];

    /** @return array<string,string> errors keyed `spec_data.<field>` (Arabic text). */
    public static function validate(array $schema, array $data, bool $draft = false, array $existing = []): array
    {
        $errors = [];
        $fields = self::fieldMap($schema);

        foreach ($data as $k => $_) {
            $k = (string) $k;
            $base = self::baseKey($k, $fields);
            if ($base === null) {
                $errors['spec_data.' . $k] = lang('Catalog.spec_unknown');
            }
        }

        foreach ($fields as $f) {
            $key = 'spec_data.' . $f['key'];
            if (!self::isVisible($f, $data, $fields)) {
                continue;
            }
            $v = $data[$f['key']] ?? null;
            if (!self::isEmpty($v) && array_key_exists('is_active', $f) && !$f['is_active']
                && (($existing[$f['key']] ?? null) !== $v)) {
                // hidden fields keep their stored value but can no longer be written
                $errors[$key] = lang('Catalog.spec_inactive');
                continue;
            }
            if (self::isEmpty($v)) {
                if (!empty($f['required']) && !empty($f['is_active'] ?? true) && !$draft) {
                    $errors[$key] = sprintf(lang('Catalog.spec_required'), $f['label']);
                }
                continue;
            }
            $type = SpecFieldType::tryFrom((string) $f['type']) ?? SpecFieldType::Text;
            $label = (string) $f['label'];
            $allowed = array_map(static fn ($o) => (string) $o['value'], $f['options'] ?? []);
            if (!empty($f['allow_other'])) {
                $allowed[] = self::OTHER;
            }
            if (in_array($type, [SpecFieldType::Select, SpecFieldType::Multiselect], true)) {
                $v = self::canonical($f, $v);
                if (array_key_exists($f['key'], $existing) && self::sameValue($existing[$f['key']], $v)) {
                    continue; // saved value the person did not change: never an error (legacy values stay editable)
                }
            }

            switch ($type) {
                case SpecFieldType::Select:
                    if (!is_scalar($v) || is_bool($v) || !in_array((string) $v, $allowed, true)) {
                        $errors[$key] = sprintf(lang(!empty($f['allow_other']) ? 'Catalog.spec_choose_other' : 'Catalog.spec_choose'), $label);
                    }
                    break;
                case SpecFieldType::Multiselect:
                    $list = is_array($v) ? $v : (is_scalar($v) && !is_bool($v) ? [$v] : null);
                    if ($list === null || !array_is_list($list) || count($list) > self::MAX_MULTI) {
                        $errors[$key] = sprintf(lang('Catalog.spec_multi'), $label);
                        break;
                    }
                    if (count(array_unique(array_map('strval', array_filter($list, 'is_scalar')))) !== count($list)) {
                        $errors[$key] = sprintf(lang('Catalog.spec_multi'), $label);
                        break;
                    }
                    foreach ($list as $item) {
                        if (!is_scalar($item) || is_bool($item) || !in_array((string) $item, $allowed, true)) {
                            $errors[$key] = sprintf(lang('Catalog.spec_multi'), $label);
                            break;
                        }
                    }
                    break;
                case SpecFieldType::Number:
                    if (!self::numberOk($v, $f)) {
                        $errors[$key] = self::rangeMessage($f);
                    }
                    break;
                case SpecFieldType::Range:
                    if (!is_array($v) || !isset($v['min'], $v['max']) || !self::numberOk($v['min'], $f) || !self::numberOk($v['max'], $f) || (float) $v['min'] > (float) $v['max']) {
                        $errors[$key] = self::rangeMessage($f);
                    }
                    break;
                case SpecFieldType::Boolean:
                    if (self::toBool($v) === null) {
                        $errors[$key] = sprintf(lang('Catalog.spec_bool'), $label);
                    }
                    break;
                default: // text, textarea
                    $max = (int) ($f['max_length'] ?? ($type === SpecFieldType::Textarea ? 2000 : 120));
                    if (!is_string($v) || mb_strlen(self::text($f, $v)) > $max) {
                        $errors[$key] = sprintf(lang('Catalog.spec_text'), $label);
                    }
            }

            if (!isset($errors[$key]) && !empty($f['allow_other']) && self::selectsOther($v)) {
                $ot = $data[$f['key'] . self::OTHER_SUFFIX] ?? null;
                if (!$draft && (!is_string($ot) || trim($ot) === '')) {
                    $errors['spec_data.' . $f['key'] . self::OTHER_SUFFIX] = sprintf(lang('Catalog.spec_other_text'), $label);
                }
            }
        }

        foreach ($fields as $f) {
            $ok = $f['key'] . self::OTHER_SUFFIX;
            if (array_key_exists($ok, $data) && !empty($f['allow_other']) && !self::isEmpty($data[$ok])
                && (!is_string($data[$ok]) || mb_strlen(self::text($f, $data[$ok])) > self::MAX_OTHER_LEN)) {
                $errors['spec_data.' . $ok] = sprintf(lang('Catalog.spec_text'), $f['label']);
            }
        }

        return $errors;
    }

    /** Drops unknown/hidden/empty values, coerces types, normalizes free text. */
    public static function clean(array $schema, array $data): array
    {
        $out = [];
        $fields = self::fieldMap($schema);
        foreach ($fields as $f) {
            if (!self::isVisible($f, $data, $fields)) {
                continue;
            }
            $v = $data[$f['key']] ?? null;
            if (self::isEmpty($v)) {
                continue;
            }
            $type = SpecFieldType::tryFrom((string) $f['type']) ?? SpecFieldType::Text;
            if (in_array($type, [SpecFieldType::Select, SpecFieldType::Multiselect], true)) {
                $v = self::canonical($f, $v);
            }
            switch ($type) {
                case SpecFieldType::Multiselect:
                    $list = is_array($v) ? $v : [$v];
                    $v = array_values(array_unique(array_map('strval', $list)));
                    break;
                case SpecFieldType::Number:
                    $v = self::num($v);
                    break;
                case SpecFieldType::Range:
                    $v = ['min' => self::num($v['min'] ?? 0), 'max' => self::num($v['max'] ?? 0)];
                    break;
                case SpecFieldType::Boolean:
                    $v = self::toBool($v) ?? false;
                    break;
                case SpecFieldType::Select:
                    $v = (string) $v;
                    break;
                default:
                    $v = self::text($f, (string) $v);
            }
            $out[$f['key']] = $v;
            if (!empty($f['allow_other']) && self::selectsOther($v)) {
                $ot = $data[$f['key'] . self::OTHER_SUFFIX] ?? null;
                if (is_string($ot) && trim($ot) !== '') {
                    $out[$f['key'] . self::OTHER_SUFFIX] = self::text($f, $ot);
                }
            }
        }
        return $out;
    }

    /** @return array<string,array> */
    public static function fieldMap(array $schema): array
    {
        $m = [];
        foreach ($schema['fields'] ?? [] as $f) {
            $m[(string) $f['key']] = $f;
        }
        return $m;
    }

    private static function baseKey(string $k, array $fields): ?string
    {
        if (isset($fields[$k])) {
            return $k;
        }
        if (str_ends_with($k, self::OTHER_SUFFIX)) {
            $b = substr($k, 0, -strlen(self::OTHER_SUFFIX));
            if (isset($fields[$b]) && !empty($fields[$b]['allow_other'])) {
                return $b;
            }
        }
        return null;
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [];
    }

    /** Visible when its own condition holds AND its parent is itself visible (depth/cycle guarded). */
    private static function isVisible(array $f, array $data, array $fields = [], int $depth = 0): bool
    {
        if (empty($f['when']['field'])) {
            return true;
        }
        if ($depth > 5) {
            return false;
        }
        $parentKey = (string) $f['when']['field'];
        if ($fields !== [] && isset($fields[$parentKey]) && !self::isVisible($fields[$parentKey], $data, $fields, $depth + 1)) {
            return false;
        }
        $cur = $data[$parentKey] ?? null;
        if (!is_scalar($cur) && $cur !== null) {
            return false; // malformed parent value must never be string-cast
        }
        return in_array((string) $cur, array_map('strval', $f['when']['in'] ?? []), true);
    }

    /**
     * Free-text value: trimmed; the Arabic transliteration normalizer and the unit/generation format normalizer
     * (SpecTextFormat) run only on spec text of the hardware groups, on save (never on read or backfill).
     */
    private static function text(array $f, string $v): string
    {
        $v = trim($v);
        $type = (string) ($f['type'] ?? 'text');
        if ($type === 'text' && empty($f['is_private']) && in_array($f['group'] ?? '', self::NORMALIZE_GROUPS, true)) {
            return SpecTextFormat::normalize(SpecSchema::normalizeText($v));
        }
        return $v;
    }

    /** Typed values ("32GB") become the option they stand for; anything unmatched is returned untouched. */
    private static function canonical(array $f, mixed $v): mixed
    {
        $opts = $f['options'] ?? [];
        $one = static function (mixed $x) use ($opts): mixed {
            if (!is_scalar($x) || is_bool($x) || (string) $x === self::OTHER) {
                return $x;
            }

            return SpecValueMatcher::match($opts, $x) ?? $x;
        };

        return is_array($v) ? array_map($one, $v) : $one($v);
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        return json_encode($a) === json_encode($b) || (is_scalar($a) && is_scalar($b) && (string) $a === (string) $b);
    }

    private static function selectsOther(mixed $v): bool
    {
        return is_array($v) ? in_array(self::OTHER, array_map('strval', $v), true) : (is_scalar($v) && (string) $v === self::OTHER);
    }

    private static function numberOk(mixed $v, array $f): bool
    {
        if (is_bool($v) || !(is_int($v) || is_float($v) || (is_string($v) && preg_match('/\A-?\d{1,15}(\.\d{1,6})?\z/D', $v))) || !is_finite((float) $v)) {
            return false;
        }
        return !(isset($f['min']) && (float) $v < (float) $f['min']) && !(isset($f['max']) && (float) $v > (float) $f['max']);
    }

    private static function rangeMessage(array $f): string
    {
        if (isset($f['min']) || isset($f['max'])) {
            return sprintf(lang('Catalog.spec_range'), $f['min'] ?? 0, $f['max'] ?? '∞', $f['label']);
        }
        return sprintf(lang('Catalog.spec_number'), $f['label']);
    }

    private static function num(mixed $v): int|float
    {
        $f = (float) $v;
        return floor($f) === $f && abs($f) < 1e15 ? (int) $f : $f;
    }

    public static function toBool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        return match (true) {
            $v === 1 || $v === '1' || $v === 'true' => true,
            $v === 0 || $v === '0' || $v === 'false' => false,
            default => null,
        };
    }
}
