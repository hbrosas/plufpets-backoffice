<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCatalogPricesRequest extends FormRequest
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
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.id' => ['required', 'integer', 'distinct', 'exists:catalog_item_variants,id'],
            'lines.*.price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999.99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Change at least one price.',
            'lines.min' => 'Change at least one price.',
            'lines.max' => 'Update 2000 prices at a time.',
            'lines.*.id.required' => 'Choose a product.',
            'lines.*.id.exists' => 'Choose a product from the list.',
            'lines.*.price.numeric' => 'Enter a valid price.',
            'lines.*.price.min' => 'Enter a price of 0 or more.',
            'lines.*.price.decimal' => 'Enter a price with up to 2 decimal places.',
            'lines.*.price.max' => 'Enter a price of 999999.99 or less.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $lines = collect($this->input('lines', []))->map(function (mixed $line): array {
            $row = is_array($line) ? $line : [];
            $price = $row['price'] ?? null;

            return [
                'id' => $row['id'] ?? null,
                'price' => $price === '' || $price === null ? null : $price,
            ];
        })->all();

        $this->merge([
            'lines' => $lines,
        ]);
    }
}
