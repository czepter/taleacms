<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Admin\Account;
use Talea\Admin\CentralAuth;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\PasswordReset;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Language;
use Talea\Core\Mail;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Requests;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Core\Sites;
use Talea\Core\View;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies:
 * 1. Register inheritance (PO decision): accounts with empty register (''), including invited users, follow the site's
 *    german_register in administration, account mails (invitation, reset, email change, requests) and the password page;
 *    an explicit user choice ('informal' or 'formal') always wins, and saving 'informal' on a formal site works (TALEA-232).
 * 2. TALEA-204 Case B: /admin/proof and /admin/passkey_setup on an English primary website render in the waiting account's
 *    language and form of address (or fall back to the originating site when the account has no own choice).
 */
final class RegisterAndCentralAuthLanguageTest extends DatabaseTestCase
{
    private ?string $savedMultisite = null;

    protected function setUp(): void
    {
        parent::setUp();
        $v = getenv('TALEA_MULTISITE');
        $this->savedMultisite = $v === false ? null : $v;
        Mail::forgetSilence();
        Language::setAdminRegister('informal');
        Language::setSiteRegister('informal');
        Language::set('en', 'admin-');
    }

    protected function tearDown(): void
    {
        if ($this->savedMultisite === null) {
            putenv('TALEA_MULTISITE');
        } else {
            putenv('TALEA_MULTISITE=' . $this->savedMultisite);
        }
        $_POST = [];
        $_GET = [];
        $_COOKIE = [];
        $_SESSION = [];
        Language::setAdminRegister('informal');
        Language::setSiteRegister('informal');
        Language::set('en', 'admin-');
        parent::tearDown();
    }

    /** @param array<string, mixed> $get @param array<string, mixed> $post @param array<string, mixed> $server @param array<string, mixed> $cookies @param array<string, mixed>|null $site */
    private function makeApp(array $get = [], array $post = [], array $server = [], array $cookies = [], ?array $site = null, ?string $prefix = null): App
    {
        $db = $prefix !== null ? $this->db()->forSite($prefix) : $this->db();
        if ($cookies !== []) {
            $_COOKIE = $cookies;
        }
        $request = new Request($get, $post, $server + ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php', 'REMOTE_ADDR' => '198.51.100.10']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => $this->dbConfig()]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('db')->setValue($app, $db);
        $ref->getProperty('settings')->setValue($app, new Settings($db));
        $ref->getProperty('view')->setValue($app, new View([TALEA_SYSTEM . '/views']));
        $session = new Session(false);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($session, true);
        $ref->getProperty('session')->setValue($app, $session);
        $ref->getProperty('site')->setValue($app, $site);

        return $app;
    }

    /** @return array{subject: string, text: string} */
    private function latestMail(string $recipient): array
    {
        $row = $this->db()->one('SELECT subject, body FROM {mail} WHERE recipient = ? ORDER BY mail_id DESC LIMIT 1', [$recipient]);
        $this->assertNotNull($row, 'expected a mail row for ' . $recipient);
        $body = json_decode((string) ($row['body'] ?? ''), true);

        return ['subject' => (string) $row['subject'], 'text' => (string) ($body['text'] ?? '')];
    }

    public function testAccountMailsAndPasswordPageFollowSiteRegisterWhenUnsetAndHonorExplicitChoice(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_name', 'Atelier Nord');
        $settings->set('site_url', 'https://example.test');
        $settings->set('site_language', 'de');
        // Force SMTP failure to a closed local port so Mail::send() deterministically queues the message text into {mail}.body
        $settings->set('mail_mode', 'smtp');
        $settings->set('smtp_host', '127.0.0.1');
        $settings->set('smtp_port', '1');
        Mail::$connectTimeout = 0.05;
        Mail::$readTimeout = 0.05;

        $invitedId = $db->insert('users', [
            'username' => 'invited_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Invited', 'email' => 'invited@example.test', 'admin' => Auth::EDITOR, 'language' => '', 'register' => '',
        ]);
        $explicitDuId = $db->insert('users', [
            'username' => 'explicit_du', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Du User', 'email' => 'du@example.test', 'admin' => Auth::EDITOR, 'language' => 'de', 'register' => 'informal',
        ]);
        $explicitSieId = $db->insert('users', [
            'username' => 'explicit_sie', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Sie User', 'email' => 'sie@example.test', 'admin' => Auth::EDITOR, 'language' => 'de', 'register' => 'formal',
        ]);

        // --- A. Formal (Sie) website ---
        $settings->set('german_register', 'formal');
        $appFormal = $this->makeApp();
        $resetFormal = new PasswordReset($appFormal);

        // 1. Invited account (register = '') on Sie site -> invitation mail uses Sie
        $invited = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$invitedId]);
        $resetFormal->sendLink($invited, 'invitation');
        $mail = $this->latestMail('invited@example.test');
        $this->assertStringContainsString('Sie haben Zugang zur Administration', $mail['text'], 'invitation for unset register on Sie site must use Sie');
        $this->assertStringContainsString('Legen Sie Ihr Passwort unter dieser Adresse fest', $mail['text']);
        $this->assertStringNotContainsString('Du hast Zugang', $mail['text']);

