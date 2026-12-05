<?php

namespace App\Controllers\Api\V1;

use App\Services\CronRunner;
use App\Services\Installer;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Internal endpoints for shared hosting without SSH/crontab. Both are 404 unless their
 * secret is configured, so they are invisible on installs that do not use them.
 */
class InternalController extends BaseApiController
{
    /**
     * POST /api/v1/internal/cron   header: X-Cron-Token: <CRON_TOKEN>
     * GET  /api/v1/internal/cron?token=...   only when CRON_ALLOW_QUERY_TOKEN=true
     *      (Plesk "Fetch a URL" cannot send headers; the token then appears in access logs).
     */
    public function cron(): ResponseInterface
    {
        if (strlen((string) env('CRON_TOKEN', '')) < 32) {
            return $this->respondError(lang('Api.route_not_found'), 404);
        }

        $presented = $this->request->getHeaderLine('X-Cron-Token');
        if ($presented === '' && strtoupper($this->request->getMethod()) === 'GET'
            && filter_var(env('CRON_ALLOW_QUERY_TOKEN', false), FILTER_VALIDATE_BOOLEAN)) {
            $presented = (string) $this->request->getGet('token');
        }

        if (!CronRunner::tokenIsValid($presented)) {
            return $this->respondError('غير مصرّح بتنفيذ المهام المجدولة.', 403);
        }

        $result = (new CronRunner())->run();

        return $this->respondSuccess($result, $result['status'] === 'busy' ? 'تنفيذ سابق ما زال قيد التشغيل.' : 'نُفّذت المهام المجدولة.', $result['status'] === 'busy' ? 409 : 200);
    }

    /**
     * POST /api/v1/internal/install   header: X-Install-Token: <INSTALL_TOKEN>
     * body (first run only): {"admin_email": "...", "admin_name": "..."}
     */
    public function install(): ResponseInterface
    {
        $installer = new Installer();
        if (!$installer->isEnabled()) {
            return $this->respondError(lang('Api.route_not_found'), 404);
        }
        // Token first: callers without the secret learn nothing (not even whether it is installed).
        if (!$installer->tokenIsValid($this->request->getHeaderLine('X-Install-Token'))) {
            return $this->respondError('رمز التثبيت غير صحيح.', 403);
        }
        if ($installer->isLocked()) {
            return $this->respondError('المتجر مثبّت مسبقًا. احذف INSTALL_TOKEN من ملف .env.', 410);
        }

        $body = $this->getJsonBody();
        $result = $installer->install(
            (string) ($body['admin_email'] ?? ''),
            (string) ($body['admin_name'] ?? 'مسؤول المتجر'),
            \App\Libraries\Input::bool($body['sample_content'] ?? false)
        );

        return $this->respondSuccess($result, 'اكتمل التثبيت. احذف INSTALL_TOKEN من ملف .env الآن.');
    }

    /**
     * POST /api/v1/internal/upgrade   header: X-Cron-Token: <CRON_TOKEN>
     * After uploading an upgrade zip: runs pending migrations and the idempotent policy-pages seeder (nothing to do
     * returns the same success). Header only; never accepts the token in the query string.
     */
    public function upgrade(): ResponseInterface
    {
        if (strlen((string) env('CRON_TOKEN', '')) < 32) {
            return $this->respondError(lang('Api.route_not_found'), 404);
        }
        if (!CronRunner::tokenIsValid($this->request->getHeaderLine('X-Cron-Token'))) {
            return $this->respondError('غير مصرّح.', 403);
        }

        // `{"specs":"audit"|"dry-run"|"apply"}`: the spec-engine rollout without a shell (HelioHost has no SSH).
        // Only this action runs then (no migrations, no pages). audit and dry-run never write; apply is additive,
        // idempotent and transactional (docs/SPEC-ENGINE-ROLLOUT.md).
        $body = $this->request->getJSON(true);
        $specs = is_array($body) && isset($body['specs']) ? (string) $body['specs'] : null;
        if ($specs !== null) {
            return $this->specsAction($specs, is_array($body['map'] ?? null) ? $body['map'] : []);
        }

        $runner = service('migrations')->setNamespace(null);
        $before = count($runner->findMigrations());
        $runner->latest();
        log_message('notice', 'Upgrade: migrations brought to latest.');
        // Store pages: missing ones are created, an edited page is never touched (idempotent).
        $pages = (new \App\Services\PolicyPagesSeeder())->seed();
        log_message('notice', 'Upgrade: policy pages seeded: ' . json_encode($pages));
        // After seeding (the pages now exist): old FAQ entries into the faq page, legacy duplicate pages deactivated. Idempotent.
        (new \App\Services\LegacyPagesDeactivator())->run();
        $faq = (new \App\Services\FaqPageConverter())->run();
        log_message('notice', 'Upgrade: faq migration: ' . ($faq['status'] ?? ''));

        return $this->respondSuccess(['migrated' => true, 'known_migrations' => $before, 'pages' => $pages], 'حُدّثت قاعدة البيانات.');
    }

    /** @param array<string,string> $map definition slug => real category slug */
    private function specsAction(string $mode, array $map): ResponseInterface
    {
        if (!in_array($mode, ['audit', 'dry-run', 'apply', 'reindex'], true)) {
            return $this->respondError('specs يجب أن تكون audit أو dry-run أو apply أو reindex.', 422);
        }
        if ($mode === 'reindex') {
            \App\Services\SpecSchemaService::flush();
            return $this->respondSuccess(['mode' => $mode, 'reindexed' => (new \App\Services\CatalogIndexService())->rebuildAll(200)], 'أُعيد بناء فهرس البحث والفلاتر.');
        }
        $db = \Config\Database::connect();
        $map = array_filter(array_map('strval', $map), static fn ($v, $k) => is_string($k) && $v !== '', ARRAY_FILTER_USE_BOTH);
        if ($mode === 'audit') {
            $report = \App\Libraries\SpecEngineAudit::report($db);
            return $this->respondSuccess(['mode' => $mode, 'lines' => \App\Libraries\SpecEngineAudit::lines($report), 'report' => $report], 'تقرير محرك المواصفات.');
        }
        $plan = \App\Libraries\SpecEngineSeeding::plan($db, $map);
        $lines = \App\Commands\SpecsSeed::describe($plan);
        if ($mode === 'dry-run' || !$plan['tables_ok']) {
            return $this->respondSuccess(['mode' => 'dry-run', 'written' => false, 'totals' => $plan['totals'], 'skipped' => $plan['skipped'], 'lines' => $lines], 'معاينة بلا كتابة.');
        }
        try {
            $manifest = \App\Libraries\SpecEngineSeeding::apply($db, $plan);
        } catch (\Throwable $e) {
            log_message('error', 'specs apply failed: ' . $e->getMessage());
            return $this->respondError('تعذر استيراد المواصفات وأُلغيت العملية كاملة. لم يتغير شيء.', 500);
        }
        \App\Services\SpecSchemaService::flush();
        $file = null;
        if ($manifest['fields'] !== [] || $manifest['types'] !== []) {
            $file = WRITEPATH . 'spec-seed-' . gmdate('Ymd-His') . '.json';
            file_put_contents($file, json_encode($manifest));
        }
        log_message('notice', 'Upgrade: specs applied: ' . json_encode(array_map('count', $manifest)));

        return $this->respondSuccess(['mode' => 'apply', 'written' => $file !== null, 'inserted' => array_map('count', $manifest), 'manifest' => $file !== null ? basename($file) : null, 'next' => 'send {"specs":"reindex"}'], 'استُورد محرك المواصفات.');
    }
}
