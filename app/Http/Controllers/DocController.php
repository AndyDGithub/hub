<?php

namespace App\Http\Controllers;

class DocController extends ContentController
{
    protected function type(): string
    {
        return 'doc';
    }

    protected function keys(): array
    {
        return ['docs', 'doc'];
    }
}
