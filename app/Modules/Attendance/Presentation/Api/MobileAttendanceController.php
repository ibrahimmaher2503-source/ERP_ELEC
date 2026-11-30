<?php

namespace App\Modules\Attendance\Presentation\Api;

use App\Modules\Attendance\Application\MobileApiException;
use App\Modules\Attendance\Application\MobileAttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileAttendanceController
{
    public function __construct(private readonly MobileAttendanceService $service) {}

    public function today(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $this->service->today($context),
        ]);
    }

    public function locations(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => [
                'locations' => $this->service->locations($context),
            ],
        ]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');
        $input = $this->mergeIdempotencyKey($request);
        $data = $this->service->checkIn(
            $context,
            $input,
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => $data['idempotent_replay'] ? 'تمت استعادة عملية تسجيل الحضور المسجلة مسبقًا.' : 'تم تسجيل الحضور بنجاح.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $data,
        ], $data['idempotent_replay'] ? 200 : 201);
    }

    public function checkOut(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');
        $input = $this->mergeIdempotencyKey($request);
        $data = $this->service->checkOut(
            $context,
            $input,
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => $data['idempotent_replay'] ? 'تمت استعادة عملية تسجيل الانصراف المسجلة مسبقًا.' : 'تم تسجيل الانصراف بنجاح.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $data,
        ], $data['idempotent_replay'] ? 200 : 201);
    }

    public function history(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $this->service->history($context, $request->only(['month', 'from', 'to'])),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $this->service->summary($context, $request->query('month')),
        ]);
    }

    public function exceptions(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');

        return response()->json([
            'success' => true,
            'server_time' => now('UTC')->toIso8601String(),
            'data' => [
                'exceptions' => $this->service->listExceptions($context),
            ],
        ]);
    }

    public function submitException(Request $request): JsonResponse
    {
        $context = $request->attributes->get('attendance_mobile_auth');
        $input = $this->mergeIdempotencyKey($request);
        $data = $this->service->submitException(
            $context,
            $input,
            (string) ($request->ip() ?? '0.0.0.0'),
            (string) ($request->userAgent() ?? '')
        );

        return response()->json([
            'success' => true,
            'message' => $data['idempotent_replay'] ? 'الطلب مسجل مسبقًا وقيد المتابعة.' : 'تم إرسال طلب الاستثناء للمراجعة.',
            'server_time' => now('UTC')->toIso8601String(),
            'data' => $data,
        ], $data['idempotent_replay'] ? 200 : 201);
    }

    private function mergeIdempotencyKey(Request $request): array
    {
        $input = $request->all();
        $headerKey = trim((string) $request->header('Idempotency-Key', ''));
        $bodyKey = isset($input['idempotency_key']) ? trim((string) $input['idempotency_key']) : '';

        if ($headerKey !== '' && $bodyKey !== '' && strcasecmp($headerKey, $bodyKey) !== 0) {
            throw new MobileApiException('IDEMPOTENCY_HEADER_MISMATCH', 'تعارض بين مفتاح التمرير في الترويسة والمحتوى.', 422);
        }

        if ($bodyKey === '' && $headerKey !== '') {
            $input['idempotency_key'] = $headerKey;
        }

        return $input;
    }
}
