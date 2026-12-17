<?php

namespace App\Http\Controllers\Web\Auth;

use App\Http\Controllers\Controller;
use App\Services\Erp\ErpAuthBridge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Contracts\View\View;

class AuthenticatedSessionController extends Controller
{
    public function __construct(private ErpAuthBridge $erpAuthBridge) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $request->session()->regenerate();
        $erpBridge = $this->erpAuthBridge->issueTokenForCredentials(
            (string) $credentials['email'],
            (string) $credentials['password']
        );
        $this->erpAuthBridge->storeTokenInSession($request, $erpBridge);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $erpToken = $this->erpAuthBridge->getTokenFromSession($request);
        if (is_string($erpToken)) {
            $this->erpAuthBridge->logoutWithToken($erpToken);
        }
        $this->erpAuthBridge->clearTokenFromSession($request);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
