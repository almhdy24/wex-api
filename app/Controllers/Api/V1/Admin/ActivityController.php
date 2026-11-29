<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\StaffActivity;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/admin/activity?since=<id>&limit=<n>
 *
 * Staff bell feed built from order events. `since` is the last event id the client has seen; the
 * response carries `meta.cursor` (the highest id scanned) so the next poll sends it back.
 * Without `since` it returns the latest items and the cursor, which lets a fresh page start silently.
 */
class ActivityController extends BaseApiController
{
    public function feed(): ResponseInterface
    {
        $since = (int) $this->request->getGet('since');
        $limit = max(1, min(50, (int) ($this->request->getGet('limit') ?: 20)));

        $db      = db_connect();
        $builder = $db->table('order_events e')
            ->select('e.id, e.event_type, e.to_status, e.created_at, o.order_number')
            ->join('orders o', 'o.id = e.order_id')
            ->whereIn('e.event_type', ['order_created', 'status_changed', 'order_expired']);

        if ($since > 0) {
            $rows = $builder->where('e.id >', $since)->orderBy('e.id', 'ASC')->limit(200)->get()->getResultArray();
        } else {
            $rows = array_reverse($builder->orderBy('e.id', 'DESC')->limit($limit * 3)->get()->getResultArray());
        }

        $cursor = $since;
        $items  = [];
        foreach ($rows as $r) {
            $cursor = max($cursor, (int) $r['id']);
            $d = StaffActivity::describe((string) $r['event_type'], $r['to_status'] ?? null, (string) $r['order_number']);
            if ($d === null) {
                continue;
            }
            $items[] = $d + [
                'id'           => (int) $r['id'],
                'order_number' => $r['order_number'],
                'created_at'   => gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $r['created_at'])),
            ];
        }
        $items = array_slice(array_reverse($items), 0, $limit); // newest first

        return $this->respondSuccess($items, 'نشاط الطلبات', ResponseInterface::HTTP_OK, ['cursor' => $cursor]);
    }
}
