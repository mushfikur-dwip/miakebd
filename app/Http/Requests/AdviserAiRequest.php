<?php

namespace App\Http\Requests;

use App\Enums\Activity;
use App\Support\Adviser\AdviserAi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Admin -> AI Helper: the AI's switch, model, daily cap and the owner's
 * notes. The key is not part of this form: it has its own two addresses
 * (AdviserAiController::key / forget), so saving the settings can never
 * change or blank it.
 */
class AdviserAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ai_status' => ['required', 'numeric', Rule::in([Activity::ENABLE, Activity::DISABLE])],
            // Only a model whose price is known: the daily cap counts from it.
            'ai_model'  => ['nullable', 'string', Rule::in(array_keys((array) config('adviser.models')))],
            // US dollars a day.
            'ai_budget' => ['nullable', 'numeric', 'min:0', 'max:' . AdviserAi::BUDGET_MAX],
            'ai_signin' => ['required', 'numeric', Rule::in([Activity::ENABLE, Activity::DISABLE])],
            'ai_notes'  => ['nullable', 'string', 'max:' . AdviserAi::NOTES_MAX],
        ];
    }

    /**
     * On only with a key, a model and a cap. A shop must never get a bill
     * nobody set a limit for.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || (int) $this->input('ai_status') !== Activity::ENABLE) {
                return;
            }

            $budget = $this->input('ai_budget');

            if (!AdviserAi::load()->hasKey() || !filled($this->input('ai_model')) || !is_numeric($budget) || (float) $budget <= 0) {
                $validator->errors()->add('ai_status', 'Save a key, choose a model and set a daily limit before switching the AI on.');
            }
        });
    }
}
