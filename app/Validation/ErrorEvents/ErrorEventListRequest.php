<?php

declare(strict_types=1);

namespace App\Validation\ErrorEvents;

use App\Enums\ClientPlatform;
use App\Libraries\KhartoumDay;
use App\Libraries\ErrorEventSanitizer;
use App\Validation\Catalog\CatalogRequest;

/**
 * GET /admin/error-events query. Filters: status (100-599), endpoint (path prefix), date_from/date_to (Khartoum days),
 * app_version, platform. Cursor pagination only: cursor, limit (1-50, default 20).
 */
final class ErrorEventListRequest extends CatalogRequest
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT     = 50;

    protected function rules(array $query): array
    {
        $out = [];

        $status = $this->scalar($query, 'status');
        if ($status !== null) {
            $n = filter_var($status, FILTER_VALIDATE_INT);
            $n === false || $n < 100 || $n > 599 ? $this->errors['status'] = lang('ErrorLookup.status_invalid') : $out['status'] = $n;
        }

        $endpoint = $this->scalar($query, 'endpoint');
        if ($endpoint !== null) {
            $endpoint = trim($endpoint, '/');
            preg_match('/\A[A-Za-z0-9_\/-]{1,80}\z/', $endpoint) === 1 ? $out['endpoint'] = $endpoint : $this->errors['endpoint'] = lang('ErrorLookup.endpoint_invalid');
        }

        $version = $this->scalar($query, 'app_version');
        if ($version !== null) {
            ErrorEventSanitizer::appVersion($version) === $version ? $out['app_version'] = $version : $this->errors['app_version'] = lang('ErrorLookup.version_invalid');
        }

        $platform = $this->scalar($query, 'platform');
        if ($platform !== null) {
            ClientPlatform::tryFrom($platform) !== null ? $out['platform'] = $platform : $this->errors['platform'] = lang('ErrorLookup.platform_invalid');
        }

        $from = $this->scalar($query, 'date_from');
        $to   = $this->scalar($query, 'date_to');
        if ($from !== null) {
            ($s = KhartoumDay::startUtc($from)) === null ? $this->errors['date_from'] = lang('AdminList.date_invalid') : $out['created_from_utc'] = $s;
        }
        if ($to !== null) {
            ($e = KhartoumDay::endExclusiveUtc($to)) === null ? $this->errors['date_to'] = lang('AdminList.date_invalid') : $out['created_before_utc'] = $e;
        }
        if (isset($out['created_from_utc'], $out['created_before_utc']) && $out['created_from_utc'] >= $out['created_before_utc']) {
            $this->errors['date_to'] = lang('AdminList.date_order');
        }

        $cursor = $this->scalar($query, 'cursor');
        if ($cursor !== null && strlen($cursor) > 300) {
            $this->errors['cursor'] = lang('AdminList.cursor_invalid');
        }
        $out['cursor'] = $cursor;

        $out['limit'] = self::DEFAULT_LIMIT;
        $limit = $query['limit'] ?? null;
        if ($limit !== null && $limit !== '') {
            $n = filter_var($limit, FILTER_VALIDATE_INT);
            $n === false || $n < 1 || $n > self::MAX_LIMIT ? $this->errors['limit'] = lang('AdminList.limit_range') : $out['limit'] = $n;
        }

        return $out;
    }
}
