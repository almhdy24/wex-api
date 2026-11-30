<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\MediaAssetModel;
use App\Validation\Media\MediaListRequest;
use App\Validation\Media\MediaUpdateRequest;
use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * Media library: upload (same safety, EXIF strip, 24 MP cap and WebP variants as product images), sha256 dedupe,
 * listing with keyset cursor, soft delete with usage block, restore and purge.
 *
 * Hosting cost (docs/HOSTING-LIMITS.md): files land in public/uploads/media (WebP variants only, 3 widths + one card),
 * soft-deleted files are purged after 30 days by retention:sweep (bounded per tick).
 */
class MediaService
{
    public const TRASH_DAYS        = 30;
    public const DEFAULT_MAX_FILES = 10;
    public const DEFAULT_MAX_ASSETS = 500;

    public function __construct(
        private ?MediaAssetModel $assets = null,
        private ?ImageService $images = null,
        private ?MediaUsageService $usage = null,
        private ?AuditLogService $audit = null,
        private ?SettingService $settings = null,
    ) {
        $this->assets   ??= new MediaAssetModel();
        $this->images   ??= new ImageService();
        $this->usage    ??= new MediaUsageService();
        $this->audit    ??= new AuditLogService();
        $this->settings ??= new SettingService();
    }

    public function maxFiles(): int
    {
        return max(1, (int) ($this->settings->get('media_max_upload_files') ?: self::DEFAULT_MAX_FILES));
    }

    public function maxAssets(): int
    {
        return max(1, (int) ($this->settings->get('media_max_assets') ?: self::DEFAULT_MAX_ASSETS));
    }

    /**
     * @param list<UploadedFile> $files
     * @return array{items:list<array<string,mixed>>,errors:list<array{name:string,message:string}>,created:int}
     */
    public function upload(array $files, ?int $userId, ?string $ip = null): array
    {
        $files = array_values(array_filter($files, static fn ($f) => $f instanceof UploadedFile));
        if ($files === []) {
            throw new ValidationFailedException(['files' => lang('Media.files_required')], lang('Media.files_required'));
        }
        if (count($files) > $this->maxFiles()) {
            $m = lang('Media.too_many_files', [$this->maxFiles()]);
            throw new ValidationFailedException(['files' => $m], $m);
        }

        $items = [];
        $errors = [];
        $created = 0;
        foreach ($files as $file) {
            $name = mb_substr(basename((string) $file->getClientName()), 0, 120);
            try {
                [$row, $isNew] = $this->storeOne($file, $name, $userId);
                $created += $isNew ? 1 : 0;
                $items[] = $this->present($row) + ['duplicate' => !$isNew];
                if ($isNew) {
                    $this->audit->log($userId, 'media_uploaded', 'media', (int) $row['id'], ['bytes' => (int) $row['bytes']], $ip);
                }
            } catch (\App\Exceptions\DiskBudgetExceededException $e) {
                throw $e; // storage is full: stop the batch
            } catch (ApiException $e) {
                if ($e->getStatusCode() === 507 || $e->getStatusCode() === 413) {
                    throw $e; // budget or size limit: stop the whole batch
                }
                $errors[] = ['name' => $name, 'message' => $e->getMessage()];
            }
        }
        if ($items === []) {
            $first = $errors[0]['message'] ?? lang('Media.files_required');
            throw new ValidationFailedException(['files' => array_column($errors, 'message') ?: [$first]], $first);
        }

        return ['items' => $items, 'errors' => $errors, 'created' => $created];
    }

    /** @return array{0:array<string,mixed>,1:bool} [row, isNew] */
    private function storeOne(UploadedFile $file, string $name, ?int $userId): array
    {
        $tmp = $file->getTempName();
        $sha = is_file($tmp) ? hash_file('sha256', $tmp) : false;
        if ($sha === false) {
            throw new ValidationFailedException(['files' => lang('Api.validation_failed')]);
        }
        // Dedupe before any decode: no CPU or disk spent on a file we already have (restores it from the trash).
        $existing = $this->assets->findBySha($sha);
        if ($existing) {
            if ($existing['deleted_at'] !== null) {
                $this->assets->update((int) $existing['id'], ['deleted_at' => null]);
                $existing['deleted_at'] = null;
            }

            return [$existing, false];
        }
        if ($this->assets->totals()['count'] >= $this->maxAssets()) {
            $m = lang('Media.library_full', [$this->maxAssets()]);
            throw new ValidationFailedException(['files' => $m], $m);
        }

        HostingBudgetService::assertCanStore();
        $stored = $this->images->storeProductImage($file, 'media');
        HostingBudgetService::noteWritten((int) ($stored['bytes'] ?? 0));
        $row = [
            'kind'          => 'image',
            'original_path' => $stored['path'],
            'thumb_path'    => $stored['thumb_path'],
            'card_path'     => $stored['card_path'] ?? null,
            'variants'      => $stored['variants'] ?? null,
            'width'         => (int) ($stored['width'] ?? 0),
            'height'        => (int) ($stored['height'] ?? 0),
            'bytes'         => (int) ($stored['bytes'] ?? 0),
            'sha256'        => $sha,
            'original_name' => $name !== '' ? $name : null,
            'uploaded_by'   => $userId,
            'created_at'    => gmdate('Y-m-d H:i:s'),
        ];
        try {
            $id = (int) $this->assets->insert($row);
        } catch (\Throwable $e) {
            self::deleteFiles($row); // lost a race on the unique sha256: keep the winner's files only
            $again = $this->assets->findBySha($sha);
            if ($again) {
                return [$again, false];
            }
            throw $e;
        }
        $row['id'] = $id;

        return [$row + ['alt_ar' => null, 'title' => null, 'tags' => null, 'deleted_at' => null], true];
    }

