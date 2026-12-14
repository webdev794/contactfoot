<?php

namespace App\Models\Concerns;

use App\Services\Codes;
use Illuminate\Validation\ValidationException;

/**
 * Refuses to save a model whose code columns hold a value missing from the shared code lists.
 * The model declares: protected array $codeFields = ['column' => 'code_list_name'];
 * A column cast to array (e.g. languages) is checked item by item.
 */
trait ValidatesCodes
{
    public static function bootValidatesCodes(): void
    {
        static::saving(function ($model) {
            $errors = [];
            foreach ($model->codeFields as $column => $list) {
                $value = $model->getAttribute($column);
                foreach ((array) $value as $code) {
                    if ($code !== null && ! Codes::has($list, (string) $code)) {
                        $errors[$column][] = "Invalid code [$code] for $column (list: $list).";
                    }
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        });
    }
}
