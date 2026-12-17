<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SharedAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private SharedAccess $access) {}

    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()])->header('Cache-Control', 'no-store');
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['identity' => 'required|string|max:160', 'password' => 'required|string|max:256']);
        $key = 'shared-login:'.hash('sha256', mb_strtolower($data['identity']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'محاولات كثيرة. حاول مجددًا بعد دقيقة.'], 429);
        }
        RateLimiter::hit($key, 60);
        $identity = mb_strtolower(trim($data['identity']));
        $user = User::whereRaw('lower(email) = ? OR lower(username) = ?', [$identity, $identity])->first();
        if (! $user || ! password_verify($data['password'], $user->password_hash)) {
            throw ValidationException::withMessages(['identity' => 'اسم المستخدم أو كلمة المرور غير صحيحة.']);
        }
        abort_unless($user->status === 'active', 403, 'الحساب موقوف. يرجى التواصل مع مدير النظام.');
        RateLimiter::clear($key);

        return $this->establish($request, $user);
    }

    public function bridge(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:4096']);
        $url = config('shared.auth_url');
        abort_unless($url, 503, 'لم يتم إعداد رابط الدخول الموحد بعد. استخدم بيانات حسابك المشترك.');
        try {
            $response = Http::connectTimeout(3)->timeout(6)->withToken($data['token'])->acceptJson()->get(rtrim($url, '/').'/api/auth/me');
        } catch (ConnectionException) {
            abort(503, 'خدمة الدخول الموحد غير متاحة حاليًا.');
        }
        abort_unless($response->successful(), 401, 'رمز الدخول غير صالح أو منتهي.');
        $identity = $response->json('user');
        abort_unless(is_array($identity) && isset($identity['id'],$identity['token_version']), 401);
        $user = User::find($identity['id']);
        abort_unless($user && $user->status === 'active' && (int) $identity['token_version'] === (int) $user->token_version, 401);

        return $this->establish($request, $user);
    }

    private function establish(Request $request, User $user): JsonResponse
    {
        abort_unless(in_array($user->role, ['super_admin', 'family_admin', 'moderator'], true), 403, 'هذه اللوحة مخصصة لإدارة الصندوق.');
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('shared_token_version', (int) $user->token_version);
        $request->session()->put('shared_expires_at', time() + max(1, config('shared.session_hours')) * 3600);

        return response()->json(['user' => $this->access->profile($user), 'csrf_token' => csrf_token()]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->access->profile($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'تم تسجيل الخروج.']);
    }
}
