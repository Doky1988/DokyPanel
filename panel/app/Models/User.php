<?php

namespace App\Models;

use App\Support\Totp;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'totp_secret',
        'recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'recovery_codes' => 'encrypted:array',
            'totp_enabled_at' => 'datetime',
            'totp_last_slice' => 'integer',
            'last_login_at' => 'datetime',
            'audit_last_seen_id' => 'integer',
        ];
    }

    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function hasTwoFactor(): bool
    {
        return $this->totp_enabled_at !== null && ! empty($this->totp_secret);
    }

    /**
     * Session marker tied to the current 2FA state. Enabling or changing 2FA
     * changes this value, so sessions created earlier must pass the challenge again.
     */
    public function twoFactorSessionState(): string
    {
        if (! $this->hasTwoFactor()) {
            return '';
        }

        return hash('sha256', (string) $this->totp_secret);
    }

    public function markLogin(?string $ip): void
    {
        $this->forceFill([
            'last_login_at' => Carbon::now(),
            'last_login_ip' => $ip,
        ])->saveQuietly();
    }

    /**
     * Consume a TOTP or recovery code atomically. Returns the used method name
     * ("TOTP" or "helyreállítási kód"), or null when the code was invalid.
     */
    public function consumeSecondFactor(string $code): ?string
    {
        return DB::transaction(function () use ($code) {
            $fresh = static::whereKey($this->getKey())->lockForUpdate()->first();
            if (! $fresh || ! $fresh->hasTwoFactor()) {
                return null;
            }

            $slice = Totp::verifySlice((string) $fresh->totp_secret, $code);
            if ($slice !== null) {
                $last = $fresh->totp_last_slice;
                if ($last !== null && $slice <= (int) $last) {
                    return null;
                }
                $fresh->forceFill(['totp_last_slice' => $slice])->save();

                return 'TOTP';
            }

            if (! str_contains($code, '-')) {
                return null;
            }
            $codes = $fresh->recovery_codes ?? [];
            $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
            foreach ($codes as $index => $hash) {
                if (password_verify($normalized, $hash)) {
                    unset($codes[$index]);
                    $fresh->forceFill(['recovery_codes' => array_values($codes)])->save();

                    return 'helyreállítási kód';
                }
            }

            return null;
        });
    }

    /**
     * Consume a recovery code. Returns true when the code was valid.
     */
    public function useRecoveryCode(string $code): bool
    {
        return DB::transaction(function () use ($code) {
            $fresh = static::whereKey($this->getKey())->lockForUpdate()->first();
            if (! $fresh) {
                return false;
            }
            $codes = $fresh->recovery_codes ?? [];
            $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
            foreach ($codes as $index => $hash) {
                if (password_verify($normalized, $hash)) {
                    unset($codes[$index]);
                    $fresh->forceFill(['recovery_codes' => array_values($codes)])->save();
                    $this->recovery_codes = array_values($codes);

                    return true;
                }
            }

            return false;
        });
    }
}
