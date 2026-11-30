<?php

namespace App\Modules\Attendance\Presentation;

use App\Modules\Attendance\Application\HrAttendanceAdminService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class AttendanceDailyExportController
{
    public function __invoke(Request $request)
    {
        $report = app(HrAttendanceAdminService::class)->dailyCsv(
            auth()->id(),
            $request->only(['branch_id', 'date', 'status', 'search'])
        );

        $cairo = static fn (?string $iso): string => $iso
            ? CarbonImmutable::parse($iso)->setTimezone('Africa/Cairo')->format('Y-m-d H:i')
            : '';

        return response()->streamDownload(function () use ($report, $cairo) {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                'work_date',
                'employee_code',
                'employee_name',
                'branch_name',
                'shift_name',
                'status',
                'check_in_cairo',
                'check_out_cairo',
                'check_in_branch',
                'worked_minutes',
                'late_minutes',
                'distance_meters',
                'suspicious',
            ], ',', '"', '');

            foreach ($report['rows'] as $row) {
                fputcsv($stream, [
                    $row['work_date'],
                    $row['employee_code'],
                    $row['employee_name'],
                    $row['branch_name'],
                    $row['shift_name'] ?? '',
                    $row['status'],
                    $cairo($row['check_in']),
                    $cairo($row['check_out']),
                    $row['check_in_branch'] ?? '',
                    $row['worked_minutes'],
                    $row['late_minutes'],
                    $row['distance_meters'] ?? '',
                    $row['suspicious'] ? 1 : 0,
                ], ',', '"', '');
            }

            fclose($stream);
        }, 'attendance-daily-'.$report['date'].'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
