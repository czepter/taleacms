<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\App;
use Talea\Core\Extensions;
use Talea\Core\Response;
use Talea\Core\ShortLinks;

/**
 * The guard of the short-link domain (setting short_link_domain, Core\ShortLinks::domain), run by Kernel::handle() before the redirect
 * of other hosts and the page cache. There a short link is followed in one hop and every other address goes to the same one on
 * site_url, so nothing of the site is shown or cached under the short host. The probe, cron, Claude (/mcp, OAuth, .well-known) and
 * /_talea answer there like on any host; the administration has its own kernel.
 */
final class ShortLinkHost
{
    public function __construct(private readonly App $app, private readonly Endpoints $endpoints)
    {
    }

    /**
     * null = not the short host, or an address that answers on any host: the request goes on as usual.
     *
     * @param \Closure(): ?Response $hold the maintenance notice or the one of a running import: it comes first, nothing is followed then
     */
    public function handle(\Closure $hold): ?Response
    {
        $request = $this->app->request;
        $path = $request->requestedPath();
        if (!ShortLinks::onDomain($this->app) || preg_match('#^/(health|tasks|mcp|mcp/upload/[^/]+|oauth/.*|\.well-known/.*|_talea/.*)$#D', $path) === 1) {
            return null;
        }
        if (($held = $hold()) !== null) {
            return $held;
        }
        $headers = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];
        if (!in_array($request->serverValues()['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            return new Response("Not found\n", 404, ['Content-Type' => 'text/plain; charset=utf-8'] + $headers);
        }
        $site = rtrim($this->app->settings()->get('site_url'), '/');
        if (Extensions::isEnabled($this->app->settings(), 'short_links') && preg_match('#^/(?:[sS]/([A-Za-z0-9]{6})|([A-Za-z0-9][A-Za-z0-9-]{1,59}))$#D', $path, $m) === 1
            && ($followed = $this->endpoints->followShortLink($m[2] ?? 's/' . $m[1], $site)) !== null) {
            return $followed;
        }
        $uri = (string) ($request->serverValues()['REQUEST_URI'] ?? '/');

        return new Response('', 302, ['Location' => $site . (str_starts_with($uri, '/') ? $uri : '/')] + $headers);
    }
}
