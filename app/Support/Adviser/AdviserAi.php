<?php

namespace App\Support\Adviser;

use App\Enums\Activity;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The adviser's AI settings (Admin -> AI Helper, 2026-12-06): the Claude API
 * key the owner pasted, the model, the daily cap in US dollars, whether only
 * signed-in customers may type to her, and the owner's notes that teach her.
 * Kept in the `adviser_ai` settings group.
 *
 * The key is write-only. It is stored encrypted with the app key, comes back
 * decrypted from key() for the one class that calls the model, and never
 * appears in page(), in forStorefront(), in a log line or in an exception.
 * This group is never merged into the storefront's settings as a whole: the
 * shop is told two things, "the AI is on" and "sign in first", and no more.
 *
 * Off until there is a key, a model whose price is known and a daily cap:
 * enabled() is what every caller asks, never the status row alone.
 *
 * One load() is one read of the group (a settings group handle answers
 * once), so a request reads it once and asks the object.
 */
final class AdviserAi
{
    public const GROUP = 'adviser_ai';

    /** The longest the owner's notes may be, in characters. */
    public const NOTES_MAX = 6000;

    /** The highest daily cap that can be typed, in US dollars. */
    public const BUDGET_MAX = 1000;

    /** What a Claude API key looks like. Nothing else is ever stored. */
    private const KEY_PATTERN = '/^sk-ant-[A-Za-z0-9_\-]{20,300}$/';

    private ?string $key = null;
    private bool $keyRead = false;

    private function __construct(private readonly array $saved)
    {
    }

    public static function load(): self
    {
        try {
            $saved = Settings::group(self::GROUP)->all();
        } catch (Throwable $exception) {
            Log::info('Adviser AI settings not read: ' . $exception->getMessage());

            $saved = [];
        }

        return new self(is_array($saved) ? $saved : []);
    }

    /** Saves any of the group's values except the key (setKey / forgetKey). */
    public static function write(array $values): void
    {
        unset($values['ai_key'], $values['ai_key_hint'], $values['ai_key_epoch']);

        if ($values !== []) {
            Settings::group(self::GROUP)->set($values);
        }
    }

    public static function validKey(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1;
    }

    public static function setKey(string $key): void
    {
        if (!self::validKey($key)) {
            throw new \InvalidArgumentException('That is not a Claude API key.');
        }

        $epoch = self::load()->keyEpoch() + 1;

        Settings::group(self::GROUP)->set([
            'ai_key'       => Crypt::encryptString($key),
            'ai_key_hint'  => substr($key, -4),
            // What the old key could use says nothing about the new one.
            'ai_models'    => null,
            // A new key may be another account, and an account cannot read
            // the conversations another one began: they start afresh.
            'ai_key_epoch' => (string) $epoch,
        ]);
    }

    /** No key, so no AI: the switch goes off with it. */
    public static function forgetKey(): void
    {
        Settings::group(self::GROUP)->set([
            'ai_key'      => null,
            'ai_key_hint' => null,
            'ai_models'   => null,
            'ai_status'   => Activity::DISABLE,
        ]);
    }

    /** Remembers which models the key could use when it was last checked. */
    public static function usable(array $ids): void
    {
        Settings::group(self::GROUP)->set(['ai_models' => json_encode([
            'ids' => array_values(array_filter($ids, 'is_string')),
            'at'  => now()->toIso8601String(),
        ])]);
    }

    /**
     * The key as the owner pasted it, or null: never saved, removed, or no
     * longer readable (the app key changed). Only the model client asks.
     */
    public function key(): ?string
    {
        if ($this->keyRead) {
            return $this->key;
        }

        $this->keyRead = true;
        $cipher        = $this->saved['ai_key'] ?? null;

        if (!is_string($cipher) || $cipher === '') {
            return null;
        }

        try {
            $key = Crypt::decryptString($cipher);
        } catch (Throwable) {
            return null;
        }

        return $this->key = self::validKey($key) ? $key : null;
    }

