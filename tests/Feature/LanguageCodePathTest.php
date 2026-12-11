<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Http\Requests\LanguageRequest;
use App\Models\Language;
use App\Models\User;
use App\Services\LanguageService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A language's code is a directory name: the editor keeps its files in
 * lang/<code>/ and resources/js/languages/<code>.json, and deleting the
 * language deletes that directory with everything in it.
 *
 * The code had no character rule, so a language saved as '../storage' pointed
 * the recursive delete at the uploads directory - product images, customer
 * photos and invoices, which are not in git. The code must now look like a
 * language code, and the directory is checked again where the damage would
 * happen, because rows saved before the rule still hold whatever was typed.
 */
class LanguageCodePathTest extends TestCase
{
    use RefreshDatabase;

    /** A throwaway language, removed in tearDown. */
    private const GOOD_CODE = 'zzcode';

    /** Outside lang/, created by the test itself - never a real project directory. */
    private string $decoy;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::findOrCreate($name, 'sanctum');
        }
        Permission::findOrCreate('settings', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->decoy = base_path('zz-language-delete-decoy');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->decoy);
        File::deleteDirectory(base_path('lang/' . self::GOOD_CODE));
        File::delete(base_path('resources/js/languages/' . self::GOOD_CODE . '.json'));
        // Where a traversing code used to land before the rule existed.
        File::delete(base_path('resources/js/storage.json'));

        parent::tearDown();
    }

    private function staff(): User
    {
        $user = User::create([
            'name' => 'Owner', 'username' => 'owner1', 'email' => 'owner1@example.test',
            'password' => bcrypt('secret123'), 'phone' => '1900000001', 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::MANAGER);
        $user->givePermissionTo(['settings']);

        return $user;
    }

    public function test_a_language_code_that_walks_out_of_the_lang_folder_is_rejected(): void
    {
        Sanctum::actingAs($this->staff());

        $this->postJson('/api/admin/setting/language', [
            'name' => 'Pirate', 'code' => '../storage', 'display_mode' => 0, 'status' => Status::ACTIVE,
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_plain_code_still_gets_its_own_translation_files(): void
    {
        Sanctum::actingAs($this->staff());

        $this->postJson('/api/admin/setting/language', [
            'name' => 'Testish', 'code' => self::GOOD_CODE, 'display_mode' => 0, 'status' => Status::ACTIVE,
        ])->assertStatus(201);

        $this->assertTrue(is_dir(base_path('lang/' . self::GOOD_CODE)));
        $this->assertFileExists(base_path('lang/' . self::GOOD_CODE . '/all.php'));
        $this->assertFileExists(base_path('resources/js/languages/' . self::GOOD_CODE . '.json'));
    }

    public function test_the_codes_the_shop_already_uses_are_still_accepted(): void
    {
        $rules = (new LanguageRequest())->rules();

        foreach (['en', 'bn', 'ar', 'pt-BR', 'zh_Hans'] as $code) {
            $this->assertTrue(
                validator(['code' => $code], ['code' => $rules['code']])->passes(),
                $code . ' must stay a valid language code'
            );
        }
    }

    public function test_deleting_a_language_saved_with_a_bad_code_touches_nothing_outside_lang(): void
    {
        // A row as it could already sit in the live table, saved before the rule.
        File::ensureDirectoryExists($this->decoy);
        File::put($this->decoy . '/keep-me.txt', 'uploads live here');

        $language = Language::create([
            'name' => 'Pirate', 'code' => '../zz-language-delete-decoy',
            'display_mode' => 0, 'status' => Status::ACTIVE,
        ]);

        $refused = false;

        try {
            app(LanguageService::class)->destroy($language);
        } catch (Exception $exception) {
            $refused = true;
            $this->assertSame(422, $exception->getCode());
        }

        $this->assertTrue($refused, 'deleting a language whose code leaves lang/ should be refused');
        $this->assertFileExists($this->decoy . '/keep-me.txt');
        $this->assertDatabaseHas('languages', ['id' => $language->id]);
    }
}
