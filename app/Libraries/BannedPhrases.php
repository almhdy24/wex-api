<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Banned marketing phrases (docs/copy/banned_phrases.txt, runtime copy app/Libraries/data/banned_phrases.txt).
 * find() returns the first banned term contained in a text (whole-word, normalised) or null.
 * Every admin field that reaches customers goes through check() (promotions, trust points, notification
 * composer, condition notes), which yields the single 422 message from lang('Copy.banned_phrase').
 */
final class BannedPhrases
{
    /** @var list<array{term:string,norm:string}>|null */
    private static ?array $terms = null;

    public static function find(string $text): ?string
    {
        $hay = ' ' . self::normalise($text) . ' ';
        foreach (self::terms() as $t) {
            if (str_contains($hay, ' ' . $t['norm'] . ' ')) {
                return $t['term'];
            }
        }

        return null;
    }

    /** Field error message or null when the text is clean. */
    public static function check(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $term = self::find($text);

        return $term === null ? null : lang('Copy.banned_phrase', ['term' => $term]);
    }

    /**
     * @param array<string,mixed> $data
     * @param list<string> $fields
     * @return array<string,string> field => message
     */
    public static function checkFields(array $data, array $fields): array
    {
        $errors = [];
        foreach ($fields as $f) {
            if (isset($data[$f]) && is_string($data[$f]) && ($m = self::check($data[$f])) !== null) {
                $errors[$f] = $m;
            }
        }

        return $errors;
    }

    /** Lowercase, strip tashkeel/tatweel, unify alef/ya/ta marbuta, punctuation to spaces, collapse whitespace. */
    public static function normalise(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}-\x{200F}\x{2060}]/u', '', $s) ?? $s;
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
        $s = preg_replace('/[^\p{L}\p{N}%]+/u', ' ', $s) ?? $s;

        return trim($s);
    }

    /** @return list<array{term:string,norm:string}> */
    private static function terms(): array
    {
        if (self::$terms !== null) {
            return self::$terms;
        }
        $out  = [];
        $path = APPPATH . 'Libraries/data/banned_phrases.txt';
        foreach (is_file($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $out[] = ['term' => $line, 'norm' => self::normalise($line)];
        }

        return self::$terms = $out;
    }
}
