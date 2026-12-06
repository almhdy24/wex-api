<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Cache-Control + weak, data-derived ETag for public catalog responses. A matching If-None-Match
 * turns the SAME response object into a 304, so CORS / request-id / security headers added by the
 * after-filters stay on it. Compression is left to the web server (mod_deflate, see public/.htaccess),
 * which is why the validator is weak.
 */
final class HttpCache
{
    /**
     * @param ?string $validator content version to use instead of the body digest (a page's own etag)
     * @param bool $revalidate emit `public, max-age=N, must-revalidate` (no stale-while-revalidate)
     */
    public static function apply(RequestInterface $request, ResponseInterface $response, int $maxAge = 60, int $swr = 120, ?string $validator = null, bool $revalidate = false): ResponseInterface
    {
        $body = (string) $response->getBody();
        $etag = 'W/"' . ($validator ?? substr(md5($body), 0, 24)) . '"';
        $response->setHeader('ETag', $etag);
        // Catalog responses are public data. A request that carries credentials must never land in a shared cache.
        // removeHeader first: CI would otherwise keep its default no-store directives next to ours
        $response->removeHeader('Cache-Control');
        $response->setHeader('Cache-Control', $request->hasHeader('Authorization')
            ? 'private, no-cache'
            : ($revalidate ? sprintf('public, max-age=%d, must-revalidate', $maxAge) : sprintf('public, max-age=%d, stale-while-revalidate=%d', $maxAge, $swr)));
        // messages follow Accept-Language, bodies are compressed per Accept-Encoding
        foreach (['Accept-Encoding', 'Accept-Language'] as $v) {
            $response->hasHeader('Vary') ? $response->appendHeader('Vary', $v) : $response->setHeader('Vary', $v);
        }

        if (self::matches($request->getHeaderLine('If-None-Match'), $etag)) {
            return $response->setStatusCode(304)->setBody('');
        }

        return $response;
    }

    private static function matches(string $header, string $etag): bool
    {
        if ($header === '') {
            return false;
        }
        // Apache mod_deflate appends "-gzip" (or "-br") inside the quotes of the ETag it sends, so the client sends that
        // form back; without dropping it, 304 never matched in production (found by curl, Round C.7).
        $strip = static fn (string $t): string => preg_replace('#-(gzip|br|deflate)"$#', '"', trim(preg_replace('#^W/#', '', trim($t))));
        foreach (explode(',', $header) as $cand) {
            if ($strip($cand) === '*' || $strip($cand) === $strip($etag)) {
                return true;
            }
        }

        return false;
    }
}
