<?php

namespace Database\Factories;

use App\Modules\Attendance\Domain\AttendanceEmployeeBranch;
use App\Modules\Organization\Domain\Branch;
use App\Modules\Organization\Domain\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

class AttendanceEmployeeBranchFactory extends Factory
{
    protected $model = AttendanceEmployeeBranch::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'branch_id' => Branch::factory(),
            'default_shift_id' => null,
            'active' => true,
            'version' => 1,
            'notes' => 'DEMO-EG: إسناد فرع تجريبي',
        ];
    }
}
