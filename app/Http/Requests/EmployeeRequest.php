<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize() : bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        // No password is needed for an employee who exists only to be credited
        // with till sales ("Sale By") and will never sign in; see can_login.
        $passwordOptional = $this->route('employee.id') || ($this->has('can_login') && !$this->boolean('can_login'));

        return [
            'name'                  => ['required', 'string', 'max:190'],
            'email'                 => [
                'required',
                'email',
                'max:190',
                Rule::unique("users", "email")->ignore($this->route('employee.id'))
            ],
            'password'              => [
                $passwordOptional ? 'nullable' : 'required',
                'string',
                'min:6'
            ],
            'password_confirmation' => [$passwordOptional ? 'nullable' : 'required', 'string', 'min:6', 'same:password'],
            // Branch access: the branches this employee may work in. None
            // means every branch (see App\Support\BranchAccess).
            'outlet_ids'            => ['nullable', 'array'],
            'outlet_ids.*'          => ['integer', 'distinct', Rule::exists('outlets', 'id')],
            // Off: listed in the POS "Sale By" picker, cannot sign in.
            'can_login'             => ['nullable', 'boolean'],
            'username'              => [
                'nullable',
                'max:190',
                Rule::unique("users", "username")->ignore($this->route('employee.id'))
            ],
            'device_token'          => ['nullable', 'string'],
            'web_token'             => ['nullable', 'string'],
            'phone'                 => [
                'nullable',
                'string',
                'max:20',
                Rule::unique("users", "phone")->ignore($this->route('employee.id'))
            ],
            'status'                => ['required', 'numeric', 'max:24'],
            'role_id'               => ['required', 'numeric'],
            'country_code'          => ['required', 'string', 'max:20'],
        ];
    }

    public function messages(){
        return [
            'password_confirmation.same' => 'Password confirmation does not match.',
            "role_id.required" => "The role field is required."
        ];
    }
}
