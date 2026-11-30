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
    public static function apply(RequestInterface $request, ResponseInterface $response, int $maxAge = 60, int $swr = 120): ResponseInterface
    {
        $body = (string) $response->getBody();
        $etag = 'W/"' . substr(md5($body), 0, 24) . '"';
        $response->setHeader('ETag', $etag);
        if (!$request->hasHeader('Authorization')) {
            $response->setHeader('Cache-Control', sprintf('public, max-age=%d, stale-while-revalidate=%d', $maxAge, $swr));
        }
        $response->hasHeader('Vary') ? $response->appendHeader('Vary', 'Accept-Encoding') : $response->setHeader('Vary', 'Accept-Encoding');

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
        $strip = static fn (string $t): string => trim(preg_replace('#^W/#', '', trim($t)));
        foreach (explode(',', $header) as $cand) {
            if ($strip($cand) === '*' || $strip($cand) === $strip($etag)) {
                return true;
            }
        }

        return false;
    }
}
