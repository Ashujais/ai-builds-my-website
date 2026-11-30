<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreProjectRequest extends FormRequest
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
            'business_name' => ['nullable', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'google_business_url' => ['nullable', 'url', 'max:600'],
            'social_links_text' => ['nullable', 'string', 'max:5000'],
            'social_links' => ['nullable', 'array', 'max:10'],
            'social_links.*' => ['nullable', 'url', 'max:600'],
            'search_web' => ['nullable', 'boolean'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['file', 'mimes:pdf,txt,md', 'max:15360'],
            'price_lists' => ['nullable', 'array', 'max:10'],
            'price_lists.*' => ['file', 'mimes:csv,tsv,txt,md,json,xlsx,pdf,jpg,jpeg,png,webp', 'max:15360'],
            'photos' => ['nullable', 'array', 'max:20'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:15360'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $links = $this->parsedSocialLinks();
            $hasInput = trim((string) $this->input('business_name', '')) !== ''
                || trim((string) $this->input('notes', '')) !== ''
                || trim((string) $this->input('google_business_url', '')) !== ''
                || $links !== []
                || $this->hasFile('documents')
                || $this->hasFile('price_lists')
                || $this->hasFile('photos');

            if (! $hasInput) {
                $validator->errors()->add(
                    'business_name',
                    'Please share at least one piece of information (business name, link, note, or file) to begin.'
                );
            }
        });
    }

    /**
     * @return array<int, string>
     */
    public function parsedSocialLinks(): array
    {
        $links = [];
        foreach ((array) $this->input('social_links', []) as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $links[] = $trimmed;
            }
        }

        $text = trim((string) $this->input('social_links_text', ''));
        if ($text !== '') {
            foreach (preg_split('/[\r\n,]+/', $text) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
                    $links[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($links));
    }
}
