<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Entities\AuditLog;
use App\Exceptions\ValidationFailedException;
use App\Libraries\AuditRedactor;
use App\Libraries\CatalogCursor;
use App\Models\AuditLogModel;
use App\Models\UserModel;
use App\Validation\Audit\AdminAuditListRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * AuditAdminController
 *
 * Audit trail viewer for administrative actions and security events.
 * Accessible by Admin only. `details` is redacted on every read (secrets masked, bank numbers last 4).
 */
class AuditAdminController extends BaseApiController
{
    protected AuditLogModel $auditLogs;
    protected UserModel $users;

    public function __construct(
        ?AuditLogModel $auditLogs = null,
        ?UserModel $users = null
    ) {
        $this->auditLogs = $auditLogs ?? new AuditLogModel();
        $this->users     = $users ?? new UserModel();
    }

    /**
     * GET /api/v1/admin/audit-logs
     *
     * Filters: action (comma list, trailing * = prefix), entity, user_id, date_from/date_to (Khartoum days).
     * Paging: page/per_page, or cursor/limit (meta.next_cursor, newest first). meta.total is always present.
     */
    public function index(): ResponseInterface
    {
        $filters    = AdminAuditListRequest::validated($this->request->getGet());
        $cursorMode = (bool) $filters['cursor_mode'];
        [$page, $perPage] = $this->getPaginationParams();
        if ($cursorMode) {
            $perPage = (int) ($filters['limit'] ?? 20);
        }

        $builder = $this->auditLogs->applyFilters($filters);
        $total   = $builder->countAllResults(false);

        $hasMore    = false;
        $nextCursor = null;
        if ($cursorMode) {
            $cursorFilters = array_diff_key($filters, ['cursor' => 1, 'limit' => 1, 'cursor_mode' => 1]);
            if (!empty($filters['cursor'])) {
                $dec = CatalogCursor::decode((string) $filters['cursor'], 'audit_logs', $cursorFilters);
                if ($dec === null) {
                    throw new ValidationFailedException(['cursor' => lang('AdminList.cursor_invalid')]);
                }
                $builder->where('id <', $dec['id']);
            }
            $logs    = $builder->orderBy('id', 'DESC')->findAll($perPage + 1);
            $hasMore = count($logs) > $perPage;
            $logs    = array_slice($logs, 0, $perPage);
            if ($hasMore && $logs !== []) {
                $nextCursor = CatalogCursor::encode((int) end($logs)->id, 'audit_logs', $cursorFilters);
            }
        } else {
            $logs = $builder->orderBy('id', 'DESC')->findAll($perPage, ($page - 1) * $perPage);
        }

        // Preload actors
        $userIds = array_values(array_filter(array_map(fn($l) => $l->user_id, $logs)));
        $usersMap = [];
        if (!empty($userIds)) {
            $userRows = $this->users->whereIn('id', $userIds)->findAll();
            foreach ($userRows as $u) {
                $usersMap[$u->id] = [
                    'id'    => $u->id,
                    'name'  => $u->name,
                    'email' => $u->email,
                ];
            }
        }

        $items = array_map(function (AuditLog $l) use ($usersMap) {
            return [
                'id'         => $l->id,
                'user'       => $l->user_id ? ($usersMap[$l->user_id] ?? null) : null,
                'action'     => $l->action,
                'entity'     => $l->entity,
                'entity_id'  => $l->entity_id,
                'details'    => AuditRedactor::redact($l->getDetails()),
                'ip'         => $l->ip,
                'created_at' => $l->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($l->created_at)) : null,
            ];
        }, $logs);

        $meta = $cursorMode
            ? ['limit' => $perPage, 'next_cursor' => $nextCursor, 'has_more' => $hasMore, 'total' => $total]
            : ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage)];

        return $this->respondSuccess($items, 'سجل العمليات الإدارية', ResponseInterface::HTTP_OK, $meta);
    }
}
