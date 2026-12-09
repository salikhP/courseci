<?php

namespace App\Http\Requests\Api\V1\GradeItem;

use App\Models\Course;
use App\Models\GradeItem;
use Illuminate\Foundation\Http\FormRequest;

class StoreGradeItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $course = $this->route('course');

        return $course instanceof Course
            && ($this->user()?->can('create', [GradeItem::class, $course]) ?? false);
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'max_score' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999.99'],
            'assignment_id' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['title', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => $this->string($field)->trim()->toString()]);
            }
        }
    }
}
