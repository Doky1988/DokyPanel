<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FtpUser extends Model
{
    protected $fillable = ['site_id', 'username', 'password', 'active', 'uid', 'gid', 'homedir', 'shell'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'uid' => 'integer', 'gid' => 'integer'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * SHA-512 crypt hash understood by ProFTPD's "SQLAuthTypes Crypt".
     */
    public static function hashPassword(string $password): string
    {
        $alphabet = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $salt = '';
        for ($i = 0; $i < 16; $i++) {
            $salt .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return crypt($password, '$6$rounds=50000$'.$salt.'$');
    }
}
