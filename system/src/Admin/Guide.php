<?php

declare(strict_types=1);

namespace Talea\Admin;

/**
 * Links from each part of the administration to its article in the guide on taleacms.com (2.4). The articles have the
 * same address in every language; the admin language picks the version (/guide, /cs/guide, /de/guide). The anchors
 * are the English headings – in another language the link simply opens the top of the article.
 */
final class Guide
{
    // TODO(HF-15): the project domain is not registered yet (docs/NAME-CHECK.md); only a link, no request is made
    public const string BASE = 'https://taleacms.com';

    /** Languages the guide is written in; other admin languages get the English one. */
    public const array LANGUAGES = ['en', 'cs', 'de'];

    /** module => article#anchor; '' is the Dashboard, 'account' is My account */
    public const array MODULES = [
        '' => 'first-steps#the-dashboard',
        'account' => 'claude-connect',
        'pages' => 'page-settings',
        'page_templates' => 'page-settings',
        'news' => 'news#writing',
        'categories' => 'news',
        'tags' => 'news',
        'collections' => 'collections',
        'facts' => 'company-details#business-facts',
        'business' => 'company-details', // 3.2: the Business details hub (formerly Business details)
        'status' => 'site-health', // 3.2: System status (formerly a Settings tab)
        'claude' => 'claude-connect', // 3.2: connecting Claude
        'blueprints' => 'industry-blueprints',
        'wizard' => 'industry-blueprints', // #31: the first-run wizard starts from a blueprint
        'connectors' => 'connections',
        'enquiries' => 'forms#enquiries',
        'forms' => 'forms',
        'bookings' => 'bookings',
        'reservations' => 'bookings',
        'requests' => 'claude-operator', // 2.15: requests to Claude; 3.2: the article that describes Ask Claude
        'subscribers' => 'newsletter',
        'newsletters' => 'newsletter#send-newsletters-from-talea',
        'media' => 'media',
        'appearance' => 'site-appearance',
        'parts' => 'site-parts',
        'menu' => 'menus',
        'components' => 'components',
        'popups' => 'popups',
        'users' => 'users-roles',
        'roles' => 'users-roles#custom-roles',
        'members' => 'users-roles#members',
        'stats' => 'statistics',
        'search_performance' => 'statistics',
        'experiments' => 'statistics#experiments',
        'seo' => 'seo#overview',
        'seo_titles' => 'seo#titles-and-descriptions',
        'redirects' => 'seo#redirects-and-404s',
        'short_links' => 'seo#redirects-and-404s',
        'missing_pages' => 'seo#redirects-and-404s',
        'audit' => 'seo#site-audit',
        'changelog' => 'backups-updates',
        'notebook' => 'claude-capabilities',
        'schedules' => 'claude-capabilities', // 2.17: scheduled runs – what a routine in Claude does on the site is described with its capabilities
        'transfer' => 'wordpress-import',
        'extensions' => 'extensions',
        'newsletter_settings' => 'newsletter',
        'addons' => 'addons',
        'fleet' => 'fleet-console',
        'sites' => 'sites',
        'owners' => 'sites',
    ];

    /** Settings tab => article#anchor */
    public const array SETTINGS = [
        'address' => 'sites',
        'general' => 'languages#how-language-versions-work',
        'company' => 'company-details',
        'seo' => 'seo#settings-seo-and-geo',
        'analytics' => 'statistics#settings-analytics',
        'cookies' => 'privacy-cookies',
        'enquiries' => 'forms#enquiries',
        'ai' => 'ai-assistant',
        'mail' => 'email',
        'reports' => 'email',
        'messages' => 'email',
        'webhooks' => 'forms#connecting-other-tools',
        'backups' => 'backups-updates',
        'console' => 'fleet-console#pair-a-site',
        'health' => 'site-health',
    ];

    /** The builder of a page, news item, collection template, site part, component or pop-up */
    public const array BUILDER = [
        'parts' => 'site-parts',
        'components' => 'components',
        'popups' => 'popups',
        'collections' => 'collection-lists',
    ];

    public static function url(string $article, string $language): string
    {
        return self::BASE . (in_array($language, self::LANGUAGES, true) && $language !== 'en' ? '/' . $language : '') . '/guide/' . $article;
    }

    /** The guide to the open screen, or null. $module '' = Dashboard, 'account' = My account. */
    public static function forScreen(string $module, string $action, string $tab, string $language): ?string
    {
        if ($action === 'builder') {
            return self::url(self::BUILDER[$module] ?? 'builder-basics', $language);
        }
        if ($module === 'settings') {
            return self::url(self::SETTINGS[$tab] ?? self::SETTINGS['general'], $language);
        }
        $article = self::MODULES[$module] ?? null;

        return $article === null ? null : self::url($article, $language);
    }
}
