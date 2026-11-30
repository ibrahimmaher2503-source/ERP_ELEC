<?php

namespace Database\Factories;

use App\Modules\Attendance\Domain\AttendanceBranchGeofence;
use App\Modules\Organization\Domain\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

class AttendanceBranchGeofenceFactory extends Factory
{
    protected $model = AttendanceBranchGeofence::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'location_name' => 'مقر فرع تجريبي — مدينة نصر',
            'latitude' => '30.0561100',
            'longitude' => '31.3301200',
            'radius_meters' => 150,
            'max_accuracy_meters' => '30.00',
            'default_shift_id' => null,
            'block_mock_location' => true,
            'block_compromised_device' => true,
            'active' => true,
            'version' => 1,
        ];
    }
}
