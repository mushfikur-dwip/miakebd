<?php

namespace Tests\Feature;

use App\Services\LanguageService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The admin language editor writes what staff type into files the server
 * then runs (lang/<code>/*.php is include()d on every request) or parses
 * (resources/js/languages/<code>.json).
 *
 * The values used to be interpolated into the file as source text, so a value
 * carrying a double quote was enough to leave lang/en/all.php unparseable and
 * every page of the shop 500ing - and a crafted one could add PHP of its own.
 * Values are now written as literals (var_export / json_encode), and a save
 * that would leave the file unreadable is refused with the old bytes kept.
 *
 * Everything here happens inside a throwaway copy of the two directories the
 * editor is allowed to touch; the shop's real translations are never written.
 */
class LanguageFileEditorTest extends TestCase
{
    private const CODE = 'zztestlang';

    private string $phpFile;
    private string $jsonFile;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = base_path('lang/' . self::CODE);
        File::ensureDirectoryExists($directory);

        $this->phpFile  = $directory . '/all.php';
        $this->jsonFile = base_path('resources/js/languages/' . self::CODE . '.json');

        File::put($this->phpFile, <<<'PHP'
        <?php

        return [
            'label' => [
                'greeting' => 'Hello',
            ],
            'message' => [
                'saved' => 'Saved',
            ],
        ];
        PHP);

        File::put($this->jsonFile, '{' . "\n" . '    "greet": "Hello JSON"' . "\n" . '}' . "\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('lang/' . self::CODE));
        File::delete($this->jsonFile);

        parent::tearDown();
    }

    /**
     * The page posts one field per translated value, named after the value it
     * is replacing (LanguageShowComponent: key = value.replaceAll(' ', '_')).
     */
    private function save(string $path, array $values): void
    {
        $request = Request::create('/api/admin/language/file-text/store', 'POST', $values + [
            'x_language_file_path' => $path,
            'x_language_file_name' => basename($path),
        ]);

        app(LanguageService::class)->fileTextStore($request);
    }

    /**
     * The file as PHP sees it. Syntax is checked first, without running any
     * of it: include()ing a broken lang file is a fatal error, not something
     * a test can report.
     */
    private function phpArray(): array
    {
        try {
            token_get_all(File::get($this->phpFile), TOKEN_PARSE);
        } catch (\Throwable $error) {
            $this->fail('the lang file no longer parses as PHP: ' . $error->getMessage());
        }

        $data = include $this->phpFile;

        $this->assertIsArray($data, 'the lang file no longer returns an array');

        return $data;
    }

    public function test_a_crafted_translation_cannot_become_php(): void
    {
        $payload = 'a" => phpinfo(), "b';

        $this->save($this->phpFile, ['Hello' => $payload]);

        // Stored as words, and the rest of the file is untouched.
        $this->assertSame($payload, $this->phpArray()['label']['greeting']);
        $this->assertSame('Saved', $this->phpArray()['message']['saved']);
    }

    public function test_real_text_with_quotes_backslashes_and_bangla_round_trips(): void
    {
        $text = 'He said "hi" \\ 50% off — ৫০% ছাড়, cost $5 {$total} العربية';

        $this->save($this->phpFile, ['Hello' => $text]);

        $this->assertSame($text, $this->phpArray()['label']['greeting']);
    }

    public function test_json_translations_are_written_as_json(): void
    {
        $text = 'Backslash \\ and "quoted" and ৫০% ছাড়';

        $this->save($this->jsonFile, ['Hello_JSON' => $text]);

        $data = json_decode(File::get($this->jsonFile), true);

        $this->assertSame(JSON_ERROR_NONE, json_last_error(), 'the JSON language file no longer parses');
        $this->assertSame($text, $data['greet']);
    }

    /**
     * The field the page posts is named after the value it replaces, and the
     * value on disk is a literal - so an apostrophe or a backslash in it is
     * escaped there. Looking for the unescaped text misses it, and the edit is
     * dropped with the save still reported as successful.
     */
    public function test_a_value_with_an_apostrophe_can_be_edited_again(): void
    {
        $this->save($this->phpFile, ['Hello' => "Don't stop"]);
        $this->assertSame("Don't stop", $this->phpArray()['label']['greeting']);

        $this->save($this->phpFile, ["Don't_stop" => 'Keep going']);
        $this->assertSame('Keep going', $this->phpArray()['label']['greeting']);
    }

    public function test_a_json_value_with_a_quote_can_be_edited_again(): void
    {
        $this->save($this->jsonFile, ['Hello_JSON' => 'say "hi"']);
        $this->assertSame('say "hi"', json_decode(File::get($this->jsonFile), true)['greet']);

        $this->save($this->jsonFile, ['say_"hi"' => 'say bye']);
        $this->assertSame('say bye', json_decode(File::get($this->jsonFile), true)['greet']);
    }

    public function test_a_save_that_would_break_the_file_is_refused_and_nothing_is_written(): void
    {
        $before = File::get($this->phpFile);

        // ' => ' is a real substring of the file, so replacing it cuts the
        // array apart - the one shape a safely quoted value can still break.
        try {
            $this->save($this->phpFile, ['_=>_' => 'X']);
            $this->fail('a save that leaves the file unparseable should be refused');
        } catch (Exception $exception) {
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertSame($before, File::get($this->phpFile));
    }
}
