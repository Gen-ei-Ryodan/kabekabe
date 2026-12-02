<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCommunityInfoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $info = $this->route('info');

        return $this->user()->can('update', $info);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:event,agenda'],
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'event_date' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:255'],
            'fee' => ['nullable', 'integer', 'min:0'],
            'is_published' => ['boolean'],
        ];
    }
}
