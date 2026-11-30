<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Organization\Application\Contracts\OrganizationApi;
use Illuminate\Support\Facades\DB;

final class GeofenceCalculator
{
    private const EARTH_RADIUS_METERS = 6371000.0;

    public function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLon / 2) ** 2);
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return round(self::EARTH_RADIUS_METERS * $c, 2);
    }

    /** @return list<array<string,mixed>> */
    public function authorizedLocationsForEmployee(int $employeeId, int $primaryBranchId): array
    {
        $companyBranches = collect(app(OrganizationApi::class)->companyBranches())->keyBy('id');
        $assignments = DB::table('attendance_employee_branches')
            ->where('employee_id', $employeeId)
            ->get()
            ->keyBy('branch_id');

        $authorizedBranchIds = [];
        $primaryAssignment = $assignments->get($primaryBranchId);
        if (! $primaryAssignment || $primaryAssignment->active) {
            $authorizedBranchIds[$primaryBranchId] = [
                'is_primary' => true,
                'default_shift_id' => $primaryAssignment?->default_shift_id ? (int) $primaryAssignment->default_shift_id : null,
            ];
        }
        foreach ($assignments as $branchId => $assignment) {
            if ($assignment->active && ! isset($authorizedBranchIds[(int) $branchId])) {
                $authorizedBranchIds[(int) $branchId] = [
                    'is_primary' => ((int) $branchId) === $primaryBranchId,
                    'default_shift_id' => $assignment->default_shift_id ? (int) $assignment->default_shift_id : null,
                ];
            }
        }

        $geofences = DB::table('attendance_branch_geofences')
            ->whereIn('branch_id', array_keys($authorizedBranchIds))
            ->get()
            ->keyBy('branch_id');

        $locations = [];
        foreach ($authorizedBranchIds as $branchId => $meta) {
            $branch = $companyBranches->get($branchId);
            if (! $branch || ! $branch['active']) {
                continue;
            }
            $fence = $geofences->get($branchId);
            $locations[] = [
                'branch_id' => (int) $branchId,
                'branch_code' => $branch['code'],
                'branch_name' => $branch['name'],
                'address' => $branch['address'],
                'is_primary' => $meta['is_primary'],
                'geofence_configured' => $fence !== null && (bool) $fence->active,
                'location_name' => $fence?->location_name ?? $branch['name'],
                'latitude' => $fence ? (float) $fence->latitude : null,
                'longitude' => $fence ? (float) $fence->longitude : null,
                'radius_meters' => $fence ? (int) $fence->radius_meters : (int) config('attendance.default_radius_meters', 150),
                'max_accuracy_meters' => $fence ? (float) $fence->max_accuracy_meters : (float) config('attendance.default_max_accuracy_meters', 30.0),
                'default_shift_id' => $meta['default_shift_id'] ?? ($fence?->default_shift_id ? (int) $fence->default_shift_id : null),
                'block_mock_location' => $fence ? (bool) $fence->block_mock_location : true,
                'block_compromised_device' => $fence ? (bool) $fence->block_compromised_device : true,
                'active' => $fence ? (bool) $fence->active : false,
            ];
        }

        usort($locations, fn ($a, $b) => ($b['is_primary'] <=> $a['is_primary']) ?: strcmp($a['branch_name'], $b['branch_name']));

        return $locations;
    }

    public function evaluate(
        int $employeeId,
        int $primaryBranchId,
        float $latitude,
        float $longitude,
        float $accuracyMeters,
        ?int $requestedBranchId = null,
    ): array {
        $authorizedLocations = $this->authorizedLocationsForEmployee($employeeId, $primaryBranchId);
        $authorizedById = collect($authorizedLocations)->keyBy('branch_id');

        $companyBranches = collect(app(OrganizationApi::class)->companyBranches())->keyBy('id');
        $allActiveGeofences = DB::table('attendance_branch_geofences')
            ->where('active', true)
            ->get()
            ->filter(fn ($fence) => ($companyBranches->get((int) $fence->branch_id)['active'] ?? false) === true)
            ->values();

        if ($requestedBranchId !== null && ! $authorizedById->has($requestedBranchId)) {
            $requestedFence = $allActiveGeofences->firstWhere('branch_id', $requestedBranchId);
            $distance = $requestedFence
                ? $this->haversineMeters($latitude, $longitude, (float) $requestedFence->latitude, (float) $requestedFence->longitude)
                : null;

            return [
                'allowed' => false,
                'error_code' => 'UNAUTHORIZED_BRANCH',
                'http_status' => 403,
                'message' => 'الموظف غير مصرح له بتسجيل الحضور في هذا الفرع.',
                'branch_id' => $requestedBranchId,
                'distance_meters' => $distance,
                'allowed_radius_meters' => $requestedFence ? (int) $requestedFence->radius_meters : null,
                'details' => [
                    'requested_branch_id' => $requestedBranchId,
                    'distance_meters' => $distance,
                ],
            ];
        }

        $candidateAuthorized = $authorizedLocations;
        if ($requestedBranchId !== null) {
            $candidateAuthorized = array_values(array_filter(
                $authorizedLocations,
                fn (array $loc) => $loc['branch_id'] === $requestedBranchId
            ));
        }

        $configuredAuthorized = array_values(array_filter(
            $candidateAuthorized,
            fn (array $loc) => $loc['geofence_configured'] && $loc['latitude'] !== null && $loc['longitude'] !== null
        ));

        if ($configuredAuthorized === []) {
            return [
                'allowed' => false,
                'error_code' => 'BRANCH_GEOFENCE_NOT_CONFIGURED',
                'http_status' => 422,
                'message' => 'لم يتم تهيئة النطاق الجغرافي لفرع الموظف بعد. تواصل مع الموارد البشرية.',
                'branch_id' => $requestedBranchId ?? $primaryBranchId,
                'distance_meters' => null,
                'allowed_radius_meters' => null,
                'details' => ['branch_id' => $requestedBranchId ?? $primaryBranchId],
            ];
        }

        $evaluatedAuthorized = [];
        foreach ($configuredAuthorized as $loc) {
            $dist = $this->haversineMeters($latitude, $longitude, (float) $loc['latitude'], (float) $loc['longitude']);
            $evaluatedAuthorized[] = $loc + [
                'distance_meters' => $dist,
                'within_radius' => $dist <= (float) $loc['radius_meters'],
            ];
        }
        usort($evaluatedAuthorized, fn ($a, $b) => $a['distance_meters'] <=> $b['distance_meters']);

        $insideAuthorized = array_values(array_filter($evaluatedAuthorized, fn ($loc) => $loc['within_radius']));

        if ($insideAuthorized !== []) {
            $best = $insideAuthorized[0];
            if ($accuracyMeters > (float) $best['max_accuracy_meters']) {
                return [
                    'allowed' => false,
                    'error_code' => 'POOR_GPS_ACCURACY',
                    'http_status' => 422,
                    'message' => sprintf(
                        'دقة إشارة GPS الحالية (%.1f م) غير كافية؛ الحد الأقصى المسموح به %.1f م.',
                        $accuracyMeters,
                        (float) $best['max_accuracy_meters']
                    ),
                    'branch_id' => $best['branch_id'],
                    'distance_meters' => $best['distance_meters'],
                    'allowed_radius_meters' => $best['radius_meters'],
                    'details' => [
                        'branch_id' => $best['branch_id'],
                        'branch_name' => $best['branch_name'],
                        'accuracy_meters' => round($accuracyMeters, 2),
                        'max_accuracy_meters' => (float) $best['max_accuracy_meters'],
                        'distance_meters' => $best['distance_meters'],
                    ],
                ];
            }

            return [
                'allowed' => true,
                'branch' => $best,
                'branch_id' => $best['branch_id'],
                'distance_meters' => $best['distance_meters'],
                'allowed_radius_meters' => $best['radius_meters'],
                'max_accuracy_meters' => (float) $best['max_accuracy_meters'],
                'geofence_snapshot' => [
                    'branch_id' => $best['branch_id'],
                    'branch_code' => $best['branch_code'],
                    'branch_name' => $best['branch_name'],
                    'location_name' => $best['location_name'],
                    'latitude' => number_format((float) $best['latitude'], 7, '.', ''),
                    'longitude' => number_format((float) $best['longitude'], 7, '.', ''),
                    'radius_meters' => $best['radius_meters'],
                    'max_accuracy_meters' => number_format((float) $best['max_accuracy_meters'], 2, '.', ''),
                ],
            ];
        }

        // If employee didn't explicitly pick a branch and is physically inside an unauthorized branch geofence, return clear error.
        if ($requestedBranchId === null) {
            foreach ($allActiveGeofences as $fence) {
                $branchId = (int) $fence->branch_id;
                if ($authorizedById->has($branchId)) {
                    continue;
                }
                $otherDist = $this->haversineMeters($latitude, $longitude, (float) $fence->latitude, (float) $fence->longitude);
                if ($otherDist <= (float) $fence->radius_meters) {
                    $branchInfo = $companyBranches->get($branchId);

                    return [
                        'allowed' => false,
                        'error_code' => 'UNAUTHORIZED_BRANCH',
                        'http_status' => 403,
                        'message' => 'أنت داخل نطاق فرع غير مصرح لك بالتسجيل فيه.',
                        'branch_id' => $branchId,
                        'distance_meters' => $otherDist,
                        'allowed_radius_meters' => (int) $fence->radius_meters,
                        'details' => [
                            'detected_branch_id' => $branchId,
                            'detected_branch_name' => $branchInfo['name'] ?? null,
                            'distance_meters' => $otherDist,
                            'allowed_radius_meters' => (int) $fence->radius_meters,
                        ],
                    ];
                }
            }
        }

        $nearest = $evaluatedAuthorized[0];
        if ($accuracyMeters > (float) $nearest['max_accuracy_meters']) {
            return [
                'allowed' => false,
                'error_code' => 'POOR_GPS_ACCURACY',
                'http_status' => 422,
                'message' => sprintf(
                    'دقة إشارة GPS الحالية (%.1f م) غير كافية؛ الحد الأقصى المسموح به %.1f م.',
                    $accuracyMeters,
                    (float) $nearest['max_accuracy_meters']
                ),
                'branch_id' => $nearest['branch_id'],
                'distance_meters' => $nearest['distance_meters'],
                'allowed_radius_meters' => $nearest['radius_meters'],
                'details' => [
                    'branch_id' => $nearest['branch_id'],
                    'branch_name' => $nearest['branch_name'],
                    'accuracy_meters' => round($accuracyMeters, 2),
                    'max_accuracy_meters' => (float) $nearest['max_accuracy_meters'],
                    'distance_meters' => $nearest['distance_meters'],
                ],
            ];
        }

        return [
            'allowed' => false,
            'error_code' => 'OUTSIDE_GEOFENCE',
            'http_status' => 422,
            'message' => sprintf(
                'أنت خارج النطاق الجغرافي المسموح للفرع (%s): المسافة %.1f م والحد المسموح %d م.',
                $nearest['branch_name'],
                $nearest['distance_meters'],
                $nearest['radius_meters']
            ),
            'branch_id' => $nearest['branch_id'],
            'distance_meters' => $nearest['distance_meters'],
            'allowed_radius_meters' => $nearest['radius_meters'],
            'details' => [
                'branch_id' => $nearest['branch_id'],
                'branch_name' => $nearest['branch_name'],
                'distance_meters' => $nearest['distance_meters'],
                'allowed_radius_meters' => $nearest['radius_meters'],
            ],
        ];
    }
}
