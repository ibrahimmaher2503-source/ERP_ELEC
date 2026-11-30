<?php

namespace App\Modules\Attendance\Domain;

use Database\Factories\AttendanceBranchGeofenceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[UseFactory(AttendanceBranchGeofenceFactory::class)]
class AttendanceBranchGeofence extends Model
{
    use HasFactory;

    protected $table = 'attendance_branch_geofences';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'radius_meters' => 'integer',
            'default_shift_id' => 'integer',
            'block_mock_location' => 'boolean',
            'block_compromised_device' => 'boolean',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }
}
