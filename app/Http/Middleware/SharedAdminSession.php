<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class SharedAdminSession
{
    public function handle(Request $request, Closure $next, string $scope = 'admin'): Response
    {
        $user = $request->user()?->fresh();
        if (! $user || $user->status !== 'active' || (int) $user->token_version !== (int) $request->session()->get('shared_token_version', -1) || time() >= (int) $request->session()->get('shared_expires_at', 0)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'انتهت الجلسة، يرجى تسجيل الدخول مجددًا.'], 401);
        }
        if ($scope !== 'any') {
            abort_unless(in_array($user->role, ['super_admin', 'family_admin', 'moderator'], true), 403, 'هذه اللوحة مخصصة لإدارة الصندوق.');
        }
        Auth::setUser($user);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
