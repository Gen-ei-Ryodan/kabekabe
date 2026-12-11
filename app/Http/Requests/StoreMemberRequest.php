<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->isAdmin();
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'nickname' => ['nullable', 'string', 'max:100'],
            'gender' => ['nullable', 'string', Rule::in(['male', 'female'])],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'birth_place' => ['nullable', 'string', 'max:100'],
            'marital_status' => ['nullable', 'string', 'max:50'],
            'religion' => ['nullable', 'string', 'max:100'],
            'place_of_worship_address' => ['nullable', 'string', 'max:500'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where('role', \App\Models\User::ROLE_MEMBER)],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'must_change_password' => ['nullable', 'boolean'],
            'phone' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'broadcast_contact' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'district' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:255'],
            'industry' => ['nullable', 'string', 'max:150'],
            'business_fields' => ['nullable', 'array'],
            'business_fields.*' => ['string', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'business_district' => ['nullable', 'string', 'max:100'],
            'business_city' => ['nullable', 'string', 'max:100'],
            'hobbies' => ['nullable', 'array'],
            'hobbies.*' => ['string', 'max:255'],
            'is_pengurus' => ['nullable', 'boolean'],
            'jabatan' => ['required', 'string', Rule::in(['pembina', 'ketua', 'wakil_ketua', 'pengurus', 'penasehat', 'anggota'])],
            'valid_until' => ['nullable', 'date'],
            'membership_status' => ['nullable', 'string', Rule::in(['active', 'inactive'])],
            'membership_started_at' => ['nullable', 'date'],
            'membership_expires_at' => ['nullable', 'date', 'after_or_equal:membership_started_at'],
            'is_partner' => ['nullable', 'string', Rule::in(['yes', 'no'])],
            'partner_email' => ['nullable', 'email', 'max:255'],
            'is_household' => ['nullable', 'boolean'],
            'companies' => ['nullable', 'array'],
            'companies.*.company' => ['nullable', 'string', 'max:255'],
            'companies.*.industry' => ['nullable', 'string', 'max:100'],
            'companies.*.position' => ['nullable', 'string', 'max:100'],
            'companies.*.address' => ['nullable', 'string', 'max:500'],
        ];
    }
}
