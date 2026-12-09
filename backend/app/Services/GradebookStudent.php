<?php

namespace App\Services;

use App\Models\User;

class GradebookStudent
{
    public function __construct(public User $student, public array $items, public array $progress) {}
}
