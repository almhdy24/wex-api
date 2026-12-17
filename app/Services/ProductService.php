<?php

namespace App\Services;

use App\Enums\ConditionGrade;
use App\Enums\ProductStatus;
use App\Libraries\SpecSchema;
use App\Entities\Product;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\BrandModel;
use App\Models\CategoryModel;
use App\Models\ProductAccessoryModel;
use App\Models\ProductImageModel;
use App\Models\ProductModel;
use App\Models\SettingModel;
use Config\Wex;

/**
 * ProductService
 *
 * Handles catalog browsing, product search/filtering, pricing presentation,
 * accessory associations, and admin product CRUD.
 */
class ProductService
{
    protected ProductModel $productModel;
    protected ProductImageModel $imageModel;
    protected ProductAccessoryModel $accessoryModel;
    protected CategoryModel $categoryModel;
    protected BrandModel $brandModel;
    protected PricingService $pricingService;
    protected SettingModel $settingModel;
    protected SettingService $settingService;
    protected SpecSchemaService $specs;
    /** stored spec_data of the product being updated (hidden fields may keep their stored value) */
    protected array $existingSpecData = [];
    /** stored is_draft of the product being updated (draft autosaves must not be validated as a publish) */
    protected ?bool $storedDraft = null;

    public function __construct(
        ?ProductModel $productModel = null,
        ?ProductImageModel $imageModel = null,
        ?ProductAccessoryModel $accessoryModel = null,
        ?CategoryModel $categoryModel = null,
        ?BrandModel $brandModel = null,
        ?PricingService $pricingService = null,
        ?SettingModel $settingModel = null,
        ?SettingService $settingService = null,
        ?SpecSchemaService $specs = null
    ) {
        $this->productModel   = $productModel ?? new ProductModel();
        $this->imageModel     = $imageModel ?? new ProductImageModel();
        $this->accessoryModel = $accessoryModel ?? new ProductAccessoryModel();
        $this->categoryModel  = $categoryModel ?? new CategoryModel();
        $this->brandModel     = $brandModel ?? new BrandModel();
        $this->pricingService = $pricingService ?? new PricingService();
        $this->settingModel   = $settingModel ?? new SettingModel();
        $this->settingService = $settingService ?? new SettingService();
        $this->specs          = $specs ?? new SpecSchemaService();
    }

    /**
     * Lists public active products with filtering, sorting, pagination,
     * and dynamic SDG price calculations.
     */
    public function listPublicProducts(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $builder = $this->productModel->where('products.is_active', 1);
        $this->applyCatalogFilters($builder, $filters);
        $sort = $this->applySort($builder, (string) ($filters['sort'] ?? 'newest'));

        $total = $builder->countAllResults(false);

        $offset = ($page - 1) * $perPage;
        $products = $builder->findAll($perPage, $offset);

        return [
            'items' => $this->formatList($products),
            'total' => $total,
            'sort'  => $sort,
        ];
    }

    /**
     * Keyset ("cursor") pagination: stable under inserts, no OFFSET scan, opaque signed cursor.
     *
     * @return array{items:array,total:?int,next_cursor:?string,has_more:bool}
     */
    public function listPublicProductsCursor(array $filters, ?string $cursor, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        $sort  = in_array($filters['sort'] ?? 'newest', \App\Validation\Catalog\ProductListRequest::SORTS, true) ? $filters['sort'] ?? 'newest' : 'newest';
        $builder = $this->productModel->where('products.is_active', 1);
        $this->applyCatalogFilters($builder, $filters);

        // The total is only computed for the first page (one extra COUNT, then clients keep it).
        $total = $cursor === null ? $builder->countAllResults(false) : null;

        if ($cursor !== null) {
            $dec = \App\Libraries\CatalogCursor::decode($cursor, $sort, $filters);
            $last = $dec ? (new ProductModel())->withDeleted()->select('id, created_at, price_aed, is_featured')->find($dec['id']) : null;
            if (!$last) {
                throw new ValidationFailedException(['cursor' => lang('Catalog.q_bad_cursor')]);
            }
            $this->applyKeyset($builder, $sort, $last);
        }
        $this->applySort($builder, $sort);
        $rows = $builder->findAll($limit + 1);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $next = $hasMore && $rows !== [] ? \App\Libraries\CatalogCursor::encode((int) end($rows)->id, $sort, $filters) : null;

        return ['items' => $this->formatList($rows), 'total' => $total, 'next_cursor' => $next, 'has_more' => $hasMore];
    }

    /** @param list<Product> $products */
    public function formatList(array $products): array
    {
        $rateSdg       = $this->pricingService->getCurrentRateSdg();
        $rateUpdatedAt = $this->pricingService->getRateUpdatedAt();
        $lowThreshold  = $this->getLowStockThreshold();

        // One query for all primary images instead of one per product (N+1).
        $imagesByProduct = $this->primaryImagesFor(array_map(static fn ($p) => (int) $p->id, $products));

        $items = [];
        foreach ($products as $prod) {
            $items[] = $this->formatProductListItem($prod, $rateSdg, $rateUpdatedAt, $lowThreshold, $imagesByProduct);
        }

        return $items;
    }

    /** Sort whitelist: every order ends with the id so pages never overlap or skip rows. */
    private const SORT_COLUMNS = [
        'newest'     => [['products.created_at', 'DESC'], ['products.id', 'DESC']],
        'price_asc'  => [['products.price_aed', 'ASC'], ['products.id', 'ASC']],
        'price_desc' => [['products.price_aed', 'DESC'], ['products.id', 'DESC']],
        'featured'   => [['products.is_featured', 'DESC'], ['products.created_at', 'DESC'], ['products.id', 'DESC']],
    ];

    protected function applySort($builder, string $sort): string
    {
        $sort = isset(self::SORT_COLUMNS[$sort]) ? $sort : 'newest';
        foreach (self::SORT_COLUMNS[$sort] as [$col, $dir]) {
            $builder->orderBy($col, $dir);
        }

        return $sort;
    }

