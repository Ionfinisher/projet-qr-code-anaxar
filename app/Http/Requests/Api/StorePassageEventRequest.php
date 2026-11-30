<?php

namespace App\Http\Requests\Api;

use App\Models\PassageEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePassageEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(PassageEvent::TYPES)],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
            'motif_derogation' => ['sometimes', 'nullable', 'string', 'max:500'],
            'terminal_id' => ['sometimes', 'nullable', 'integer', 'exists:terminals,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