        // 2. Password page opened via invitation token by unset-register user on Sie site -> uses Sie
        preg_match('/token=([a-f0-9]{64})/', $mail['text'], $m);
        $this->assertCount(2, $m);
        $pwAppFormal = $this->makeApp(['action' => 'password', 'token' => $m[1]]);
        // Simulate logged-out request starting in informal adminRegister before PasswordReset switches to the token user
        Language::setAdminRegister('informal');
        Language::set('en', 'admin-');
        $pwResp = (new PasswordReset($pwAppFormal))->handle();
        $this->assertSame(200, $pwResp->status);
        $this->assertSame('de', Language::code());
        $this->assertSame('formal', Language::register(), 'password page for unset-register user on Sie site must use formal');

        // 3. Explicit du account on Sie site -> reset mail AND password page use du
        $duUser = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$explicitDuId]);
        $resetFormal->sendLink($duUser, 'request');
        $duMail = $this->latestMail('du@example.test');
        $this->assertStringContainsString('Wenn du kein neues Passwort angefordert hast', $duMail['text'], 'explicit du choice overrides Sie site in reset mail');
        $this->assertStringNotContainsString('Wenn Sie kein neues Passwort', $duMail['text']);
        preg_match('/token=([a-f0-9]{64})/', $duMail['text'], $mDu);
        $this->assertCount(2, $mDu);
        $pwDuResp = (new PasswordReset($this->makeApp(['action' => 'password', 'token' => $mDu[1]])))->handle();
        $this->assertSame(200, $pwDuResp->status);
        $this->assertSame('informal', Language::register(), 'password page for explicit du user on Sie site must use informal');

        // 4. Requests::notifyRequester for unset-register user on Sie site -> Sie mail
        $reqId = $db->insert('requests', ['title' => 'Startseite prüfen', 'text' => 'Bitte prüfen', 'status' => 'new', 'author_id' => $invitedId, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        Requests::notifyRequester($appFormal, (array) Requests::get($appFormal, $reqId), 'Fertig.');
        $reqMail = $this->latestMail('invited@example.test');
        $this->assertStringContainsString('Ihr Auftrag „Startseite prüfen“ ist als erledigt markiert.', $reqMail['text'], 'request notification for unset register on Sie site must use Sie');

        // --- B. Informal (du) website ---
        $settings->set('german_register', 'informal');
        $appInformal = $this->makeApp();
        $resetInformal = new PasswordReset($appInformal);

        // 5. Invited account (register = '') on du site -> invitation mail uses du
        $resetInformal->sendLink($invited, 'invitation');
        $mailDuSite = $this->latestMail('invited@example.test');
        $this->assertStringContainsString('Du hast Zugang zur Administration', $mailDuSite['text'], 'invitation for unset register on du site must use du');
        $this->assertStringContainsString('Lege dein Passwort unter dieser Adresse fest', $mailDuSite['text']);

        // 6. Explicit Sie account on du site -> reset mail AND password page use Sie
        $sieUser = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$explicitSieId]);
        $resetInformal->sendLink($sieUser, 'request');
        $sieMail = $this->latestMail('sie@example.test');
        $this->assertStringContainsString('Wenn Sie kein neues Passwort angefordert haben', $sieMail['text'], 'explicit Sie choice overrides du site in reset mail');
        preg_match('/token=([a-f0-9]{64})/', $sieMail['text'], $mSie);
        $this->assertCount(2, $mSie);
        $pwSieResp = (new PasswordReset($this->makeApp(['action' => 'password', 'token' => $mSie[1]])))->handle();
        $this->assertSame(200, $pwSieResp->status);
        $this->assertSame('formal', Language::register(), 'password page for explicit Sie user on du site must use formal');
    }

    public function testAccountProfileSaveAllowsChoosingDuOnFormalSiteAndPreservesRegisterWhenHidden(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_name', 'Atelier Nord');
        $settings->set('site_url', 'https://example.test');
        $settings->set('site_language', 'de');
        $settings->set('german_register', 'formal');

        $userId = $db->insert('users', [
            'username' => 'profile_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Test', 'email' => 'profile@example.test', 'admin' => Auth::ADMIN, 'language' => 'de', 'register' => '',
        ]);

        // 1. TALEA-232: on a formal (Sie) site, choosing 'informal' (du) saves 'informal' and switches admin to du
        $post = [
            'op' => 'profile', 'name' => 'Test', 'email' => 'profile@example.test',
            'url' => '', 'position' => '', 'photo' => '', 'bio' => '',
            'language' => 'de', 'register' => 'informal',
        ];
        $_POST = $post;
        $_COOKIE[Session::COOKIE] = 'test-session';
        $app = $this->makeApp(['action' => 'account', 'tab' => 'details'], $post, ['REQUEST_METHOD' => 'POST']);
        $app->session->set('user_id', $userId);
        $resp = (new Account(new AdminKernel($app)))->handle();
        $this->assertSame(302, $resp->status);
        $stored = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);
        $this->assertSame('informal', $stored['register'], 'choosing du on a Sie site must persist explicit informal');
        $this->assertSame('informal', Language::adminRegister($stored, $settings));

        // 2. Saving profile on English admin (where register dropdown is not posted) must NOT overwrite existing register
        $db->update('users', ['language' => 'en', 'register' => 'formal'], ['user_id' => $userId]);
        $enPost = [
            'op' => 'profile', 'name' => 'Test EN', 'email' => 'profile@example.test',
            'url' => '', 'position' => '', 'photo' => '', 'bio' => '',
            'language' => 'de',
        ];
        $_POST = $enPost;
        $appEn = $this->makeApp(['action' => 'account', 'tab' => 'details'], $enPost, ['REQUEST_METHOD' => 'POST']);
        $appEn->session->set('user_id', $userId);
        (new Account(new AdminKernel($appEn)))->handle();
        $this->assertSame('formal', (string) $db->value('SELECT register FROM {users} WHERE user_id = ?', [$userId]), 'omitted register field must keep existing choice');
    }

    public function testAccountProfileSaveKeepsEmptyRegisterWhenUnchangedAndStoresDeliberateChoice(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_name', 'Atelier Nord');
        $settings->set('site_url', 'https://example.test');
        $settings->set('site_language', 'de');

        $userId = $db->insert('users', [
            'username' => 'inherit_save_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Initial', 'email' => 'inherit-save@example.test', 'admin' => Auth::ADMIN, 'language' => 'de', 'register' => '',
        ]);

        $saveProfile = function (array $extra) use ($userId): void {
            $post = $extra + [
                'op' => 'profile', 'name' => 'Updated', 'email' => 'inherit-save@example.test',
                'url' => '', 'position' => '', 'photo' => '', 'bio' => '',
                'language' => 'de',
            ];
            $_POST = $post;
            $_COOKIE[Session::COOKIE] = 'test-session';
            $app = $this->makeApp(['action' => 'account', 'tab' => 'details'], $post, ['REQUEST_METHOD' => 'POST']);
            $app->session->set('user_id', $userId);
            $resp = (new Account(new AdminKernel($app)))->handle();
            $this->assertSame(302, $resp->status);
        };
        $storedRegister = fn (): string => (string) $db->value('SELECT register FROM {users} WHERE user_id = ?', [$userId]);

        // 1. No own choice ('') on a formal (Sie) site: saving without changing the preselected 'formal' keeps ''
        $settings->set('german_register', 'formal');
        $saveProfile(['name' => 'Renamed on Sie', 'register' => 'formal']);
        $this->assertSame('', $storedRegister(), 'saving My account without changing register on a formal site must keep empty register');
        // Switching the site to informal later makes this account follow automatically
        $settings->set('german_register', 'informal');
        $this->assertSame('informal', Language::adminRegister((array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]), $settings));

        // 2. No own choice ('') on an informal (du) site: saving without changing the preselected 'informal' keeps ''
        $saveProfile(['name' => 'Renamed on du', 'register' => 'informal']);
        $this->assertSame('', $storedRegister(), 'saving My account without changing register on an informal site must keep empty register');
        $settings->set('german_register', 'formal');
        $this->assertSame('formal', Language::adminRegister((array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]), $settings));

        // 3. Deliberate change IS saved: choosing du ('informal') on a formal (Sie) site persists 'informal' (TALEA-232)
        $saveProfile(['register' => 'informal']);
        $this->assertSame('informal', $storedRegister(), 'deliberately choosing informal on a formal site must persist informal');
        $this->assertSame('informal', Language::adminRegister((array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]), $settings));

        // 4. Existing explicit choice stays persisted even if the site later matches it and user saves unchanged
        $settings->set('german_register', 'informal');
        $saveProfile(['name' => 'Kept explicit du', 'register' => 'informal']);
        $this->assertSame('informal', $storedRegister(), 'existing explicit informal choice stays stored on unchanged save');
        $settings->set('german_register', 'formal');
        $this->assertSame('informal', Language::adminRegister((array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]), $settings));

        // 5. Deliberate switch from explicit informal to formal on a formal site also persists 'formal'
        $saveProfile(['register' => 'formal']);
        $this->assertSame('formal', $storedRegister(), 'switching an explicit choice to formal persists formal');
        $settings->set('german_register', 'informal');
        $this->assertSame('formal', Language::adminRegister((array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]), $settings));

        // 6. Deliberate choice from '' to formal on an informal site persists 'formal'
        $db->update('users', ['register' => ''], ['user_id' => $userId]);
        $saveProfile(['register' => 'formal']);
        $this->assertSame('formal', $storedRegister(), 'deliberately choosing formal on an informal site persists formal');
    }

    public function testAccountProfileSaveKeepsEmptyLanguageWhenUnchangedAndStoresDeliberateChoice(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_name', 'Atelier Nord');
        $settings->set('site_url', 'https://example.test');
        $settings->set('german_register', 'formal');

        $userId = $db->insert('users', [
            'username' => 'inherit_lang_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
            'name' => 'Initial', 'email' => 'inherit-lang@example.test', 'admin' => Auth::ADMIN, 'language' => '', 'register' => '',
        ]);

        $saveProfile = function (array $extra) use ($userId): void {
            $post = $extra + [
                'op' => 'profile', 'name' => 'Updated', 'email' => 'inherit-lang@example.test',
                'url' => '', 'position' => '', 'photo' => '', 'bio' => '',
            ];
            $_POST = $post;
            $_COOKIE[Session::COOKIE] = 'test-session';
            $app = $this->makeApp(['action' => 'account', 'tab' => 'details'], $post, ['REQUEST_METHOD' => 'POST']);
            $app->session->set('user_id', $userId);
            $resp = (new Account(new AdminKernel($app)))->handle();
            $this->assertSame(302, $resp->status);
        };
        $storedLanguage = fn (): string => (string) $db->value('SELECT language FROM {users} WHERE user_id = ?', [$userId]);
        $loadUser = fn (): array => (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);

        // 1. No own choice ('') on a German site: saving without changing the preselected 'de' keeps ''
        $settings->set('site_language', 'de');
        $saveProfile(['name' => 'Renamed on DE', 'language' => 'de', 'register' => 'formal']);
        $this->assertSame('', $storedLanguage(), 'saving My account without changing language on a German site must keep empty language');
        $settings->set('site_language', 'en');
        $this->assertSame('en', Language::adminCode($loadUser(), $settings), 'account without own language follows site language change to en');

        // 2. Regional site language (de-at -> base de): saving preselected 'de' keeps ''
        $settings->set('site_language', 'de-at');
        $saveProfile(['name' => 'Renamed on DE-AT', 'language' => 'de', 'register' => 'formal']);
        $this->assertSame('', $storedLanguage(), 'saving preselected de on a de-at site keeps empty language');

        // 3. Non-admin site language (cs -> effective admin language 'en'): saving preselected 'en' keeps ''
        $settings->set('site_language', 'cs');
        $saveProfile(['name' => 'Renamed on CS', 'language' => 'en']);
        $this->assertSame('', $storedLanguage(), 'saving preselected fallback en on a Czech (non-admin) site must keep empty language');
        $settings->set('site_language', 'de');
        $this->assertSame('de', Language::adminCode($loadUser(), $settings), 'account follows when site changes from non-admin cs to de');

        // 4. Deliberate choice of 'en' on a German site is stored explicitly (empty would follow 'de')
        $saveProfile(['language' => 'en']);
        $this->assertSame('en', $storedLanguage(), 'deliberately choosing en on a German site persists explicit en');
        $this->assertSame('en', Language::adminCode($loadUser(), $settings));

        // 5. Existing explicit 'en' stays stored even when site is 'en' or non-admin 'cs' and user saves unchanged
        $settings->set('site_language', 'cs');
        $saveProfile(['name' => 'Kept explicit EN', 'language' => 'en']);
        $this->assertSame('en', $storedLanguage(), 'existing explicit en stays stored on unchanged save on a cs site');
        $settings->set('site_language', 'de');
        $this->assertSame('en', Language::adminCode($loadUser(), $settings), 'explicit en does not follow later switch to de');

        // 6. Deliberate choice of 'de' on a non-admin 'cs' site from '' is stored explicitly
        $db->update('users', ['language' => ''], ['user_id' => $userId]);
        $settings->set('site_language', 'cs');
        $saveProfile(['language' => 'de']);
        $this->assertSame('de', $storedLanguage(), 'deliberately choosing de on a cs site persists explicit de');
        $this->assertSame('de', Language::adminCode($loadUser(), $settings));

        // 7. Existing explicit 'de' stays stored on unchanged save on a 'de' site and survives omitted/unknown language field
        $settings->set('site_language', 'de');
        $saveProfile(['name' => 'Kept explicit DE', 'language' => 'de']);
        $this->assertSame('de', $storedLanguage(), 'existing explicit de stays stored on unchanged save on a de site');
        $saveProfile(['name' => 'Omitted language']);
        $this->assertSame('de', $storedLanguage(), 'omitted language field preserves existing choice');
        $settings->set('site_language', 'en');
        $this->assertSame('de', Language::adminCode($loadUser(), $settings));
    }

    public function testCentralAuthProofAndPasskeySetupUseWaitingAccountLanguageOnEnglishPrimarySite(): void
    {
        putenv('TALEA_MULTISITE=1');
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack(); // creating site 2 tables executes DDL
        }

        // Primary site 1: English / informal
        $s1 = new Settings($db);
        $s1->set('site_name', 'Primary EN');
        $s1->set('site_url', 'https://primary.example');
        $s1->set('site_language', 'en');
        $s1->set('german_register', 'informal');

        $db->run('DELETE FROM {site_domains}');
        $db->update('sites', ['name' => 'Primary EN', 'status' => 'live', 'ready_at' => date('Y-m-d H:i:s')], ['site_id' => 1]);
        $primaryPublicId = (string) $db->value('SELECT public_id FROM {sites} WHERE site_id = 1');
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);

        // Secondary site 2: German / formal (Sie)
        $site2Prefix = Sites::add($db, 'Zweite DE', 'zweite');
        $site2Row = (array) $db->one('SELECT * FROM {sites} WHERE prefix = ?', [$site2Prefix]);
        $site2Id = (int) $site2Row['site_id'];
        $site2PublicId = (string) $site2Row['public_id'];
        Migrator::migrate(['site_prefix' => $site2Prefix] + $this->dbConfig());
        $db2 = $db->forSite($site2Prefix);
        $s2 = new Settings($db2);
        $s2->set('site_name', 'Zweite DE');
        $s2->set('site_url', 'https://zweite.example');
        $s2->set('site_language', 'de');
        $s2->set('german_register', 'formal');
        $db->update('sites', ['status' => 'live', 'ready_at' => date('Y-m-d H:i:s')], ['site_id' => $site2Id]);
        $db->insert('site_domains', ['site_id' => $site2Id, 'host' => 'zweite.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);

        $primarySite = ['site_id' => 1, 'public_id' => $primaryPublicId, 'prefix' => 'tl_', 'name' => 'Primary EN', 'host' => 'primary.example'];

        try {
            $explicitUserId = $db->insert('users', [
                'username' => 'de_sie_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
                'name' => 'Anna', 'email' => 'anna@example.test', 'admin' => Auth::ADMIN, 'language' => 'de', 'register' => 'formal',
            ]);
            $inheritUserId = $db->insert('users', [
                'username' => 'inherit_user', 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT),
                'name' => 'Bernd', 'email' => 'bernd@example.test', 'admin' => Auth::ADMIN, 'language' => '', 'register' => '',
            ]);

            foreach ([
                'explicit de/formal account' => $explicitUserId,
                'unset language/register falling back to German Sie origin site' => $inheritUserId,
            ] as $label => $uid) {
                // 1. /admin/proof GET + POST (step=options) on English primary site
                $flowSecret = bin2hex(random_bytes(32));
                $proofToken = Sites::handoffToken($db, $uid, 1, 'primary.example', Sites::flowHash($flowSecret), '198.51.100.10', 'proof_start', null, null, null, [
                    'origin_site_id' => $site2Id,
                    'origin_public_id' => $site2PublicId,
                    'origin_host' => 'zweite.example',
                    'target_flow_hash' => hash('sha256', 'target-flow'),
                ]);
                Language::setAdminRegister('informal');
                Language::set('en', 'admin-');
                $appProof = $this->makeApp(
                    ['action' => 'proof'],
                    [],
                    ['HTTP_HOST' => 'primary.example', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/proof'],
                    ['__Host-' . Sites::FLOW_COOKIE => $flowSecret, '__Host-' . Sites::CLAIM_COOKIE => $proofToken],
                    $primarySite,
                );
                $proofResp = (new CentralAuth(new AdminKernel($appProof)))->handlePrimaryProof();
                $this->assertSame(200, $proofResp->status, $label . ': GET /admin/proof');
                $this->assertStringContainsString('<html lang="de">', $proofResp->body, $label . ': proof html lang must be de');
                $this->assertStringContainsString('Mit Passkey bestätigen', $proofResp->body, $label . ': proof heading must be German');
                $this->assertStringContainsString('Bestätigen Sie die Änderung auf Zweite DE (zweite.example) mit Ihrem Passkey', $proofResp->body, $label . ': proof body must use German Sie');
                $this->assertStringNotContainsString('Confirm with your passkey', $proofResp->body);

                // POST step=options (user has no passkey on primary site -> error must also be German)
                Language::set('en', 'admin-');
                $appProofPost = $this->makeApp(
                    ['action' => 'proof'],
                    ['step' => 'options'],
                    ['HTTP_HOST' => 'primary.example', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/proof'],
                    ['__Host-' . Sites::FLOW_COOKIE => $flowSecret],
                    $primarySite,
                );
                $appProofPost->session->set('central_proof_token', $proofToken);
                $optsResp = (new CentralAuth(new AdminKernel($appProofPost)))->handlePrimaryProof();
                $this->assertSame(400, $optsResp->status);
                $this->assertStringContainsString('Dieses Konto hat keinen Passkey auf der primären Website.', $optsResp->body, $label . ': proof AJAX error must be German');

                // 2. /admin/passkey_setup GET + POST (step=save without challenge) on English primary site
                $setupFlow = bin2hex(random_bytes(32));
                $setupToken = Sites::handoffToken($db, $uid, 1, 'primary.example', Sites::flowHash($setupFlow), '198.51.100.10', 'passkey_setup', null, null, null, [
                    'origin_site_id' => $site2Id,
                    'origin_public_id' => $site2PublicId,
                    'origin_host' => 'zweite.example',
                    'device_name' => 'MacBook',
                ]);
                Language::setAdminRegister('informal');
                Language::set('en', 'admin-');
                $appSetup = $this->makeApp(
                    ['action' => 'passkey_setup'],
                    [],
                    ['HTTP_HOST' => 'primary.example', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/passkey_setup'],
                    ['__Host-' . Sites::FLOW_COOKIE => $setupFlow, '__Host-' . Sites::CLAIM_COOKIE => $setupToken],
                    $primarySite,
                );
                $setupResp = (new CentralAuth(new AdminKernel($appSetup)))->handlePrimaryPasskeySetup();
                $this->assertSame(200, $setupResp->status, $label . ': GET /admin/passkey_setup');
                $this->assertStringContainsString('<html lang="de">', $setupResp->body, $label . ': passkey_setup html lang must be de');
                $this->assertStringContainsString('Passkey hinzufügen', $setupResp->body, $label . ': passkey_setup heading must be German');
                $this->assertStringContainsString('Bewahren Sie Ihre Wiederherstellungscodes auf', $setupResp->body, $label . ': passkey_setup backup hint must use German Sie');
                $this->assertStringNotContainsString('Add a passkey', $setupResp->body);

                Language::set('en', 'admin-');
                $appSetupPost = $this->makeApp(
                    ['action' => 'passkey_setup'],
                    ['step' => 'save'],
                    ['HTTP_HOST' => 'primary.example', 'HTTPS' => 'on', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/passkey_setup'],
                    ['__Host-' . Sites::FLOW_COOKIE => $setupFlow],
                    $primarySite,
                );
                $appSetupPost->session->set('central_passkey_setup_token', $setupToken);
                $saveErr = (new CentralAuth(new AdminKernel($appSetupPost)))->handlePrimaryPasskeySetup();
                $this->assertSame(400, $saveErr->status);
                $this->assertStringContainsString('Bitte versuchen Sie es erneut.', $saveErr->body, $label . ': passkey_setup AJAX error must use German Sie');
            }
        } finally {
            $db->run('DELETE FROM {handoff_tokens}');
            $db->run("DELETE FROM {users} WHERE username IN ('de_sie_user', 'inherit_user')");
            $db->run('DELETE FROM {site_domains}');
            $db->run('DELETE FROM {sites} WHERE site_id <> 1');
            [$off, $on] = $db->dialect()->foreignKeysOff();
            foreach ($off as $sql) {
                $db->run($sql);
            }
            foreach (array_reverse($db->all($db->dialect()->listTablesSql(), [addcslashes($site2Prefix, '_%\\') . '%'])) as $t) {
                $db->run('DROP TABLE IF EXISTS ' . $db->dialect()->quote((string) $t['name']));
            }
            foreach ($on as $sql) {
                $db->run($sql);
            }
        }
    }
}
