<?php

namespace App\Modules\Attendance\Domain;

use Database\Factories\AttendanceEmployeeBranchFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[UseFactory(AttendanceEmployeeBranchFactory::class)]
class AttendanceEmployeeBranch extends Model
{
    use HasFactory;

    protected $table = 'attendance_employee_branches';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'branch_id' => 'integer',
            'default_shift_id' => 'integer',
            'active' => 'boolean',
            'version' => 'integer',
        ];
    }
}
