<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Libraries\AdminAudit;
use App\Services\SpecCatalogService;
use App\Services\SpecOptionService;
use App\Services\SpecSchemaService;
use App\Validation\Spec\HideRequest;
use App\Validation\Spec\ProductTypeRequest;
use App\Validation\Spec\ReorderRequest;
use App\Validation\Spec\SpecFieldRequest;
use App\Validation\Spec\SpecOptionRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Admin API of the spec engine (product types, fields, options). Thin: logic lives in the services. */
class SpecAdminController extends BaseApiController
{
    private SpecCatalogService $catalog;
    private SpecOptionService $optionSvc;

    public function __construct(?SpecCatalogService $catalog = null, ?SpecOptionService $options = null)
    {
        $this->catalog   = $catalog ?? new SpecCatalogService();
        $this->optionSvc = $options ?? new SpecOptionService();
    }

    private function audit(string $action, string $entity, int $id, array $d = []): void
    {
        AdminAudit::log($this->request, $this->currentUser(), $action, $entity, $id, $d);
    }

    /** GET /admin/spec-schema (includes private fields, hidden fields/options) */
    public function schema(): ResponseInterface
    {
        $g = fn (string $k) => is_string($this->request->getGet($k)) && preg_match('/^[a-z0-9_]{1,40}$/', $this->request->getGet($k)) ? $this->request->getGet($k) : null;
        return $this->respondSuccess((new SpecSchemaService())->publicSchemas($g('category'), $g('type'), true), 'نماذج المواصفات (الإدارة)', 200, SpecSchemaService::meta());
    }

    // ---- product types
    public function types(): ResponseInterface
    {
        $c = $this->request->getGet('category_id');
        return $this->respondSuccess($this->catalog->listTypes(is_numeric($c) ? (int) $c : null), 'أنواع المنتجات');
    }

    public function createType(): ResponseInterface
    {
        $t = $this->catalog->createType(ProductTypeRequest::validated($this->getJsonBody()));
        $this->audit('product_type_created', 'product_type', (int) $t['id'], ['after' => $t]);
        return $this->respondCreated($t, 'تم إنشاء النوع');
    }

    public function updateType(int $id): ResponseInterface
    {
        $t = $this->catalog->updateType($id, ProductTypeRequest::validated($this->getJsonBody(), true));
        $this->audit('product_type_updated', 'product_type', $id, ['after' => $t]);
        return $this->respondSuccess($t, 'تم تحديث النوع');
    }

    public function deleteType(int $id): ResponseInterface
    {
        $this->catalog->deleteType($id);
        $this->audit('product_type_deleted', 'product_type', $id);
        return $this->respondSuccess(null, 'تم حذف النوع');
    }

    public function reorderTypes(): ResponseInterface
    {
        $ids = ReorderRequest::validated($this->getJsonBody())['ids'];
        $r = $this->catalog->reorderTypes($ids);
        $this->audit('product_types_reordered', 'product_type', $ids[0], ['ids' => $ids]);
        return $this->respondSuccess($r, 'تم حفظ الترتيب');
    }

    public function hideType(int $id): ResponseInterface
    {
        $h = HideRequest::validated($this->getJsonBody())['hidden'];
        $t = $this->catalog->hideType($id, (bool) $h);
        $this->audit('product_type_hidden', 'product_type', $id, ['hidden' => (bool) $h]);
        return $this->respondSuccess($t, $h ? 'تم إخفاء النوع' : 'تم إظهار النوع');
    }

    // ---- fields
    public function fields(): ResponseInterface
    {
        $c = $this->request->getGet('category_id');
        $t = $this->request->getGet('product_type_id');
        return $this->respondSuccess($this->catalog->listFields(is_numeric($c) ? (int) $c : null, is_numeric($t) ? (int) $t : null), 'حقول المواصفات');
    }

