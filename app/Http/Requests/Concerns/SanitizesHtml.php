<?php

namespace App\Http\Requests\Concerns;

use App\Support\HtmlSanitizer;

/**
 * For form requests that carry rich text shown with v-html later: the named
 * fields are cleaned (App\Support\HtmlSanitizer) before validation, so the
 * length rules judge what will actually be stored.
 */
trait SanitizesHtml
{
    protected function sanitizeHtmlFields(array $fields): void
    {
        $clean = [];

        foreach ($fields as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $clean[$field] = HtmlSanitizer::clean($value);
            }
        }

        if ($clean !== []) {
            $this->merge($clean);
        }
    }
}
