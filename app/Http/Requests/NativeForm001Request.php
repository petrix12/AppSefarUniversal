<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NativeForm001Request extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->hasRole('Cliente');
    }

    public function rules(): array
    {
        return [
            'form_id' => ['required', 'string', 'regex:/^[a-f0-9-]{36}$/i'],
            'idempotency_key' => ['required', 'uuid'],
            'schema_hash' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'responses' => ['nullable', 'array'],
            'uploads' => ['nullable', 'array'],
            'uploads.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }
}
