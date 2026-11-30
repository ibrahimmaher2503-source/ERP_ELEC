<?php

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\AttendanceAccess;
use App\Modules\Organization\Application\Contracts\OrganizationApi;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AttendanceMobileApkDownloadController
{
    public function __invoke(Request $request): BinaryFileResponse
    {
        $actorId = (int) $request->user()->id;

        $authorized = app(AttendanceAccess::class)->branches($actorId, 'view') !== []
            || app(OrganizationApi::class)->hasActiveLinkedEmployee($actorId, now('Africa/Cairo')->toDateString());

        abort_unless($authorized, 403, 'غير مصرح بتحميل تطبيق الحضور.');

        $path = config('attendance.apk_artifact_path');
        $filename = (string) config('attendance.apk_download_filename', 'technical-power-attendance-release.apk');

        abort_unless(
            is_string($path) && $path !== '' && is_file($path) && is_readable($path),
            404,
            'حزمة تطبيق الأندرويد غير متوفرة حاليًا.'
        );

        $sha256 = strtoupper((string) hash_file('sha256', $path));

        $response = response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.android.package-archive',
            'X-Content-Type-Options' => 'nosniff',
            'X-APK-SHA256' => $sha256,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }
}
