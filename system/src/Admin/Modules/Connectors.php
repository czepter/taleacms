<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Connectors as Hub;
use Talea\Core\GoogleBusiness;
use Talea\Core\Response;

/**
 * Connections to outside services (2.13, Core\Connectors): for each service of the curated list its credentials (the
 * site's own OAuth app or an API token – never shown back), its settings, connecting and disconnecting, and the last
 * calls. Administrators only.
 */
final class Connectors extends Module
{
    public const string IDENT = 'connectors';
    public const string NAME = 'Integrations';
    public const string GROUP = 'Settings';
    public const string ICON = 'connections';
    public const bool ADMIN_ONLY = true;

    protected function actionList(): Response
    {
        $services = [];
        foreach (Hub::SERVICES as $class) {
            $services[$class::KEY] = ['class' => $class, 'row' => Hub::row($this->db, $class::KEY), 'config' => Hub::config($this->db, $class::KEY)];
        }

        // the Search Console properties loaded by the button (actionProperties) are shown once
        $properties = $this->app->session->get('connector_properties');
        $this->app->session->set('connector_properties', null);

        // a save the proof was missing for: the service's form shows what was typed (never the secret)
        $kept = $this->app->session->get('connector_form');
        $this->app->session->set('connector_form', null);
        if (is_array($kept) && isset($services[$kept['service'] ?? ''])) {
            $services[$kept['service']]['row'] = array_merge((array) $services[$kept['service']]['row'], ['client_id' => $kept['client_id'], 'account' => $kept['account']]) + ['secret' => null];
            $services[$kept['service']]['config'] = $kept['config'] + $services[$kept['service']]['config'];
        }

        return $this->view('list', 'Integrations', ['services' => $services, 'status' => array_column(Hub::status($this->db), null, 'service'), 'redirectUri' => Hub::redirectUri($this->app),
            'log' => $this->db->all('SELECT created_at, service, action, status, ok, ms, error FROM {connector_log} ORDER BY id DESC LIMIT 30'),
            'queue' => (int) $this->db->value('SELECT COUNT(*) FROM {connector_queue} WHERE next_attempt IS NOT NULL'),
            'properties' => is_array($properties) ? array_values(array_filter($properties, 'is_string')) : null,
            // the Business Profile section of Google (2.13, Core\GoogleBusiness): the locations to choose from, the chosen one, the last fetched rating
            'gbpLocations' => GoogleBusiness::knownLocations($this->app->settings()), 'gbpLocation' => GoogleBusiness::location($this->db), 'gbpSummary' => GoogleBusiness::summary($this->app->settings())]);
    }

    /** "Load my properties": the Search Console properties the connected Google account may read (Core\SearchData). */
    protected function actionProperties(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        try {
            $this->app->session->set('connector_properties', \Talea\Core\SearchData::properties($this->app));
        } catch (\RuntimeException $e) {
            return $this->back(t('The properties could not be loaded: %s', $e->getMessage()), '', [], 'error');
        }

        return $this->back();
    }

    /** One of the loaded properties becomes the Search Console property of the Google connection. */
    protected function actionProperty(): Response
    {
        $site = trim($this->request->post('site'));
        if (!$this->request->isPost() || $site === '' || preg_match('#^(sc-domain:[a-z0-9.-]+|https?://[^\s"<>]+)$#i', $site) !== 1) {
            return $this->back();
        }
        Hub::saveConfig($this->app, \Talea\Connectors\Google::KEY, ['search_console_site' => $site]);

        return $this->back(t('Search data will be loaded for %s.', $site));
    }

    /** "Load my locations": the Business Profile locations of the connected Google account, for the location select. */
    protected function actionGbpLocations(): Response
    {
        if (!$this->request->isPost() || !Hub::isConnected($this->db, \Talea\Connectors\Google::KEY)) {
            return $this->back();
        }
        [$locations, $error] = GoogleBusiness::loadLocations($this->app);
        if ($error !== null) {
            return $this->back(t('The locations could not be loaded: %s', $error), '', [], 'error');
        }

        return $this->back($locations === [] ? t('The Google account manages no Business Profile location.') : t('%d locations loaded – choose one and save.', count($locations)));
    }

    /** "Sync now": the hours go to the chosen location and the reviews come in, without waiting for the daily job. */
    protected function actionGbpSync(): Response
    {
        if (!$this->request->isPost() || !GoogleBusiness::ready($this->db)) {
            return $this->back();
        }
        GoogleBusiness::hoursChanged($this->app);
        $error = GoogleBusiness::pullReviews($this->app);
        Hub::processQueue($this->app);

        return $error === null ? $this->back('The hours were sent and the reviews fetched.') : $this->back(t('The reviews could not be fetched: %s', $error), '', [], 'error');
    }

    /** The credentials and settings of one service; an empty secret field keeps the stored secret. */
    protected function actionSave(): Response
    {
        $key = $this->request->post('service');
        if (!$this->request->isPost() || Hub::service($key) === null) {
            return $this->back();
        }
        $config = is_array($_POST['config'] ?? null) ? array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $_POST['config']) : [];
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            // credentials and settings decide where enquiries, hours and reviews go: a fresh proof first, the typed values stay in the form
            $this->app->session->set('connector_form', ['service' => $key, 'client_id' => $this->request->post('client_id'), 'account' => $this->request->post('account'), 'config' => $config]);

            return $this->back(t('Nothing was saved: %s', t($refusal)), '', [], 'error');
        }
        Hub::saveCredentials($this->app, $key, $this->request->post('client_id'), $this->request->post('secret'), $this->request->post('account'), $config);

        return $this->back('Saved.');
    }

    /** Starts the sign-in of an OAuth service: to the service, which sends the administrator back to the callback. */
    protected function actionConnect(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was connected: %s', t($refusal)), '', [], 'error'); // whoever signs in at the service receives the site's data
        }
        try {
            return Response::redirect(Hub::authorizeUrl($this->app, $this->request->post('service')));
        } catch (\DomainException $e) {
            return $this->back($e->getMessage(), '', [], 'error');
        }
    }

    protected function actionCallback(): Response
    {
        if ($this->request->get('error') !== '') {
            return $this->back(t('The sign-in was cancelled: %s', mb_substr($this->request->get('error'), 0, 80)), '', [], 'error');
        }
        try {
            $key = Hub::callback($this->app, $this->request->get('code'), $this->request->get('state'));
        } catch (\DomainException $e) {
            return $this->back($e->getMessage(), '', [], 'error');
        }

        return $this->back(t('%s is connected.', (string) (Hub::service($key))::NAME));
    }

    /** "Create the sheet" (2.13, Core\EnquirySheet): the Google spreadsheet the enquiries go to; its id is kept in the settings. */
    protected function actionSheet(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $error = \Talea\Core\EnquirySheet::create($this->app);

        return $error === '' ? $this->back('The sheet was created – tick “Enquiries to a sheet” and new enquiries will appear in it.') : $this->back($error, '', [], 'error');
    }

    protected function actionDisconnect(): Response
    {
        if ($this->request->isPost() && Hub::service($this->request->post('service')) !== null) {
            Hub::disconnect($this->app, $this->request->post('service'));

            return $this->back('Disconnected – the stored sign-in was deleted.');
        }

        return $this->back();
    }
}
