<?php

namespace App\Http\Requests;

use App\Rules\StrictEmailAddress;
use Illuminate\Foundation\Http\FormRequest;

class StaffStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'max:255', new StrictEmailAddress, 'unique:users,email'],
        ];
    }
}
