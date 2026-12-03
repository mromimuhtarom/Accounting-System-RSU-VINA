<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LoginController extends Controller
{
    public function create(){ return view('auth.login'); }
    public function store(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $remember = $request->boolean('remember');
        if (!$this->attemptLogin($data['email'], $data['password'], $remember)) {
            return back()->withErrors([
                'email' => 'Login gagal. Periksa email dan password. Jika akses akun diblokir, hubungi tim IT untuk mengaktifkan kembali akun dan mengganti password.',
            ])->onlyInput('email', 'remember');
        }
        $request->session()->regenerate();
        $request->session()->put('last_activity_at', now()->timestamp);
        $request->session()->put('keep_signed_in', $remember);
        if (!$remember) app(\App\Services\AuthenticationSessionService::class)->forgetPersistentCookie();
        app(\App\Services\AuthenticationSessionService::class)->start($request, $request->user());
        return redirect()->intended(route('dashboard'));
    }

    private function attemptLogin(string $email, string $password, bool $remember): bool
    {
        $credentials = ['email' => $email, 'password' => $password, 'is_active' => true];

        return DB::transaction(function () use ($credentials, $remember) {
            $user = User::where('email', $credentials['email'])->where('is_active', true)->lockForUpdate()->first();

            $authenticated = Auth::attemptWhen(
                $credentials,
                fn (User $candidate) => $user?->is($candidate) && $user->login_locked_at === null,
                $remember,
            );

            if ($authenticated) {
                $user->clearLoginLock();
                $user->last_login_at = now();
                $user->save();
            } elseif ($user && $user->login_locked_at === null) {
                $now = now();
                if (!$user->first_failed_login_at || $user->first_failed_login_at->lte($now->copy()->subMinutes(15))) {
                    $user->clearLoginLock();
                    $user->first_failed_login_at = $now;
                }
                if (++$user->failed_login_attempts >= 5) {
                    $user->login_locked_at = $now;
                }
                $user->save();
            }

            return $authenticated;
        });
    }
    public function destroy(Request $request)
    {
        if ($request->input('reason') === 'idle_timeout' && $request->session()->get('keep_signed_in', false)) return response()->noContent();
        app(\App\Services\AuthenticationSessionService::class)->endCurrent($request, $request->input('reason') === 'idle_timeout' ? 'idle_timeout' : 'manual');
        app(\App\Services\AuthenticationSessionService::class)->forgetPersistentCookie();
        Auth::logoutCurrentDevice(); $request->session()->invalidate(); $request->session()->regenerateToken(); return redirect()->route('login');
    }
}
