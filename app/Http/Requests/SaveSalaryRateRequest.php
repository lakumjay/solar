<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveSalaryRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'effective_month' => ['required', 'date_format:Y-m'],
            'salary_mode' => ['nullable', 'string', 'in:monthly,daily,fixed'],
            'monthly_salary' => ['required_if:salary_mode,monthly,fixed', 'nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'full_day_rate' => ['required_if:salary_mode,daily,fixed', 'nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'half_day_rate' => ['required_if:salary_mode,daily,fixed', 'nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ];
    }
}
