<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/version   read-only, no auth, never cached.
 * {commit, built_at, features[], spec_engine} so the admin can tell when its build needs API routes the live server
 * does not have yet (a partial upload). No environment, host, paths or secrets.
 */
class VersionController extends BaseApiController
{
    /**
     * Feature keys this API build serves. Add a key in the SAME commit that adds the routes; the admin lists the keys
     * it needs in src/admin/capabilities.js (wex-web).
     */
    public const FEATURES = [
        'version',              // this endpoint
        'spec_admin',           // /admin/spec-schema, /admin/spec-fields*, /admin/spec-options*, /admin/product-types*
        'spec_option_add',      // POST /admin/spec-fields/{id}/options (idempotent by label)
        'spec_os_editions',     // os: Windows 11/10 Home and Pro, gpu_model for integrated graphics too
        'error_lookup',         // GET /admin/error-events/{ref}
        'store_pages',          // /admin/pages*
        'internal_upgrade_specs', // POST /internal/upgrade {"specs": ...}
    ];

    public function index(): ResponseInterface
    {
        $stamp = ['commit' => null, 'built_at' => null];
        $file = ROOTPATH . 'build-stamp.json';
        if (is_file($file)) {
            $j = json_decode((string) @file_get_contents($file), true);
            if (is_array($j)) {
                $stamp['commit'] = is_string($j['commit'] ?? null) ? substr(preg_replace('/[^0-9a-f]/i', '', $j['commit']), 0, 40) : null;
                $stamp['built_at'] = is_string($j['built_at'] ?? null) ? substr($j['built_at'], 0, 32) : null;
            }
        }

        return $this->respondSuccess([
            'commit'      => $stamp['commit'] ?: null,
            'built_at'    => $stamp['built_at'],
            'features'    => self::FEATURES,
            'spec_engine' => self::specEngineActive(),
        ])->setHeader('Cache-Control', 'no-store');
    }

    /** true when the spec engine has fields (the admin then gets ids and can save options to the shared list). */
    private static function specEngineActive(): bool
    {
        try {
            $db = \Config\Database::connect();
            return $db->tableExists('spec_fields') && $db->table('spec_fields')->countAllResults() > 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
