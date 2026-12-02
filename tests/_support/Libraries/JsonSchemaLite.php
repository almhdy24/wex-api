<?php

declare(strict_types=1);

namespace Tests\Support\Libraries;

/**
 * Tiny JSON Schema validator (no dependency): type, enum, const, properties, required, additionalProperties,
 * items, oneOf, $ref ("#/definitions/x"), minLength, maxLength, minimum, pattern, format date-time.
 * Enough for docs/contracts/*.json. validate() returns a list of "path: problem" strings (empty = valid).
 */
final class JsonSchemaLite
{
    /** @param array<string,mixed> $schema */
    public function __construct(private array $schema)
    {
    }

    /** Validator for one named entry of a schema file's "definitions". @param array<string,mixed> $file */
    public static function forDefinition(array $file, string $name): self
    {
        return new self(['$ref' => '#/definitions/' . $name, 'definitions' => $file['definitions'] ?? []]);
    }

    /** @return list<string> */
    public function validate(mixed $data): array
    {
        $errors = [];
        $this->check($this->schema, $data, '$', $errors);

        return $errors;
    }

    /** @param array<string,mixed> $s @param list<string> $errors */
    private function check(array $s, mixed $d, string $path, array &$errors): void
    {
        if (isset($s['$ref'])) {
            $s = $this->resolve((string) $s['$ref']);
        }
        if (isset($s['oneOf'])) {
            $ok = 0;
            foreach ($s['oneOf'] as $alt) {
                $e = [];
                $this->check($alt, $d, $path, $e);
                $ok += $e === [] ? 1 : 0;
            }
            if ($ok !== 1) {
                $errors[] = "$path: must match exactly one of oneOf (matched $ok)";
            }

            return;
        }
        if (isset($s['type']) && !$this->typeOk((array) $s['type'], $d)) {
            $errors[] = "$path: expected " . implode('|', (array) $s['type']) . ', got ' . $this->typeOf($d);

            return;
        }
        if (array_key_exists('const', $s) && $d !== $s['const']) {
            $errors[] = "$path: must equal " . json_encode($s['const'], JSON_UNESCAPED_UNICODE);
        }
        if (isset($s['enum']) && !in_array($d, $s['enum'], true)) {
            $errors[] = "$path: " . json_encode($d, JSON_UNESCAPED_UNICODE) . ' is not in the allowed values';
        }
        if (is_string($d)) {
            if (isset($s['minLength']) && mb_strlen($d) < $s['minLength']) {
                $errors[] = "$path: shorter than {$s['minLength']}";
            }
            if (isset($s['maxLength']) && mb_strlen($d) > $s['maxLength']) {
                $errors[] = "$path: longer than {$s['maxLength']}";
            }
            if (isset($s['pattern']) && preg_match('/' . str_replace('/', '\/', $s['pattern']) . '/u', $d) !== 1) {
                $errors[] = "$path: does not match {$s['pattern']}";
            }
            if (($s['format'] ?? null) === 'date-time' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $d) !== 1) {
                $errors[] = "$path: not an ISO-8601 date-time";
            }
        }
        if ((is_int($d) || is_float($d)) && isset($s['minimum']) && $d < $s['minimum']) {
            $errors[] = "$path: below {$s['minimum']}";
        }
        if (is_array($d) && array_is_list($d) && isset($s['items'])) {
            foreach ($d as $i => $item) {
                $this->check($s['items'], $item, "{$path}[{$i}]", $errors);
            }
            if (isset($s['maxItems']) && count($d) > $s['maxItems']) {
                $errors[] = "$path: more than {$s['maxItems']} items";
            }
        }
        if (is_array($d) && !array_is_list($d) || ($d === [] && ($s['type'] ?? null) === 'object')) {
            foreach ($s['required'] ?? [] as $k) {
                if (!array_key_exists($k, $d)) {
                    $errors[] = "$path: missing required key '$k'";
                }
            }
            $props = $s['properties'] ?? [];
            foreach ($d as $k => $v) {
                if (isset($props[$k])) {
                    $this->check($props[$k], $v, "$path.$k", $errors);
                } elseif (($s['additionalProperties'] ?? true) === false) {
                    $errors[] = "$path: unexpected key '$k' (add it to the schema in docs/contracts if it is intended)";
                } elseif (is_array($s['additionalProperties'] ?? null)) {
                    $this->check($s['additionalProperties'], $v, "$path.$k", $errors);
                }
            }
        }
    }

    /** @return array<string,mixed> */
    private function resolve(string $ref): array
    {
        if (!str_starts_with($ref, '#/definitions/')) {
            throw new \InvalidArgumentException("unsupported \$ref {$ref}");
        }
        $name = substr($ref, strlen('#/definitions/'));

        return $this->schema['definitions'][$name] ?? throw new \InvalidArgumentException("unknown definition {$name}");
    }

    /** @param list<string> $types */
    private function typeOk(array $types, mixed $d): bool
    {
        foreach ($types as $t) {
            $ok = match ($t) {
                'string'  => is_string($d),
                'integer' => is_int($d),
                'number'  => is_int($d) || is_float($d),
                'boolean' => is_bool($d),
                'null'    => $d === null,
                'array'   => is_array($d) && array_is_list($d),
                'object'  => is_array($d) && (!array_is_list($d) || $d === []),
                default   => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private function typeOf(mixed $d): string
    {
        return $d === null ? 'null' : (is_array($d) ? (array_is_list($d) ? 'array' : 'object') : get_debug_type($d));
    }
}
