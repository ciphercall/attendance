<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\Erp\ErpAuthBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        private AccessControlService $accessControl,
        private ErpAuthBridge $erpAuthBridge
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        $token = auth('api')->login($user);
        $erpBridge = $this->erpAuthBridge->issueTokenForCredentials(
            $validated['email'],
            $validated['password']
        );
        $erpStored = $this->erpAuthBridge->storeTokenInSession($request, $erpBridge);
        $bridgeStatus = (string) ($erpBridge['status'] ?? 'failed');
        $bridgeMessage = (string) ($erpBridge['message'] ?? 'ERP token unavailable.');

        if ($erpStored) {
            $erpStatus = 'ok';
            $erpMessage = 'ERP token issued and stored in server session.';
        } elseif ($bridgeStatus === 'disabled' || $bridgeStatus === 'failed') {
            $erpStatus = $bridgeStatus;
            $erpMessage = $bridgeMessage;
        } elseif (! $request->hasSession()) {
            $erpStatus = 'session_unavailable';
            $erpMessage = 'Session unavailable for API request; ERP token not stored.';
        } else {
            $erpStatus = $bridgeStatus;
            $erpMessage = $bridgeMessage;
        }

        $erpAuth = [
            'bridged' => $erpStored,
            'status' => $erpStatus,
            'message' => $erpMessage,
        ];

        return response()->json([
            'success' => true,
            'message' => 'Successfully logged in.',
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
            'user' => $user,
            'erp_auth' => $erpAuth,
        ]);
    }

    public function me(): JsonResponse
    {
        $user = auth('api')->user();
        $permissions = $user ? $this->accessControl->permissionNamesForUser($user) : [];
        $sectors = $user ? $this->accessControl->managedSectorIds($user) : [];

        return response()->json([
            'message' => 'User fetched successfully.',
            'user' => array_merge($user?->toArray() ?? [], [
                'permissions' => $permissions,
                'managed_sector_ids' => $sectors,
            ]),
        ]);
    }

    public function logout(): JsonResponse
    {
        $erpToken = $this->erpAuthBridge->getTokenFromSession(request());
        if (is_string($erpToken)) {
            $this->erpAuthBridge->logoutWithToken($erpToken);
        }
        $this->erpAuthBridge->clearTokenFromSession(request());

        auth('api')->logout();

        return response()->json(['message' => 'Successfully logged out.']);
    }
}
