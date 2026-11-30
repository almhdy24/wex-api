<?php

declare(strict_types=1);

namespace App\Validation\Audit;

use App\Libraries\KhartoumDay;
use App\Validation\Catalog\CatalogRequest;

/**
 * GET /admin/audit-logs query. Filters: action (comma list up to 10; a trailing * is a prefix, e.g. media_*),
 * entity, user_id, date_from/date_to (Khartoum days -> UTC window). Cursor mode when `cursor` or `limit` (max 50)
 * is sent; otherwise page/per_page.
 */
final class AdminAuditListRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $out = [];

        $action = $this->scalar($query, 'action');
        if ($action !== null) {
            $parts = array_values(array_unique(array_filter(array_map('trim', explode(',', $action)), static fn ($p) => $p !== '')));
            $ok = $parts !== [] && count($parts) <= 10;
            foreach ($parts as $p) {
                $ok = $ok && preg_match('/\A[a-z0-9_]{1,50}\*?\z/', $p) === 1;
            }
            $ok ? $out['actions'] = $parts : $this->errors['action'] = lang('AdminList.audit_action_invalid');
        }

        $entity = $this->scalar($query, 'entity');
        if ($entity !== null) {
            preg_match('/\A[a-z0-9_]{1,50}\z/', $entity) === 1 ? $out['entity'] = $entity : $this->errors['entity'] = lang('AdminList.audit_entity_invalid');
        }

        $uid = $this->scalar($query, 'user_id');
        if ($uid !== null) {
            $n = filter_var($uid, FILTER_VALIDATE_INT);
            $n === false || $n < 1 ? $this->errors['user_id'] = lang('AdminList.audit_user_invalid') : $out['user_id'] = $n;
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
        $out['limit']  = null;
        $limit = $query['limit'] ?? null;
        if ($limit !== null && $limit !== '') {
            $n = filter_var($limit, FILTER_VALIDATE_INT);
            $n === false || $n < 1 || $n > 50 ? $this->errors['limit'] = lang('AdminList.limit_range') : $out['limit'] = $n;
        }
        $out['cursor_mode'] = $cursor !== null || $out['limit'] !== null;

        return $out;
    }
}
