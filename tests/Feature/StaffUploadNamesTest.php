<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\NotificationSetting;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\User;
use App\Services\FirebaseService;
use App\Services\NotificationService;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\MakesTestImages;
use Tests\TestCase;

/**
 * Uploads from the admin side. Every upload is stored under a name whose
 * extension is what its bytes are - the client's name used to be kept, and
 * public/storage serves a real PNG called photo.html as a page on this
 * origin, from any staff account that can upload a picture. Profile photos
 * are photos of people and go through CustomerPhoto like the customers' own,
 * and the Firebase service-account key never sits on the public disk.
 */
class StaffUploadNamesTest extends TestCase
{
    use MakesTestImages, RefreshDatabase;

    private User $owner;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        // Setting somebody else's photo is a write: customers_edit /
        // employees_edit / administrators_edit, not the list/read permission
        // (all three endpoints moved off those in the admin authz pass).
        foreach (['products_create', 'settings', 'customers', 'customers_edit', 'employees', 'employees_edit', 'administrators_show', 'administrators_edit'] as $permission) {
            Permission::findOrCreate($permission, 'sanctum');
            Role::findById(EnumRole::ADMIN, 'sanctum')->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner   = $this->user('owner', EnumRole::ADMIN);
        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    // --- every upload -----------------------------------------------------

    public function test_an_upload_is_stored_with_the_extension_of_what_its_bytes_are(): void
    {
        $media = $this->product->addMedia($this->upload('photo.html', self::png()))->toMediaCollection('product');

        $this->assertSame('photo.png', $media->file_name);
    }

    public function test_dots_in_a_name_cannot_make_a_second_extension(): void
    {
        $media = $this->product->addMedia($this->upload('Front View.html.JPG', self::testCard()))->toMediaCollection('product');

        $this->assertSame('Front-View-html.jpg', $media->file_name);
    }

    public function test_a_pdf_keeps_being_a_pdf(): void
    {
        $pdf   = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
        $media = $this->product->addMedia($this->upload('invoice.html', $pdf))->toMediaCollection('product-attachment');

        $this->assertSame('invoice.pdf', $media->file_name);
    }

    public function test_a_name_chosen_by_the_code_is_kept(): void
    {
        // A file the code made itself (barcodes), added by its path...
        $path = sys_get_temp_dir() . '/barcode-SERUM1-' . getmypid() . '.png';
        file_put_contents($path, self::png());
        $barcode = $this->product->addMedia($path)->toMediaCollection('product-barcode');
        // ...and an upload the code names itself.
        $chosen = $this->product->addMedia($this->upload('photo.html', self::png()))->usingFileName('chosen.png')->toMediaCollection('product');

        $this->assertSame([basename($path), 'chosen.png'], [$barcode->file_name, $chosen->file_name]);
    }

    public function test_a_product_photo_uploaded_from_the_admin_is_named_after_its_bytes(): void
    {
        Sanctum::actingAs($this->owner);

        $this->post("/api/admin/product/upload-image/{$this->product->id}", [
            'image' => $this->upload('photo.html', self::png() . '<script>alert(document.domain)</script>'),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $this->assertSame('photo.png', $this->product->fresh()->getFirstMedia('product')->file_name);
    }

    public function test_a_brand_picture_uploaded_from_the_admin_is_named_after_its_bytes(): void
    {
        Sanctum::actingAs($this->owner);

        $this->post('/api/admin/setting/product-brand', [
            'name' => 'Cosrx', 'status' => Status::ACTIVE, 'image' => $this->upload('logo.html', self::png()),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $this->assertSame('logo.png', ProductBrand::where('name', 'Cosrx')->sole()->getFirstMedia('product-brand')->file_name);
    }

    // --- profile photos set by staff -------------------------------------

    public static function profilePaths(): array
    {
        return [
            'a customer'      => ['customer', EnumRole::CUSTOMER],
            'an employee'     => ['employee', EnumRole::MANAGER],
            'an administrator' => ['administrator', EnumRole::ADMIN],
        ];
    }

    #[DataProvider('profilePaths')]
    public function test_a_profile_photo_set_by_staff_gets_a_random_name_and_loses_its_exif(string $path, int $role): void
    {
        $person = $this->user('person', $role);
        Sanctum::actingAs($this->owner);

        $this->post("/api/admin/{$path}/change-image/{$person->id}", [
            'image' => $this->upload('photo.html', self::withExif(self::testCard(), 6)),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $media  = $person->fresh()->getFirstMedia('profile');
        $stored = Storage::disk('public')->get($media->getPathRelativeToRoot());
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}[.]jpg$/', $media->file_name);
        $this->assertNotContains(0xE1, self::jpegMarkers($stored));
        $this->assertSame([32, 64, 'image/jpeg'], self::sizeOf($stored), 'not turned upright');
    }

    #[DataProvider('profilePaths')]
    public function test_a_refused_profile_photo_set_by_staff_leaves_the_old_one(string $path, int $role): void
    {
        $person = $this->user('person', $role);
        $old    = $person->addMedia($this->file(self::png()))->toMediaCollection('profile');
        Sanctum::actingAs($this->owner);

        $this->post("/api/admin/{$path}/change-image/{$person->id}", [
            'image' => $this->upload('photo.png', self::pngClaiming(10000, 10000)),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame([$old->id], $person->fresh()->getMedia('profile')->pluck('id')->all());
    }

    // --- the Firebase service-account key --------------------------------

    public function test_the_firebase_key_is_kept_off_the_public_disk_under_a_fixed_name(): void
    {
        $this->notificationSetting();

        $media = app(NotificationService::class)->storeServiceAccountKey($this->upload('key.html', self::serviceAccount()));

        $this->assertSame(['local', 'service-account-file.json'], [$media->disk, $media->file_name]);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(self::serviceAccount(), Storage::disk('local')->get($media->getPathRelativeToRoot()));
    }

    public function test_push_notifications_read_the_key_from_where_it_is_kept(): void
    {
        $this->notificationSetting();
        $media = app(NotificationService::class)->storeServiceAccountKey($this->upload('key.json', self::serviceAccount()));

        $this->assertSame(Storage::disk('local')->path($media->getPathRelativeToRoot()), (new FirebaseService)->keyFilePath());
    }

    public function test_a_key_left_on_the_public_disk_is_moved_off_it(): void
    {
        $setting = $this->notificationSetting();
        // Stored the way it used to be: public disk, under the client's extension.
        $old = $setting->addMedia($this->file(self::serviceAccount()))->usingFileName('service-account-file.json')->toMediaCollection('notification-file');
        $this->assertTrue(is_file((new FirebaseService)->keyFilePath()), 'push must keep working until it is moved');

        (require database_path('migrations/2026_11_01_000001_move_firebase_key_off_the_public_disk.php'))->up();

        $media = $setting->fresh()->getFirstMedia('notification-file');
        $this->assertSame(['local', 'service-account-file.json'], [$media->disk, $media->file_name]);
        $this->assertFalse(Storage::disk('public')->exists($old->getPathRelativeToRoot()));
        $this->assertSame(self::serviceAccount(), Storage::disk('local')->get($media->getPathRelativeToRoot()));
    }

    // --- fixtures ---------------------------------------------------------

    private function user(string $name, int $role): User
    {
        $user = User::create([
            'name' => ucfirst($name), 'username' => $name, 'email' => "{$name}@example.com", 'password' => bcrypt('secret123'),
            'phone' => '017' . random_int(10000000, 99999999), 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function notificationSetting(): NotificationSetting
    {
        Settings::group('notification')->set(['notification_fcm_json_file' => '']);

        return NotificationSetting::where('key', 'notification_fcm_json_file')->sole();
    }

    private static function serviceAccount(): string
    {
        return json_encode(['type' => 'service_account', 'project_id' => 'suglow-test', 'private_key' => "-----BEGIN PRIVATE KEY-----\nx\n-----END PRIVATE KEY-----\n"]);
    }
}
