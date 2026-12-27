<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    protected $fillable = ['domain', 'aliases', 'php_version', 'user', 'uid', 'gid', 'enabled', 'ssl'];

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'uid' => 'integer',
            'gid' => 'integer',
            'enabled' => 'boolean',
            'ssl' => 'boolean',
        ];
    }

    public function ftpUsers(): HasMany
    {
        return $this->hasMany(FtpUser::class);
    }

    public function home(): string
    {
        return rtrim((string) config('dokypanel.sites_base', '/var/www'), '/').'/'.$this->domain;
    }

    public function docroot(): string
    {
        return $this->home().'/public';
    }

    /** Payload sent to the DokyPanel agent. */
    public function agentPayload(?bool $ssl = null): array
    {
        return [
            'id' => $this->id,
            'domain' => $this->domain,
            'aliases' => array_values($this->aliases ?? []),
            'php_version' => $this->php_version,
            'user' => $this->user,
            'home' => $this->home(),
            'enabled' => (bool) $this->enabled,
            'ssl' => $ssl ?? (bool) $this->ssl,
        ];
    }
}
