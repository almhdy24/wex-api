<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Libraries\PageText;

/**
 * Static, script-free HTML of a store page for crawlers, Google Play reviewers and browsers without JavaScript.
 * The text is the admin-edited page (plain format, docs/PAGES-FORMAT.md); everything is HTML-escaped, then only
 * https://, mailto: and tel: text and bare email addresses become links. No inline script, no external resource.
 */
class PageHtmlService
{
    public const SLUGS = ['privacy', 'terms', 'returns', 'delivery', 'contact', 'faq', 'delete-account', 'about'];

    public const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

    public const UNAVAILABLE = 'الصفحة غير متاحة حاليًا';

    /** Route of the SPA page that holds the real account-deletion form (outside the static slug list). */
    public const DELETE_FORM_PATH = '/delete-account/request';

    /** @return array{status:int,html:string,etag:?string} */
    public function render(string $slug, string $lang = 'ar'): array
    {
        $lang = $lang === 'en' ? 'en' : 'ar';
        $base = (new SeoService())->baseUrl();
        $svc  = new PageService();
        try {
            if (!in_array($slug, self::SLUGS, true)) {
                throw new NotFoundException(self::UNAVAILABLE);
            }
            $page = $svc->getPageBySlug($slug);
            $d    = $svc->publicShape($page, $lang);
        } catch (NotFoundException) {
            return ['status' => 404, 'html' => $this->unavailable($base), 'etag' => null];
        }

        $dir   = $d['lang'] === 'en' ? 'ltr' : 'rtl';
        $brand = self::e((string) (new SettingService())->get('shop_name', 'Wex Technology'));
        $t     = $d['lang'] === 'en'
            ? ['updated' => 'Last updated', 'effective' => 'Effective date', 'home' => 'Back to the store', 'form' => 'Open the account deletion form', 'other' => 'العربية']
            : ['updated' => 'آخر تحديث', 'effective' => 'تاريخ السريان', 'home' => 'العودة إلى المتجر', 'form' => 'افتح نموذج حذف الحساب', 'other' => 'English'];
        $canonical = $base . '/' . $slug . ($d['lang'] === 'en' ? '?lang=en' : '');
        $other     = $base . '/' . $slug . ($d['lang'] === 'en' ? '' : '?lang=en');
        $desc      = self::e(mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/^(?:#{2,3} |- )/mu', '', str_replace('{{delete_account_form}}', '', $d['body'])))), 0, 160));
        $meta      = [];
        if ($d['effective_date']) {
            $meta[] = $t['effective'] . ': ' . self::e(PageText::formatDate($d['effective_date'], $d['lang']) ?: (string) $d['effective_date']);
        }
        if ($d['updated_at']) {
            $meta[] = $t['updated'] . ': <time datetime="' . self::e($d['updated_at']) . '">' . self::e(substr($d['updated_at'], 0, 10)) . '</time>';
        }
        $hasEn = trim((string) ($page->body_en ?? '')) !== '';
        $toggle = ($d['lang'] === 'en' || $hasEn) ? '<a href="' . self::e($other) . '" hreflang="' . ($d['lang'] === 'en' ? 'ar' : 'en') . '">' . $t['other'] . '</a> · ' : '';

        $html = '<!doctype html><html lang="' . $d['lang'] . '" dir="' . $dir . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($d['title']) . ' | ' . $brand . '</title>'
            . '<meta name="description" content="' . $desc . '">'
            . '<link rel="canonical" href="' . self::e($canonical) . '">'
            . '<style>body{font-family:system-ui,"Segoe UI",Tahoma,Arial,sans-serif;line-height:1.9;margin:0;background:#fff;color:#1a1a1a}'
            . 'main{max-width:46rem;margin:0 auto;padding:1.5rem 1rem 3rem}h1{font-size:1.6rem}h2{font-size:1.25rem;margin-top:2rem}h3{font-size:1.05rem}'
            . 'a{color:#0b4f9c}.meta,nav{color:#555;font-size:.9rem}</style></head><body><main>'
            . '<nav><a href="/">' . $t['home'] . '</a> · ' . $toggle . '<a href="/contact">' . $brand . '</a></nav>'
            . '<article><h1>' . self::e($d['title']) . '</h1>'
            . ($meta !== [] ? '<p class="meta">' . implode(' · ', $meta) . '</p>' : '')
            . $this->body($d['body'], $t['form'])
            . '</article></main></body></html>';

        return ['status' => 200, 'html' => $html, 'etag' => $d['etag']];
    }

    private function unavailable(string $base): string
    {
        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . self::UNAVAILABLE . '</title></head><body><main><h1>' . self::UNAVAILABLE . '</h1>'
            . '<p><a href="' . self::e($base) . '/">العودة إلى المتجر</a></p></main></body></html>';
    }

    /** Plain text -> HTML blocks: "## " h2, "### " h3, "- " list, blank line = paragraph, {{delete_account_form}} = link to the form page. */
    private function body(string $text, string $formLabel): string
    {
        $out  = '';
        $n    = 0;
        foreach (preg_split('/\n{2,}/', trim($text)) ?: [] as $block) {
            $lines = explode("\n", trim($block));
            if (trim($block) === '{{delete_account_form}}') {
                $out .= '<p><a href="' . self::DELETE_FORM_PATH . '">' . self::e($formLabel) . '</a></p>';
                continue;
            }
            $list = [];
            $flush = function () use (&$list, &$out): void {
                if ($list !== []) {
                    $out .= '<ul>' . implode('', array_map(fn (string $i): string => '<li>' . self::inline($i) . '</li>', $list)) . '</ul>';
                    $list = [];
                }
            };
            $para = [];
            foreach ($lines as $line) {
                if (str_starts_with($line, '### ') || str_starts_with($line, '## ')) {
                    $flush();
                    if ($para !== []) {
                        $out .= '<p>' . implode('<br>', array_map([self::class, 'inline'], $para)) . '</p>';
                        $para = [];
                    }
                    $lvl  = str_starts_with($line, '### ') ? 3 : 2;
                    $out .= '<h' . $lvl . ' id="s' . (++$n) . '">' . self::inline(substr($line, $lvl + 1)) . '</h' . $lvl . '>';
                } elseif (str_starts_with($line, '- ')) {
                    if ($para !== []) {
                        $out .= '<p>' . implode('<br>', array_map([self::class, 'inline'], $para)) . '</p>';
                        $para = [];
                    }
                    $list[] = substr($line, 2);
                } else {
                    $flush();
                    $para[] = $line;
                }
            }
            $flush();
            if ($para !== []) {
                $out .= '<p>' . implode('<br>', array_map([self::class, 'inline'], $para)) . '</p>';
            }
        }

        return $out;
    }

    /** Escape, then link https:// URLs, mailto:/tel: text and bare email addresses. */
    private static function inline(string $s): string
    {
        $s = self::e($s);

        return preg_replace_callback(
            '~(https://(?:(?!&quot;|&#039;|&lt;|&gt;)[^\s<])*[^\s<.,;:!?)\x{060C}\x{061B};]|mailto:[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}|tel:\+?[0-9][0-9\-]{4,}|\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b)~u',
            static function (array $m): string {
                $t    = $m[1];
                $href = str_contains($t, '@') && !str_starts_with($t, 'mailto:') ? 'mailto:' . $t : $t;

                return '<a href="' . $href . '" rel="noopener nofollow">' . $t . '</a>';
            },
            $s
        ) ?? $s;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
