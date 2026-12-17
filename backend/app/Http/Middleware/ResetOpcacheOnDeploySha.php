<?php

namespace App\Http\Middleware;

use App\Services\ZKTeco\ZktecoFpmOpcacheDeployReset;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResetOpcacheOnDeploySha
{
    public function __construct(
        private ZktecoFpmOpcacheDeployReset $deployReset,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->deployReset->maybeReset();

        return $next($request);
    }
}
