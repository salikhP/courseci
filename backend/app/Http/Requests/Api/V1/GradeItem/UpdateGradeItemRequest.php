<?php

namespace App\Http\Requests\Api\V1\GradeItem;

use App\Models\GradeItem;
use Illuminate\Validation\ValidationException;

class UpdateGradeItemRequest extends StoreGradeItemRequest
{
    public function authorize(): bool
    {
        $item = $this->route('grade_item');

        return $item instanceof GradeItem && ($this->user()?->can('update', $item) ?? false);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();
        array_unshift($rules['title'], 'sometimes');
        array_unshift($rules['max_score'], 'sometimes');

        return $rules;
    }

    public function validateChanges(GradeItem $item): void
    {
        if ($this->exists('max_score') && (float) $this->input('max_score') !== (float) $item->max_score
            && $item->grades()->exists()) {
            throw ValidationException::withMessages([
                'max_score' => 'The maximum score cannot be changed after a grade exists.',
            ]);
        }
    }
}
