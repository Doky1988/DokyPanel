<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MailDomain extends Model
{
    protected $fillable = ['domain', 'dkim_selector', 'dkim_public', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function mailboxes(): HasMany
    {
        return $this->hasMany(MailMailbox::class, 'domain_id')->orderBy('email');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(MailAlias::class, 'domain_id')->orderBy('source');
    }

    public function mailHost(): string
    {
        return 'mail.'.config('dokypanel.server_hostname');
    }

    public function dkimName(): string
    {
        return $this->dkim_selector.'._domainkey';
    }
}
