<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class QuestionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'requestId' => 'sometimes|uuid',
            'examCode' => [
                'required',
                'string',
                'regex:/^20\d{2}_(haru|aki)_[1-5]$/',
            ],
            'questionCode' => 'required|string|regex:/^\d+_\d+_\d+$/',
            'message' => 'required|string|max:1000',
        ];
    }
}
