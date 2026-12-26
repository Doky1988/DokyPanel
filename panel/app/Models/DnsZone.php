<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DnsZone extends Model
{
    protected $fillable = ['domain'];

    public function records(): HasMany
    {
        return $this->hasMany(DnsRecord::class, 'zone_id')->orderBy('name')->orderBy('type');
    }

    public function nameservers(): array
    {
        return ['ns1.'.$this->domain, 'ns2.'.$this->domain];
    }

    /**
     * Records in the payload format expected by the agent.
     */
    public function agentRecords(?array $override = null): array
    {
        $records = $override ?? $this->records()->get()->all();

        return array_map(fn ($r) => [
            'name' => $r instanceof DnsRecord ? $r->name : $r['name'],
            'type' => $r instanceof DnsRecord ? $r->type : $r['type'],
            'content' => $r instanceof DnsRecord ? $r->content : $r['content'],
            'ttl' => $r instanceof DnsRecord ? (int) $r->ttl : (int) ($r['ttl'] ?? 300),
            'priority' => $r instanceof DnsRecord ? $r->priority : ($r['priority'] ?? null),
        ], $records);
    }
}
