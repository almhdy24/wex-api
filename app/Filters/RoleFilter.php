<?php

namespace App\Filters;

use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * RoleFilter
 *
 * Verifies that the authenticated user possesses one of the required roles.
 */
class RoleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $user = $request->auth_user ?? null;

        if (!$user) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 401, lang('Api.unauthorized'));
        }

        if (empty($arguments)) {
            // Misconfigured route: fail closed.
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 403, lang('Api.forbidden'));
        }

        // Arguments can be passed like ['admin'] or ['staff', 'admin'] or 'staff,admin'
        $allowedRoles = [];
        foreach ($arguments as $arg) {
            foreach (explode(',', $arg) as $role) {
                $trimmed = trim($role);
                if ($trimmed !== '') {
                    $allowedRoles[] = $trimmed;
                }
            }
        }

        if (!in_array($user->role, $allowedRoles, true)) {
            return \App\Libraries\ErrorResponder::make(\Config\Services::response(), 403, lang('Api.forbidden'));
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
