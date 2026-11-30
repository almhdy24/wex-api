<?php

declare(strict_types=1);

namespace Tests\Support\Concerns;

use App\Entities\User;
use App\Models\UserModel;
use App\Services\TokenService;

/** Test helpers: customers with tokens, JSON requests. Used by the Phase 1.4 feature tests. */
trait StoreFixtures
{
    protected function makeUser(string $email, string $role = 'customer'): User
    {
        $m = new UserModel();
        $u = $m->where('email', $email)->first();
        if (!$u) {
            $m->insert(new User(['name' => 'مستخدم اختبار', 'email' => $email, 'role' => $role, 'is_active' => true]));
            $u = $m->where('email', $email)->first();
        }
        return $u;
    }

    protected function tokenFor(User $u): string
    {
        return (new TokenService())->generateAccessToken($u)['access_token'];
    }

    /** @return \CodeIgniter\Test\TestResponse */
    protected function api(string $method, string $path, ?string $token = null, ?array $body = null, array $headers = [])
    {
        $h = ['Content-Type' => 'application/json'] + $headers;
        if ($token !== null) {
            $h['Authorization'] = 'Bearer ' . $token;
        }
        $req = $this->withHeaders($h);
        if ($body !== null) {
            $req = $req->withBody(json_encode($body));
        }
        return $req->call($method, $path);
    }

    protected function json($res): array
    {
        return json_decode($res->getJSON(), true) ?? [];
    }
}
