<?php

namespace App\Modules\Attendance\Presentation\Api;

use App\Modules\Attendance\Application\MobileAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileAuthController
{
    public function __construct(private readonly MobileAuthService $authService) {}

    public function login(Request $request): JsonResponse
    {
        $payload = $this->authService->login(
            $request->all(),
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تسجيل الدخول بنجاح.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $payload,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');
        $this->authService->logout(
            $context,
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تسجيل الخروج بنجاح.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => null,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => [
                'user' => [
                    'id' => $context['user']['id'],
                    'name' => $context['user']['name'],
                    'email' => $context['user']['email'],
                ],
                'employee' => $context['employee'],
                'primary_branch' => $context['primary_branch'],
                'device' => $context['device'],
            ],
        ]);
    }

    public function devices(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => [
                'devices' => $this->authService->devices(
                    (int) $context['employee']['id'],
                    (int) $context['device_id']
                ),
            ],
        ]);
    }

    public function revokeDevice(Request $request, int $device): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');
        $this->authService->revokeOwnDevice(
            $context,
            $device,
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إلغاء اعتماد الجهاز بنجاح.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => null,
        ]);
    }
}
