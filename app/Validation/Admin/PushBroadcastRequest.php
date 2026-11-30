<?php

declare(strict_types=1);

namespace App\Validation\Admin;

use App\Validation\Store\StoreRequest;

/** POST /admin/push/broadcast {title<=120, body<=500, link?, segment: all|customers|with-open-orders, scheduled_at?}. */
final class PushBroadcastRequest extends StoreRequest
{
    public const SEGMENTS = ['all', 'customers', 'with-open-orders'];

    protected function rules(array $body, bool $partial): array
    {
        $str = static fn (string $k, string $d = ''): string => is_scalar($body[$k] ?? null) ? trim((string) $body[$k]) : $d;
        $title   = $str('title');
        $msg     = $str('body');
        $link    = $str('link', '/notifications');
        $segment = $str('segment', 'customers');
        $sched   = !empty($body['scheduled_at']) && is_scalar($body['scheduled_at']) ? (string) $body['scheduled_at'] : null;

        if ($title === '' || mb_strlen($title) > 120) {
            $this->errors['title'] = lang('AdminList.broadcast_title_invalid');
        }
        if ($msg === '' || mb_strlen($msg) > 500) {
            $this->errors['body'] = lang('AdminList.broadcast_body_invalid');
        }
        foreach (['title' => $title, 'body' => $msg] as $f => $text) {
            if (!isset($this->errors[$f]) && ($m = \App\Libraries\BannedPhrases::check($text)) !== null) {
                $this->errors[$f] = $m;
            }
        }
        if (!in_array($segment, self::SEGMENTS, true)) {
            $this->errors['segment'] = lang('AdminList.broadcast_segment_invalid');
        }
        if ($link !== '' && (!str_starts_with($link, '/') || str_starts_with($link, '//'))) {
            $this->errors['link'] = lang('AdminList.broadcast_link_invalid');
        }
        if ($sched !== null && strtotime($sched) === false) {
            $this->errors['scheduled_at'] = lang('AdminList.broadcast_schedule_invalid');
        }

        return ['title' => $title, 'body' => $msg, 'link' => $link !== '' ? $link : '/notifications', 'segment' => $segment, 'scheduled_at' => $sched];
    }
}
