<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Services\ScopedDocumentScanService;
use App\Support\Poste;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ScanDocumentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'token' => [
                'required',
                'string',
                'max:4096',
                'regex:/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/',
            ],
            'poste' => [
                Rule::requiredIf(fn (): bool => $this->user()?->hasRole(ScopedDocumentScanService::ROLE_GUERITE) === true),
                function (string $attribute, mixed $value, Closure $fail): void {
                    // Facultatif pour les administrateurs : l'absence signifie « tous les documents ».
                    // Un champ présent mais vide est en revanche invalide.
                    if (! $this->exists('poste')) {
                        return;
                    }

                    if ((! is_int($value) && ! is_string($value)) || Poste::normalizeScope($value) === null) {
                        $fail('Le poste demandé est invalide.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'token.required' => 'Le token QR est requis.',
            'token.string' => 'Le token QR est invalide.',
            'token.max' => 'Le token QR est invalide.',
            'token.regex' => 'Le token QR est invalide.',
            'poste.required' => 'Le poste est requis pour un agent de guérite.',
        ];
    }

    public function scope(): int|string|null
    {
        $value = $this->validated('poste');

        return is_int($value) || is_string($value) ? Poste::normalizeScope($value) : null;
    }
}