    /** (c1 > v1) OR (c1 = v1 AND c2 > v2) ... in the direction of each sort column. */
    protected function applyKeyset($builder, string $sort, object $last): void
    {
        $cols = self::SORT_COLUMNS[$sort];
        $builder->groupStart();
        foreach ($cols as $i => [$col, $dir]) {
            $builder->orGroupStart();
            for ($j = 0; $j < $i; $j++) {
                $c = self::SORT_COLUMNS[$sort][$j][0];
                $builder->where($c, $last->{substr($c, 9)});
            }
            $builder->where($col . ($dir === 'ASC' ? ' >' : ' <'), $last->{substr($col, 9)});
            $builder->groupEnd();
        }
        $builder->groupEnd();
    }

    /**
     * Applies the public catalog filters (base filters + spec[] filters) to a builder on `products`.
     * $exceptSpec leaves one spec field out (disjunctive facet counting).
     *
     * @param \CodeIgniter\Model|\CodeIgniter\Database\BaseBuilder $builder
     */
    public function applyCatalogFilters($builder, array $filters, ?string $exceptSpec = null): void
    {
        // Filter by Product Type: legacy type (laptop/phone/accessory) or an accessory product type key
        if (!empty($filters['type'])) {
            if (in_array($filters['type'], Wex::PRODUCT_TYPES, true)) {
                $builder->where('products.type', $filters['type']);
            } elseif (in_array(SpecSchemaService::resolveSubtype((string) $filters['type']), $this->specs->subtypeValues(), true)) {
                $builder->where('products.subcategory', SpecSchemaService::resolveSubtype((string) $filters['type']));
            }
        }

        // Filter by Category (slug or ID)
        if (!empty($filters['category'])) {
            if (is_numeric($filters['category'])) {
                $builder->where('products.category_id', (int) $filters['category']);
            } else {
                $cat = $this->categoryModel->where('slug', $filters['category'])->first();
                $builder->where('products.category_id', $cat ? (int) $cat->id : 0);
            }
        }

        // Filter by Brand (slug, name, or ID)
        if (!empty($filters['brand'])) {
            if (is_numeric($filters['brand'])) {
                $builder->where('products.brand_id', (int) $filters['brand']);
            } else {
                $brandInput = trim((string) $filters['brand']);
                $brand = $this->brandModel
                    ->groupStart()
                        ->where('slug', strtolower($brandInput))
                        ->orWhere('name', $brandInput)
                    ->groupEnd()
                    ->first();
                $builder->where('products.brand_id', $brand ? (int) $brand->id : 0);
            }
        }

        if (!empty($filters['condition']) && in_array($filters['condition'], Wex::CONDITIONS, true)) {
            $builder->where('products.condition', $filters['condition']);
        }
        if (!empty($filters['deal'])) {
            $builder->where('products.compare_at_price IS NOT NULL', null, false)->where('products.compare_at_price > products.price_aed', null, false);
        }

        // Price range in SDG (internal conversion to AED)
        if (isset($filters['min_price_sdg']) && is_numeric($filters['min_price_sdg'])) {
            $builder->where('products.price_aed >=', (int) floor((int) $filters['min_price_sdg'] / $this->pricingService->getCurrentRateSdg()));
        }
        if (isset($filters['max_price_sdg']) && is_numeric($filters['max_price_sdg'])) {
            $builder->where('products.price_aed <=', (int) ceil((int) $filters['max_price_sdg'] / $this->pricingService->getCurrentRateSdg()));
        }
        if (isset($filters['min_price_aed']) && is_numeric($filters['min_price_aed'])) {
            $builder->where('products.price_aed >=', (int) $filters['min_price_aed']);
        }
        if (isset($filters['max_price_aed']) && is_numeric($filters['max_price_aed'])) {
            $builder->where('products.price_aed <=', (int) $filters['max_price_aed']);
        }

        if (isset($filters['featured'])) {
            $builder->where('products.is_featured', filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }
        if (isset($filters['in_stock']) && filter_var($filters['in_stock'], FILTER_VALIDATE_BOOLEAN)) {
            $builder->where('products.stock_quantity >', 0);
        }

        // Search Query (q): Arabic-normalised, cross-script, every word must match.
        if (!empty($filters['q'])) {
            $this->applySearch($builder, (string) $filters['q']);
        }

        // Spec filters (already validated against the public filterable schema)
        $index = new \App\Models\SpecIndexModel();
        foreach ((array) ($filters['spec'] ?? []) as $key => $f) {
            if ($key === $exceptSpec) {
                continue;
            }
            $key = (string) $key;
            if (isset($f['values'])) {
                $builder->whereIn('products.id', static fn ($b) => $index->productsWithValues($b, $key, $f['values']));
            } else {
                $builder->whereIn('products.id', static fn ($b) => $index->productsInRange($b, $key, $f['min'] ?? null, $f['max'] ?? null));
            }
        }
    }

    /**
     * Retrieves full product detail by slug for public viewing.
     */
    public function getPublicProductDetail(string $slug): array
    {
        $product = $this->productModel->where('slug', $slug)->where('is_active', 1)->first();

        if (!$product && is_numeric($slug)) {
            $product = $this->productModel->where('id', (int) $slug)->where('is_active', 1)->first();
        }

        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        $rateSdg       = $this->pricingService->getCurrentRateSdg();
        $rateUpdatedAt = $this->pricingService->getRateUpdatedAt();
        $lowThreshold  = $this->getLowStockThreshold();

        // Load images
        $images = $this->imageModel
            ->where('product_id', $product->id)
            ->orderBy('is_primary', 'DESC')
            ->orderBy('sort_order', 'ASC')
            ->findAll();

        $formattedImages = array_map(static fn($img) => [
            'id'         => (int) $img->id,
            'path'       => $img->path,
            'thumb_path' => $img->thumb_path,
            'card_path'  => $img->card_path ?? null,
            'variants'   => self::variantsOf($img),
            'focal'      => $img->focal_x !== null && $img->focal_y !== null ? ['x' => (float) $img->focal_x, 'y' => (float) $img->focal_y] : null,
            'is_primary' => (bool) $img->is_primary,
            'sort_order' => (int) $img->sort_order,
        ], $images);

        // Load accessories
        $accessories = $this->getSuggestedAccessories((int) $product->id, $rateSdg, $rateUpdatedAt, $lowThreshold);

        // Category & Brand info
        $category = $this->categoryModel->find($product->category_id);
        $brand    = $product->brand_id ? $this->brandModel->find($product->brand_id) : null;

        return [
            'id'                => (int) $product->id,
            'slug'              => $product->slug,
            'type'              => $product->type,
            'name'              => $product->name,
            'short_description' => $product->short_description,
            'description'       => $product->description,
            'condition'         => $product->condition,
            'price_sdg'         => $this->pricingService->convertAedToSdg((int) $product->price_aed, $rateSdg),
            'compare_at_sdg'    => $this->compareAtSdg($product, $rateSdg),
            'stock_status'      => $product->getStockStatus($lowThreshold),
            'warranty_text'     => $product->warranty_text,
            'condition_grade'   => $product->condition_grade ?? null,
            'condition_grade_label'   => ConditionGrade::tryFrom((string) ($product->condition_grade ?? ''))?->label(),
            'condition_grade_explain' => ConditionGrade::tryFrom((string) ($product->condition_grade ?? ''))?->explain(),
            'condition_notes'   => ($n = trim((string) ($product->condition_notes ?? ''))) !== '' ? $n : null,
            'warranty_days'     => isset($product->warranty_days) ? (int) $product->warranty_days : null,
            'included_items'    => is_string($product->included_items ?? null) ? (json_decode($product->included_items, true) ?: []) : [],
            'specs'             => $this->publicSpecs($product),
            'subcategory'       => $product->subcategory ?? null,
            'spec_chips'        => $this->specs->chips((string) $product->type, $product->getSpecData(), $product->subcategory ?? null),
            'is_featured'       => (bool) $product->is_featured,
            'category'          => $category ? [
                'id'      => (int) $category->id,
                'name_ar' => $category->name_ar,
                'name_en' => $category->name_en,
                'slug'    => $category->slug,
            ] : null,
            'brand'             => $brand ? [
                'id'   => (int) $brand->id,
                'name' => $brand->name,
                'slug' => $brand->slug,
            ] : null,
            'images'            => $formattedImages,
            'accessories'       => $accessories,
        ];
    }

    /**
     * Formats a single product for catalog list views.
     */
    /**
     * Primary (else first by sort order) image per product, in a single query.
     *
     * @param list<int> $productIds
     * @return array<int, object>
     */
    public function primaryImagesFor(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->imageModel
            ->whereIn('product_id', $productIds)
            ->orderBy('product_id', 'ASC')
            ->orderBy('is_primary', 'DESC')
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC')
            ->findAll();
        $out = [];
        foreach ($rows as $img) {
            $out[(int) $img->product_id] ??= $img;
        }

        return $out;
    }

    /** Public WebP variants of an image row (w480/w960/w1600/card_webp) or null for rows not yet backfilled. */
    public static function variantsOf(object $img): ?array
    {
        $v = json_decode((string) ($img->variants ?? ''), true);

        return is_array($v) && $v !== [] ? $v : null;
    }

    protected function formatProductListItem(Product $prod, int $rateSdg, string $rateUpdatedAt, int $lowThreshold, ?array $imagesByProduct = null): array
    {
        // Get primary or first image (preloaded for lists; single query otherwise)
        $primaryImage = $imagesByProduct !== null
            ? ($imagesByProduct[(int) $prod->id] ?? null)
            : ($this->primaryImagesFor([(int) $prod->id])[(int) $prod->id] ?? null);

        return [
            'id'                => (int) $prod->id,
            'slug'              => $prod->slug,
            'type'              => $prod->type,
            'name'              => $prod->name,
            'short_description' => $prod->short_description,
            'condition'         => $prod->condition,
            'price_sdg'         => $this->pricingService->convertAedToSdg((int) $prod->price_aed, $rateSdg),
            'compare_at_sdg'    => $this->compareAtSdg($prod, $rateSdg),
            'stock_status'      => $prod->getStockStatus($lowThreshold),
            'is_featured'       => (bool) $prod->is_featured,
            // Compact spec map so list cards can show "i5 · 8GB · 256GB SSD" without a detail call.
            'specs'             => $this->publicSpecs($prod),
            'subcategory'       => $prod->subcategory ?? null,
            'spec_chips'        => $this->specs->chips((string) $prod->type, $prod->getSpecData(), $prod->subcategory ?? null),
            'image'             => $primaryImage ? [
                'path'       => $primaryImage->path,
                'thumb_path' => $primaryImage->thumb_path,
                'card_path'  => $primaryImage->card_path ?? null,
                'variants'   => self::variantsOf($primaryImage),
            ] : null,
        ];
    }

    /**
     * Loads suggested accessories linked to a product.
     */
    protected function getSuggestedAccessories(int $productId, int $rateSdg, string $rateUpdatedAt, int $lowThreshold): array
    {
        $links = $this->accessoryModel
            ->where('product_id', $productId)
            ->orderBy('sort_order', 'ASC')
            ->findAll();

        if (empty($links)) {
            return [];
        }

        $accessoryIds = array_map(static fn($l) => (int) $l->accessory_id, $links);
        $accessories  = $this->productModel
            ->whereIn('id', $accessoryIds)
            ->where('is_active', 1)
            ->findAll();

        $items = [];
        $imgs = $this->primaryImagesFor(array_map(static fn ($a) => (int) $a->id, $accessories));
        foreach ($accessories as $acc) {
            $img = $imgs[(int) $acc->id] ?? null;

            $items[] = [
                'id'                => (int) $acc->id,
                'slug'              => $acc->slug,
                'type'              => $acc->type,
                'name'              => $acc->name,
                'short_description' => $acc->short_description,
                'condition'         => $acc->condition,
                'price_sdg'         => $this->pricingService->convertAedToSdg((int) $acc->price_aed, $rateSdg),
                'stock_status'      => $acc->getStockStatus($lowThreshold),
                'image'             => $img ? [
                    'path'       => $img->path,
                    'thumb_path' => $img->thumb_path,
                    'card_path'  => $img->card_path ?? null,
                    'variants'   => self::variantsOf($img),
                ] : null,
            ];
        }

        return $items;
    }

    /**
     * Retrieves the low stock threshold setting.
     */
    protected function getLowStockThreshold(): int
    {
        $row = $this->settingModel->where('key', 'low_stock_threshold')->first();
        return $row ? max(1, (int) $row->value) : 2;
    }

    // -----------------------------------------------------------------
    // Admin Management Methods
    // -----------------------------------------------------------------

    public function listAdminProducts(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $builder = $this->productModel;

        if (!empty($filters['type'])) {
            $builder->where('type', $filters['type']);
        }
        if (!empty($filters['category_id'])) {
            $builder->where('category_id', (int) $filters['category_id']);
        }
        if (isset($filters['is_active'])) {
            $builder->where('is_active', (int) $filters['is_active']);
        }
        $threshold = $this->getLowStockThreshold();
        $stock = $filters['stock'] ?? '';
        if (!empty($filters['out_of_stock']) || $stock === 'out_of_stock') {
            $builder->where('stock_quantity <=', 0);
        } elseif ($stock === 'in_stock') {
            $builder->where('stock_quantity >', 0);
        } elseif ($stock === 'low_stock') {
            $builder->where('stock_quantity >', 0)->where('stock_quantity <=', $threshold);
        }
        if (!empty($filters['condition']) && in_array($filters['condition'], Wex::CONDITIONS, true)) {
            $builder->where('condition', $filters['condition']);
        }
        if (!empty($filters['brand_id'])) {
            $builder->where('brand_id', (int) $filters['brand_id']);
        }
        switch ($filters['status'] ?? '') {
            case 'published':
                $builder->where('is_active', 1)->where('is_draft', 0);
                break;
            case 'draft':
                $builder->where('is_draft', 1);
                break;
            case 'archived': // same flags as the legacy 'hidden' filter (ProductStatus::Archived)
            case 'hidden':
                $builder->where('is_active', 0)->where('is_draft', 0);
                break;
            case 'out':
                $builder->where('stock_quantity <=', 0)->where('is_draft', 0);
                break;
        }
        if (!empty($filters['subcategory'])) {
            $builder->where('subcategory', (string) $filters['subcategory']);
        }
        if (isset($filters['needs_review']) && $filters['needs_review'] !== '') {
            $builder->where('needs_review', (int) $filters['needs_review']);
        }
        if (isset($filters['is_draft']) && $filters['is_draft'] !== '') {
            $builder->where('is_draft', (int) $filters['is_draft']);
        }
        if (!empty($filters['q'])) {
            $this->applySearch($builder, (string) $filters['q']);
        }

        $total = $builder->countAllResults(false);
        $offset = ($page - 1) * $perPage;
        $sorts = [
            'newest'     => ['id', 'DESC'],
            'oldest'     => ['id', 'ASC'],
            'price_asc'  => ['price_aed', 'ASC'],
            'price_desc' => ['price_aed', 'DESC'],
            'stock_asc'  => ['stock_quantity', 'ASC'],
            'name'       => ['name', 'ASC'],
        ];
        [$col, $dir] = $sorts[$filters['sort'] ?? 'newest'] ?? $sorts['newest'];
        $items = $builder->orderBy($col, $dir)->orderBy('id', 'DESC')->findAll($perPage, $offset);

        return [
            'low_stock_threshold' => $threshold,
            'items' => $items,
            'total' => $total,
        ];
    }

    /** @return array<string,int> */
    /**
     * Products per lifecycle status (one query, soft-deleted rows excluded): published, draft, archived.
     *
     * @return array{published:int,draft:int,archived:int}
     */
    public function adminStatusCounts(): array
    {
        $row = (new ProductModel())->builder()
            ->select('SUM(CASE WHEN is_draft = 0 AND is_active = 1 THEN 1 ELSE 0 END) AS published, '
                . 'SUM(CASE WHEN is_draft = 1 THEN 1 ELSE 0 END) AS draft, '
                . 'SUM(CASE WHEN is_draft = 0 AND is_active = 0 THEN 1 ELSE 0 END) AS archived', false)
            ->where('deleted_at IS NULL')->get()->getRowArray() ?: [];

        return ['published' => (int) ($row['published'] ?? 0), 'draft' => (int) ($row['draft'] ?? 0), 'archived' => (int) ($row['archived'] ?? 0)];
    }

    public function adminCounts(): array
    {
        $count = fn (array $where) => (int) (new ProductModel())->where($where)->countAllResults();
        return $this->adminStatusCounts() + [
            'all'          => $count([]),
            'laptop'       => $count(['type' => Wex::PRODUCT_TYPE_LAPTOP]),
            'phone'        => $count(['type' => Wex::PRODUCT_TYPE_PHONE]),
            'accessory'    => $count(['type' => Wex::PRODUCT_TYPE_ACCESSORY]),
            'needs_review' => $count(['needs_review' => 1]),
            'draft'        => $count(['is_draft' => 1]),
            'hidden'       => $count(['is_active' => 0, 'is_draft' => 0]),
            'out_of_stock' => $count(['stock_quantity <=' => 0, 'is_draft' => 0]),
        ];
    }

    /** Old (higher) price in SDG, or null when the product is not on deal. */
    protected function compareAtSdg(object $p, int $rateSdg): ?int
    {
        $c = (int) ($p->compare_at_price ?? 0);

        return $c > (int) $p->price_aed ? $this->pricingService->convertAedToSdg($c, $rateSdg) : null;
    }

    public function createProduct(array $data): Product
    {
        $data = $this->applyStatus($data);
        $this->existingSpecData = [];
        $this->storedDraft = null;
        $this->validateProductData($data);
        $this->assertSkuFree($data['sku'] ?? null, null);

        $now = gmdate('Y-m-d H:i:s');
        $slug = $this->generateUniqueSlug($data['name']);
        $isDraft = !empty($data['is_draft']) && \App\Libraries\Input::bool($data['is_draft']);

        $id = $this->insertProductRow([
            'type'              => $data['type'],
            'category_id'       => (int) $data['category_id'],
            'brand_id'          => !empty($data['brand_id']) ? (int) $data['brand_id'] : null,
            'name'              => trim($data['name']),
            'slug'              => $slug,
            'short_description' => $data['short_description'] ?? null,
            'description'       => $data['description'] ?? null,
            'condition'         => $data['condition'] ?? Wex::CONDITION_NEW,
            'price_aed'         => (int) ($data['price_aed'] ?? 0),
            'compare_at_price'  => !empty($data['compare_at_price']) ? (int) $data['compare_at_price'] : null,
            'specs'             => $this->specsForStorage($data),
            'subcategory'       => !empty($data['subcategory']) && ($data['type'] ?? '') === Wex::PRODUCT_TYPE_ACCESSORY ? (string) $data['subcategory'] : null,
            'spec_data'         => $this->specDataForStorage($data),
            'needs_review'      => 0,
            'is_draft'          => $isDraft ? 1 : 0,
            'warranty_text'     => $data['warranty_text'] ?? null,
            'condition_grade'   => !empty($data['condition_grade']) ? (string) $data['condition_grade'] : null,
            'condition_notes'   => isset($data['condition_notes']) && trim((string) $data['condition_notes']) !== '' ? trim((string) $data['condition_notes']) : null,
            'warranty_days'     => isset($data['warranty_days']) && $data['warranty_days'] !== '' ? (int) $data['warranty_days'] : null,
            'included_items'    => $this->includedItemsForStorage($data),
            'private_notes'     => isset($data['private_notes']) && $data['private_notes'] !== '' ? (string) $data['private_notes'] : null,
            'serial_number'     => isset($data['serial_number']) && $data['serial_number'] !== '' ? trim((string) $data['serial_number']) : null,
            'sku'               => isset($data['sku']) && trim((string) $data['sku']) !== '' ? trim((string) $data['sku']) : null,
            'stock_quantity'    => isset($data['stock_quantity']) ? (int) $data['stock_quantity'] : 0,
            'is_active'         => $isDraft ? 0 : (isset($data['is_active']) ? (int) \App\Libraries\Input::bool($data['is_active']) : 1),
            'is_featured'       => isset($data['is_featured']) ? (int) \App\Libraries\Input::bool($data['is_featured']) : 0,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        $this->settingService->touchPricesUpdatedAt();
        (new PriceRecomputeService())->store((int) $id, (int) ($data['price_aed'] ?? 0));
        $this->refreshSearchText((int) $id);

        return $this->productModel->find($id);
    }

    public function updateProduct(int $id, array $data): Product
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        $data = $this->applyStatus($data);
        if (isset($data['spec_data']) || !empty($data['subcategory']) || array_key_exists('type', $data)) {
            $data += ['type' => $product->type, 'condition' => $product->condition, 'subcategory' => $product->subcategory ?? null];
        }
        $this->existingSpecData = $product->getSpecData();
        $this->storedDraft = (bool) ($product->is_draft ?? false);
        $this->validateProductData($data, true);
        if (array_key_exists('sku', $data)) {
            $this->assertSkuFree($data['sku'], $id);
        }

        $updateFields = [];

        if (isset($data['name'])) {
            $name = trim($data['name']);
            if ($name !== $product->name) {
                $updateFields['name'] = $name;
                $updateFields['slug'] = $this->generateUniqueSlug($name, $id);
            }
        }

        $allowedKeys = [
            'type', 'category_id', 'brand_id', 'short_description', 'description',
            'condition', 'price_aed', 'warranty_text', 'stock_quantity',
            'is_active', 'is_featured', 'subcategory', 'is_draft', 'needs_review', 'compare_at_price',
            'condition_grade', 'condition_notes', 'warranty_days', 'private_notes', 'serial_number', 'sku',
        ];

        $intKeys  = ['category_id', 'price_aed', 'stock_quantity'];
        $boolKeys = ['is_active', 'is_featured', 'is_draft', 'needs_review'];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key];
                if (in_array($key, $intKeys, true)) {
                    $value = (int) $value;
                } elseif (in_array($key, $boolKeys, true)) {
                    $value = (int) filter_var($value, FILTER_VALIDATE_BOOLEAN);
                } elseif ($key === 'brand_id') {
                    $value = !empty($value) ? (int) $value : null;
                } elseif ($key === 'compare_at_price') {
                    $value = !empty($value) ? (int) $value : null;
                } elseif ($key === 'warranty_days') {
                    $value = $value === null || $value === '' ? null : (int) $value;
                } elseif (in_array($key, ['condition_grade', 'condition_notes', 'private_notes', 'serial_number', 'sku'], true)) {
                    $value = $value === null || trim((string) $value) === '' ? null : trim((string) $value);
                }
                $updateFields[$key] = $value;
            }
        }

