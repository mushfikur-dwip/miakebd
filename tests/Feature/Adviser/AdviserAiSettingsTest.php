<?php

namespace Tests\Feature\Adviser;

use App\Enums\Activity;
use App\Support\Adviser\AdviserAi;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Admin -> AI Helper: the Claude API key, the model, the daily cap and the
 * owner's notes (2026-12-06).
 *
 * The owner pastes the key on this page. From then on it is write-only: it
 * is stored encrypted, no answer of the server holds it or its ciphertext,
 * and the page shows only its last four characters. The AI cannot be
 * switched on until there is a key, a model whose price is known and a daily
 * cap - a shop must never get a bill nobody set a limit for.
 */
class AdviserAiSettingsTest extends TestCase
{
    use RefreshDatabase;
    use BuildsAdviserShop;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->bootShopSettings();
    }

    private function valid(array $over = []): array
    {
        return $over + [
            'ai_status' => Activity::DISABLE,
            'ai_model'  => 'claude-haiku-5-5',
            'ai_budget' => '2',
            'ai_signin' => Activity::DISABLE,
            'ai_notes'  => 'Recommend sunscreen with every routine.',
        ];
    }

    /** Everything stored for the group, as the database holds it. */
    private function stored(): string
    {
        return DB::table('settings')->where('group', AdviserAi::GROUP)->get()->toJson();
    }

    public function test_a_shop_that_never_opened_the_page_has_no_ai(): void
    {
        $ai = AdviserAi::load();

        $this->assertFalse($ai->hasKey());
        $this->assertNull($ai->key());
        $this->assertFalse($ai->ready());
        $this->assertFalse($ai->enabled());
        $this->assertSame(['adviser_ai' => Activity::DISABLE, 'adviser_ai_signin' => Activity::DISABLE], AdviserAi::forStorefront());

        $this->staff();
        $this->getJson('/api/admin/adviser/ai')->assertOk()
            ->assertJsonPath('data.ai.has_key', false)
            ->assertJsonPath('data.ai.key_hint', null)
            ->assertJsonPath('data.ai.ready', false)
            ->assertJsonPath('data.ai.ai_status', Activity::DISABLE);
    }

    public function test_a_saved_key_is_shown_only_as_its_last_four_characters(): void
    {
        $this->staff();

        $response = $this->putJson('/api/admin/adviser/ai/key', ['key' => self::FAKE_KEY])->assertOk()
            ->assertJsonPath('data.ai.has_key', true)
            ->assertJsonPath('data.ai.key_hint', '9xQ4');

        $this->assertStringNotContainsString(self::FAKE_KEY, $response->getContent());
        $this->assertStringNotContainsString(self::FAKE_KEY, $this->getJson('/api/admin/adviser/ai')->getContent());

        // Encrypted at rest: the table never holds the key as typed.
        $this->assertStringNotContainsString(self::FAKE_KEY, $this->stored());
        $this->assertStringNotContainsString(substr(self::FAKE_KEY, 0, 24), $this->stored());

        // And it comes back whole for the one caller that needs it.
        $this->assertSame(self::FAKE_KEY, AdviserAi::load()->key());
    }

    public function test_the_page_never_holds_the_stored_ciphertext(): void
    {
        $this->staff();
        $this->putJson('/api/admin/adviser/ai/key', ['key' => self::FAKE_KEY])->assertOk();

        $cipher = Settings::group(AdviserAi::GROUP)->get('ai_key');
        $this->assertIsString($cipher);
        $this->assertNotSame('', $cipher);

        $page = $this->getJson('/api/admin/adviser/ai')->getContent();
        $this->assertStringNotContainsString($cipher, $page);
        $this->assertStringNotContainsString('ai_key"', str_replace('ai_key_hint', '', $page));
    }

    public function test_a_key_pasted_with_spaces_around_it_is_taken(): void
    {
        $this->staff();

        $this->putJson('/api/admin/adviser/ai/key', ['key' => "  " . self::FAKE_KEY . "\n"])->assertOk();

        $this->assertSame(self::FAKE_KEY, AdviserAi::load()->key());
    }

    public function test_something_that_is_not_a_claude_key_is_refused(): void
    {
        $this->staff();

        foreach (['', 'hello', 'sk-proj-abcdefghijklmnopqrstuvwxyz', 'sk-ant-short', 'sk-ant-api03-has a space in the middle of it', 'sk-ant-api03-quote"injection${X}aaaaaaaaaaaa'] as $bad) {
            $this->putJson('/api/admin/adviser/ai/key', ['key' => $bad])->assertStatus(422);
        }

        $this->assertFalse(AdviserAi::load()->hasKey());
    }

    public function test_removing_the_key_switches_the_ai_off(): void
    {
        $this->staff();
        $this->aiReady();
        $this->assertTrue(AdviserAi::load()->enabled());

        $this->deleteJson('/api/admin/adviser/ai/key')->assertOk()
            ->assertJsonPath('data.ai.has_key', false)
            ->assertJsonPath('data.ai.ai_status', Activity::DISABLE);

        $ai = AdviserAi::load();
        $this->assertNull($ai->key());
        $this->assertFalse($ai->enabled());
    }

    public function test_the_ai_cannot_be_switched_on_before_it_has_a_key_a_model_and_a_cap(): void
    {
        $this->staff();

        // No key yet.
        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_status' => Activity::ENABLE]))
            ->assertStatus(422)->assertJsonValidationErrors('ai_status');

        $this->putJson('/api/admin/adviser/ai/key', ['key' => self::FAKE_KEY])->assertOk();

        // A key, but no model.
        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_status' => Activity::ENABLE, 'ai_model' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('ai_status');

        // A key and a model, but no cap, or a cap of nothing.
        foreach ([null, '', '0'] as $cap) {
            $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_status' => Activity::ENABLE, 'ai_budget' => $cap]))
                ->assertStatus(422)->assertJsonValidationErrors('ai_status');
        }
        $this->assertFalse(AdviserAi::load()->enabled());

        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_status' => Activity::ENABLE]))->assertOk()
            ->assertJsonPath('data.ai.ai_status', Activity::ENABLE)
            ->assertJsonPath('data.ai.ready', true);

        $ai = AdviserAi::load();
        $this->assertTrue($ai->enabled());
        $this->assertSame('claude-haiku-5-5', $ai->model());
        $this->assertSame(2_000_000, $ai->budgetMicro());
        $this->assertSame('Recommend sunscreen with every routine.', $ai->notes());
    }

    public function test_only_a_model_whose_price_is_known_can_be_chosen(): void
    {
        $this->staff();

        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_model' => 'claude-opus-9']))
            ->assertStatus(422)->assertJsonValidationErrors('ai_model');

        foreach (array_keys(config('adviser.models')) as $model) {
            $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_model' => $model]))->assertOk();
        }

        $listed = $this->getJson('/api/admin/adviser/ai')->json('data.ai.models');
        $this->assertSame(array_keys(config('adviser.models')), array_column($listed, 'id'));
        $this->assertSame([null], array_values(array_unique(array_column($listed, 'usable'))));
    }

    public function test_her_notes_have_a_length_limit(): void
    {
        $this->staff();

        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_notes' => str_repeat('ক', AdviserAi::NOTES_MAX)]))->assertOk();
        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_notes' => str_repeat('ক', AdviserAi::NOTES_MAX + 1)]))
            ->assertStatus(422)->assertJsonValidationErrors('ai_notes');
    }

    public function test_saving_the_settings_never_touches_the_key(): void
    {
        $this->staff();
        $this->putJson('/api/admin/adviser/ai/key', ['key' => self::FAKE_KEY])->assertOk();

        // A page that posts a key field with the settings is not listened to.
        $this->putJson('/api/admin/adviser/ai', $this->valid(['ai_key' => 'sk-ant-api03-someoneElsesKeySomeoneElsesKey', 'key' => 'x']))->assertOk();

        $this->assertSame(self::FAKE_KEY, AdviserAi::load()->key());
    }

    public function test_a_key_that_can_no_longer_be_decrypted_reads_as_no_key(): void
    {
        $this->aiReady();
        Settings::group(AdviserAi::GROUP)->set(['ai_key' => 'not-a-ciphertext']);

        $ai = AdviserAi::load();

        $this->assertNull($ai->key());
        $this->assertFalse($ai->hasKey());
        $this->assertFalse($ai->enabled());
    }

    public function test_staff_without_the_settings_permission_are_refused(): void
    {
        $this->staff('products');

        $this->getJson('/api/admin/adviser/ai')->assertStatus(403);
        $this->putJson('/api/admin/adviser/ai', $this->valid())->assertStatus(403);
        $this->putJson('/api/admin/adviser/ai/key', ['key' => self::FAKE_KEY])->assertStatus(403);
        $this->deleteJson('/api/admin/adviser/ai/key')->assertStatus(403);

        $this->assertFalse(AdviserAi::load()->hasKey());
    }

    public function test_the_shop_is_told_only_whether_the_ai_is_on(): void
    {
        $this->aiReady(['ai_signin' => Activity::ENABLE, 'ai_notes' => 'SECRET-NOTE-FOR-HER']);
        Cache::flush();

        $body = $this->getJson('/api/frontend/setting')->assertOk()
            ->assertJsonPath('data.adviser_ai', Activity::ENABLE)
            ->assertJsonPath('data.adviser_ai_signin', Activity::ENABLE)
            ->getContent();

        $cipher = Settings::group(AdviserAi::GROUP)->get('ai_key');

        foreach ([self::FAKE_KEY, $cipher, '9xQ4', 'SECRET-NOTE-FOR-HER', 'ai_key', 'ai_notes', 'ai_budget', 'ai_model', 'claude-haiku'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
    }

    public function test_a_switch_left_on_without_a_key_is_off_for_the_shop(): void
    {
        // The status row says On, but there is nothing to call the model with.
        AdviserAi::write(['ai_status' => Activity::ENABLE, 'ai_model' => 'claude-haiku-5-5', 'ai_budget' => '2']);

        $this->assertFalse(AdviserAi::load()->enabled());
        $this->assertSame(Activity::DISABLE, AdviserAi::forStorefront()['adviser_ai']);
    }
}
