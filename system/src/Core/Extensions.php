<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Built-in features (the admin screen "Features"; "extensions" in the code and the settings key) – optional parts of the
 * system that the administrator switches on and off.
 *
 * All of them are part of the package and are made in the Talea project. Code of other developers comes as add-ons
 * (Extension\Registry, 3.0) – not through this list. A disabled feature disappears from the administration menu and from
 * the site, the data stays.
 *
 * A feature that is new and switched on by default needs a migration that adds it to sites with a saved choice (0016);
 * one that is off by default needs a migration that switches it on where a site already uses it.
 */
final class Extensions
{
    /** key => [name, description, enabled by default] */
    public const array CATALOG = [
        'news' => ['News', 'News and blog: the /news listing with categories and tags, RSS, the News element in the builder and a link in the automatic menu.', true],
        'enquiries' => ['Forms and enquiries', 'The Form element in the builder and the Enquiries inbox: submitted enquiries are stored, arrive by e-mail and can be passed to a colleague or a CRM.', true],
        'newsletter_signup' => ['Newsletter', 'The Newsletter sign-up element in the builder: visitors enter an e-mail and confirm it by a link (double opt-in). Send them your latest news in an e-mail styled by the design system (through an SMTP server, while cron runs), pass confirmed subscribers to your mailing service (Brevo, MailerLite, Mailchimp, Ecomail, SmartEmailing, webhook), or export them to CSV.', false],
        'bookings' => ['Bookings', 'Online booking of appointments: the Booking element in the builder, services and people with their hours, reminders by e-mail and the Bookings list in the administration.', false],
        'reservations' => ['Table reservations', 'Table reservations for restaurants and bars: guests reserve seats in an area (dining room, terrace, bar) for a day and time, and the capacity of the area is never overbooked.', false],
        'stats' => ['Statistics', 'Your own cookie-free traffic analytics.', true],
        'redirects' => ['Redirects', '301 redirects from old addresses – essential after moving from another site.', true],
        'short_links' => ['Short links', 'Short addresses and QR codes for print, with campaign parameters that stay off the paper. A short link can be pointed at new content any time.', true],
        'languages' => ['Language versions of the site', 'A site in several languages: each further version (e.g. /cs/…) has its own pages, categories and news, a language switcher and hreflang tags. Pick the languages in Settings → General.', false],
        'assistant' => ['Writing assistant (your own key)', 'In the builder, new sections from a description and text rewrites; in news, headlines, intro, SEO description, tags, proofreading, image descriptions and translation. Needs your own Claude, OpenAI, Google or Mistral key (AI settings); text is sent only when you click an assistant button.', false],
        'members' => ['Member login', 'Visitor accounts without passwords: members sign in with a link sent by e-mail, belong to groups, and pages, collection items and news can be restricted to chosen groups. Gated content is never cached, indexed or searchable. Members are invited by you or sign up themselves (your choice). No payments.', false],
        'fleet' => ['Fleet console', 'Makes this installation the console of your other Talea sites: they report to it every hour, it shows all of them on one screen sorted by what needs attention, checks that they are up and decides when they install a new version – test sites first, the rest two days later. It never gets into the sites.', false],
        'notice_board' => ['Official notice board', 'The official notice board preset for municipalities and other offices: notices with posting and takedown dates, a permanent archive and an append-only audit trail (the list_notice_log tool). Applying the Municipality blueprint turns it on. Switching it off hides it but never deletes notices or their log.', false],
        'page_check' => ['Page check', 'A focus keyword, a score from 0 to 100 and a list of what to fix for every page, news item and collection item.', true],
        'claude' => ['AI connections', 'MCP server at /mcp: an AI tool builds pages in the builder with your account\'s permissions, edits the header, footer, collections and look, and writes news. Pages and news are saved as drafts that you publish, the menu and look go into the draft look; settings apply straight away. Everyone manages their own connections under AI connections and My account.', true],
    ];

    /** @return list<string> */
    public static function enabled(Settings $settings): array
    {
        return self::fromValue($settings->get('extensions'));
    }

    /**
     * The features a stored "extensions" value switches on: '' = the default set, '-' = none.
     *
     * @return list<string>
     */
    public static function fromValue(string $stored): array
    {
        if ($stored === '') {
            return array_keys(array_filter(self::CATALOG, fn (array $r): bool => $r[2]));
        }

        return array_values(array_intersect(explode(',', $stored), array_keys(self::CATALOG)));
    }

    public static function isEnabled(Settings $settings, string $key): bool
    {
        return $key === '' || in_array($key, self::enabled($settings), true);
    }

    /**
     * The features a site imported from an archive switches on (SiteImport): those the archive switched on, and those on by
     * default that the archive names neither on nor off – they are newer than the site it came from, so they keep their
     * default. An archive without an off list (exported before the list existed) names every feature.
     *
     * @return list<string>
     */
    public static function imported(string $on, mixed $off): array
    {
        $on = array_values(array_intersect(explode(',', $on), array_keys(self::CATALOG)));

        return is_string($off) ? array_values(array_unique([...$on, ...array_diff(self::fromValue(''), explode(',', $off))])) : $on;
    }

    /** @param list<string> $keys */
    public static function save(Settings $settings, array $keys): void
    {
        $keys = array_values(array_intersect($keys, array_keys(self::CATALOG)));
        // an empty string means "default state", so an empty selection is saved as "-"
        $settings->set('extensions', $keys === [] ? '-' : implode(',', $keys));
    }
}