    /** @return array<string,mixed> */
    public function list(array $query): array
    {
        [$f, $errors] = MediaListRequest::check($query);
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $b = $this->assets->builder();
        $f['trash'] ? $b->where('deleted_at IS NOT NULL', null, false) : $b->where('deleted_at', null);
        if ($f['q'] !== '') {
            $b->groupStart()->like('original_name', $f['q'])->orLike('alt_ar', $f['q'])->orLike('title', $f['q'])->orLike('tags', mb_strtolower($f['q']))->groupEnd();
        }
        if ($f['tag'] !== '') {
            $b->like('tags', ',' . $f['tag'] . ',');
        }
        if ($f['usage'] !== 'all') {
            $used = $this->usage->usedIds();
            if ($f['usage'] === 'used') {
                $used === [] ? $b->where('1 = 0', null, false) : $b->whereIn('id', $used);
            } elseif ($used !== []) {
                $b->whereNotIn('id', $used);
            }
        }
        // Keyset pagination: cursor is the last id (newest/oldest) or "bytes.id" (largest).
        if ($f['cursor'] !== null) {
            if ($f['sort'] === 'largest') {
                [$bytes, $id] = array_pad(explode('.', $f['cursor']), 2, '0');
                $b->groupStart()->where('bytes <', (int) $bytes)->orGroupStart()->where('bytes', (int) $bytes)->where('id <', (int) $id)->groupEnd()->groupEnd();
            } else {
                $b->where($f['sort'] === 'oldest' ? 'id >' : 'id <', (int) $f['cursor']);
            }
        }
        match ($f['sort']) {
            'oldest'  => $b->orderBy('id', 'ASC'),
            'largest' => $b->orderBy('bytes', 'DESC')->orderBy('id', 'DESC'),
            default   => $b->orderBy('id', 'DESC'),
        };
        $rows = $b->limit($f['limit'] + 1)->get()->getResultArray();
        $more = count($rows) > $f['limit'];
        $rows = array_slice($rows, 0, $f['limit']);

        $usage = $this->usage->usageFor(array_map(static fn ($r) => (int) $r['id'], $rows));
        $items = array_map(fn ($r) => $this->present($r) + ['usage_count' => count($usage[(int) $r['id']] ?? []), 'in_use' => ($usage[(int) $r['id']] ?? []) !== []], $rows);

        $last = $rows === [] ? null : $rows[count($rows) - 1];
        $next = $more && $last ? ($f['sort'] === 'largest' ? $last['bytes'] . '.' . $last['id'] : (string) $last['id']) : null;
        $totals = $this->assets->totals();

        return [
            'items' => $items,
            'meta'  => ['next_cursor' => $next, 'has_more' => $more, 'limit' => $f['limit'], 'library' => $totals + ['max_assets' => $this->maxAssets()]],
        ];
    }

    /** @return array<string,mixed> */
    public function get(int $id, bool $withTrashed = false): array
    {
        $row = $this->assets->find($id);
        if (!$row || (!$withTrashed && $row['deleted_at'] !== null)) {
            throw new NotFoundException(lang('Media.not_found'));
        }

        return $row;
    }

    /** @return array<string,mixed> */
    public function update(int $id, array $input, ?int $userId, ?string $ip = null): array
    {
        $row = $this->get($id);
        [$cols, $errors] = MediaUpdateRequest::check($input);
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
        $this->assets->update($id, $cols);
        $this->audit->log($userId, 'media_updated', 'media', $id, ['fields' => array_keys($cols)], $ip);

        return $this->present($this->get($id));
    }

