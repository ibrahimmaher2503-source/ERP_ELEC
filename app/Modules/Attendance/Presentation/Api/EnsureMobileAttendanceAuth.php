<?php

namespace App\Modules\Attendance\Presentation\Api;

use App\Modules\Attendance\Application\MobileApiException;
use App\Modules\Attendance\Application\MobileAuthService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class EnsureMobileAttendanceAuth
{
    public function __construct(private readonly MobileAuthService $authService) {}

    public function handle(Request $request, Closure $next)
    {
        $bearer = $request->bearerToken();
        if (! $bearer) {
            throw new MobileApiException('UNAUTHENTICATED', 'يلزم تسجيل الدخول أولاً.', 401);
        }

        $context = $this->authService->authenticateToken(
            $bearer,
            $request->header('X-Device-Uid')
        );

        $request->attributes->set('attendance_mobile_auth', $context);
        if ($context['auth_user']) {
            Auth::setUser($context['auth_user']);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');

        return $response;
    }
}
