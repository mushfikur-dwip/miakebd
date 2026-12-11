<?php

namespace App\Libraries;


use Exception;
use Illuminate\Database\QueryException;

class QueryExceptionLibrary
{

    /**
     * @param Exception $e
     * @return string
     */
    public static function message(Exception $e): string
    {
        if ($e instanceof QueryException && isset($e->errorInfo[1])) {
            if ($e->errorInfo[1] === 1451) {
                return trans('all.message.resource_already_used');
            } else {
                // config(), not env(): once the server runs config:cache,
                // env() reads null here and the raw PDO text would be hidden
                // (or shown) by accident.
                return config('app.debug') ? $e->getMessage() : trans('all.message.database_error_message');
            }
        } else {
            return $e->getMessage();
        }
    }
}
