<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Libraries\PageText;
use App\Libraries\ReturnsPolicyGuard;

/**
 * Validation of one page write (POST /admin/pages, PATCH /admin/pages/{id}).
 * Fields: slug, title (<= 120), body (<= 60000), title_en / body_en (optional English text), effective_date (YYYY-MM-DD or empty),
 * is_active. Text is plain: tags are stripped, links limited to https:/mailto:/tel:, only known {{tokens}}, no banned
 * phrases, no reference-currency words, nothing that contradicts the return policy.
 * Protected pages (Google Play requires them) can never be emptied, shortened below 300 characters or deactivated;
 * delete-account must keep {{delete_account_form}} and privacy must keep {{contact_email}}.
 */
final class PageRequest
{
    public const PROTECTED_SLUGS = ['privacy', 'terms', 'delete-account'];
    public const RESERVED_SLUGS  = ['overrides'];
    public const PROTECTED_MIN   = 300;
    public const MAX_SLUG        = 64;

    /** Tokens a protected page must keep: slug => token. */
    private const REQUIRED_TOKEN = ['delete-account' => PageText::FORM_TOKEN, 'privacy' => 'contact_email'];

    /**
     * @param array<string,mixed> $data request body
     * @param ?array<string,mixed> $existing the stored page (update) or null (create)
     * @return array{0:array<string,mixed>,1:array<string,string>} [clean fields to store, field => message]
     */
    public static function check(array $data, ?array $existing): array
    {
        $clean  = [];
        $errors = [];
        $creating = $existing === null;
        $slug     = $existing['slug'] ?? '';

        if ($creating || array_key_exists('slug', $data)) {
            $v = is_string($data['slug'] ?? null) ? trim($data['slug']) : '';
            if ($v === '' || mb_strlen($v) > self::MAX_SLUG || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $v) !== 1) {
                $errors['slug'] = lang('Pages.slug_invalid');
            } elseif (in_array($v, self::RESERVED_SLUGS, true)) {
                $errors['slug'] = lang('Pages.slug_reserved');
            } elseif (!$creating && $v !== $slug && self::isProtected($slug)) {
                $errors['slug'] = lang('Pages.protected_slug');
            } else {
                $clean['slug'] = $v;
                $slug          = $v;
            }
        }
        $protected = self::isProtected($slug);

        $title = self::text($data, 'title', $creating, 'title_required', PageText::MAX_TITLE, $clean, $errors, false);
        $body  = self::text($data, 'body', $creating, 'body_required', PageText::MAX_BODY, $clean, $errors, true);
        foreach (['title_en' => PageText::MAX_TITLE, 'body_en' => PageText::MAX_BODY] as $f => $max) {
            if (array_key_exists($f, $data)) {
                $v = self::text($data, $f, false, '', $max, $clean, $errors, $f === 'body_en');
                if ($v === '' && !isset($errors[$f])) {
                    $clean[$f] = null;
                }
            }
        }

        if ($protected) {
            foreach (['body' => $body, 'body_en' => $clean['body_en'] ?? null] as $f => $v) {
                if ($v === null || isset($errors[$f])) {
                    continue;
                }
                if ($v === '' && $f === 'body') {
                    $errors[$f] = lang('Pages.protected_empty');
                } elseif ($f === 'body' && mb_strlen($v) < self::PROTECTED_MIN) {
                    $errors[$f] = lang('Pages.protected_min', [self::PROTECTED_MIN]);
                } elseif (isset(self::REQUIRED_TOKEN[$slug]) && $v !== '' && !self::hasToken($v, self::REQUIRED_TOKEN[$slug])) {
                    $errors[$f] = lang($slug === 'privacy' ? 'Pages.need_email_token' : 'Pages.need_form_token', ['{{' . self::REQUIRED_TOKEN[$slug] . '}}']);
                }
            }
            if ($title === '' && array_key_exists('title', $data)) {
                $errors['title'] = lang('Pages.title_required');
            }
        }

        if (array_key_exists('effective_date', $data)) {
            $d = $data['effective_date'];
            if ($d === null || $d === '') {
                $clean['effective_date'] = null;
            } elseif (is_string($d) && self::isDate($d)) {
                $clean['effective_date'] = $d;
            } else {
                $errors['effective_date'] = lang('Pages.date_invalid');
            }
        }
        if (array_key_exists('is_active', $data)) {
            $on = \App\Libraries\Input::bool($data['is_active']);
            if (!$on && $protected) {
                $errors['is_active'] = lang('Pages.protected_inactive');
            } else {
                $clean['is_active'] = (int) $on;
            }
        }

        return [$clean, $errors];
    }

    public static function isProtected(string $slug): bool
    {
        return in_array($slug, self::PROTECTED_SLUGS, true);
    }

    /** Sanitises + validates one text field into $clean; returns the sanitised text or null when the field was not sent. */
    private static function text(array $data, string $f, bool $required, string $requiredKey, int $max, array &$clean, array &$errors, bool $lines): ?string
    {
        if (!array_key_exists($f, $data) && !$required) {
            return null;
        }
        $raw = $data[$f] ?? '';
        if (!is_string($raw)) {
            $errors[$f] = lang($requiredKey !== '' ? 'Pages.' . $requiredKey : 'Pages.body_required');

            return '';
        }
        $v = PageText::sanitize($raw);
        if ($v === '' && $requiredKey !== '') {
            $errors[$f] = lang('Pages.' . $requiredKey);

            return '';
        }
        $err = PageText::check($f, $v, $max);
        if ($err === [] && $v !== '') {
            foreach ($lines ? explode("\n", $v) : [$v] as $line) {
                if (ReturnsPolicyGuard::check($line) !== []) {
                    $err[$f] = ReturnsPolicyGuard::message($line);
                    break;
                }
            }
        }
        if ($err !== []) {
            $errors += $err;
        } else {
            $clean[$f] = $v;
        }

        return $v;
    }

    private static function hasToken(string $text, string $token): bool
    {
        return preg_match('/\{\{\s*' . preg_quote($token, '/') . '\s*\}\}/u', $text) === 1;
    }

    private static function isDate(string $s): bool
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);

        return $d !== false && $d->format('Y-m-d') === $s;
    }
}
