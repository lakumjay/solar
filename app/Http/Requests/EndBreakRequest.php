<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EndBreakRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! app(\App\Services\FamilyAttendanceService::class)->isFamilyOnlyActor($this->user());
    }

    public function rules(): array
    {
        return [
            'selfie' => ['required', 'image', 'max:5120'],
        ];
    }
}
