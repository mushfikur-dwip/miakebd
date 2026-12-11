<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something the owner taught the AI adviser (Admin -> AI Helper -> Improve
 * her brain, 2026-12-06): a question and the answer to give. A `quick`
 * lesson is also shown to customers as a frequent question, answered from
 * here with no AI.
 */
class AdviserLesson extends Model
{
    /** Lessons she can hold. Each is read before every answer, so the list is kept short. */
    public const MAX = 40;

    /** Lessons that may also be a frequent question in the customer's panel. */
    public const QUICK_MAX = 8;

    public const QUESTION_MAX = 200;
    public const ANSWER_MAX   = 600;

    protected $table = 'adviser_lessons';

    protected $fillable = ['question', 'answer', 'quick'];

    protected $casts = ['quick' => 'boolean'];
}
