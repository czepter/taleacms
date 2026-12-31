<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Owners;
use Talea\Core\Passkey;
use Talea\Core\Response;
use Talea\Core\Sites;
use Talea\Core\Totp;

/**
 * Centralized multisite sign-in via the primary website (site 1's confirmed primary host), browser-bound site switches,
 * cross-owner operator handoffs, remote passkey confirmations (fresh proof on non-primary sites) and primary passkey
 * registration for non-primary sites.
 *
 * Security invariants:
 * - Every handoff token is bound to a confirmed target host from {site_domains} and to the initiating browser's
 *   first-party flow cookie (__Host-tl_auth_flow on HTTPS root, SameSite=Lax).
 * - Tokens travel exclusively in POST bodies and short-lived first-party SameSite=Lax cookies (never URLs, logs, Referer).
 * - Targets are resolved strictly from confirmed database rows, never from untrusted Host or X-Forwarded-* headers.
 * - Centralized sign-in for another site never creates a login session or remember cookie on the primary website.
 * - Proof tokens can only be claimed when the exact same user is already signed in on the target site.
 */
final class CentralAuth
{
    public function __construct(private readonly Kernel $kernel)
    {
    }

    /**
     * Redirects an unauthenticated top-level visit on a non-primary site to the primary website's central sign-in,
     * after setting the browser-binding flow cookie on this target host.
     */
    public function redirectToPrimary(): Response
    {
        $app = $this->kernel->app;
        $request = $app->request;
        $site = $app->site;
        $primaryHost = Sites::primaryLoginHost($app->db());
        if ($site === null || $primaryHost === null) {
            return Response::redirect($app->url('admin.php?action=local'), 303);
        }
        $flowSecret = Sites::issueFlowCookie($app->session, $request);
        $flowHash = Sites::flowHash($flowSecret);
        $to = $this->currentLanding();
        $primaryOrigin = Sites::confirmedOrigin($app->db(), 1, $primaryHost);
        $query = ['target' => (string) $site['public_id'], 'host' => (string) $site['host'], 'flow' => $flowHash];
        if ($to !== null) {
            $query['to'] = $to;
        }

        return Response::redirect($primaryOrigin . $request->basePath() . '/admin?' . http_build_query($query), 303)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * Reads and validates central sign-in parameters on the primary website.
     * Returns null when no central sign-in was requested, 'invalid' when parameters were present but invalid/unconfirmed,
     * or the validated target array.
     *
     * @return array{site_id: int, public_id: string, name: string, prefix: string, host: string, origin: string, flow: string, to: ?string, local_url: string}|string|null
     */
    public function centralTarget(): array|string|null
    {
        $app = $this->kernel->app;
        $request = $app->request;
        $targetId = $request->isPost() ? ($request->post('central_target') ?: $request->get('target')) : $request->get('target');
        $flow = $request->isPost() ? ($request->post('central_flow') ?: $request->get('flow')) : $request->get('flow');
        $host = $request->isPost() ? ($request->post('central_host') ?: $request->get('host')) : $request->get('host');
        $toRaw = $request->isPost() ? ($request->post('central_to') ?: $request->get('to')) : $request->get('to');
        if ($targetId === '' && $flow === '') {
            return null;
        }
        if (!Sites::enabled() || !Sites::isPrimaryLoginHost($app)) {
            return 'invalid';
        }
        if (preg_match('/^[a-f0-9]{64}$/', $flow) !== 1) {
            return 'invalid';
        }
        $resolved = Sites::resolveTargetSite($app->db(), $targetId, $host);
        if ($resolved === null) {
            return 'invalid';
        }
        $origin = Sites::confirmedOrigin($app->db(), $resolved['site_id'], $resolved['host']);

        return $resolved + [
            'origin' => $origin,
            'flow' => $flow,
            'to' => Sites::landing($toRaw),
            'local_url' => $origin . $request->basePath() . '/admin/local',
        ];
    }

    /** Renders a 400 error page for an invalid central sign-in / handoff request without redirecting anywhere. */
    public function invalidRequest(?string $message = null): Response
    {
        $app = $this->kernel->app;

        return Response::html($app->view->render('admin/bare', [
            'app' => $app,
            'heading' => t('Invalid sign-in request'),
            'content' => '<p class="notice notice-error" role="alert">' . e(t($message ?? 'The sign-in request is invalid or has expired. Start signing in again on the website you want to open.')) . '</p>',
        ]), 400)->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * Pre-existing primary session: never auto-hands off on GET. Shows a clear confirmation screen requiring an explicit
     * CSRF-protected POST before issuing the handoff token; the primary session itself stays untouched.
     *
     * @param array{site_id: int, public_id: string, name: string, prefix: string, host: string, origin: string, flow: string, to: ?string, local_url: string} $target
     */
    public function handleSignedInConfirm(array $target): Response
    {
        $app = $this->kernel->app;
        $user = (array) $app->auth()->user();
        $allowed = Sites::allows($app->db(), $user, $target['site_id']);
        $needsPasskey = $allowed && $app->auth()->passkeyOnly($user, $target['site_id']) && !$app->auth()->hasPasskeyFactor();
        $error = null;
        if ($app->request->isPost()) {
            if (!$allowed) {
                return $this->invalidRequest('You have no access to this site.');
            }
            if ($app->request->post('central_confirm') === '1') {
                if ($needsPasskey && ($refusal = $app->auth()->confirmPasskeyOrBackup($app->request)) !== null) {
                    $error = t($refusal);
                } else {
                    $factor = $app->auth()->passkeyFactorKind() ?? $app->auth()->sessionFactor();
                    $freshProof = $app->auth()->ownFreshSeconds() > 0 ? $app->auth()->passkeyFactorKind() : null;
                    $token = Sites::handoffToken(
                        $app->db(),
                        (int) $user['user_id'],
                        $target['site_id'],
                        $target['host'],
                        $target['flow'],
                        Antispam::visitorKey($app->request, $app->settings()),
                        'login',
                        $app->auth()->rememberGrant(),
                        $freshProof,
                        $target['to'],
                        $factor !== null ? ['auth_factor' => $factor] : null,
                    );

                    return $this->handoffPostResponse($target['origin'], $target['name'], $token);
                }
            }
        }

        return Response::html($app->view->render('admin/bare', [
            'app' => $app,
            'heading' => t('Sign in to %s', $target['name']),
            'content' => $app->view->render('admin/central_confirm', [
                'app' => $app,
                'csrf' => $app->session->csrfField(),
                'user' => $user,
                'target' => $target,
                'allowed' => $allowed,
                'needsPasskey' => $needsPasskey,
                'hasLocalKey' => $app->auth()->localKeys((int) $user['user_id']) !== [],
                'error' => $error,
            ]),
        ]), !$allowed || $error !== null ? 403 : 200)->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * Finishes a centralized credential sign-in on the primary website: destroys the temporary unauthenticated session
     * (leaving zero session or remember cookie on the primary website), mints the one-time browser-bound handoff token
     * and returns the auto-submitting POST page to the target site.
     *
     * @param array{site_id: int, public_id: string, name: string, prefix: string, host: string, origin: string, flow: string, to: ?string, local_url: string} $target
     * @param array{user_id: int, remember: ?string, proof_kind: string} $authResult
     */
    public function completeCentralLogin(array $target, array $authResult): Response
    {
        $app = $this->kernel->app;
        $token = Sites::handoffToken(
            $app->db(),
            $authResult['user_id'],
            $target['site_id'],
            $target['host'],
            $target['flow'],
            Antispam::visitorKey($app->request, $app->settings()),
            'login',
            $authResult['remember'],
            $authResult['proof_kind'],
            $target['to'],
        );
        // no new session and no remember cookie may remain on the primary website
        $app->session->destroy();
        $app->session->cookie(\Talea\Core\Session::COOKIE, '', time() - 86400);

        return $this->handoffPostResponse($target['origin'], $target['name'], $token);
    }

    /**
     * Same as completeCentralLogin() for passkey AJAX sign-in (step=key): destroys the temporary primary session, mints
     * the handoff token and returns JSON instructing image/passkeys.js to POST the token to the target site.
     *
     * @param array{site_id: int, public_id: string, name: string, prefix: string, host: string, origin: string, flow: string, to: ?string, local_url: string} $target
     * @param array{user_id: int, remember: ?string, proof_kind: string} $authResult
     */
    public function completeCentralPasskeyJson(array $target, array $authResult): Response
    {
        $app = $this->kernel->app;
        $token = Sites::handoffToken(
            $app->db(),
            $authResult['user_id'],
            $target['site_id'],
            $target['host'],
            $target['flow'],
            Antispam::visitorKey($app->request, $app->settings()),
            'login',
            $authResult['remember'],
            $authResult['proof_kind'],
            $target['to'],
        );
        $app->session->destroy();
        $app->session->cookie(\Talea\Core\Session::COOKIE, '', time() - 86400);

        return Response::json([
            'ok' => true,
            'handoff_action' => $target['origin'] . $app->request->basePath() . '/admin/handoff',
            'handoff_token' => $token,
        ])->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Renders the minimal auto-submitting POST form that carries the one-time token strictly in the POST body. */
    public function handoffPostResponse(string $targetOrigin, string $targetName, string $token, string $endpoint = '/admin/handoff'): Response
    {
        $app = $this->kernel->app;
        $action = $targetOrigin . $app->request->basePath() . $endpoint;

        return Response::html($app->view->render('admin/handoff_post', [
            'app' => $app,
            'action' => $action,
            'token' => $token,
            'targetName' => $targetName,
        ]))
            ->withHeader('X-Talea-Form-Action', $targetOrigin)
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store, private');
    }

    /**
     * Handles all /admin/handoff requests:
     * 1. POST with token: validates pending existence without redeeming, sets short-lived SameSite=Lax claim cookie, 303 to GET /admin/handoff.
     * 2. GET ?start=<nonce>&from=<site>[&operator=1]: target-site first step of site-switcher / operator handoff -> sets flow cookie, bounces back.
     * 3. GET ?finish=<nonce>&flow=<hash>[&operator=1]: source-site step of site-switcher / operator handoff -> verifies session intent, auto-POSTs token.
     * 4. GET (same-origin after POST): verifies claim cookie + flow cookie atomically, signs in or records proof.
     */
    public function handleHandoff(): Response
    {
        $app = $this->kernel->app;
        $request = $app->request;
        if (!Sites::enabled() || $app->site === null) {
            return Response::redirect($app->url('admin.php'), 303);
        }

        // Step 1: cross-site POST carries the token strictly in the POST body (never URL/logs/Referer)
        if ($request->isPost()) {
            $token = $request->post('token');
            if (Sites::handoffPending($app->db(), $token, (int) $app->site['site_id'], (string) $app->site['host'], ['login', 'switch', 'proof'])) {
                Sites::setClaimCookie($app->session, $request, $token);
            }

            return Response::redirect($app->url('admin.php?action=handoff'), 303)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        // Step 2: target-side start of browser-bound site switcher or cross-owner operator handoff
        if ($request->get('start') !== '') {
            return $this->handleSwitchStart();
        }

        // Step 3: source-side completion of browser-bound site switcher or cross-owner operator handoff
        if ($request->get('finish') !== '') {
            return $this->handleSwitchFinish();
        }

        // Step 4: same-origin GET claiming tl_handoff_claim + tl_auth_flow together
        $token = Sites::readClaimCookie($request);
        $flowSecret = Sites::readFlowCookie($request);
        Sites::clearClaimCookie($app->session, $request);
        if ($token === '' || $flowSecret === '') {
            return $this->failedHandoff();
        }
        $currentUserId = $app->auth()->id() ?: null;
        $claimed = Sites::claimHandoff(
            $app->db(),
            $token,
            (int) $app->site['site_id'],
            (string) $app->site['host'],
            $flowSecret,
            Antispam::visitorKey($request, $app->settings()),
            $currentUserId,
            ['login', 'switch', 'proof'],
        );
        if ($claimed === null) {
            return $this->failedHandoff();
        }
        Sites::clearFlowCookie($app->session, $request);

        if ($claimed['purpose'] === 'proof') {
            if (!$app->auth()->recordRemoteProof((string) ($claimed['proof_kind'] ?? 'passkey'), $claimed['user_id'])) {
                return $this->invalidRequest('The confirmation does not belong to the signed-in account.');
            }

            return Response::html($app->view->render('admin/bare', [
                'app' => $app,
                'heading' => t('Confirmed'),
                'content' => $app->view->render('admin/proof_done', ['app' => $app]),
            ]))->withHeader('Referrer-Policy', 'no-referrer');
        }

        $authFactor = is_string($claimed['context']['auth_factor'] ?? null) ? $claimed['context']['auth_factor'] : null;
        if (!$app->auth()->signInFromHandoff($claimed['user_id'], $claimed['remember'], $claimed['proof_kind'], $claimed['purpose'] === 'switch', $authFactor)) {
            return $this->invalidRequest('You have no access to this site.');
        }
        ChangeLog::write($app, 'signed_in', 'login', $claimed['purpose'] === 'switch' ? 'handoff' : 'central');

        $dest = match (true) {
            $claimed['landing'] !== null => $app->url('admin.php?' . $claimed['landing']),
            is_array($app->session->get('pending_oauth')) => $app->url('admin.php?action=oauth'),
            default => $app->url('admin.php'),
        };

        return Response::redirect($dest, 303)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Target site sets its browser-binding flow cookie and bounces back to the confirmed source host. */
    private function handleSwitchStart(): Response
    {
        $app = $this->kernel->app;
        $request = $app->request;
        $nonce = $request->get('start');
        $fromId = $request->get('from');
        $fromHost = $request->get('from_host');
        $isOperator = $request->get('operator') === '1';
        $purpose = $request->get('purpose');
        if (preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1 || $fromId === '' || !in_array($purpose, ['', 'passkey_setup', 'proof_start'], true)) {
            return $this->invalidRequest();
        }
        if ($purpose !== '' && ($isOperator || !Sites::isPrimaryLoginHost($app))) {
            return $this->invalidRequest();
        }
        if ($isOperator) {
            if (!Owners::enabled()) {
                return $this->invalidRequest();
            }
            $sourceDb = $app->db()->forOwner($app->db()->installPrefix);
        } else {
            $sourceDb = $app->db();
        }
        $source = Sites::resolveTargetSite($sourceDb, $fromId, $fromHost);
        if ($source === null) {
            return $this->invalidRequest();
        }
        $flowSecret = Sites::issueFlowCookie($app->session, $request);
        $flowHash = Sites::flowHash($flowSecret);
        $sourceOrigin = Sites::confirmedOrigin($sourceDb, $source['site_id'], $source['host']);
        $query = ['finish' => $nonce, 'flow' => $flowHash]
            + ($isOperator ? ['operator' => '1'] : [])
            + ($purpose !== '' ? ['purpose' => $purpose] : []);

        return Response::redirect($sourceOrigin . $request->basePath() . '/admin/handoff?' . http_build_query($query), 303)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Source site verifies the session intent created by the CSRF-protected POST and auto-POSTs the one-time token. */
    private function handleSwitchFinish(): Response
    {
        $app = $this->kernel->app;
        $request = $app->request;
        $nonce = $request->get('finish');
        $flowHash = $request->get('flow');
        $isOperator = $request->get('operator') === '1';
        $purpose = $request->get('purpose');
        $user = $app->auth()->user();
        if ($user === null || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1 || preg_match('/^[a-f0-9]{64}$/', $flowHash) !== 1 || !in_array($purpose, ['', 'passkey_setup', 'proof_start'], true)) {
            return $this->invalidRequest();
        }
        if ($purpose === 'passkey_setup') {
            $intent = $app->session->get('passkey_setup_intent');
            $app->session->remove('passkey_setup_intent');
            $primaryHost = Sites::primaryLoginHost($app->db());
            if (!is_array($intent)
                || !hash_equals((string) ($intent['nonce'] ?? ''), $nonce)
                || (int) ($intent['user_id'] ?? 0) !== (int) $user['user_id']
                || time() > (int) ($intent['expires'] ?? 0)
                || $primaryHost === null
                || $app->site === null
                || Sites::isPrimaryLoginHost($app)
            ) {
                return $this->invalidRequest();
            }
            try {
                $token = Sites::handoffToken(
                    $app->db(),
                    (int) $user['user_id'],
                    1,
                    $primaryHost,
                    $flowHash,
                    Antispam::visitorKey($request, $app->settings()),
                    'passkey_setup',
                    null,
                    null,
                    null,
                    [
                        'origin_site_id' => (int) $app->site['site_id'],
                        'origin_public_id' => (string) $app->site['public_id'],
                        'origin_host' => (string) $app->site['host'],
                        'device_name' => (string) ($intent['name'] ?? ''),
                    ],
                );
            } catch (\DomainException) {
                return $this->invalidRequest();
            }
            $primaryOrigin = Sites::confirmedOrigin($app->db(), 1, $primaryHost);

            return $this->handoffPostResponse($primaryOrigin, $primaryHost, $token, '/admin/passkey_setup');
        }
        if ($purpose === 'proof_start') {
            $intent = $app->session->get('remote_proof_intent');
            $app->session->remove('remote_proof_intent');
            $primaryHost = Sites::primaryLoginHost($app->db());
            if (!is_array($intent)
                || !hash_equals((string) ($intent['nonce'] ?? ''), $nonce)
                || (int) ($intent['user_id'] ?? 0) !== (int) $user['user_id']
                || time() > (int) ($intent['expires'] ?? 0)
                || $primaryHost === null
                || $app->site === null
                || Sites::isPrimaryLoginHost($app)
            ) {
                return $this->invalidRequest();
            }
            try {
                $token = Sites::handoffToken(
                    $app->db(),
                    (int) $user['user_id'],
                    1,
                    $primaryHost,
                    $flowHash,
                    Antispam::visitorKey($request, $app->settings()),
                    'proof_start',
                    null,
                    null,
                    null,
                    [
                        'origin_site_id' => (int) $app->site['site_id'],
                        'origin_public_id' => (string) $app->site['public_id'],
                        'origin_host' => (string) $app->site['host'],
                        'target_flow_hash' => (string) ($intent['target_flow_hash'] ?? ''),
                    ],
                );
            } catch (\DomainException) {
                return $this->invalidRequest();
            }
            $primaryOrigin = Sites::confirmedOrigin($app->db(), 1, $primaryHost);

            return $this->handoffPostResponse($primaryOrigin, $primaryHost, $token, '/admin/proof');
        }
        if ($isOperator) {
            $intent = $app->session->get('operator_switch_intent');
            $app->session->remove('operator_switch_intent');
            if (!is_array($intent) || !hash_equals((string) ($intent['nonce'] ?? ''), $nonce) || time() > (int) ($intent['expires'] ?? 0)) {
                return $this->invalidRequest();
            }
            $result = Owners::handoff($app->db(), $user, (string) $intent['owner_id'], (string) $intent['site_id'], Antispam::visitorKey($request, $app->settings()), $flowHash);
            if (is_string($result)) {
                $app->session->flash('error', $result);

                return Response::redirect($app->url('admin.php?module=owners&action=edit&id=' . rawurlencode((string) $intent['owner_id'])), 303);
            }
            [$token, , $origin, $siteName] = $result;
            ChangeLog::write($app, 'owners', 'open', (string) ($intent['owner_name'] ?? ''));

            return $this->handoffPostResponse($origin, $siteName, $token);
        }

        if (!$app->auth()->isAdmin()) {
            return $this->invalidRequest();
        }
        $intent = $app->session->get('switch_intent');
        $app->session->remove('switch_intent');
        if (!is_array($intent) || !hash_equals((string) ($intent['nonce'] ?? ''), $nonce) || time() > (int) ($intent['expires'] ?? 0)) {
            return $this->invalidRequest();
        }
        $origin = Sites::confirmedOrigin($app->db(), (int) $intent['site_id'], (string) $intent['target_host']);
        if ($app->auth()->passkeyOnly($user, (int) $intent['site_id']) && !$app->auth()->hasPasskeyFactor()) {
            $toParam = $intent['to'] !== null ? '?' . http_build_query(['to' => (string) $intent['to']]) : '';

            return Response::redirect($origin . $request->basePath() . '/admin' . $toParam, 303)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }
        $factor = $app->auth()->passkeyFactorKind() ?? $app->auth()->sessionFactor();
        $freshProof = $app->auth()->ownFreshSeconds() > 0 ? $app->auth()->passkeyFactorKind() : null;
        try {
            $token = Sites::handoffToken(
                $app->db(),
                (int) $user['user_id'],
                (int) $intent['site_id'],
                (string) $intent['target_host'],
                $flowHash,
                Antispam::visitorKey($request, $app->settings()),
                'switch',
                $app->auth()->rememberGrant(),
                $freshProof,
                $intent['to'] !== null ? (string) $intent['to'] : null,
                $factor !== null ? ['auth_factor' => $factor] : null,
            );
        } catch (\DomainException $e) {
            $app->session->flash('error', $e->getMessage());

            return Response::redirect($app->url('admin.php?module=sites'), 303);
        }

        return $this->handoffPostResponse($origin, (string) ($intent['site_name'] ?? $intent['target_host']), $token);
    }

    /** Shown when a handoff claim fails (expired, wrong browser/cookie, replayed): never loops back automatically. */
    private function failedHandoff(): Response
    {
        $app = $this->kernel->app;

        return Response::html($app->view->render('admin/bare', [
            'app' => $app,
            'heading' => t('Sign-in could not be completed'),
            'content' => '<p class="notice notice-error" role="alert">' . e(t('The sign-in handoff expired or belongs to another browser. Try signing in again.')) . '</p>'
                . '<p class="buttons"><a class="btn" href="' . e($app->url('admin.php')) . '">' . e(t('Sign in again')) . '</a> '
                . '<a class="navigation" href="' . e($app->url('admin.php?action=local')) . '">' . e(t('Local sign-in')) . '</a></p>',
        ]), 400)->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Shown after signing out on a non-primary site so the browser does not immediately redirect back to the primary site. */
    public function signedOutPage(): Response
    {
        $app = $this->kernel->app;

        return Response::html($app->view->render('admin/bare', [
            'app' => $app,
            'heading' => t('Signed out'),
            'content' => $app->view->render('admin/signed_out', [
                'app' => $app,
                'primaryHost' => Sites::primaryLoginHost($app->db()),
            ]),
        ]))->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * Non-primary site (signed-in): starts a remote passkey confirmation on the primary website by setting this host's
     * browser-binding flow cookie (for the return proof token), storing a short-lived session intent and returning the
     * opaque primary handoff start URL (no bearer token or signature in any URL).
     */
    public function startRemoteProof(): Response
    {
        $app = $this->kernel->app;
        $user = $app->auth()->user();
        $primaryHost = Sites::primaryLoginHost($app->db());
        if ($user === null || !Sites::enabled() || Sites::isPrimaryLoginHost($app) || $app->site === null || $primaryHost === null) {
            return Response::json(['error' => t('Remote passkey confirmation is not available on this site.')], 400);
        }
        if ($app->auth()->primaryKeys((int) $user['user_id']) === []) {
            return Response::json(['error' => t('This account has no passkey on the primary website.')], 400);
        }
        $targetFlowSecret = Sites::issueFlowCookie($app->session, $app->request);
        $nonce = bin2hex(random_bytes(16));
        $app->session->set('remote_proof_intent', [
            'nonce' => $nonce,
            'user_id' => (int) $user['user_id'],
            'target_flow_hash' => Sites::flowHash($targetFlowSecret),
            'expires' => time() + 120,
        ]);
        $primaryOrigin = Sites::confirmedOrigin($app->db(), 1, $primaryHost);
        $query = [
            'start' => $nonce,
            'from' => (string) $app->site['public_id'],
            'from_host' => (string) $app->site['host'],
            'purpose' => 'proof_start',
        ];

        return Response::json([
            'url' => $primaryOrigin . $app->request->basePath() . '/admin/handoff?' . http_build_query($query),
        ]);
    }

    /**
     * Primary website: handles remote passkey confirmation delivered strictly via a one-time, browser- and network-bound
     * POST handoff token (never a bearer URL), without creating any login session on the primary website.
     */
    public function handlePrimaryProof(): Response
    {
        $app = $this->kernel->app;
        $r = $app->request;
        $db = $app->db();
        $primaryHost = Sites::enabled() ? Sites::primaryLoginHost($db) : null;
        if (!Sites::enabled() || !Sites::isPrimaryLoginHost($app) || $primaryHost === null) {
            return $r->isPost() && $r->post('step') !== '' ? Response::json(['error' => t('The confirmation request is not valid.')], 400) : $this->invalidRequest();
        }

        // Step 1: cross-site POST carries the one-time proof_start token strictly in the POST body
        if ($r->isPost() && $r->post('step') === '' && $r->post('token') !== '') {
            $token = $r->post('token');
            if (Sites::handoffPending($db, $token, 1, $primaryHost, ['proof_start'])) {
                Sites::setClaimCookie($app->session, $r, $token);
            }

            return Response::redirect($app->url('admin.php?action=proof'), 303)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        $address = Antispam::visitorKey($r, $app->settings());
        $flowSecret = Sites::readFlowCookie($r);

        // Step 2: same-origin GET validates claim cookie (or active session token) against flow cookie & network
        if (!$r->isPost()) {
            $claimToken = Sites::readClaimCookie($r);
            Sites::clearClaimCookie($app->session, $r);
            $token = $claimToken !== '' ? $claimToken : (string) $app->session->get('central_proof_token', '');
            $pending = Sites::pendingCeremonyHandoff($db, $token, $primaryHost, $flowSecret, $address, 'proof_start');
            if ($pending === null) {
                $app->session->remove('central_proof_token');

                return $this->invalidRequest('The confirmation request has expired. Close this window and try again.');
            }
            $app->session->set('central_proof_token', $token);
            $user = $pending['user'];
            $target = $pending['target'];
            $this->useAccountLanguage($user, $target);
            $targetOrigin = Sites::confirmedOrigin($db, $target['site_id'], $target['host']);
            $accountLabel = (string) ($user['name'] !== '' ? $user['name'] . ' (' . $user['username'] . ')' : $user['username']);

            return Response::html($app->view->render('admin/bare', [
                'app' => $app,
                'heading' => t('Confirm with your passkey'),
                'content' => $app->view->render('admin/proof_central', [
                    'app' => $app,
                    'csrf' => $app->session->csrfField(),
                    'target' => $target,
                    'accountLabel' => $accountLabel,
                ]),
            ]))
                ->withHeader('X-Talea-Form-Action', $targetOrigin)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        // Step 3 & 4: CSRF-protected AJAX steps bound to the active ceremony token, primary flow cookie and network
        $token = (string) $app->session->get('central_proof_token', '');
        $pending = Sites::pendingCeremonyHandoff($db, $token, $primaryHost, $flowSecret, $address, 'proof_start');
        if ($pending === null) {
            $app->session->remove('central_proof_token');

            return Response::json(['error' => t('The confirmation request has expired. Close this window and try again.')], 400);
        }
        $user = $pending['user'];
        $target = $pending['target'];
        $this->useAccountLanguage($user, $target);
        $targetFlowHash = (string) ($pending['context']['target_flow_hash'] ?? '');
        $primaryOrigin = Sites::confirmedOrigin($db, 1, $primaryHost);
        $targetOrigin = Sites::confirmedOrigin($db, $target['site_id'], $target['host']);

        if ($r->post('step') === 'options') {
            $options = $app->auth()->remoteProofChallenge((int) $user['user_id'], $primaryOrigin);

            return Response::json($options ?? ['error' => t('This account has no passkey on the primary website.')], $options === null ? 400 : 200);
        }
        if ($r->post('step') === 'verify') {
            $error = $app->auth()->verifyRemoteProof((int) $user['user_id'], (array) json_decode((string) ($_POST['answer'] ?? ''), true), $primaryOrigin, $address);
            if ($error !== null) {
                return Response::json(['error' => t($error)], 401);
            }
            // Atomically consume the one-time proof_start token before minting the return proof token
            $claimed = Sites::claimHandoff($db, $token, 1, $primaryHost, $flowSecret, $address, null, ['proof_start']);
            $app->session->remove('central_proof_token');
            Sites::clearFlowCookie($app->session, $r);
            if ($claimed === null || preg_match('/^[a-f0-9]{64}$/', $targetFlowHash) !== 1) {
                return Response::json(['error' => t('The confirmation request has expired. Close this window and try again.')], 400);
            }
            $returnToken = Sites::handoffToken(
                $db,
                (int) $user['user_id'],
                $target['site_id'],
                $target['host'],
                $targetFlowHash,
                $address,
                'proof',
                null,
                'passkey',
            );
            if ($app->auth()->user() === null) {
                $app->session->destroy();
                $app->session->cookie(\Talea\Core\Session::COOKIE, '', time() - 86400);
            }

            return Response::json([
                'ok' => true,
                'handoff_action' => $targetOrigin . $r->basePath() . '/admin/handoff',
                'handoff_token' => $returnToken,
            ])->withHeader('Referrer-Policy', 'no-referrer');
        }

        return Response::json(['error' => t('Invalid request')], 400);
    }

    /**
     * Primary website: focused passkey registration started from a non-primary site's My account screen, authorized
     * strictly via a single-use, browser- and network-bound POST handoff token (consumed atomically on save, never a
     * reusable bearer URL). Works even for site-restricted users without access to site 1.
     */
    public function handlePrimaryPasskeySetup(): Response
    {
        $app = $this->kernel->app;
        $r = $app->request;
        $db = $app->db();
        $primaryHost = Sites::enabled() ? Sites::primaryLoginHost($db) : null;
        if (!Sites::enabled() || !Sites::isPrimaryLoginHost($app) || $primaryHost === null) {
            return $r->isPost() && $r->post('step') !== '' ? Response::json(['error' => t('The request is not valid.')], 400) : $this->invalidRequest();
        }

        // Step 1: cross-site POST carries the one-time passkey_setup token strictly in the POST body
        if ($r->isPost() && $r->post('step') === '' && $r->post('token') !== '') {
            $token = $r->post('token');
            if (Sites::handoffPending($db, $token, 1, $primaryHost, ['passkey_setup'])) {
                Sites::setClaimCookie($app->session, $r, $token);
            }

            return Response::redirect($app->url('admin.php?action=passkey_setup'), 303)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        $address = Antispam::visitorKey($r, $app->settings());
        $flowSecret = Sites::readFlowCookie($r);

        // Step 2: same-origin GET validates claim cookie (or active session token) against flow cookie & network
        if (!$r->isPost()) {
            $claimToken = Sites::readClaimCookie($r);
            Sites::clearClaimCookie($app->session, $r);
            $token = $claimToken !== '' ? $claimToken : (string) $app->session->get('central_passkey_setup_token', '');
            $pending = Sites::pendingCeremonyHandoff($db, $token, $primaryHost, $flowSecret, $address, 'passkey_setup');
            if ($pending === null) {
                $app->session->remove('central_passkey_setup_token');

                return $this->invalidRequest('The request has expired. Start again from My account.');
            }
            $app->session->set('central_passkey_setup_token', $token);
            $user = $pending['user'];
            $target = $pending['target'];
            $this->useAccountLanguage($user, $target);
            $targetOrigin = Sites::confirmedOrigin($db, $target['site_id'], $target['host']);
            $returnUrl = $targetOrigin . $r->basePath() . '/admin/account?tab=sign-in';
            $accountLabel = (string) ($user['name'] !== '' ? $user['name'] . ' (' . $user['username'] . ')' : $user['username']);

            return Response::html($app->view->render('admin/bare', [
                'app' => $app,
                'heading' => t('Add a passkey'),
                'content' => $app->view->render('admin/passkey_setup', [
                    'app' => $app,
                    'csrf' => $app->session->csrfField(),
                    'target' => $target,
                    'accountLabel' => $accountLabel,
                    'deviceName' => (string) ($pending['context']['device_name'] ?? ''),
                    'primaryHost' => $primaryHost,
                    'returnUrl' => $returnUrl,
                ]),
            ]))
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        // Step 3 & 4: CSRF-protected AJAX steps bound to the active ceremony token, primary flow cookie and network
        $token = (string) $app->session->get('central_passkey_setup_token', '');
        $pending = Sites::pendingCeremonyHandoff($db, $token, $primaryHost, $flowSecret, $address, 'passkey_setup');
        if ($pending === null) {
            $app->session->remove('central_passkey_setup_token');

            return Response::json(['error' => t('The request has expired. Start again from My account.')], 400);
        }
        $user = $pending['user'];
        $target = $pending['target'];
        $this->useAccountLanguage($user, $target);
        $primaryOrigin = Sites::confirmedOrigin($db, 1, $primaryHost);
        $targetOrigin = Sites::confirmedOrigin($db, $target['site_id'], $target['host']);
        $returnUrl = $targetOrigin . $r->basePath() . '/admin/account?tab=sign-in';

        if ($r->post('step') === 'options') {
            $challenge = Passkey::challenge();
            $app->session->set('central_passkey_reg', ['challenge' => $challenge, 'user_id' => (int) $user['user_id'], 'time' => time()]);

            return Response::json(Passkey::registrationOptions(
                $challenge,
                Passkey::rpId($primaryOrigin),
                $app->settings()->get('site_name'),
                Passkey::b64(substr(hash('sha256', 'talea-passkey|' . $primaryOrigin . '|' . $user['user_id'], true), 0, 16)),
                (string) $user['username'],
                (string) $user['name'],
                array_map(static fn (array $k): string => (string) $k['credential_id'], $app->auth()->accountKeys((int) $user['user_id'])),
            ));
        }
        if ($r->post('step') === 'save') {
            $stored = $app->session->get('central_passkey_reg');
            $app->session->remove('central_passkey_reg');
            if (!is_array($stored) || (int) ($stored['user_id'] ?? 0) !== (int) $user['user_id'] || time() - (int) ($stored['time'] ?? 0) > 300) {
                return Response::json(['error' => t('The response does not belong to this attempt. Please try again.')], 400);
            }
            try {
                $new = Passkey::verifyRegistration((array) json_decode((string) ($_POST['answer'] ?? ''), true), (string) $stored['challenge'], Passkey::origin($primaryOrigin), Passkey::rpId($primaryOrigin));
            } catch (\RuntimeException $e) {
                return Response::json(['error' => t($e->getMessage())], 400);
            }
            $hash = hash('sha256', Passkey::fromB64($new['id']));
            if ($db->value('SELECT passkey_id FROM {user_passkeys} WHERE credential_hash = ?', [$hash]) !== null) {
                return Response::json(['error' => t('This key is already registered.')], 400);
            }
            // Atomically consume the one-time passkey_setup token before writing the new passkey
            $claimed = Sites::claimHandoff($db, $token, 1, $primaryHost, $flowSecret, $address, null, ['passkey_setup']);
            $app->session->remove('central_passkey_setup_token');
            Sites::clearFlowCookie($app->session, $r);
            if ($claimed === null) {
                return Response::json(['error' => t('The request has expired. Start again from My account.')], 400);
            }
            $name = mb_substr(trim($r->post('name') ?: (string) ($pending['context']['device_name'] ?? '')), 0, 80);
            $first = !$app->auth()->hasTwoStep($user);
            $db->insert('user_passkeys', [
                'user_id' => $user['user_id'],
                'name' => $name !== '' ? $name : t('Passkey'),
                'credential_hash' => $hash,
                'credential_id' => $new['id'],
                'public_key' => $new['key'],
                'alg' => $new['alg'],
                'rp_id' => Passkey::rpId($primaryOrigin),
                'sign_count' => $new['counter'],
                'created_at' => date('Y-m-d H:i:s'),
                'discoverable' => match ($r->post('discoverable')) { '1' => 1, '0' => 0, default => null },
            ]);
            $backupCodes = [];
            if ($first) {
                [$backupCodes, $json] = Totp::backupCodes();
                $db->update('users', ['totp_backup_codes' => $json], ['user_id' => $user['user_id']]);
                $app->auth()->forgetOtherDevices((int) $user['user_id']); // earlier sessions and remember cookies must not bypass the new second factor
                ChangeLog::write($app, 'account', 'two_step_on', 'passkey');
            }
            ChangeLog::write($app, 'account', 'passkey_added', $name);
            if ($app->auth()->user() === null) {
                $app->session->destroy();
                $app->session->cookie(\Talea\Core\Session::COOKIE, '', time() - 86400);
            }

            return Response::json(['ok' => true, 'backup_codes' => $backupCodes, 'return_url' => $returnUrl]);
        }

        return Response::json(['error' => t('Invalid request')], 400);
    }

    /**
     * Switches the admin dictionary to the pending ceremony account's language and form of address, falling back
     * to the originating site's settings when the account has no own choice.
     *
     * @param array<string, mixed> $user
     * @param array{prefix: string} $target
     */
    private function useAccountLanguage(array $user, array $target): void
    {
        $originSettings = new \Talea\Core\Settings($this->kernel->app->db()->forSite($target['prefix']));
        \Talea\Core\Language::setAdminRegister(\Talea\Core\Language::adminRegister($user, $originSettings));
        \Talea\Core\Language::set(\Talea\Core\Language::adminCode($user, $originSettings), 'admin-');
    }

    /** Extracts a safe relative admin landing query from the current request, or null. */
    private function currentLanding(): ?string
    {
        $r = $this->kernel->app->request;
        if ($r->get('action') === 'oauth' || is_array($this->kernel->app->session->get('pending_oauth'))) {
            return 'action=oauth';
        }
        $module = $r->get('module');
        if ($module !== '') {
            $pairs = ['module=' . $module];
            foreach (['action', 'status', 'id', 'tab'] as $k) {
                $v = $r->get($k);
                if ($v !== '') {
                    $pairs[] = $k . '=' . $v;
                }
            }

            return Sites::landing(implode('&', $pairs));
        }
        if ($r->get('action') === 'account') {
            $tab = $r->get('tab');

            return Sites::landing('action=account' . ($tab !== '' ? '&tab=' . $tab : ''));
        }

        return null;
    }
}
