<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'type' => ['nullable', 'in:promo,membership,community,system,transaction'],
            'recipient_ids' => ['required_if:target_mode,specific', 'nullable', 'array', 'min:1'],
            'recipient_ids.*' => ['integer', 'exists:users,id'],
            'recipient_id' => ['nullable'],
            'audience' => ['required', 'in:member,partner,all'],
            'account_status' => ['required', 'in:all,active,inactive,expiring_7_days'],
            'target_mode' => ['required', 'in:all,specific'],
            'action_url' => ['nullable', 'string', 'max:255'],
        ];
    }
}
