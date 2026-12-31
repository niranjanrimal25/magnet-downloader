<?php

namespace App\Http\Requests;

use App\Support\MagnetUri;
use Illuminate\Foundation\Http\FormRequest;

class StoreDownloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $magnet = $this->input('magnet');
        if (is_string($magnet)) {
            $this->merge(['magnet' => trim($magnet)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Preview-first is the default (see DownloadService):
            // server fetches metadata only, user downloads on-device.
            'preview_only' => ['nullable', 'boolean'],
            'magnet' => [
                'required',
                'string',
                'max:8192',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! is_string($value) || ! MagnetUri::isValid($value)) {
                        try {
                            MagnetUri::parse(is_string($value) ? $value : '');
                            $fail('Please provide a valid magnet link.');
                        } catch (\App\Support\InvalidMagnetException $e) {
                            $fail($e->getMessage());
                        }
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'magnet.required' => 'Paste a magnet link first.',
        ];
    }
}
