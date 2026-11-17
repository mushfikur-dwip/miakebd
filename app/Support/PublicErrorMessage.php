<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * What an anonymous caller may be told about a failure.
 *
 * bootstrap/app.php turns a QueryException into "A database error occurred."
 * on purpose, but the Frontend controllers catch Exception themselves and
 * answered with $exception->getMessage(): with APP_DEBUG off that handed a
 * stranger the SQLSTATE code, the SQL with its table and column names and the
 * bindings - a free map of the schema and of the database host's state. The
 * real text goes to laravel.log instead, and only a developer running with
 * APP_DEBUG on still sees it in the response.
 *
 * Everything else is passed through unchanged: the messages the shop writes
 * for the shopper (a coupon that expired, stock that ran out, "not found")
 * arrive exactly as before.
 */
class PublicErrorMessage
{
    public static function of(Throwable $exception): string
    {
        if ($exception instanceof QueryException || $exception instanceof PDOException) {
            Log::error('Public API database failure: ' . $exception->getMessage());

            return config('app.debug')
                ? $exception->getMessage()
                : (string) trans('all.message.database_error_message');
        }

        return (string) $exception->getMessage();
    }
}
