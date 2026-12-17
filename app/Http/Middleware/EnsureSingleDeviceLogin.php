<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Satu akun hanya boleh aktif di 1 device.
 * Login di device baru mengubah users.login_token; device lama yang
 * membawa token berbeda langsung di-logout (per guard, sesi partner
 * di browser yang sama tidak ikut terbunuh).
 */
class EnsureSingleDeviceLogin
{
    private const SESSION_PREFIX = 'login_token.';

    /**
     * Akun yang diizinkan aktif di lebih dari 1 device (maks 2 device).
     */
    private const MULTI_DEVICE_EMAILS = [
        'komunitasbisniskatolik@gmail.com',
    ];

    private const MAX_MULTI_DEVICES = 2;

    public static function sessionKey(string $guard): string
    {
        return self::SESSION_PREFIX.$guard;
    }

    public static function issueToken(User $user, string $guard, Request $request): string
    {
        $isMultiDevice = $user->role === User::ROLE_ADMIN
            || in_array(strtolower((string) $user->email), self::MULTI_DEVICE_EMAILS, true);
        // Two tokens, including a legacy 40-character token, fit in login_token.
        $token = Str::random($isMultiDevice ? 20 : 40);

        DB::transaction(function () use ($user, $isMultiDevice, $token): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = $isMultiDevice ? array_filter(explode(',', (string) $lockedUser->login_token)) : [];
            $existing[] = $token;
            $lockedUser->forceFill([
                'login_token' => implode(',', array_slice($existing, -($isMultiDevice ? self::MAX_MULTI_DEVICES : 1))),
                'last_login_at' => now(),
            ])->save();
        });

        $request->session()->put(self::sessionKey($guard), $token);

        return $token;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $kickedPortal = null;

        foreach (['web', 'partner'] as $guard) {
            $user = Auth::guard($guard)->user();

            if (! $user) {
                continue;
            }

            $sessionToken = $request->session()->get(self::sessionKey($guard));

            // Admin harus memiliki token agar batas dua perangkat berlaku juga untuk sesi lama.
            if (($sessionToken === null || $user->login_token === null) && $user->role !== User::ROLE_ADMIN) {
                continue;
            }

            $validTokens = array_filter(explode(',', (string) $user->login_token));
            $matched = false;
            foreach ($validTokens as $validToken) {
                if ($sessionToken !== null && hash_equals($validToken, (string) $sessionToken)) {
                    $matched = true;
                    break;
                }
            }

            if ($matched) {
                continue;
            }

            $kickedPortal ??= $this->loginRoute($user->role);

            Auth::guard($guard)->logoutCurrentDevice();
        }

        if ($kickedPortal !== null) {
            return redirect()->route($kickedPortal)->with('status', 'Sesi Anda di device lama diakhiri karena akun ini login di perangkat lain.');
        }

        return $next($request);
    }

    private function loginRoute(string $role): string
    {
        return match ($role) {
            User::ROLE_ADMIN => 'admin.login',
            User::ROLE_VENDOR => 'partner.login',
            default => 'login',
        };
    }
}
