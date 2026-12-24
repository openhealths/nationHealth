<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\PhoneNumber;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class SendEmailRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['required', new PhoneNumber()],
            '_token' => 'required|csrf_token',
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'phone.required' => trans('validation.required', ['attribute' => 'телефон']),
            '_token.required' => trans('validation.required', ['attribute' => 'токен CSRF']),
            '_token.csrf_token' => __('validation.custom.Token.csrfToken'),
        ];
    }

    /**
     * Configure the validator instance.
     *
     * @param  Validator  $validator
     * @return void
     */
    protected function withValidator(Validator $validator): void
    {
        $validator->addExtension('csrf_token', function ($attribute, $value, $parameters, $validator) {
            return csrf_token() === $value;
        });
    }
}