    public function createField(): ResponseInterface
    {
        $f = $this->catalog->createField(SpecFieldRequest::validated($this->getJsonBody()));
        $this->audit('spec_field_created', 'spec_field', (int) $f['id'], ['after' => $f]);
        return $this->respondCreated($f, 'تم إنشاء الحقل');
    }

    public function updateField(int $id): ResponseInterface
    {
        $f = $this->catalog->updateField($id, SpecFieldRequest::validated($this->getJsonBody(), true));
        $this->audit('spec_field_updated', 'spec_field', $id, ['after' => $f]);
        return $this->respondSuccess($f, 'تم تحديث الحقل');
    }

    public function deleteField(int $id): ResponseInterface
    {
        $this->catalog->deleteField($id);
        $this->audit('spec_field_deleted', 'spec_field', $id);
        return $this->respondSuccess(null, 'تم حذف الحقل');
    }

    public function reorderFields(): ResponseInterface
    {
        $ids = ReorderRequest::validated($this->getJsonBody())['ids'];
        $r = $this->catalog->reorderFields($ids);
        $this->audit('spec_fields_reordered', 'spec_field', $ids[0], ['ids' => $ids]);
        return $this->respondSuccess($r, 'تم حفظ الترتيب');
    }

    public function hideField(int $id): ResponseInterface
    {
        $h = HideRequest::validated($this->getJsonBody())['hidden'];
        $f = $this->catalog->hideField($id, (bool) $h);
        $this->audit('spec_field_hidden', 'spec_field', $id, ['hidden' => (bool) $h]);
        return $this->respondSuccess($f, $h ? 'تم إخفاء الحقل' : 'تم إظهار الحقل');
    }

    // ---- options
    public function options(int $fieldId): ResponseInterface
    {
        return $this->respondSuccess($this->optionSvc->list($fieldId), 'خيارات الحقل');
    }

    /** POST /admin/spec-fields/{id}/options — inline custom option (is_custom = 1), idempotent by label. */
    public function addOption(int $fieldId): ResponseInterface
    {
        $d = SpecOptionRequest::validated($this->getJsonBody());
        $r = $this->optionSvc->addCustom($fieldId, $d['label_ar']);
        if ($r['created']) {
            $this->audit('spec_option_created', 'spec_option', (int) $r['option']['id'], ['after' => $r['option']]);
            return $this->respondCreated($r['option'], 'تمت إضافة الخيار');
        }
        return $this->respondSuccess($r['option'], 'الخيار موجود مسبقاً');
    }

    public function reorderOptions(int $fieldId): ResponseInterface
    {
        $ids = ReorderRequest::validated($this->getJsonBody())['ids'];
        $r = $this->optionSvc->reorder($fieldId, $ids);
        $this->audit('spec_options_reordered', 'spec_field', $fieldId, ['ids' => $ids]);
        return $this->respondSuccess($r, 'تم حفظ الترتيب');
    }

    public function updateOption(int $id): ResponseInterface
    {
        $o = $this->optionSvc->update($id, SpecOptionRequest::validated($this->getJsonBody(), true));
        $this->audit('spec_option_updated', 'spec_option', $id, ['after' => $o]);
        return $this->respondSuccess($o, 'تم تحديث الخيار');
    }

    public function hideOption(int $id): ResponseInterface
    {
        $h = HideRequest::validated($this->getJsonBody())['hidden'];
        $o = $this->optionSvc->hide($id, (bool) $h);
        $this->audit('spec_option_hidden', 'spec_option', $id, ['hidden' => (bool) $h]);
        return $this->respondSuccess($o, $h ? 'تم إخفاء الخيار' : 'تم إظهار الخيار');
    }

    public function deleteOption(int $id): ResponseInterface
    {
        $this->optionSvc->delete($id);
        $this->audit('spec_option_deleted', 'spec_option', $id);
        return $this->respondSuccess(null, 'تم حذف الخيار');
    }
}
