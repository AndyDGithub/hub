<?php

namespace App\Http\Controllers;

class CourseController extends ContentController
{
    protected function type(): string
    {
        return 'course';
    }

    protected function keys(): array
    {
        return ['courses', 'course'];
    }
}
