<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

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
            'last_login_at' => 'datetime',
            'audit_last_seen_id' => 'integer',
        ];
    }

    public function hasTwoFactor(): bool
    {
        return $this->totp_enabled_at !== null && ! empty($this->totp_secret);
    }

    public function markLogin(?string $ip): void
    {
        $this->forceFill([
            'last_login_at' => Carbon::now(),
            'last_login_ip' => $ip,
        ])->saveQuietly();
    }

    /**
     * Consume a recovery code. Returns true when the code was valid.
     */
    public function useRecoveryCode(string $code): bool
    {
        $codes = $this->recovery_codes ?? [];
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        foreach ($codes as $index => $hash) {
            if (password_verify($normalized, $hash)) {
                unset($codes[$index]);
                $this->forceFill(['recovery_codes' => array_values($codes)])->save();
                return true;
            }
        }

        return false;
    }
}
