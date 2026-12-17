<?php

namespace App\Services\Erp;

use Illuminate\Http\Request;

class ErpRequestTokenResolver
{
    public function __construct(private ErpAuthBridge $authBridge) {}

    public function resolve(Request $request): ?string
    {
        $bearer = trim((string) $request->bearerToken());
        if ($bearer !== '') {
            return $bearer;
        }

        $session = $this->authBridge->getTokenFromSession($request);
        if (is_string($session) && trim($session) !== '') {
            return trim($session);
        }

        $serviceToken = trim((string) config('erp.token', ''));

        return $serviceToken !== '' ? $serviceToken : null;
    }
}
