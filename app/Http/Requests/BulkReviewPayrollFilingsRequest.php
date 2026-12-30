<?php

namespace App\Http\Requests;

use App\Enums\PayrollFilingStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkReviewPayrollFilingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:payroll_filings,id'],
            'status' => ['required', Rule::in([
                PayrollFilingStatus::Approved->value,
                PayrollFilingStatus::Rejected->value,
            ])],
            'review_notes' => ['nullable', 'array'],
            'review_notes.*' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.required' => 'Choose a request.',
            'ids.min' => 'Choose a request.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $notes = $this->input('review_notes');

        if (! is_array($notes)) {
            return;
        }

        $trimmed = [];

        foreach ($notes as $id => $note) {
            $trimmed[$id] = is_string($note) ? (trim($note) ?: null) : $note;
        }

        $this->merge([
            'review_notes' => $trimmed,
        ]);
    }
}
