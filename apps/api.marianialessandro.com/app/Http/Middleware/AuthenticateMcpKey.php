<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Nutrition\NutritionAccessPolicy;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpKey implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next, string $scope = 'nutrition'): Response
    {
        $key = $request->bearerToken() ?? '';
        $digest = (string) config('nutrition_mcp.key_sha256');
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $digest) && preg_match('/\Anutrition_mcp_[A-Za-z0-9_-]{43}\z/', $key) && hash_equals($digest, hash('sha256', $key)), 401, 'Invalid MCP key.');

        $adminId = filter_var(config('nutrition_mcp.admin_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $admin = $adminId ? User::find($adminId) : null;
        $scopes = config('nutrition_mcp.scopes');
        $validScopes = [...NutritionAccessPolicy::SCOPES, 'site:read', 'site:write', 'sql:dml'];
        abort_unless($admin?->is_admin && $scopes && !array_diff($scopes, $validScopes), 403);

        if ($scope === 'nutrition') {
            $nutritionScopes = array_values(array_intersect($scopes, NutritionAccessPolicy::SCOPES));
            abort_unless($nutritionScopes, 403);
            $request->attributes->set('nutrition_scopes', $nutritionScopes);
        } else {
            abort_unless(in_array($scope, $scopes, true), 403);
        }

        $request->setUserResolver(fn () => $admin);
        return $next($request);
    }
}
