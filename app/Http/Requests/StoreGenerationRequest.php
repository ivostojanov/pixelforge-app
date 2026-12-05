<?php

namespace App\Http\Requests;

use App\Pixelforge\PricingCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Mirrors Pixelforge's own validation so users get field errors right away
 * instead of a 422 from Pixelforge after submitting.
 */
class StoreGenerationRequest extends FormRequest
{
    public const MAX_PROMPT_LENGTH = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    protected function prepareForValidation(): void
    {
        $this->merge([
            'reference_images' => array_values(array_filter(
                array_map(fn ($url) => is_string($url) ? trim($url) : $url, (array) $this->input('reference_images', [])),
                fn ($url) => $url !== '' && $url !== null,
            )),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $pricing = app(PricingCatalog::class)->current();

        return [
            'prompt' => ['required', 'string', 'max:' . self::MAX_PROMPT_LENGTH],
            'size' => ['required', 'string', Rule::in($pricing->sizes())],
            'quality' => ['required', 'string', Rule::in($pricing->qualities())],
            'reference_images' => ['array', 'max:' . self::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['string', 'url:http,https', 'max:2048'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference_images.max' => 'You can add at most :max reference images.',
            'reference_images.*.url' => 'Reference images must be http(s) URLs.',
        ];
    }
}