    /** @return list<array{type:string,id:int,label:?string}> */
    public function usageOf(int $id): array
    {
        $this->get($id, true);

        return $this->usage->usageFor([$id])[$id] ?? [];
    }

    /** Soft delete. Blocked with 409 and the usage list while any content still references the asset. */
    public function delete(int $id, ?int $userId, ?string $ip = null): void
    {
        $this->get($id);
        $uses = $this->usage->usageFor([$id])[$id] ?? [];
        if ($uses !== []) {
            $lines = array_map(static fn (array $u): string => lang('Media.use_' . $u['type']) . ($u['label'] ? ': ' . $u['label'] : ''), $uses);
            throw new ApiException(lang('Media.in_use', [count($uses)]), 409, ['usage' => array_slice($lines, 0, 20)]);
        }
        $this->assets->update($id, ['deleted_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit->log($userId, 'media_deleted', 'media', $id, [], $ip);
    }

    /** @return array<string,mixed> */
    public function restore(int $id, ?int $userId, ?string $ip = null): array
    {
        $row = $this->get($id, true);
        if ($row['deleted_at'] === null) {
            throw new ValidationFailedException(['id' => lang('Media.not_deleted')], lang('Media.not_deleted'));
        }
        $this->assets->update($id, ['deleted_at' => null]);
        $this->audit->log($userId, 'media_restored', 'media', $id, [], $ip);

        return $this->present($this->get($id));
    }

    /** Hard-deletes assets soft-deleted for more than 30 days (files first, then the row). Bounded per call. */
    public function purgeTrashed(int $limit = 20): int
    {
        $cut  = gmdate('Y-m-d H:i:s', time() - self::TRASH_DAYS * 86400);
        $rows = $this->assets->where('deleted_at IS NOT NULL', null, false)->where('deleted_at <', $cut)->orderBy('id', 'ASC')->findAll($limit);
        $n = 0;
        foreach ($rows as $r) {
            if (($this->usage->usageFor([(int) $r['id']])[(int) $r['id']] ?? []) !== []) {
                $this->assets->update((int) $r['id'], ['deleted_at' => null]); // referenced again by an older path: keep it
                continue;
            }
            self::deleteFiles($r);
            $this->assets->delete((int) $r['id']);
            $n++;
        }

        return $n;
    }

    /** Removes every file of an asset (only inside public/uploads). */
    public static function deleteFiles(array $asset): void
    {
        foreach (MediaUsageService::pathsOf($asset) as $p) {
            ImageService::unlinkPublicUpload($p);
        }
    }

    /** Public shape of an asset. */
    public function present(array $r): array
    {
        $variants = json_decode((string) ($r['variants'] ?? ''), true);
        $url      = static fn (?string $p): ?string => $p ? base_url($p) : null;

        return [
            'id'            => (int) $r['id'],
            'kind'          => $r['kind'] ?? 'image',
            'url'           => $url($r['original_path']),
            'thumb_url'     => $url($r['thumb_path'] ?? null),
            'card_url'      => $url($r['card_path'] ?? null),
            'variants'      => array_map($url, is_array($variants) ? $variants : []),
            'width'         => (int) ($r['width'] ?? 0),
            'height'        => (int) ($r['height'] ?? 0),
            'bytes'         => (int) ($r['bytes'] ?? 0),
            'original_name' => $r['original_name'] ?? null,
            'alt_ar'        => $r['alt_ar'] ?? null,
            'title'         => $r['title'] ?? null,
            'tags'          => array_values(array_filter(explode(',', (string) ($r['tags'] ?? '')), static fn ($t) => $t !== '')),
            'uploaded_by'   => isset($r['uploaded_by']) ? (int) $r['uploaded_by'] : null,
            'created_at'    => !empty($r['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($r['created_at'] . ' UTC')) : null,
            'deleted_at'    => !empty($r['deleted_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($r['deleted_at'] . ' UTC')) : null,
        ];
    }

    // ---- references used by content services ----

    /**
     * Resolves a media_id sent by an admin form to the live asset row, or throws 422. Used by hero slides,
     * promotions and product images so that the form only ever sends an id, never a path or URL.
     *
     * @return array<string,mixed>
     */
    public function requireLive(mixed $mediaId): array
    {
        $id = filter_var($mediaId, FILTER_VALIDATE_INT);
        $row = $id !== false && $id > 0 ? $this->assets->find($id) : null;
        if (!$row || $row['deleted_at'] !== null) {
            throw new ValidationFailedException(['media_id' => lang('Media.media_invalid')], lang('Media.media_invalid'));
        }

        return $row;
    }
}
