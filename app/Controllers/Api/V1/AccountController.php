<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\AccountDeletionService;
use App\Services\AccountExportService;
use App\Validation\Account\PublicDeletionConfirmRequest;
use App\Validation\Account\PublicDeletionEmailRequest;
use App\Validation\Account\ReauthRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Account deletion and data rights. Thin: validation classes + AccountDeletionService / AccountExportService. */
class AccountController extends BaseApiController
{
    protected AccountDeletionService $deletion;

    public function __construct(?AccountDeletionService $deletion = null)
    {
        $this->deletion = $deletion ?? new AccountDeletionService();
    }

    /** POST /api/v1/account/deletion-code (auth): mail a fresh confirmation code to the account email. */
    public function deletionCode(): ResponseInterface
    {
        $this->deletion->sendReauthCode($this->currentUser(), $this->request->getIPAddress());

        return $this->respondSuccess(null, lang('Account.deletion_code_sent'));
    }

    /** DELETE /api/v1/account/request-deletion (auth) {code | id_token} */
    public function requestDeletion(): ResponseInterface
    {
        $v    = ReauthRequest::validated($this->getJsonBody());
        $user = $this->currentUser();
        $r    = $v['id_token'] !== null
            ? $this->deletion->requestWithGoogle($user, $v['id_token'])
            : $this->deletion->requestWithCode($user, (string) $v['code']);

        return $this->respondSuccess($r, lang($r['already_pending'] ? 'Account.already_pending' : 'Account.deletion_requested'))
            ->setHeader('Cache-Control', 'private, no-store');
    }

    /** POST /api/v1/account/cancel-deletion (auth) */
    public function cancelDeletion(): ResponseInterface
    {
        $this->deletion->cancel($this->currentUser());

        return $this->respondSuccess(['status' => 'active'], lang('Account.deletion_cancelled'));
    }

    /** GET /api/v1/account/export (auth) */
    public function export(): ResponseInterface
    {
        $data = (new AccountExportService())->export((int) $this->currentUser()->id);

        return $this->respondSuccess($data, lang('Account.export_ready'))->setHeader('Cache-Control', 'private, no-store');
    }

    /** POST /api/v1/account/deletion-request {email} (public): same answer whether or not the email exists. */
    public function publicRequest(): ResponseInterface
    {
        $v = PublicDeletionEmailRequest::validated($this->getJsonBody());
        $this->deletion->publicRequestCode($v['email'], $this->request->getIPAddress());

        return $this->respondSuccess(null, lang('Account.code_sent'));
    }

    /** POST /api/v1/account/deletion-request/confirm {email, code} (public) */
    public function publicConfirm(): ResponseInterface
    {
        $v = PublicDeletionConfirmRequest::validated($this->getJsonBody());
        $r = $this->deletion->publicConfirm($v['email'], $v['code']);

        return $this->respondSuccess($r, lang('Account.deletion_requested'))->setHeader('Cache-Control', 'private, no-store');
    }
}
