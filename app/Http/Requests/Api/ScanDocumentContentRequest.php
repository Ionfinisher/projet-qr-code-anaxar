<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

class ScanDocumentContentRequest extends ScanDocumentsRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'document_id' => ['required', 'integer', 'min:1'],
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'document_id.required' => 'Le document demandé est requis.',
            'document_id.integer' => 'Le document demandé est invalide.',
            'document_id.min' => 'Le document demandé est invalide.',
        ]);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['document_id' => $this->route('document')]);
    }

    public function documentId(): int
    {
        return (int) $this->validated('document_id');
    }
}
