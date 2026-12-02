<?php

namespace App\Controllers\Api\V1;

use App\Models\SettingModel;
use App\Services\PricingService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * SettingsController
 *
 * Public shop profile and store operational details.
 * Exchange rates and bank details are omitted for customers.
 */
class SettingsController extends BaseApiController
{
    protected SettingModel $settingModel;
    protected PricingService $pricingService;

    public function __construct(
        ?SettingModel $settingModel = null,
        ?PricingService $pricingService = null
    ) {
        $this->settingModel   = $settingModel ?? new SettingModel();
        $this->pricingService = $pricingService ?? new PricingService();
    }

    /**
     * GET /api/v1/shop
     *
     * Returns public shop metadata, price lock duration, app discount rate,
     * and prices_updated_at. Exchange rate and bank details are strictly omitted.
     */
    public function shop(): ResponseInterface
    {
        $data = (new \App\Services\PublicShopService($this->settingModel, $this->pricingService))->data();

        return \App\Libraries\HttpCache::apply($this->request, $this->respondSuccess($data, 'معلومات المتجر'), 60, 0, null, true);
    }
}
