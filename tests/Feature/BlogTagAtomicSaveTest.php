<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Saving a blog post stored the article first and attached its concerns
 * (tags) second. When a selected tag had been deleted meanwhile the second
 * step failed, the admin saw "failed" - and the post was already saved, so
 * the retry made a second copy. Tags are checked first now and the save is
 * one transaction: either everything lands or nothing does.
 */
class BlogTagAtomicSaveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('blog', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $editor = User::create([
            'name' => 'editor', 'username' => 'editor', 'email' => 'editor@example.com',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $editor->assignRole(EnumRole::MANAGER);
        $editor->givePermissionTo('blog');
        Sanctum::actingAs($editor);
        Http::preventStrayRequests();
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Daily skincare tutorial', 'content' => '<p>Follow this routine.</p>', 'status' => Status::ACTIVE,
        ];
    }

    private function tag(string $name): BlogTag
    {
        return BlogTag::create(['name' => $name, 'slug' => strtolower($name), 'status' => Status::ACTIVE]);
    }

    public function test_a_post_naming_a_tag_that_no_longer_exists_is_not_saved(): void
    {
        $this->postJson('/api/admin/blog', $this->payload(['tags' => '999']))->assertStatus(422);

        $this->assertSame(0, BlogPost::count(), 'nothing is stored when the save reports failure');
    }

    public function test_a_post_with_a_real_tag_is_saved_with_it(): void
    {
        $acne = $this->tag('Acne');

        $id = $this->postJson('/api/admin/blog', $this->payload(['tags' => (string) $acne->id]))->assertSuccessful()->json('data.id');

        $this->assertSame([$acne->id], BlogPost::findOrFail($id)->tags->pluck('id')->all());
    }

    public function test_an_edit_naming_a_missing_tag_changes_nothing(): void
    {
        $acne = $this->tag('Acne');
        $id   = $this->postJson('/api/admin/blog', $this->payload(['tags' => (string) $acne->id]))->assertSuccessful()->json('data.id');

        $this->postJson('/api/admin/blog/' . $id, $this->payload(['title' => 'Changed', 'tags' => $acne->id . ',999']))->assertStatus(422);

        $post = BlogPost::findOrFail($id);
        $this->assertSame('Daily skincare tutorial', $post->title);
        $this->assertSame([$acne->id], $post->tags->pluck('id')->all());
    }
}
