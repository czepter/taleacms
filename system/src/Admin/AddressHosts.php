<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Domains;
use Talea\Core\Request;
use Talea\Core\Sites;
use Talea\Core\SiteUrl;

/** Primary host name and host list data for the Address and visibility tab (both single-site and multisite). */
final class AddressHosts
{
    /**
     * @return array{
     *     multisite: bool,
     *     site: array<string, mixed>|null,
     *     host: string,
     *     dnsOnly: bool,
     *     locked: bool,
     *     siteUrl: string,
     *     primaryDomainHost: ?string,
     *     divergence: ?array{site_url: string, site_url_host: string, primary_host: string, primary_verified: bool},
     *     passkeyCount: int
     * }
     */
    public static function of(App $app, Db $db, Request $request): array
    {
        $multisite = Sites::enabled();
        $id = $multisite ? (int) ($app->site['site_id'] ?? 1) : 1;
        $site = null;
        if ($multisite) {
            foreach (Sites::overview($db, false) as $row) {
                if ((int) $row['site_id'] === $id) {
                    $site = $row;
                    break;
                }
            }
        }
        $siteUrl = $app->settings()->get('site_url');
        $primaryDomainHost = Sites::primaryDomainHost($db, $id);
        $oldHosts = array_values(array_filter([$primaryDomainHost ?? '', SiteUrl::hostOf($siteUrl)]));

        return [
            'multisite' => $multisite,
            'site' => $site,
            'host' => Sites::requestHost($request),
            'dnsOnly' => $multisite && Domains::dnsOnly($db),
            'locked' => SiteUrl::lockedForSite($db, $id),
            'siteUrl' => $siteUrl,
            'primaryDomainHost' => $primaryDomainHost,
            'divergence' => SiteUrl::divergence($db, $id),
            'passkeyCount' => SiteUrl::passkeyFallbacksForHosts($db, $oldHosts, ''),
        ];
    }
}
