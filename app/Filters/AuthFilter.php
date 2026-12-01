<?php

namespace App\Filters;

use App\Exceptions\UnauthorizedException;
use App\Models\UserModel;
use App\Services\TokenService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * AuthFilter
 *
 * Validates the JWT Bearer access token, verifies the user is active,
 * and injects the authenticated user into the request.
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $header = $request->getHeaderLine('Authorization');

        if ($header === '' || !preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.unauthorized'));
        }

        $token = trim($matches[1]);
        $tokenService = new TokenService();

        try {
            $payload = $tokenService->decodeAccessToken($token);
        } catch (\Firebase\JWT\ExpiredException | \Firebase\JWT\SignatureInvalidException | \Firebase\JWT\BeforeValidException | \UnexpectedValueException | \DomainException | \InvalidArgumentException $e) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.unauthorized'));
        }

        if (empty($payload->sub)) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.unauthorized'));
        }

        $userModel = new UserModel();
        $user = $userModel->find($payload->sub);

        if (!$user) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.unauthorized'));
        }

        if (!$user->is_active) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.account_inactive'), null, \App\Enums\ErrorCode::AccountInactive);
        }

        // Inject the active authenticated user into the request object
        $request->auth_user = $user;
        // Login session (refresh-token family) of this access token; absent on tokens minted before `sid` existed.
        $request->auth_sid = isset($payload->sid) && is_string($payload->sid) ? $payload->sid : null;

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
