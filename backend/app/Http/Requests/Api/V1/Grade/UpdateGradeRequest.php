<?php

namespace App\Http\Requests\Api\V1\Grade;

use App\Models\Grade;

class UpdateGradeRequest extends StoreGradeRequest
{
    public function authorize(): bool
    {
        $grade = $this->route('grade');

        return $grade instanceof Grade && ($this->user()?->can('update', $grade) ?? false);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['student_id'] = ['prohibited'];
        array_unshift($rules['score'], 'sometimes');

        return $rules;
    }
}
