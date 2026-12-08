<?php

namespace App\Console\Commands;

use App\Enums\Activity;
use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use App\Services\CashPinService;
use App\Support\StaffLoginOtp;
use App\Support\WeakPasswords;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * `php artisan security:audit` - the settings and credentials this release
 * cannot change for you, checked in one place, meant to be run on the server
 * after every deploy.
 *
 * Reads only. Exit code 1 when anything FAILs, so a deploy script can stop
 * on it. Nothing here prints a password, token or key.
 */
class SecurityAudit extends Command
{
    protected $signature = 'security:audit {--json : Machine-readable output}';

    protected $description = 'Check production settings, default passwords and PINs, and other things only the owner can change';

    /** @var array<int, array{check: string, status: string, detail: string}> */
    private array $rows = [];

    public function handle(): int
    {
        $this->environment();
        $this->cookiesAndTokens();
        $this->accounts();
        $this->pins();
        $this->staffOtp();
        $this->sourceMaps();

        if ($this->option('json')) {
            $this->line(json_encode($this->rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Check', 'Status', 'Detail'], array_map(fn($row) => [$row['check'], $row['status'], $row['detail']], $this->rows));
        }

        $failed = collect($this->rows)->where('status', 'FAIL')->count();
        $warned = collect($this->rows)->where('status', 'WARN')->count();

        if (!$this->option('json')) {
            $this->line('');
            $this->line($failed ? "<error>{$failed} FAIL</error>, {$warned} WARN" : "<info>0 FAIL</info>, {$warned} WARN");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function environment(): void
    {
        $this->row('APP_DEBUG', !config('app.debug') ? 'PASS' : 'FAIL',
            config('app.debug') ? 'Debug is ON: every error page shows file paths, env and database details to visitors. Set APP_DEBUG=false.' : 'off');

        $this->row('APP_ENV', config('app.env') === 'production' ? 'PASS' : 'WARN',
            'APP_ENV=' . config('app.env') . (config('app.env') === 'production' ? '' : ' (production expected on the live server)'));

        $key = (string) config('app.key');
        $this->row('APP_KEY', $key !== '' && strlen($key) >= 32 ? 'PASS' : 'FAIL',
            $key === '' ? 'No application key. Run php artisan key:generate.' : 'set');

        $this->row('Debugbar', !config('debugbar.enabled', false) ? 'PASS' : 'FAIL',
            config('debugbar.enabled', false) ? 'Debugbar is enabled: it serves the query log and session contents to visitors. Set DEBUGBAR_ENABLED=false.' : 'off');

        $origins = (array) config('cors.allowed_origins', []);
        $this->row('CORS origins', $origins !== [] && !in_array('*', $origins, true) ? 'PASS' : 'FAIL',
            in_array('*', $origins, true) ? 'Any site may read API responses. Remove * from CORS_ALLOWED_ORIGINS.' : ($origins === [] ? 'No origin allowed - set APP_URL.' : implode(', ', $origins)));
    }

    private function cookiesAndTokens(): void
    {
        $https = str_starts_with((string) config('app.url'), 'https://');

        $this->row('SESSION_SECURE_COOKIE', config('session.secure') || !$https ? 'PASS' : 'FAIL',
            config('session.secure') ? 'cookies only over HTTPS' : ($https ? 'The site is HTTPS but its cookies may travel over plain HTTP too. Set SESSION_SECURE_COOKIE=true.' : 'not HTTPS'));

        $staff    = (int) config('sanctum.idle.staff');
        $customer = (int) config('sanctum.idle.customer');
        $this->row('Token idle expiry', $staff > 0 && $customer > 0 ? 'PASS' : 'WARN',
            $staff > 0 && $customer > 0
                ? sprintf('staff %d days, customers %d days', intdiv($staff, 1440), intdiv($customer, 1440))
                : 'A limit is 0: tokens of that kind never expire. See SANCTUM_STAFF_IDLE_MINUTES / SANCTUM_CUSTOMER_IDLE_MINUTES.');
    }

    private function accounts(): void
    {
        try {
            $staff = User::whereHas('roles', fn($query) => $query->where('id', '!=', Role::CUSTOMER))->get();
        } catch (Throwable $e) {
            $this->row('Staff passwords', 'WARN', 'Could not read users: ' . $e->getMessage());

            return;
        }

        $weak = [];
        foreach ($staff as $user) {
            foreach (WeakPasswords::LIST as $password) {
                if (Hash::check($password, $user->password)) {
                    $weak[] = $user->email ?: ($user->country_code . $user->phone);
                    break;
                }
            }
        }

        $this->row('Staff passwords', $weak === [] ? 'PASS' : 'FAIL',
            $weak === [] ? count($staff) . ' staff account(s), none on a default password'
                : 'Default/common password on: ' . implode(', ', $weak) . '. Change them from Administrators / Employees.');

        $unreachable = $staff->filter(fn($user) => StaffLoginOtp::channel($user) === null)->map(fn($user) => $user->email ?: $user->name)->all();
        $this->row('Staff OTP reachable', $unreachable === [] ? 'PASS' : 'WARN',
            $unreachable === [] ? 'every staff account has a phone (with an SMS gateway on) or an email for sign-in codes'
                : 'No way to send a sign-in code to: ' . implode(', ', $unreachable) . ' (they sign in with the password alone).');
    }

    private function pins(): void
    {
        try {
            $pins    = app(CashPinService::class);
            $default = Outlet::query()->get()->filter(fn($outlet) => $pins->usesDefault((int) $outlet->id))->pluck('name')->all();
            $method  = $pins->matchesMethodPin(CashPinService::METHOD_PIN_DEFAULT);
        } catch (Throwable $e) {
            $this->row('Cash PINs', 'WARN', 'Could not read branches: ' . $e->getMessage());

            return;
        }

        $this->row('Branch cash PINs', $default === [] ? 'PASS' : 'FAIL',
            $default === [] ? 'every branch has its own PIN' : 'Still on the install PIN: ' . implode(', ', $default) . '. Change it on the Cash Calculation page.');

        $this->row('Payment-method PIN', !$method ? 'PASS' : 'FAIL',
            $method ? 'Still the install PIN. Change it on the Cash Calculation page (Method PIN).' : 'changed');
    }

    private function staffOtp(): void
    {
        $this->row('Staff login OTP', StaffLoginOtp::enabled() ? 'PASS' : 'WARN',
            StaffLoginOtp::enabled() ? 'on: staff sign-ins from a new device need a code' : 'off (Settings > Site, or php artisan security:mfa on)');

        $gateway = (int) Settings::group('site')->get('site_default_sms_gateway');
        $this->row('SMS gateway', $gateway > 0 ? 'PASS' : 'WARN',
            $gateway > 0 ? 'set' : 'No default SMS gateway: sign-in codes and OTPs go by email only.');
    }

    private function sourceMaps(): void
    {
        $maps = glob(public_path('build/assets/*.map')) ?: [];

        $this->row('Source maps', $maps === [] ? 'PASS' : 'FAIL',
            $maps === [] ? 'none in public/build' : count($maps) . ' .map file(s) in public/build expose the source. Rebuild with sourcemap off and delete them.');
    }

    private function row(string $check, string $status, string $detail): void
    {
        $this->rows[] = compact('check', 'status', 'detail');
    }
}
