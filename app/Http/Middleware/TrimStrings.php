<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TrimStrings as Middleware;

class TrimStrings extends Middleware
{
    /**
     * The names of the attributes that should not be trimmed.
     *
     * @var array<int, string>
     */
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
        // Prompt and schema text is hashed as it is: trimming the closing newline of a stored prompt would make a revision saved with no change carry another hash.
        'prompt_content',
        'schema_content',
    ];
}
