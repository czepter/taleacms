<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Response;
use Talea\Core\Suppression;
use Talea\Core\SubscriberSites;

/**
 * News subscribers (the Newsletter extension): who subscribed with the Newsletter subscription element and whether they
 * confirmed the subscription. Newsletters go to them from the Newsletters module (Core\Mailing); confirmed addresses can
 * also go to a mailing service or be exported to CSV, with an unsubscribe link, for another tool.
 */
final class Subscribers extends Module
{
    public const string IDENT = 'subscribers';
    public const string EXTENSION = 'newsletter_signup';
    public const string NAME = 'Subscribers';
    public const string GROUP = 'E-mail';
    public const string ICON = 'newsletter_signup';
    public const string TABLE = 'subscribers';

    protected function actionList(): Response
    {
        $search = mb_substr($this->request->get('search'), 0, 100);
        $pageNumber = max(1, $this->request->getInt('page', 1));
        $whereParts = $search !== '' ? ' WHERE ' . $this->db->dialect()->likeInsensitive('email') : '';
        $params = $search !== '' ? ['%' . addcslashes($search, '%_\\') . '%'] : [];

        // multisite: "all sites" is one row per address over the sites' lists (Core\SubscriberSites), read-only; each site is handled on its own
        $sites = $this->request->get('sites') === 'all' ? Sites::inboxSites($this->app) : [];
        $all = $sites !== [];
        $list = $all ? SubscriberSites::list($this->db, $sites, $search, $pageNumber) : null;

        $service = \Talea\Core\Newsletter::isEnabled($this->app->settings()) ? $this->app->settings()->get('newsletter_service') : '';

        return $this->view('list', 'Subscribers', [
            'subscribers' => $list['rows'] ?? $this->withKept($this->db->all('SELECT * FROM {subscribers}' . $whereParts . ' ORDER BY subscriber_id DESC LIMIT 100 OFFSET ' . (($pageNumber - 1) * 100), $params)),
            'total' => $list['total'] ?? (int) $this->db->value('SELECT COUNT(*) FROM {subscribers}' . $whereParts, $params),
            'confirmed' => $list['confirmed'] ?? (int) $this->db->value('SELECT COUNT(*) FROM {subscribers} WHERE status = 1'),
            'service' => $service,
            'queue' => $this->db->one('SELECT SUM(CASE WHEN next_attempt_at IS NOT NULL THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN next_attempt_at IS NULL THEN 1 ELSE 0 END) AS failed FROM {subscription_queue}'
                // with no service connected only the removals from an earlier one still go out
                . ($service === '' ? " WHERE action LIKE 'remove:%'" : '')) ?? ['pending' => 0, 'failed' => 0],
            'search' => $search, 'pageNumber' => $pageNumber,
            'sites' => $all ? array_column($sites, null, 'site_id') : [], 'sitesFilter' => Sites::inboxFilter($this->app, $all),
        ]);
    }

    /**
     * An administrator puts an address back on the lists: the entry "unsubscribed" or "bounced" is lifted (the person asked to, or the mailbox works
     * again). "Erased" is never lifted, here or anywhere else: it is the proof that a person's data was erased, so an erased address never subscribes again
     * (the sign-up answers the same for every address, so nobody learns who was erased).
     */
    protected function actionLift(): Response
    {
        $o = $this->request->isPost() && $this->app->auth()->isAdmin() ? $this->db->one('SELECT email FROM {subscribers} WHERE subscriber_id = ?', [$this->idParam('subscriber_id')]) : null;
        $reason = $this->request->post('reason');
        if ($o === null || !in_array($reason, [Suppression::UNSUBSCRIBED, Suppression::BOUNCED], true)) {
            return $this->back();
        }
        if (Suppression::forget($this->db, (string) $o['email'], $reason) > 0) {
            \Talea\Admin\ChangeLog::write($this->app, 'subscribers', 'lift ' . $reason, '');
        }

        return $this->back('The address will receive newsletters again.');
    }

