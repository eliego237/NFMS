<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],

            'training_ids' => [
                'sometimes',
                'required',
                'array',
                'min:1',
            ],

            'training_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:trainings,id',
            ],
        ];
    }
}
