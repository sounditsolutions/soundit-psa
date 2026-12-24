<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Rules\StrictEmailAddress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StaffUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** An address sent back unchanged is saved as stored, whatever space the trim took off it. */
    protected function prepareForValidation(): void
    {
        $this->merge(['email' => StrictEmailAddress::asStored($this->input('email'), [$this->route('user')->email])]);
    }

    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'max:255', new StrictEmailAddress([$user->email]), "unique:users,email,{$user->id}"],
            'is_active' => ['boolean'],
            'role' => ['required', Rule::enum(UserRole::class)],
        ];
    }
}
