<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailMailbox extends Model
{
    protected $fillable = [
        'domain_id', 'email', 'local_part', 'name', 'password_hash', 'quota_mb', 'active',
        'autoresponder_enabled', 'autoresponder_subject', 'autoresponder_body',
    ];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'quota_mb' => 'integer',
            'active' => 'boolean',
            'autoresponder_enabled' => 'boolean',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(MailDomain::class, 'domain_id');
    }

    /**
     * SHA512-CRYPT hash in the {SCHEME}hash format understood by Dovecot.
     */
    public static function hashPassword(string $password): string
    {
        $alphabet = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $salt = '';
        for ($i = 0; $i < 16; $i++) {
            $salt .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return '{SHA512-CRYPT}'.crypt($password, '$6$rounds=50000$'.$salt.'$');
    }

    /**
     * The personal Sieve script (autoresponder) managed by DokyPanel.
     */
    public function sieveScript(): string
    {
        if (! $this->autoresponder_enabled) {
            return '';
        }
        $escape = function (string $text): string {
            $text = str_replace(["\r\n", "\r"], "\n", $text);

            return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $text);
        };
        $subject = $escape((string) ($this->autoresponder_subject ?: 'Automatikus válasz'));
        $body = $escape((string) $this->autoresponder_body);

        return "require [\"vacation\"];\n"
            ."vacation :days 1 :subject \"{$subject}\" \"{$body}\";\n";
    }
}
