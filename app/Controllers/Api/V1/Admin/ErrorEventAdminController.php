<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Libraries\AdminAudit;
use App\Libraries\CatalogCursor;
use App\Services\ErrorEventService;
use App\Validation\ErrorEvents\ErrorEventListRequest;
use App\Validation\ErrorEvents\ErrorEventShowRequest;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Error reference lookup (admin only; docs/ERROR-LOOKUP.md). Thin: validation classes in, ErrorEventService out.
 */
class ErrorEventAdminController extends BaseApiController
{
    /** GET /api/v1/admin/error-events/{ref}: every lookup (found or not) is audit-logged with the ref only. */
    public function show(string $ref = ''): ResponseInterface
    {
        $ref   = ErrorEventShowRequest::validated(['ref' => rawurldecode($ref)])['ref'];
        $event = (new ErrorEventService())->lookup($ref);

        AdminAudit::log($this->request, $this->request->auth_user ?? null, 'error_lookup', 'error_event', null, ['ref' => $ref, 'found' => $event !== null]);

        if ($event === null) {
            throw new NotFoundException(lang('ErrorLookup.not_found'));
        }

        return $this->respondSuccess($event, '');
    }

    /** GET /api/v1/admin/error-events: newest first, cursor pagination (limit <= 50). */
    public function index(): ResponseInterface
    {
        $f             = ErrorEventListRequest::validated($this->request->getGet());
        $limit         = (int) $f['limit'];
        $cursorFilters = array_diff_key($f, ['cursor' => 1, 'limit' => 1]);
        $before        = null;
        if (!empty($f['cursor'])) {
            $dec = CatalogCursor::decode((string) $f['cursor'], 'error_events', $cursorFilters);
            if ($dec === null) {
                throw new ValidationFailedException(['cursor' => lang('AdminList.cursor_invalid')]);
            }
            $before = $dec['id'];
        }

        $page = (new ErrorEventService())->list($cursorFilters, $limit, $before);
        $next = $page['has_more'] && $page['last_id'] !== null ? CatalogCursor::encode($page['last_id'], 'error_events', $cursorFilters) : null;

        return $this->respondSuccess($page['items'], '', 200, ['limit' => $limit, 'next_cursor' => $next, 'has_more' => $page['has_more']]);
    }
}
