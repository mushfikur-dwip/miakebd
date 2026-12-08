<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BlogVideoPublishingTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        Permission::findOrCreate('blog', 'sanctum');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->editor = $this->user('editor', EnumRole::MANAGER);
        $this->editor->givePermissionTo('blog');
        Sanctum::actingAs($this->editor);
        Http::preventStrayRequests();
    }

    private function user(string $name, int $role): User
    {
        $user = User::create([
            'name' => $name, 'username' => $name, 'email' => $name . '@example.com',
            'password' => bcrypt('secret'), 'status' => Status::ACTIVE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Daily skincare tutorial',
            'content' => '<p>Follow this routine.</p>',
            'status' => Status::ACTIVE,
        ];
    }

    private function videos(): array
    {
        return [
            ['url' => 'https://youtu.be/dQw4w9WgXcQ?si=tracking', 'aspect_ratio' => '16:9', 'title' => 'Cleanse', 'description' => 'A simple routine', 'upload_date' => '2025-01-10', 'transcript' => "First cleanse.\nThen rinse."],
            ['url' => 'https://www.facebook.com/reel/123456789012345/', 'aspect_ratio' => 'auto', 'title' => 'Moisturize'],
            ['url' => 'https://www.tiktok.com/@suglow/video/7400000000000000000', 'aspect_ratio' => '1080:1920', 'title' => 'Apply sunscreen', 'thumbnail_url' => 'https://cdn.suglow.com/sunscreen.jpg'],
        ];
    }

    public function test_admin_can_save_multipart_video_json_and_read_editable_and_public_payloads(): void
    {
        $response = $this->post('/api/admin/blog', $this->payload(['videos' => json_encode($this->videos())]), ['Accept' => 'application/json'])
            ->assertSuccessful()
            ->assertJsonCount(3, 'data.videos')
            ->assertJsonPath('data.videos.0.url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ')
            ->assertJsonPath('data.videos.1.aspect_ratio', 'auto');

        $id = $response->json('data.id');
        $post = BlogPost::findOrFail($id);
        $this->assertCount(3, $post->videos);
        $this->getJson('/api/admin/blog/show/' . $id)
            ->assertSuccessful()
            ->assertJsonPath('data.videos.2.aspect_ratio', '1080:1920');

        $this->getJson('/api/frontend/blog/show/' . $post->slug)
            ->assertSuccessful()
            ->assertJsonCount(3, 'data.videos')
            ->assertJsonPath('data.videos.0.provider', 'youtube')
            ->assertJsonPath('data.videos.0.embed_url', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
            ->assertJsonPath('data.videos.0.thumbnail_url', 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg')
            ->assertJsonPath('data.videos.0.transcript', "First cleanse.\nThen rinse.")
            ->assertJsonPath('data.videos.1.aspect_ratio', '9:16')
            ->assertJsonPath('data.videos.2.aspect_ratio', '1080:1920');
        Http::assertNothingSent();
    }

    public function test_editing_omitted_videos_preserves_them_and_an_empty_list_removes_them(): void
    {
        $id = $this->postJson('/api/admin/blog', $this->payload(['videos' => $this->videos()]))->assertSuccessful()->json('data.id');
        $post = BlogPost::findOrFail($id);
        // Prime public cache, then ensure an admin edit invalidates it.
        $this->getJson('/api/frontend/blog/show/' . $post->slug)->assertJsonCount(3, 'data.videos');

        $this->postJson('/api/admin/blog/' . $id, $this->payload(['title' => 'Updated routine']))
            ->assertSuccessful()->assertJsonCount(3, 'data.videos');
        $this->postJson('/api/admin/blog/' . $id, $this->payload(['title' => 'Updated routine', 'videos' => [['url' => 'https://www.tiktok.com/@suglow/video/7400000000000000000', 'aspect_ratio' => '16:9']]]))
            ->assertSuccessful()->assertJsonCount(1, 'data.videos');
        $this->getJson('/api/frontend/blog/show/' . $post->slug)->assertSuccessful()
            ->assertJsonCount(1, 'data.videos')->assertJsonPath('data.videos.0.aspect_ratio', '16:9');
        $this->postJson('/api/admin/blog/' . $id, $this->payload(['title' => 'Updated routine', 'videos' => []]))
            ->assertSuccessful()->assertJsonPath('data.videos', []);
        $this->assertSame([], $post->fresh()->videos);
        $this->getJson('/api/frontend/blog/show/' . $post->slug)->assertSuccessful()->assertJsonPath('data.videos', []);
    }

    public function test_existing_posts_without_videos_and_explicit_null_remain_valid(): void
    {
        $post = BlogPost::create($this->payload(['slug' => 'old-routine', 'published_at' => now()->subDay()]));
        $this->assertNull($post->videos);
        $this->getJson('/api/admin/blog/show/' . $post->id)->assertSuccessful()->assertJsonPath('data.videos', []);
        $this->getJson('/api/frontend/blog/show/' . $post->slug)->assertSuccessful()->assertJsonPath('data.videos', []);
        $this->postJson('/api/admin/blog/' . $post->id, $this->payload(['videos' => null]))
            ->assertSuccessful()->assertJsonPath('data.videos', []);
    }

    public function test_drafts_and_future_posts_do_not_publish_video_details(): void
    {
        foreach ([['status' => Status::INACTIVE], ['published_at' => now()->addWeek()->toDateTimeString()]] as $index => $attributes) {
            $response = $this->postJson('/api/admin/blog', $this->payload($attributes + ['title' => 'Scheduled video ' . $index, 'videos' => $this->videos()]))->assertSuccessful();
            $this->getJson('/api/frontend/blog/show/' . $response->json('data.slug'))->assertNotFound();
        }
    }

    public function test_invalid_video_values_cannot_be_saved(): void
    {
        foreach ([
            [['url' => 'javascript:alert(1)'], 'videos.0.url'],
            [['url' => 'https://youtube.com.evil.com/watch?v=dQw4w9WgXcQ'], 'videos.0.url'],
            [['url' => 'https://www.facebook.com/plugins/video.php?href=http%3A%2F%2F127.0.0.1%2F'], 'videos.0.url'],
            [['url' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>'], 'videos.0.url'],
            [['url' => 'https://vm.tiktok.com/short/'], 'videos.0.url'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'aspect_ratio' => '0:16'], 'videos.0.aspect_ratio'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'aspect_ratio' => '1:100'], 'videos.0.aspect_ratio'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'aspect_ratio' => '16:9;position:fixed'], 'videos.0.aspect_ratio'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'thumbnail_url' => 'https://127.0.0.1/secret.jpg'], 'videos.0.thumbnail_url'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'upload_date' => '2026-02-30'], 'videos.0.upload_date'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'upload_date' => now()->addYear()->format('Y-m-d')], 'videos.0.upload_date'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'transcript' => '<img src=x onerror=alert(1)>'], 'videos.0.transcript'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => str_repeat('a', 191)], 'videos.0.title'],
            [['url' => 'https://youtu.be/dQw4w9WgXcQ', 'embed_url' => 'https://evil.com/'], 'videos.0'],
        ] as [$video, $error]) {
            $this->postJson('/api/admin/blog', $this->payload(['videos' => [$video]]))
                ->assertUnprocessable()->assertJsonValidationErrors($error);
        }
        $this->assertDatabaseCount('blog_posts', 0);
        Http::assertNothingSent();
    }

    public function test_malformed_json_and_oversized_lists_fail_without_clearing_existing_videos(): void
    {
        $id = $this->postJson('/api/admin/blog', $this->payload(['videos' => $this->videos()]))->assertSuccessful()->json('data.id');
        foreach (['{broken', '"plain string"', ['url' => 'https://youtu.be/dQw4w9WgXcQ'], array_fill(0, 11, ['url' => 'https://youtu.be/dQw4w9WgXcQ'])] as $invalid) {
            $this->postJson('/api/admin/blog/' . $id, $this->payload(['videos' => $invalid]))
                ->assertUnprocessable()->assertJsonValidationErrors('videos');
        }
        $this->assertCount(3, BlogPost::findOrFail($id)->videos);
    }

    public function test_customers_and_staff_without_blog_permission_cannot_write_videos(): void
    {
        foreach ([EnumRole::CUSTOMER, EnumRole::MANAGER] as $role) {
            Sanctum::actingAs($this->user('denied' . $role, $role));
            $this->postJson('/api/admin/blog', $this->payload(['videos' => $this->videos()]))->assertForbidden();
        }
        $this->assertDatabaseCount('blog_posts', 0);
    }
}
