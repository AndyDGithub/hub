<?php

namespace App\Http\Controllers;

class ExerciceController extends ContentController
{
    protected function type(): string
    {
        return 'exercise';
    }

    protected function keys(): array
    {
        return ['exercices', 'exercise'];
    }
}
