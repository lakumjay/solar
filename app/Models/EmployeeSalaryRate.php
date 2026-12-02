<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeSalaryRate extends Model
{
    protected $fillable = ['employee_id', 'effective_month', 'salary_mode', 'monthly_salary', 'full_day_rate', 'half_day_rate', 'created_by'];

    protected function casts(): array
    {
        return ['effective_month' => 'date:Y-m-d', 'monthly_salary' => 'decimal:2', 'full_day_rate' => 'decimal:2', 'half_day_rate' => 'decimal:2'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