    /** How many keys have been saved so far: which key a conversation began with. */
    public function keyEpoch(): int
    {
        $epoch = $this->saved['ai_key_epoch'] ?? 0;

        return is_numeric($epoch) ? max(0, (int) $epoch) : 0;
    }

    public function hasKey(): bool
    {
        return $this->key() !== null;
    }

    /** The chosen model, when its price is known. */
    public function model(): ?string
    {
        $model = $this->saved['ai_model'] ?? null;

        return is_string($model) && is_array(config('adviser.models.' . $model)) ? $model : null;
    }

    public function notes(): string
    {
        $notes = $this->saved['ai_notes'] ?? '';

        return is_scalar($notes) ? trim((string) $notes) : '';
    }

    /** The daily cap in millionths of a US dollar; 0 when none is set. */
    public function budgetMicro(): int
    {
        $budget = $this->saved['ai_budget'] ?? null;

        if (!is_numeric($budget) || (float) $budget <= 0) {
            return 0;
        }

        return (int) round(min((float) $budget, self::BUDGET_MAX) * 1_000_000);
    }

    /** Everything a model call needs, and a limit on what it may spend. */
    public function ready(): bool
    {
        return $this->hasKey() && $this->model() !== null && $this->budgetMicro() > 0;
    }

    /** The AI answers customers: switched on, and ready. */
    public function enabled(): bool
    {
        return $this->switchedOn() && $this->ready();
    }

    public function signinOnly(): bool
    {
        return (int) ($this->saved['ai_signin'] ?? Activity::DISABLE) === Activity::ENABLE;
    }

    /** All the shop is told. */
    public static function forStorefront(): array
    {
        $ai = self::load();

        return [
            'adviser_ai'        => $ai->enabled() ? Activity::ENABLE : Activity::DISABLE,
            'adviser_ai_signin' => $ai->signinOnly() ? Activity::ENABLE : Activity::DISABLE,
        ];
    }

    /** The admin page. The key is not in it, in any form. */
    public function page(): array
    {
        $budget  = $this->saved['ai_budget'] ?? null;
        $checked = $this->checked();
        $models  = [];

        foreach ((array) config('adviser.models') as $id => $model) {
            $models[] = [
                'id'     => $id,
                'name'   => $model['name'],
                'in'     => $model['in'],
                'out'    => $model['out'],
                // null: the key was never checked.
                'usable' => $checked === null ? null : in_array($id, $checked['ids'], true),
            ];
        }

        return [
            'ai_status'  => $this->enabled() ? Activity::ENABLE : Activity::DISABLE,
            'ai_model'   => $this->model(),
            'ai_budget'  => is_numeric($budget) && (float) $budget > 0 ? (string) $budget : '',
            'ai_signin'  => $this->signinOnly() ? Activity::ENABLE : Activity::DISABLE,
            'ai_notes'   => $this->notes(),
            'has_key'    => $this->hasKey(),
            'key_hint'   => $this->hasKey() ? $this->hint() : null,
            'ready'      => $this->ready(),
            'models'     => $models,
            'checked_at' => $checked['at'] ?? null,
        ];
    }

    private function switchedOn(): bool
    {
        return (int) ($this->saved['ai_status'] ?? Activity::DISABLE) === Activity::ENABLE;
    }

    private function hint(): ?string
    {
        $hint = $this->saved['ai_key_hint'] ?? null;

        return is_string($hint) && $hint !== '' ? $hint : null;
    }

    /** @return array{ids: array<int,string>, at: ?string}|null */
    private function checked(): ?array
    {
        $raw = $this->saved['ai_models'] ?? null;

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded) || !is_array($decoded['ids'] ?? null)) {
            return null;
        }

        return ['ids' => $decoded['ids'], 'at' => is_string($decoded['at'] ?? null) ? $decoded['at'] : null];
    }
}