        if (array_key_exists('included_items', $data)) {
            $updateFields['included_items'] = $this->includedItemsForStorage($data);
        }
        if (isset($data['specs']) && !isset($data['spec_data']) && $product->getSpecData() === []) {
            // free-text specs are only accepted for legacy rows without structured data
            $updateFields['specs'] = is_array($data['specs'])
                ? json_encode($data['specs'], JSON_UNESCAPED_UNICODE)
                : $data['specs'];
        }
        if (isset($data['spec_data']) && is_array($data['spec_data'])) {
            $type = (string) ($data['type'] ?? $product->type);
            $cond = (string) ($data['condition'] ?? $product->condition);
            $sub = (string) ($data['subcategory'] ?? $product->subcategory ?? '') ?: null;
            $clean = $this->specs->clean($type, $data['spec_data'], $cond, $sub);
            $updateFields['spec_data'] = json_encode($clean, JSON_UNESCAPED_UNICODE);
            $updateFields['specs'] = json_encode($this->specs->labelMap($type, $clean, $sub), JSON_UNESCAPED_UNICODE);
            if (isset($clean['included_items']) && !array_key_exists('included_items', $data)) {
                $updateFields['included_items'] = json_encode($clean['included_items'], JSON_UNESCAPED_UNICODE);
            }
            // Saving structured specs resolves a "needs review" flag.
            $updateFields['needs_review'] = 0;
        }
        $effType = (string) ($data['type'] ?? $product->type);
        if ($effType !== Wex::PRODUCT_TYPE_ACCESSORY && ($product->subcategory ?? null) !== null) {
            $updateFields['subcategory'] = null; // sub-types exist for accessories only
        }
        $this->revalidateStoredSpecs($product, $data, $updateFields);
        if (!empty($updateFields['is_draft'])) {
            $updateFields['is_active'] = 0;
        } elseif (array_key_exists('is_draft', $updateFields) && !array_key_exists('is_active', $updateFields)) {
            $updateFields['is_active'] = 1; // publishing a draft
        }

