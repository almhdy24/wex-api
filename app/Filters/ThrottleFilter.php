<?php

namespace App\Filters;

use App\Exceptions\TooManyRequestsException;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * ThrottleFilter
 *
 * Implements token-bucket rate limiting via CodeIgniter Throttler.
 * Returns 429 Too Many Requests when limits are exceeded.
 */
class ThrottleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        // Don't throttle in testing environment or local development on loopback
        $ip = $request->getIPAddress();
        $env = \App\Libraries\RuntimeEnv::name();
        if ($env === 'testing' || ($env === 'development' && ($ip === '127.0.0.1' || $ip === '::1' || $ip === 'localhost'))) {
            return null;
        }

        $throttler = Services::throttler();

        $capacity = isset($arguments[0]) ? (int) $arguments[0] : 120;
        $seconds  = isset($arguments[1]) ? (int) $arguments[1] : 60;
        $name     = isset($arguments[2]) ? (string) $arguments[2] : 'global';

        $ip = $request->getIPAddress();

        // Identity only counts when the JWT verifies (signature + expiry). An unverified or junk
        // Authorization header must never mint a fresh bucket, so such requests are keyed by IP alone.
        $uid = $this->verifiedUserId($request);

        // Outer per-IP bucket that ignores the Authorization header entirely.
        $ipCapacity = $uid === null ? $capacity : $capacity * 5; // shared NATs: logged-in users get headroom
        $buckets = [[md5('throttle_ip_' . $name . '_' . $ip), $ipCapacity]];
        if ($uid !== null) {
            $buckets[] = [md5('throttle_u_' . $name . '_' . $uid), $capacity];
        }

        foreach ($buckets as [$key, $cap]) {
            if ($throttler->check($key, $cap, $seconds) === false) {
                $retryAfter = $throttler->getTokenTime();
                if ($retryAfter < 1) {
                    $retryAfter = 60;
                }

                return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 429, lang('Api.too_many_requests'))->setHeader('Retry-After', (string) $retryAfter);
            }
        }

        return null;
    }

    private function verifiedUserId(RequestInterface $request): ?string
    {
        $h = $request->getHeaderLine('Authorization');
        if ($h === '' || !preg_match('/^Bearer\s+(.+)$/i', $h, $m)) {
            return null;
        }
        try {
            $payload = (new \App\Services\TokenService())->decodeAccessToken(trim($m[1]));
        } catch (\Throwable) {
            return null;
        }

        return empty($payload->sub) ? null : (string) $payload->sub;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
