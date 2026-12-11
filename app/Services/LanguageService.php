<?php

namespace App\Services;


use App\Http\Requests\LanguageFileTextGetRequest;
use App\Libraries\AppLibrary;
use Exception;
use App\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\LanguageRequest;
use App\Http\Requests\PaginateRequest;
use App\Libraries\QueryExceptionLibrary;
use Dipokhalder\Settings\Facades\Settings;


class LanguageService
{

    protected $languageFilter = [
        'name',
        'code',
        'status',
    ];
    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            return Language::where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->languageFilter)) {
                        $query->where($key, 'like', '%' . $request . '%');
                    }
                }
            })->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function store(LanguageRequest $request)
    {
        try {
            [$directory, $jsonFile] = $this->languagePaths($request->code);

            if (!file_exists($jsonFile)) {
                copy(base_path("resources/js/languages/en.json"), $jsonFile);
            }

            if (!file_exists($directory)) {
                mkdir($directory, 0755);
                $files = scandir(base_path("lang/en"));
                if (count($files) > 2) {
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            copy(base_path("lang/en/{$file}"), $directory . DIRECTORY_SEPARATOR . $file);
                        }
                    }
                }
            }

            $language = Language::create($request->validated());
            if ($request->image) {
                $language->addMediaFromRequest('image')->toMediaCollection('language');
            }

            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(LanguageRequest $request, Language $language): Language
    {
        try {
            $language->update($request->validated());
            if ($request->image) {
                $language->clearMediaCollection('language');
                $language->addMediaFromRequest('image')->toMediaCollection('language');
            }
            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function destroy(Language $language): void
    {
        try {
            if (Settings::group('site')->get("site_default_language") != $language->id) {
                if (!env('DEMO')) {
                    // Rows saved before the code rule existed may still hold
                    // anything, and this is where the damage would be done.
                    [$directory, $jsonFile] = $this->languagePaths($language->code);

                    AppLibrary::deleteDir($directory, base_path('lang'));
                    if (file_exists($jsonFile)) {
                        unlink($jsonFile);
                    }
                }
                $language->delete();
            } else {
                throw new Exception("Default language not deletable", 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Language $language): Language
    {
        try {
            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function fileList(Language $language)
    {
        try {
            $i = 0;
            $array = [];

            if (file_exists(base_path("resources/js/languages/{$language->code}.json"))) {
                $array[$i] = (object)[
                    'path' => base_path("resources/js/languages/{$language->code}.json"),
                    'name' => "{$language->code}.json"
                ];
                $i++;
            }

            if (file_exists(base_path("lang/{$language->code}"))) {
                $files = scandir(base_path("lang/{$language->code}"));
                if (count($files) > 2) {
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            $array[$i] = (object)[
                                'path' => base_path("lang/{$language->code}/{$file}"),
                                'name' => $file
                            ];
                            $i++;
                        }
                    }
                }
            }
            return collect($array);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * The two paths a language owns: lang/<code>/ and the SPA's
     * resources/js/languages/<code>.json.
     *
     * The code is a directory name, and it used to be whatever was typed, so
     * a language saved as '../storage' pointed destroy()'s recursive delete at
     * the uploads directory. It must look like a language code, and the
     * directory is checked to sit directly inside lang/ even so.
     *
     * @return array{0: string, 1: string}
     * @throws Exception
     */
    private function languagePaths(?string $code): array
    {
        $code = (string) $code;

        if (!preg_match('/^[A-Za-z0-9_-]{2,10}$/', $code)) {
            throw new Exception(trans('all.message.language_file_invalid'), 422);
        }

        $directory = base_path('lang/' . $code);
        $resolved  = realpath($directory);
        $root      = realpath(base_path('lang'));

        if ($resolved !== false && ($root === false || dirname($resolved) !== $root)) {
            throw new Exception(trans('all.message.language_file_invalid'), 422);
        }

        return [$directory, base_path('resources/js/languages/' . $code . '.json')];
    }

    /**
     * The only paths this feature ever legitimately touches are the two
     * directories fileList() builds its list from.
     *
     * Both this method and fileTextStore() took an absolute path straight off
     * the request. fileText() then include()s it, and fileTextStore() writes to
     * it - between them, read-anything and write-anything on the server, which
     * is a route from the settings permission to running code. realpath()
     * resolves any ../ before the comparison, so traversal cannot walk out of
     * the allowed directories.
     */
    private function assertLanguageFilePath(?string $path): string
    {
        $resolved = $path ? realpath($path) : false;

        if ($resolved === false) {
            throw new Exception(trans('all.message.language_file_invalid'), 422);
        }

        $allowed = [
            realpath(base_path('lang')),
            realpath(base_path('resources/js/languages')),
        ];

        foreach ($allowed as $directory) {
            if ($directory && str_starts_with($resolved, $directory . DIRECTORY_SEPARATOR)) {
                return $resolved;
            }
        }

        throw new Exception(trans('all.message.language_file_invalid'), 422);
    }

    /**
     * @throws Exception
     */
    public function fileText(LanguageFileTextGetRequest $request)
    {
        $path = $this->assertLanguageFilePath($request->path);

        $explodeName = explode('.', $request->name);
        if (count($explodeName) > 1) {
            if ($explodeName[1] == 'json') {
                include($path);
            } else {
                return include($path);
            }
        }
    }

    /**
     * @throws Exception
     */
    public function fileTextStore(Request $request): void
    {
        try {
            $path = $this->assertLanguageFilePath($request->x_language_file_path);
            $isJson = str_ends_with(strtolower($path), '.json');

            $original    = file_get_contents($path);
            $fileContent = $original;
            foreach ($request->all() as $key => $value) {
                if ($key != 'x_language_file_path' && $key != 'x_language_file_name') {
                    if (is_array($value) || is_object($value)) {
                        continue;
                    }
                    $key = str_replace('_', ' ', $key);
                    // What staff type is written as a literal, never as source
                    // text: a lang/*.php file is include()d on every request,
                    // so an interpolated value was executable PHP - and one
                    // stray quote took every page of the shop down with it.
                    $literal = $this->languageLiteral((string) $value, $isJson);
                    $needle  = $this->languageNeedle($key, $fileContent, $isJson);
                    if ($needle !== null) {
                        $fileContent = str_replace($needle, $literal, $fileContent);
                    }
                }
            }

            // A posted field name is a search needle, so it can still match
            // across two values and cut the file apart. Nothing unreadable is
            // ever written, and a short write is put back as it was.
            if (!$this->languageContentReadable($fileContent, $isJson)) {
                throw new Exception(trans('all.message.language_file_invalid'), 422);
            }

            file_put_contents($path, $fileContent);

            if (!$this->languageContentReadable((string) file_get_contents($path), $isJson)) {
                file_put_contents($path, $original);
                throw new Exception(trans('all.message.language_file_invalid'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * Where in the file the value being replaced sits.
     *
     * The page names each field after the value it is replacing, and values
     * are stored as literals - so an apostrophe or a backslash in one is
     * escaped on disk ('Don\'t stop', "say \"hi\""). Looking only for the
     * plain text missed those, and the edit was dropped while the save still
     * reported success. The escaped form is tried first; for a value with
     * nothing to escape it is the same string, so ordinary saves are
     * unchanged. The bare double-quoted form stays last: that is how values
     * saved before this were written.
     */
    private function languageNeedle(string $key, string $content, bool $isJson): ?string
    {
        $candidates = $isJson
            ? [json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\"{$key}\"", "'" . $key . "'"]
            : [var_export($key, true), "'" . $key . "'", "\"{$key}\""];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && strpos($content, $candidate) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * One translated value, quoted for the kind of file it goes into:
     * var_export() for PHP (single quoted, so no interpolation and no code),
     * json_encode() for resources/js/languages/*.json.
     *
     * @throws Exception
     */
    private function languageLiteral(string $value, bool $isJson): string
    {
        if (!$isJson) {
            return var_export($value, true);
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            throw new Exception(trans('all.message.language_file_invalid'), 422);
        }

        return $encoded;
    }

    /**
     * Whether the file would still be readable. The PHP side is checked by
     * the tokeniser, which reads the syntax without running a line of it.
     */
    private function languageContentReadable(string $content, bool $isJson): bool
    {
        if ($isJson) {
            json_decode($content, true);

            return json_last_error() === JSON_ERROR_NONE;
        }

        try {
            token_get_all($content, TOKEN_PARSE);
        } catch (\Throwable $error) {
            return false;
        }

        return true;
    }
}
