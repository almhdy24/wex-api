<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * Owner decision (final): NO returns after receipt. The customer inspects the device at pickup or delivery; a clear
 * technical defect the device page did not state gets a full immediate refund by transfer to the paying account; in every
 * other case there is no return and no refund. Page text may not promise anything else.
 *
 * Port of wex-web tools/lint_returns.py (check_sentence); the patterns live in data/returns_guard_patterns.json
 * (kept out of the code so the copy linters do not read them as copy). Negated clauses pass. Rules returned:
 *   returns-period      a period in days/hours/weeks next to a return/refund term
 *   returns-window      "within a period" promise next to a return/refund term
 *   costs               a handling-type charge or any deduction on a return/refund
 *   returns-accepted    returns/refunds/exchanges accepted, allowed or possible (not negated)
 * Run it per line of text (the sentence splitter works on one line, like the web linter).
 */
final class ReturnsPolicyGuard
{
    /** @var array<string,string>|null */
    private static ?array $p = null;

    /** @return list<array{0:string,1:string}> [rule, message] per distinct rule, [] = consistent with the owner policy */
    public static function check(string $text): array
    {
        $p   = self::patterns();
        $t   = self::norm($text);
        $out = [];

        foreach (preg_split($p['splitSent'], $t) ?: [] as $sent) {
            if (preg_match($p['question'], $sent) === 1) {
                continue; // a question promises nothing
            }
            foreach (preg_split($p['splitClause'], $sent) ?: [] as $clause) {
                $negated = preg_match($p['neg'], $clause) === 1;
                if (preg_match($p['restock'], $clause) === 1 && !$negated) {
                    $out[] = ['costs', 'cost'];
                }
                $hasRet = preg_match($p['retAr'], $clause) === 1
                    || preg_match($p['retEn'], (string) preg_replace($p['returnsTo'], '', $clause)) === 1;
                if (!$hasRet) {
                    continue;
                }
                if ((preg_match($p['periodAr'], $clause) === 1 || preg_match($p['periodEn'], $clause) === 1)
                    && !($negated && preg_match($p['num'], $clause) !== 1)) {
                    $out[] = ['returns-period', 'period'];
                } elseif ((preg_match($p['withinAr'], $clause) === 1 || preg_match($p['withinEn'], $clause) === 1) && !$negated) {
                    $out[] = ['returns-window', 'within a period'];
                }
                if (preg_match($p['restock'], $clause) === 1 || (!$negated && (preg_match($p['feeAr'], $clause) === 1 || preg_match($p['feeEn'], $clause) === 1))) {
                    $out[] = ['costs', 'cost or deduction'];
                }
                if (!$negated && (preg_match($p['acceptAr'], $clause) === 1 || preg_match($p['acceptEn'], $clause) === 1)) {
                    $out[] = ['returns-accepted', 'returns accepted'];
                }
            }
        }
        $seen = [];
        $uniq = [];
        foreach ($out as $r) {
            if (!isset($seen[$r[0]])) {
                $seen[$r[0]] = true;
                $uniq[]      = $r;
            }
        }

        return $uniq;
    }

    /** Field error or null. */
    public static function message(string $text): ?string
    {
        return self::check($text) === [] ? null : lang('Pages.returns_contradiction');
    }

    /** @return array<string,string> */
    private static function patterns(): array
    {
        return self::$p ??= json_decode((string) file_get_contents(__DIR__ . '/data/returns_guard_patterns.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function norm(string $s): string
    {
        $s = preg_replace('/[\x{064B}-\x{0670}\x{0640}\x{2060}\x{200C}\x{200D}]/u', '', $s) ?? $s;

        return preg_replace('/\s+/u', ' ', $s) ?? $s;
    }
}
