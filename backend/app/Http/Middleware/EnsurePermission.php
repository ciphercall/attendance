<?php

namespace App\Http\Middleware;

use App\Services\AccessControlService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function __construct(private AccessControlService $accessControl) {}

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        $candidates = [];

        foreach ($permissions as $permission) {
            foreach (explode('|', $permission) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $candidates[] = $part;
                }
            }
        }

        $allowed = $user && collect($candidates)->contains(
            fn (string $permission) => $this->accessControl->userCan($user, $permission)
        );

        if (! $allowed) {
            abort($request->expectsJson() ? 403 : 403, 'This action is unauthorized.');
        }

        return $next($request);
    }
}