    protected function actionDelete(): Response
    {
        $o = $this->request->isPost() ? $this->db->one('SELECT email, status FROM {subscribers} WHERE subscriber_id = ?', [$this->idParam('subscriber_id')]) : null;
        if ($o !== null) {
            Suppression::add($this->db, (string) $o['email'], Suppression::UNSUBSCRIBED); // a restore of an older backup must not put them back on the list
            $this->db->delete('subscribers', ['subscriber_id' => $this->idParam('subscriber_id')]);
            if ((int) $o['status'] === 1) {
                \Talea\Core\Newsletter::enqueue($this->app, (string) $o['email'], 'remove'); // from the mailing service too
            }
        }

        return $this->back('The subscriber has been deleted.');
    }

    /** After connecting the service: all confirmed subscribers who are not in it yet go to the queue – and the first batch right away. */
    protected function actionSync(): Response
    {
        if (!$this->request->isPost() || !$this->app->auth()->isAdmin()) {
            return $this->back();
        }
        $count = \Talea\Core\Newsletter::enqueueAll($this->app);
        \Talea\Core\Newsletter::processQueue($this->app, 20);

        return $this->back(t('%d subscribers are going to the mailing service; the site sends the rest gradually in the background.', $count));
    }

    /** Retry failed transfers right away. */
    protected function actionRetry(): Response
    {
        if (!$this->request->isPost() || !$this->app->auth()->isAdmin()) {
            return $this->back();
        }
        \Talea\Core\Newsletter::retry($this->app);
        \Talea\Core\Newsletter::processQueue($this->app, 20);

        return $this->back('The failed transfers were tried again – see the result in the Service column.');
    }

    /** Rows per keyset-paginated batch when streaming CSV exports. */
    private const int CSV_CHUNK = 500;

    /** Confirmed subscribers to CSV (UTF-8 with BOM, semicolon) with an unsubscribe link. */
    protected function actionCsv(): Response
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, [t('Email'), t('Subscribed'), t('Confirmed'), t('Unsubscribe link'), t('Consent: wording'), t('Consent: page'), t('Consent: form')], ';', '"', '');
        $after = 0;
        do {
            $rows = $this->db->all(
                'SELECT subscriber_id, email, created_at, confirmed_at, token, language, consent_text, consent_page, consent_form FROM {subscribers} WHERE status = 1 AND subscriber_id > ? ORDER BY subscriber_id LIMIT ' . self::CSV_CHUNK,
                [$after],
            );
            foreach ($rows as $o) {
                $after = (int) $o['subscriber_id'];
                $row = array_map(fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
                    [(string) $o['email'], (string) $o['created_at'], (string) $o['confirmed_at'], \Talea\Front\Subscription::unsubscribeLink($this->app, (string) $o['token'], (string) $o['language']),
                        (string) $o['consent_text'], (string) $o['consent_page'], (string) $o['consent_form']]);
                fputcsv($f, $row, ';', '"', '');
            }
        } while (count($rows) === self::CSV_CHUNK);
        rewind($f);
        $csv = (string) stream_get_contents($f);
        fclose($f);
        \Talea\Admin\ChangeLog::write($this->app, 'subscribers', 'export CSV', '');

        return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="subscribers-' . date('Y-m-d') . '.csv"']);
    }

    /**
     * Each row with what the suppression list keeps about its address (`kept`: reason => date), so the list says why a confirmed subscriber gets no newsletter.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withKept(array $rows): array
    {
        $print = Suppression::fingerprinter($this->db);
        $kept = [];
        foreach (Suppression::REASONS as $reason) {
            foreach (Suppression::listed($this->db, $reason) as $fingerprint => $date) {
                $kept[$fingerprint][$reason] = $date;
            }
        }
        foreach ($rows as &$row) {
            $row['kept'] = $kept[(string) $print((string) $row['email'])] ?? [];
        }

        return $rows;
    }
}
