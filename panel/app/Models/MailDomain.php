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

    /**
     * The hostname the domain's MX record points to (also the A record name the panel
     * creates in its own BIND zones). For the server's own domain this equals the
     * server's mail hostname (mail.<server hostname>).
     */
    public function mailHost(): string
    {
        return 'mail.'.$this->domain;
    }

    public function dkimName(): string
    {
        return $this->dkim_selector.'._domainkey';
    }
}