        if (!empty($updateFields)) {
            $updateFields['updated_at'] = gmdate('Y-m-d H:i:s');
            $this->guardSkuRace($updateFields['sku'] ?? null, fn () => $this->productModel->update($id, $updateFields));
            $product = $this->productModel->find($id);

            if (array_key_exists('price_aed', $updateFields)) {
                $this->settingService->touchPricesUpdatedAt();
                (new PriceRecomputeService())->store($id, (int) $updateFields['price_aed']);
            }
            $this->refreshSearchText($id);
            $product = $this->productModel->find($id);
            if (array_key_exists('price_aed', $updateFields) || array_key_exists('stock_quantity', $updateFields) || array_key_exists('is_active', $updateFields)) {
                (new AlertService())->dispatchForProduct($id);
            }
        }

        return $product;
    }

    public function deleteProduct(int $id): bool
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        return (bool) $this->productModel->delete($id);
    }

    /** Undo of a soft delete (admin "تراجع"). */
    public function restoreProduct(int $id): Product
    {
        $row = $this->productModel->onlyDeleted()->find($id);
        if (!$row) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }
        $this->productModel->builder()->where('id', $id)->update(['deleted_at' => null]);
        $this->refreshSearchText($id);

        return $this->productModel->find($id);
    }

    public function updateStock(int $id, int $stockQuantity): Product
    {
        $product = $this->productModel->find($id);
        if (!$product) {
            throw new NotFoundException(lang('Api.product_not_found'));
        }

        $this->productModel->update($id, [
            'stock_quantity' => max(0, $stockQuantity),
            'updated_at'     => gmdate('Y-m-d H:i:s'),
        ]);
        (new AlertService())->dispatchForProduct($id);

        return $this->productModel->find($id);
    }

    public function linkAccessory(int $productId, int $accessoryId): bool
    {
        $product   = $this->productModel->find($productId);
        $accessory = $this->productModel->find($accessoryId);

        if (!$product || !$accessory) {
            throw new NotFoundException('الجهاز أو الإكسسوار غير موجود');
        }

        if ($productId === $accessoryId) {
            throw new ValidationFailedException(['accessory_id' => 'لا يمكن ربط الجهاز بنفسه كملحق']);
        }

        $exists = $this->accessoryModel
            ->where('product_id', $productId)
            ->where('accessory_id', $accessoryId)
            ->first();

        if ($exists) {
            return true;
        }

        $maxSort = (int) $this->accessoryModel
            ->where('product_id', $productId)
            ->selectMax('sort_order')
            ->first()?->sort_order;

        return (bool) $this->accessoryModel->insert([
            'product_id'   => $productId,
            'accessory_id' => $accessoryId,
            'sort_order'   => $maxSort + 1,
        ]);
    }

    public function unlinkAccessory(int $productId, int $accessoryId): bool
    {
        return (bool) $this->accessoryModel
            ->where('product_id', $productId)
            ->where('accessory_id', $accessoryId)
            ->delete();
    }

    /**
     * Every normalised query word must appear in search_text (or the raw name/slug, for
     * rows saved before search_text existed).
     */
    public function applySearch($builder, string $query): void
    {
        $tokens = \App\Libraries\ArabicSearch::tokens($query);
        if ($tokens === []) {
            return;
        }
        foreach ($tokens as $tok) {
            $builder->groupStart()
                ->like('products.search_text', ' ' . $tok)          // word-start match
                ->orGroupStart()
                    ->where('products.search_text', null)            // rows not yet indexed
                    ->like('products.name', $tok)
                ->groupEnd()
                ->groupEnd();
        }
    }

    /** Rebuilds search_text and spec_index for up to $limit products whose index was cleared (NULL). */
    public function reindexPending(int $limit = 100): int
    {
        return (new CatalogIndexService())->reindexPending($limit);
    }

    protected function indexer(): CatalogIndexService
    {
        return new CatalogIndexService();
    }

    /** Recomputes products.search_text and the spec filter index of one product. */
    public function refreshSearchText(int $productId): void
    {
        try {
            $this->indexer()->reindexProducts([$productId]);
        } catch (\Throwable $e) {
            // The save already succeeded: never turn it into a 500. Leave the row marked (search_text NULL)
            // so the cron task `search:reindex` repairs it; until then search falls back to the name.
            log_message('error', 'catalog reindex failed for product {id}: {msg}', ['id' => $productId, 'msg' => $e->getMessage()]);
            try {
                $this->productModel->builder()->where('id', $productId)->update(['search_text' => null]);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Validates product input. With $partial=true (PATCH) only the keys present are checked,
     * but every present key is checked: an update must not be able to set a zero/negative
     * price, negative stock, an unknown type/condition or a non-existent category/brand.
     */
    protected function validateProductData(array $data, bool $partial = false): void
    {
        $errors = [];
        $has = static fn (string $k): bool => !$partial || array_key_exists($k, $data);
        $draft = array_key_exists('is_draft', $data) ? (!empty($data['is_draft']) && \App\Libraries\Input::bool($data['is_draft'])) : (bool) $this->storedDraft;

        if ($has('name') && trim((string) ($data['name'] ?? '')) === '') {
            $errors['name'] = 'اسم الجهاز مطلوب';
        } elseif ($has('name') && mb_strlen(trim((string) $data['name'])) > 191) {
            $errors['name'] = 'اسم الجهاز طويل جدًا';
        }
        if ($has('type') && (empty($data['type']) || !in_array($data['type'], Wex::PRODUCT_TYPES, true))) {
            $errors['type'] = 'اختر نوع المنتج: حاسوب أو هاتف أو ملحق';
        }
        if ($has('condition') && !($draft && empty($data['condition'])) && (empty($data['condition']) || !in_array($data['condition'], Wex::CONDITIONS, true))) {
            $errors['condition'] = 'اختر حالة الجهاز: جديد أو مستعمل مستورد أو مجدد';
        }
        if ($has('price_aed') && !($draft && empty($data['price_aed'])) && (!isset($data['price_aed']) || filter_var($data['price_aed'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]) === false)) {
            $errors['price_aed'] = 'السعر مطلوب ويجب أن يكون رقمًا صحيحًا أكبر من صفر';
        }
        if (!empty($data['compare_at_price'])) {
            $cmp = filter_var($data['compare_at_price'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
            $basePrice = isset($data['price_aed']) ? (int) $data['price_aed'] : null;
            if ($cmp === false) {
                $errors['compare_at_price'] = 'السعر قبل الخصم يجب أن يكون رقمًا صحيحًا';
            } elseif ($basePrice !== null && $cmp <= $basePrice) {
                $errors['compare_at_price'] = 'السعر قبل الخصم يجب أن يكون أكبر من سعر البيع';
            }
        }
        if (array_key_exists('stock_quantity', $data) && filter_var($data['stock_quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]) === false) {
            $errors['stock_quantity'] = 'الكمية يجب أن تكون رقمًا صحيحًا بين 0 و 100000';
        }
        if ($has('category_id')) {
            if (empty($data['category_id']) || !is_numeric($data['category_id'])) {
                $errors['category_id'] = 'فئة المنتج مطلوبة';
            } elseif (!$this->categoryModel->find((int) $data['category_id'])) {
                $errors['category_id'] = 'الفئة المحددة غير موجودة';
            }
        }
        if (!empty($data['brand_id']) && (!is_numeric($data['brand_id']) || !$this->brandModel->find((int) $data['brand_id']))) {
            $errors['brand_id'] = 'الماركة المحددة غير موجودة';
        }

        if (!empty($data['condition_grade']) && (!is_string($data['condition_grade']) || ConditionGrade::tryFrom($data['condition_grade']) === null)) {
            $errors['condition_grade'] = 'درجة الحالة غير صالحة (جديد، A، B، C)';
        }
        if (isset($data['warranty_days']) && $data['warranty_days'] !== '' && filter_var($data['warranty_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]) === false) {
            $errors['warranty_days'] = 'مدة الكفالة بالأيام: رقم بين 0 و 3650';
        }
        if (isset($data['included_items']) && (!is_array($data['included_items']) || count($data['included_items']) > 30 || array_filter($data['included_items'], static fn ($i) => !is_string($i) || mb_strlen($i) > 60) !== [])) {
            $errors['included_items'] = 'قائمة المرفقات غير صالحة';
        }
        if (isset($data['condition_notes'])) {
            if (!is_string($data['condition_notes']) || mb_strlen(trim($data['condition_notes'])) > 300) {
                $errors['condition_notes'] = 'ملاحظات الحالة طويلة جدًا (300 حرف كحد أقصى)';
            } elseif (($m = \App\Libraries\BannedPhrases::check($data['condition_notes'])) !== null) {
                $errors['condition_notes'] = $m;
            }
        }
        foreach (['sku' => 60, 'serial_number' => 80, 'private_notes' => 5000] as $k => $max) {
            if (isset($data[$k]) && (!is_string($data[$k]) || mb_strlen($data[$k]) > $max)) {
                $errors[$k] = 'القيمة غير صالحة أو طويلة جدًا';
            }
        }
        if (isset($data['status']) && (!is_string($data['status']) || ProductStatus::tryFrom($data['status']) === null)) {
            $errors['status'] = lang('Catalog.status_invalid');
        }
        if (!empty($data['subcategory']) && !empty($data['type']) && $data['type'] !== Wex::PRODUCT_TYPE_ACCESSORY) {
            $errors['subcategory'] = lang('Catalog.subcategory_only_accessory');
        }
        if (!empty($data['subcategory']) && !in_array($data['subcategory'], $this->specs->subtypeValues(), true)) {
            $errors['subcategory'] = 'اختر نوع الملحق من القائمة';
        }
        $isDraft = $draft;
        if (!$partial && ($data['type'] ?? '') === Wex::PRODUCT_TYPE_ACCESSORY && empty($data['subcategory']) && !$isDraft && array_key_exists('spec_data', $data)) {
            $errors['subcategory'] = 'اختر نوع الملحق';
        }
        if (isset($data['spec_data'])) {
            if (!is_array($data['spec_data'])) {
                $errors['spec_data'] = 'صيغة المواصفات غير صالحة';
            } elseif (!empty($data['type']) && in_array($data['type'], Wex::PRODUCT_TYPES, true)) {
                $errors += $this->specs->validate((string) $data['type'], $data['spec_data'], $isDraft, $data['condition'] ?? null, $data['subcategory'] ?? null, $this->existingSpecData);
            }
        }

        if (!empty($errors)) {
            throw new ValidationFailedException($errors);
        }
    }

    /** Public customer-facing specs: derived from structured data at read time (private/hidden fields never leak). */
    protected function publicSpecs(Product $p): array
    {
        $sd = $p->getSpecData();
        return $sd === [] ? $p->getSpecs() : $this->specs->labelMap((string) $p->type, $sd, $p->subcategory ?? null);
    }

    /**
     * Re-validates the STORED spec_data when it is not being replaced but its validity context changes:
     * publishing a draft, or changing type / subcategory / condition.
     */
    protected function revalidateStoredSpecs(Product $p, array $data, array $upd): void
    {
        if (isset($data['spec_data'])) {
            return; // validated by validateProductData
        }
        $wasDraft   = (bool) ($p->is_draft ?? false);
        $effDraft   = array_key_exists('is_draft', $upd) ? (bool) $upd['is_draft'] : $wasDraft;
        $publishing = $wasDraft && !$effDraft;
        $typeChanged = array_key_exists('type', $data) && (string) $data['type'] !== (string) $p->type;
        $oldSub = ($p->subcategory ?? null) ?: null;
        $newSub = array_key_exists('subcategory', $upd) ? ($upd['subcategory'] ?: null) : (array_key_exists('subcategory', $data) ? ($data['subcategory'] ?: null) : $oldSub);
        $subChanged = $newSub !== $oldSub;
        if (!$publishing && !$typeChanged && !$subChanged) {
            return; // price / stock / condition edits never re-judge stored specs
        }
        $stored = $p->getSpecData();
        // Legacy rows with only free-text specs have nothing structured to validate.
        if ($stored === [] && $p->getSpecs() !== []) {
            return;
        }
        $type = (string) ($data['type'] ?? $p->type);
        $errors = $this->specs->validate($type, $stored, $effDraft, (string) ($data['condition'] ?? $p->condition), $newSub, $stored);
        if ($publishing && !$typeChanged && !$subChanged) {
            // legacy keys we are not writing are not a reason to block a publish
            $unknown = lang('Catalog.spec_unknown');
            $errors = array_filter($errors, static fn ($m) => $m !== $unknown);
        }
        if (!$effDraft && $type === Wex::PRODUCT_TYPE_ACCESSORY && $newSub === null && ($publishing || $subChanged)) {
            $errors['subcategory'] = 'اختر نوع الملحق';
        }
        if ($errors !== []) {
            throw new ValidationFailedException($errors);
        }
    }

    /** Insert with the unique-sku race mapped to a field error (works with DBDebug on or off). */
    protected function insertProductRow(array $row): int|string|false
    {
        $id = false;
        $this->guardSkuRace($row['sku'] ?? null, function () use ($row, &$id) {
            $id = $this->productModel->insert($row);
            return $id;
        });
        return $id;
    }

    protected function guardSkuRace(mixed $sku, callable $write): void
    {
        $sku = is_string($sku) && trim($sku) !== '' ? trim($sku) : null;
        try {
            $ok = $write();
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            if ($sku !== null && $this->productModel->withDeleted()->where('sku', $sku)->countAllResults() > 0) {
                throw new ValidationFailedException(['sku' => 'رمز المنتج (SKU) مستخدم لمنتج آخر']);
            }
            throw $e;
        }
        if ($ok === false && $sku !== null && $this->productModel->withDeleted()->where('sku', $sku)->countAllResults() > 0) {
            throw new ValidationFailedException(['sku' => 'رمز المنتج (SKU) مستخدم لمنتج آخر']);
        }
    }

    /** Maps the optional `status` (draft|published|archived) onto the existing is_draft/is_active flags. */
    protected function applyStatus(array $data): array
    {
        if (isset($data['status']) && is_string($data['status']) && ($st = ProductStatus::tryFrom($data['status'])) !== null) {
            $data = $st->flags() + $data;
            unset($data['status']);
        }
        return $data;
    }

    protected function assertSkuFree(mixed $sku, ?int $ignoreId): void
    {
        if (!is_string($sku) || trim($sku) === '') {
            return;
        }
        $q = $this->productModel->withDeleted()->where('sku', trim($sku));
        if ($ignoreId !== null) {
            $q->where('id !=', $ignoreId);
        }
        if ($q->countAllResults() > 0) {
            throw new ValidationFailedException(['sku' => 'رمز المنتج (SKU) مستخدم لمنتج آخر']);
        }
    }

    /** included_items column: explicit list wins, else the cleaned spec_data value. */
    protected function includedItemsForStorage(array $data): ?string
    {
        $items = $data['included_items'] ?? null;
        if ($items === null && isset($data['spec_data']['included_items'])) {
            $items = $data['spec_data']['included_items'];
        }
        if (!is_array($items) || $items === []) {
            return null;
        }
        return json_encode(array_values(array_map('strval', $items)), JSON_UNESCAPED_UNICODE);
    }

    /** Legacy `specs` text for storage; structured data (when sent) regenerates it from the schema. */
    protected function specsForStorage(array $data): ?string
    {
        if (isset($data['spec_data']) && is_array($data['spec_data'])) {
            $clean = $this->specs->clean((string) $data['type'], $data['spec_data'], $data['condition'] ?? null, $data['subcategory'] ?? null);
            return json_encode($this->specs->labelMap((string) $data['type'], $clean, $data['subcategory'] ?? null), JSON_UNESCAPED_UNICODE);
        }
        return isset($data['specs']) ? (is_array($data['specs']) ? json_encode($data['specs'], JSON_UNESCAPED_UNICODE) : $data['specs']) : null;
    }

    protected function specDataForStorage(array $data): ?string
    {
        if (!isset($data['spec_data']) || !is_array($data['spec_data'])) {
            return null;
        }
        return json_encode($this->specs->clean((string) $data['type'], $data['spec_data'], $data['condition'] ?? null, $data['subcategory'] ?? null), JSON_UNESCAPED_UNICODE);
    }

    protected function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        // Simple slugger transliterating English words and cleaning up
        $slug = preg_replace('/[^\p{L}\p{Nd}]+/u', '-', mb_strtolower(trim($name)));
        $slug = trim($slug, '-');

        if ($slug === '') {
            $slug = 'product-' . bin2hex(random_bytes(4));
        }

        $originalSlug = $slug;
        $counter = 1;

        while (true) {
            $builder = $this->productModel->withDeleted()->where('slug', $slug);
            if ($ignoreId !== null) {
                $builder->where('id !=', $ignoreId);
            }
            if ($builder->countAllResults() === 0) {
                break;
            }
            $slug = $originalSlug . '-' . (++$counter);
        }

        return $slug;
    }
}
