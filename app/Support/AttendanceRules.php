<?php

namespace App\Support;

use Carbon\Carbon;
use Dipokhalder\Settings\Facades\Settings;

/**
 * The attendance rules the owner can edit: the weekly off day(s), the sign-in
 * window, the admin PIN's tries and lock, whether sign-in needs an approved
 * device, and the late fine per minute.
 *
 * Since 2026-12-03 the "last time" is when being late starts: after it an
 * employee can still shift in until `closes_at` (12:30) and is fined
 * `fine_per_minute` taka for every minute past the last time; after
 * `closes_at` shift-in is shut and they are Absent.
 *
 * They live in the `attendance` settings group with the defaults below kept in
 * code, so a fresh install needs no settings migration and a key that was
 * never saved still has the owner's answer. Settings values come back as
 * strings; a group handle is single-use, so load() reads the whole group in one
 * call and save() writes it in one.
 */
final class AttendanceRules
{
    public const GROUP = 'attendance';

    /** The owner's answers of 2026-11-10, until they save something else. */
    public const DEFAULTS = [
        'off_days'     => '1',       // ISO weekday, Monday = 1
        'opens_at'     => '06:00',
        'last_time'    => '10:15',
        // Shift-in shuts here; between last_time and this it is late, with a
        // fine (owner, 2026-12-03: "up to 12:30 pm"). Absent after it.
        'closes_at'    => '12:30',
        'max_tries'    => '2',
        'lock_minutes' => '15',
        'devices_only' => '0',
        // A Telegram message to the shop chat on each sign-in (2026-11-13).
        'telegram_sign_in' => '1',
        // Taka per minute for a shift-in after the last time (2026-12-03).
        'fine_per_minute' => '2',
    ];

    public const BEFORE = 'before';
    public const OPEN   = 'open';
    /** Past the last time, before shift-in closes: allowed, with a fine. */
    public const LATE   = 'late';
    /** Shift-in has closed for this employee today. */
    public const AFTER  = 'after';

    public function __construct(
        /** @var int[] ISO weekdays that are off; may be empty */
        public readonly array $offDays,
        public readonly string $opensAt,
        public readonly string $lastTime,
        public readonly int $maxTries,
        public readonly int $lockMinutes,
        public readonly bool $devicesOnly,
        public readonly bool $telegramSignIn = true,
        public readonly int $finePerMinute = 2,
        public readonly string $closesAt = '12:30'
    ) {
    }

    public static function load(): self
    {
        $stored = Settings::group(self::GROUP)->all();
        $stored = is_array($stored) ? array_filter($stored, fn($value) => $value !== null) : [];
        $values = array_merge(self::DEFAULTS, $stored);

        return new self(
            self::parseOffDays($values['off_days']),
            self::parseTime($values['opens_at'], self::DEFAULTS['opens_at']),
            self::parseTime($values['last_time'], self::DEFAULTS['last_time']),
            max(1, (int) $values['max_tries']),
            max(1, (int) $values['lock_minutes']),
            (string) $values['devices_only'] === '1',
            (string) $values['telegram_sign_in'] !== '0',
            max(0, (int) $values['fine_per_minute']),
            self::parseTime($values['closes_at'], self::DEFAULTS['closes_at'])
        );
    }

    /** The API shape in (off_days as a list of weekdays), strings stored. */
    public static function save(array $values): void
    {
        $days = collect(is_array($values['off_days'] ?? null) ? $values['off_days'] : [])
            ->map(fn($day) => (int) $day)
            ->filter(fn(int $day) => $day >= 1 && $day <= 7)
            ->unique()
            ->sort()
            ->values();

        Settings::group(self::GROUP)->set([
            'off_days'     => $days->implode(','),
            'opens_at'     => self::parseTime($values['opens_at'] ?? null, self::DEFAULTS['opens_at']),
            'last_time'    => self::parseTime($values['last_time'] ?? null, self::DEFAULTS['last_time']),
            'closes_at'    => self::parseTime($values['closes_at'] ?? null, self::DEFAULTS['closes_at']),
            'max_tries'    => (string) max(1, (int) ($values['max_tries'] ?? self::DEFAULTS['max_tries'])),
            'lock_minutes' => (string) max(1, (int) ($values['lock_minutes'] ?? self::DEFAULTS['lock_minutes'])),
            'devices_only' => filter_var($values['devices_only'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'telegram_sign_in' => filter_var($values['telegram_sign_in'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'fine_per_minute'  => (string) max(0, (int) ($values['fine_per_minute'] ?? self::DEFAULTS['fine_per_minute'])),
        ]);
    }

    /** The shape the page and the API contract use. */
    public function toArray(): array
    {
        return [
            'off_days'     => $this->offDays,
            'opens_at'     => $this->opensAt,
            'last_time'    => $this->lastTime,
            'closes_at'    => $this->closesAt,
            'max_tries'    => $this->maxTries,
            'lock_minutes' => $this->lockMinutes,
            'devices_only' => $this->devicesOnly,
            'telegram_sign_in' => $this->telegramSignIn,
            'fine_per_minute'  => $this->finePerMinute,
        ];
    }

    /** Is this `Y-m-d` date an off day under the weekly rule alone? */
    public function isOffDay(string $date): bool
    {
        return in_array(AttendanceClock::weekday($date), $this->offDays, true);
    }

    /**
     * Where $now stands for one employee (their own last time, or the shop's):
     * before the opening, on time, late (with a fine) or closed. Each last
     * minute counts whole: 10:15:59 is on time, 10:16:00 is late; 12:30:59
     * is still late, 12:31:00 is closed.
     */
    public function windowState(Carbon $now, ?string $lastTime = null): string
    {
        $time = $now->format('H:i');
        $last = $lastTime ?? $this->lastTime;

        if ($time < $this->opensAt) {
            return self::BEFORE;
        }

        if ($time <= $last) {
            return self::OPEN;
        }

        return $time > $this->closeTimeFor($last) ? self::AFTER : self::LATE;
    }

    /**
     * When shift-in shuts for someone whose last time is $lastTime: the
     * shop's closing time, or their own last time when that is later (an
     * employee due at 2 PM is never closed at 12:30).
     */
    public function closeTimeFor(?string $lastTime = null): string
    {
        return max($this->closesAt, $lastTime ?? $this->lastTime);
    }

    /**
     * Whole minutes after the last time: 10:15 is on time, 10:16 is 1 minute
     * late (the last minute counts whole, as in windowState()). 0 when on time.
     */
    public function lateMinutes(Carbon $now, ?string $lastTime = null): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $lastTime ?? $this->lastTime));

        return max(0, ((int) $now->format('G')) * 60 + (int) $now->format('i') - ($hour * 60 + $minute));
    }

    /**
     * The last time that applies to one employee: their own when the admin
     * gave them one beside their PIN, otherwise the shop's.
     */
    public function lastTimeFor(mixed $own): string
    {
        return self::isTime($own) ? (string) $own : $this->lastTime;
    }

    /** Is this an `HH:MM` time of day? */
    public static function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    /** @return int[] */
    private static function parseOffDays(mixed $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = explode(',', (string) $value);
        }

        return collect($parts)
            ->map(fn($day) => (int) trim((string) $day))
            ->filter(fn(int $day) => $day >= 1 && $day <= 7)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private static function parseTime(mixed $value, string $fallback): string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $fallback;
    }
}
