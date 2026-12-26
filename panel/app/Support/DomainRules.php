<?php

namespace App\Support;

use App\Models\Site;

class DomainRules
{
    public const REGEX = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/';

    public static function normalize(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim($domain, '/');

        return rtrim($domain, '.');
    }

    public static function isValid(string $domain): bool
    {
        return (bool) preg_match(self::REGEX, $domain);
    }

    /**
     * Hostnames that belong to the panel / server infrastructure and can not be used
     * as a website domain or alias.
     *
     * @return list<string>
     */
    public static function reservedHosts(): array
    {
        $panel = (string) config('dokypanel.panel_host');
        $host = (string) config('dokypanel.server_hostname');

        return array_values(array_unique(array_filter([
            $panel,
            'www.'.$panel,
            'mail.'.$host,
            'webmail.'.$host,
            'ns1.'.$host,
            'ns2.'.$host,
        ])));
    }

    public static function isReserved(string $domain): bool
    {
        return in_array($domain, self::reservedHosts(), true);
    }

    /**
     * True when the domain is already used as the primary domain or an alias of
     * another website.
     */
    public static function inUse(string $domain, ?int $ignoreSiteId = null): bool
    {
        $sites = Site::query()
            ->when($ignoreSiteId, fn ($q) => $q->where('id', '!=', $ignoreSiteId))
            ->get(['domain', 'aliases']);

        foreach ($sites as $site) {
            if ($site->domain === $domain) {
                return true;
            }
            if (in_array($domain, $site->aliases ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
