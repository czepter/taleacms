<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Connections;

use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * 2.3 - 2.8: leads, statistics, speed beacons, forms, embeds, page head code, accessibility and hand-over audits, CAPTCHA, GTM, website import,
 * migration report and enquiry import (was: section 45 of tools/test.sh). The OAuth client of section 43 is recreated for the last test.
 */
#[Group('site')]
final class LeadsStatisticsFormsTest extends SiteTestCase
{
    use ConnectionHelpers;

    private const string PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';

    /** @var array<string, string> hidden fields of the lead form (zdroj, prvek, as_cas, as_podpis) */
    private static array $form = [];
    /** @var list<string> what the fields of the lead form are posted under */
    private static array $names = [];
    /** @var resource|null */
    private static $captchaServer = null;

    public static function tearDownAfterClass(): void
    {
        self::stopCaptcha();
        parent::tearDownAfterClass();
    }

    // ---- helpers

    private function clearCache(): void
    {
        $this->site()->clearPageCache();
    }

    /** Fetches /leads-23 as a visitor and remembers the hidden form fields. */
    private function loadForm(): \Talea\Tests\Site\Support\Response
    {
        $this->clearCache();
        $response = $this->site()->client()->get('/leads-23');
        self::$form = [];
        foreach (['source', 'element', 'as_time', 'as_signature'] as $name) {
            self::$form[$name] = $response->field($name);
        }
        self::$names = FormNames::of($response->body, self::$form['element']);

        return $response;
    }

    /** Posts the lead form; returns the redirect address (old submit_form / captcha_post). @param array<string, mixed> $fields */
    private function submitForm(array $fields): string
    {
        return $this->site()->client()->post('/form', self::$form + ['back' => '/leads-23'] + FormNames::map($fields, self::$names))->redirect;
    }

    private function captchaPost(string $email, array $extra = []): string
    {
        return $this->submitForm(['p0' => ['Bathroom'], 'p2' => $email] + $extra);
    }

    private function startCaptcha(): void
    {
        $dir = $this->site()->workDir('captcha');
        file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$answer = $_POST['response'] ?? '';
header('Content-Type: application/json');
echo json_encode(($_POST['secret'] ?? '') !== 'test-secret' ? ['success' => false] : match ($answer) { 'pass' => ['success' => true, 'score' => 0.9], 'low' => ['success' => true, 'score' => 0.2], default => ['success' => false] });
PHP);
        $port = $this->site()->port('captcha');
        self::$captchaServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, 'router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2) !== false) {
                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('The fake CAPTCHA provider did not start.');
    }

    private static function stopCaptcha(): void
    {
        if (self::$captchaServer !== null) {
            proc_terminate(self::$captchaServer);
            proc_close(self::$captchaServer);
            self::$captchaServer = null;
        }
    }

    /** One field of a tool's JSON result (old import_field): arrays come back as compact JSON. */
    private function resultField(string $tool, array $arguments, string $key): string
    {
        return $this->fieldOf($this->toolText($tool, $arguments), $key);
    }

    private function fieldOf(string $text, string $key): string
    {
        $value = (json_decode($text, true) ?: [])[$key] ?? '';

        return is_array($value) ? (string) json_encode($value) : (string) $value;
    }

    /** Runs a paged website import / report call until the phase is not $while any more; returns the last answer text. */
    private function pump(string $tool, array $first, string $idKey, string $while, array $next = []): string
    {
        $text = $this->toolText($tool, $first);
        $id = $this->fieldOf($text, $idKey);
        for ($i = 0; $i < 20 && $this->fieldOf($text, 'phase') === $while; $i++) {
            $text = $this->toolText($tool, [$idKey => $id] + $next);
        }

        return $text;
    }

    private function oldPage(string $title, string $description, string $body): string
    {
        return sprintf('<!doctype html><html><head><title>%s | Old Oak</title><meta name="description" content="%s"></head><body><header><nav><a href="/">Old home</a> <a href="/our-story/">About</a></nav></header><main><h1>%s</h1>%s</main><footer>Old footer 1990</footer></body></html>', $title, $description, $title, $body);
    }

    // ---- tests, in the order of the old section

    public function testACampaignVisitOnAPhoneCountsInTheStatistics(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'formular'");
        $this->countView($site->client(), '/?utm_source=facebook&utm_medium=paid&utm_campaign=autumn', self::PHONE);

        $this->assertSame('1|1', $site->value("SELECT CONCAT(COALESCE((SELECT SUM(visits) FROM tl_stats_campaigns WHERE campaign = 'facebook / paid / autumn'), 0), '|', COALESCE((SELECT SUM(visits) FROM tl_stats_devices WHERE device = 'phone'), 0) > 0)"),
            'a visit from a campaign on a phone counts in the statistics');
    }

    #[Depends('testACampaignVisitOnAPhoneCountsInTheStatistics')]
    public function testFormWithTickedOptionsEmbedAndPageHeadCode(): void
    {
        $site = $this->site();
        $page = $this->firstId($site->mcp('create_page', ['title' => 'Leads 23', 'visible' => true]));
        $this->assertGreaterThan(0, $page, 'the lead page was created');
        $site->mcp('save_build', ['id' => $site->publicId('pages', $page), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'form', 'content' => ['name' => 'Enquiry 23', 'fields' => [
                ['label' => 'Services', 'type' => 'checkboxes', 'required' => true, 'checkbox_options' => "Kitchen\nBathroom"],
                ['label' => 'Product', 'type' => 'hidden', 'value' => 'Oak chair'],
                ['label' => 'Email', 'type' => 'email', 'required' => true],
            ]]],
            ['type' => 'embed', 'content' => ['address' => 'https://calendly.com/acme/consultation', 'title' => 'Book a consultation']],
            ['type' => 'embed', 'content' => ['address' => 'https://evil.example/x']],
        ]]]]]);
        // set in the administration, never through MCP (2.5.1)
        $site->exec('UPDATE tl_pages SET head_code = ? WHERE page_id = ?', ['<meta name="talea-test" content="23">', $page]);

        $form = $this->loadForm();
        $this->assertStringContainsString('type="checkbox" name="' . FormNames::of($form->body)[0] . '[]" value="Kitchen"', $form->body, 'ticked options on the page');
        $this->assertStringNotContainsString('Oak chair', $form->body, 'the hidden value is not on the page');
        $this->assertStringContainsString('data-insert="https://calendly.com/acme/consultation?embed_type=Inline&amp;hide_gdpr_banner=1"', $form->body, 'Embed: a known service after a click');
        $this->assertStringNotContainsString('evil.example', $form->body, 'Embed: anything else not at all');
        $this->assertStringContainsString('<meta name="talea-test" content="23">', $form->body, 'code in the head of the page');
        $this->assertStringNotContainsString('talea-test', $site->client()->get('/')->body, 'code in the head of one page only');

        $answer = $this->answerRaw($site->mcp('update_page', ['id' => $site->publicId('pages', $page), 'head_code' => '<script>x()</script>']));
        $this->assertStringContainsString('only in the administration', $answer, 'MCP cannot set head code, not even with full access (2.5.1)');
        $answer = $this->answerRaw($site->mcp('update_settings', ['settings' => ['head_code' => '<script>x()</script>', 'marketing_code' => '<script>y()</script>']]));
        $this->assertStringContainsString('set only in the administration', $answer, 'MCP refuses code for the whole site with a reason');
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_settings WHERE name IN ('head_code','marketing_code') AND value LIKE '%<script>%'"), 'MCP cannot set code for the whole site (2.5.1)');
    }

    #[Depends('testFormWithTickedOptionsEmbedAndPageHeadCode')]
    public function testEnquiryOriginAndStatisticsOverMcpAndAdmin(): void
    {
        $site = $this->site();
        sleep(1); // the form must have been open a few seconds (anti-spam time signature)
        $this->submitForm(['p0' => ['Bathroom'], 'p2' => 'petr@example.cz', 'tl_landing' => '/services', 'tl_campaign' => 'utm_source=google&utm_medium=cpc&utm_campaign=kitchen', 'tl_referrer' => 'google.com']);
        $this->assertSame('/services|google.com|utm_source=google&utm_medium=cpc&utm_campaign=kitchen', $site->value("SELECT CONCAT(landing_page, '|', referrer, '|', campaign) FROM tl_enquiries WHERE email = 'petr@example.cz'"),
            'an enquiry carries the first page, the campaign and the referring site of the visit');

        $text = $this->toolText('get_stats', ['days' => 7]);
        $this->assertStringContainsString('"campaign":"google / cpc / kitchen"', $text, 'get_stats: campaigns');
        $this->assertStringContainsString('"device":"phone"', $text, 'get_stats: devices');
        $this->assertStringContainsString('"path":"/services"', $text, 'get_stats: the first pages of leads');
        $this->assertPage('/admin.php?module=stats&days=7', 200, 'google / cpc / kitchen', message: 'Statistics: pages, campaigns and first pages that bring leads');
    }

    #[Depends('testEnquiryOriginAndStatisticsOverMcpAndAdmin')]
    public function testRealUserSpeedBeacon(): void
    {
        $site = $this->site();
        $visitor = $site->client();
        $this->clearCache();
        $this->countView($visitor, '/services');
        $this->assertMatchesRegularExpression('#<script src="/image/vitals.js\?v=[^"]*" defer data-vitals="/vitals" data-view="/_view"[^>]*></script>#', $visitor->get('/services')->body, '2.8: the speed beacon script loads deferred with the statistics on');
        $this->assertStringNotContainsString('blocking="render" data-vitals', $visitor->get('/services')->body, '2.8: the beacon script does not block rendering');
        $this->assertStringNotContainsString('vitals.js', $site->admin()->get('/services')->body, '2.8: no speed beacon for signed-in users');

        $beacon = $visitor->post('/vitals', ['path' => '/services', 'lcp' => 1800, 'cls' => 0.05, 'inp' => 120]);
        $this->assertSame(204, $beacon->status, '2.8: a beacon answers 204');
        $visitor->post('/vitals', ['path' => '/neexistuje-vitals', 'lcp' => 1800]);                            // a page the statistics never saw
        $visitor->post('/vitals', ['path' => '/services', 'lcp' => 1800], [], 'curl/8.0');                       // a bot
        $visitor->post('/vitals', ['path' => '/services', 'lcp' => 999999, 'cls' => 'abc']);                     // out of range, not numeric
        $this->assertSame('/services:cls:2:1,/services:inp:2:1,/services:lcp:3:1', $site->value("SELECT GROUP_CONCAT(CONCAT(path, ':', metric, ':', bucket, ':', samples) ORDER BY metric) FROM tl_web_vitals"),
            '2.8: the beacon lands in histogram buckets per metric; made-up pages, bots and nonsense do not');

        $stats = $site->admin()->get('/admin.php?module=stats&days=7')->body;
        $this->assertStringContainsString('href="/services"', $stats, '2.8: Statistics list the page');
        $this->assertMatchesRegularExpression('#2[.,]0 s <span class="badge badge-published">good</span> <span class="badge" title="Fewer than 10 measurements[^"]*">not yet meaningful</span>#', $stats, '2.8: one measurement shows the rating, marked as not yet meaningful');
        $this->assertStringContainsString('"lcp_rating":"good","lcp_tentative":true', $this->toolText('get_stats', ['days' => 7]), '2.8: get_stats marks a rating below WebVitals::RATE_FROM measurements as tentative');
        $site->exec('UPDATE tl_web_vitals SET samples = ' . \Talea\Core\WebVitals::RATE_FROM);
        $stats = $site->admin()->get('/admin.php?module=stats&days=7')->body;
        $this->assertMatchesRegularExpression('#2[.,]0 s <span class="badge badge-published">#', $stats, '2.8: Statistics show p75 LCP with the rating');
        $this->assertMatchesRegularExpression('#150 ms <span class="badge badge-published">#', $stats, '2.8: Statistics show p75 INP with the rating');
        $text = $this->toolText('get_stats', ['days' => 7]);
        $this->assertStringContainsString('"web_vitals":[{"path":"/services","samples":10,"lcp_p75":2000', $text, '2.8: get_stats carries web_vitals');
        $this->assertStringContainsString('"lcp_rating":"good","lcp_tentative":false', $text, '2.8: get_stats LCP rating, measured enough');
        $this->assertStringNotContainsString('not yet meaningful', $stats, '2.8: enough measurements - no hint');
        $this->assertStringContainsString('"cls_p75":0.05', $text, '2.8: get_stats CLS');
        $this->assertStringContainsString('"inp_p75":150', $text, '2.8: get_stats INP');

        // 3.2: the old setting still works over MCP and switches the Statistics feature
        $site->mcp('update_settings', ['settings' => ['stats' => '0']]);
        $this->clearCache();
        $this->assertSame('0', (string) $site->value("SELECT FIND_IN_SET('stats', value) FROM tl_settings WHERE name = 'extensions'"), '3.2: update_settings stats=0 switches the Statistics feature off');
        $this->assertStringNotContainsString('vitals', $visitor->get('/services')->body, '2.8: statistics off - no beacon script on the page');
        $visitor->post('/vitals', ['path' => '/services', 'lcp' => 1800]);
        $this->assertSame((string) (3 * \Talea\Core\WebVitals::RATE_FROM), (string) $site->value('SELECT SUM(samples) FROM tl_web_vitals'), '2.8: statistics off - a beacon is not counted');
        $text = $this->toolText('update_settings', ['settings' => ['stats' => true]]);
        $this->clearCache();
        $this->assertStringContainsString('"stats":"1"', $text, '3.2: update_settings stats=true answers 1');
        $this->assertSame('1', (string) $site->value("SELECT (LENGTH(value) - LENGTH(REPLACE(value, 'stats', ''))) DIV LENGTH('stats') FROM tl_settings WHERE name = 'extensions'"),
            '3.2: update_settings stats=true switches the Statistics feature on again, once');

        // the audit: p75 LCP from 2.0 s (30 measurements 35 days ago) to 3.0 s (30 today) is flagged, /services with one measurement is not
        $site->exec("INSERT INTO tl_web_vitals (day, path, metric, bucket, samples) VALUES (CURDATE() - INTERVAL 35 DAY, '/audit-pomalu', 'lcp', 3, 30), (CURDATE(), '/audit-pomalu', 'lcp', 5, 30)");
        $text = $this->toolText('site_audit', ['kind' => 'speed']);
        $this->assertStringContainsString('"path":"/audit-pomalu"', $text, '2.8: the site audit flags the slowed page');
        $this->assertMatchesRegularExpression('#3[.,]0 s#', $text, '2.8: the audit names the new p75 LCP');
        $this->assertStringNotContainsString('/services', $text, '2.8: the site audit flags only a page that got worse by more than 25 %');
        $site->exec("DELETE FROM tl_web_vitals WHERE path = '/audit-pomalu'");
    }

    #[Depends('testRealUserSpeedBeacon')]
    public function testRequiredGroupAndOfferedOptionsOnly(): void
    {
        $site = $this->site();
        $this->assertMatchesRegularExpression('#result=field&field=0#', $this->submitForm(['p2' => 'tick@example.cz']), 'a required group needs at least one ticked option');
        $this->submitForm(['p0' => ['Kitchen', 'Forged'], 'p1' => 'Hacked', 'p2' => 'tick@example.cz']);
        $stored = json_decode((string) $site->value("SELECT data FROM tl_enquiries WHERE email = 'tick@example.cz'"), true);
        $this->assertSame([['Services', 'Kitchen'], ['Product', 'Oak chair'], ['Email', 'tick@example.cz']], array_map(static fn (array $d): array => [$d[0], $d[1]], $stored),
            "ticked options (only offered ones) and the form's own hidden value are saved");
        $this->assertSame(self::$names, array_column($stored, 'name'), 'each answer carries the name it was posted under');
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testAccessibilityAndHandOverAudits(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Access 23', 'visible' => true, 'content' => '<p>Prices: <a href="/services">click here</a>.</p><table><tr><td>1</td></tr></table>']);
        $text = $this->toolText('site_audit', ['kind' => 'accessibility']);
        $this->assertStringContainsString('click here', $text, 'site audit: link texts');
        $this->assertStringContainsString('header cells', $text, 'site audit: tables');
        $this->assertStringContainsString('accessibility statement', $text, 'site audit: the accessibility statement');

        // 2.4 for agencies
        $this->assertPage('/admin.php?module=roles&action=new&preset=client', 200, 'name="name" value="Client"', message: '2.4: ready-made Client role fills the form');
        $this->assertDoesNotMatchRegularExpression('#"handover": ?"agency"#', $this->toolText('site_audit', ['kind' => 'handover']), 'hand-over check: no agency card, no agency check');
        $site->setting('agency_enabled', '1');
        $text = $this->toolText('site_audit', ['kind' => 'handover']);
        $this->assertMatchesRegularExpression('#"handover": ?"agency"#', $text, 'hand-over check: agency contact missing');
        $this->assertMatchesRegularExpression('#"handover": ?"smtp"#', $text, 'hand-over check: SMTP missing');

        $site->mcp('update_settings', ['settings' => ['agency_name' => 'Studio Test', 'agency_email' => 'help@studio.example', 'agency_phone' => '+420 777 123 456']]);
        $login = $site->client()->get('/admin.php')->body;
        $this->assertStringContainsString('Studio Test', $login, 'sign-in screen shows whom to ask for help');
        $this->assertStringContainsString('mailto:help@studio.example', $login, 'sign-in screen: the agency e-mail');
        $this->assertStringContainsString('tel:+420777123456', $login, 'sign-in screen: the agency phone');
        $this->assertPage('/admin.php?module=pages', 200, 'class="agency"', message: '2.4: admin footer shows the agency');
        $this->assertDoesNotMatchRegularExpression('#"handover": ?"agency"#', $this->toolText('site_audit', ['kind' => 'handover']), 'hand-over check: the agency contact is set');
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testCookieBarAsksConsentForLeadOrigins(): void
    {
        $site = $this->site();
        $site->mcp('update_settings', ['settings' => ['cookies_mode' => 'builtin', 'lead_attribution' => '1']]);
        $this->clearCache();
        $body = $site->client()->get('/leads-23')->body;
        $this->assertStringContainsString('data-category="marketing"', $body, 'cookie bar: marketing consent');
        $this->assertStringContainsString('tl-origin', $body, 'cookie bar: lead origin script');
        $this->assertStringContainsString('globalPrivacyControl', $body, 'cookie bar: Global Privacy Control');
        $this->assertStringContainsString('name="tl_landing"', $body, 'cookie bar: the form carries the origin field');
        $site->mcp('update_settings', ['settings' => ['lead_attribution' => '0']]);
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testCaptchaOnTopOfTheBuiltInProtection(): void
    {
        $site = $this->site();
        $this->startCaptcha();
        foreach ([['captcha_provider', 'turnstile'], ['captcha_site_key', 'test-site'], ['captcha_secret', 'test-secret']] as [$name, $value]) {
            $site->setting($name, $value);
        }
        $site->exec("DELETE FROM tl_ip_checks WHERE type IN ('formular','odber')");

        $form = $this->loadForm();
        $this->assertStringContainsString('<div class="tl-captcha" data-captcha="turnstile" data-sitekey="test-site" data-field="cf-turnstile-response"></div>', $form->body, 'CAPTCHA: the box of the Turnstile widget in the form');
        $this->assertStringNotContainsString('data-captcha-script', $form->body, 'CAPTCHA: no stand-in for the provider’s script on a site without TALEA_CAPTCHA_SCRIPT');
        $this->assertSame(0, substr_count($form->body, '<script src="https://challenges.cloudflare.com'), 'CAPTCHA: its script is not on the page: image/captcha.js loads it when the form comes near');
        $this->assertStringContainsString('/image/captcha.js', $form->body, 'CAPTCHA: the script that renders the widget and waits for its token');
        sleep(1);
        $this->assertStringContainsString('result=captcha', $this->captchaPost('fail@example.cz', ['cf-turnstile-response' => 'wrong']), 'CAPTCHA: a failed check is refused');
        $this->assertStringContainsString('result=captcha', $this->captchaPost('none@example.cz'), 'CAPTCHA: a form without the answer is refused');
        $this->captchaPost('pass@example.cz', ['cf-turnstile-response' => 'pass']);
        $this->assertSame('pass@example.cz', $site->value("SELECT GROUP_CONCAT(email ORDER BY email) FROM tl_enquiries WHERE email IN ('fail@example.cz','none@example.cz','pass@example.cz')"),
            'CAPTCHA: a passed check saves the enquiry, the failed ones not');

        $site->setting('captcha_provider', 'recaptcha');
        $form = $this->loadForm();
        $this->assertStringContainsString('name="g-recaptcha-response" value="" data-recaptcha="test-site"', $form->body, 'reCAPTCHA v3 field');
        $this->assertStringContainsString('recaptcha/api.js?render=test-site', $form->body, 'reCAPTCHA v3 script');
        sleep(1);
        $this->assertStringContainsString('result=captcha', $this->captchaPost('low@example.cz', ['g-recaptcha-response' => 'low']), 'reCAPTCHA v3: a low score is refused');

        self::stopCaptcha();
        $this->captchaPost('down@example.cz', ['g-recaptcha-response' => 'pass']);
        $site->setting('captcha_fail_open', '0');
        $this->assertStringContainsString('result=captcha', $this->captchaPost('closed@example.cz', ['g-recaptcha-response' => 'pass']), 'CAPTCHA: fail closed when the owner chose so');
        $this->assertSame('down@example.cz', $site->value("SELECT GROUP_CONCAT(email) FROM tl_enquiries WHERE email IN ('down@example.cz','closed@example.cz')"),
            "CAPTCHA: when the provider is down the owner's choice decides");

        $site->mcp('update_settings', ['settings' => ['captcha_secret' => 'stolen', 'captcha_provider' => 'hcaptcha', 'captcha_site_key' => 'other', 'captcha_fail_open' => '1']]);
        $this->assertSame('test-secret', $site->settingValue('captcha_secret'), 'CAPTCHA: Claude cannot set the secret key');
        $this->assertSame(['recaptcha', 'test-site', '0'], [$site->settingValue('captcha_provider'), $site->settingValue('captcha_site_key'), $site->settingValue('captcha_fail_open')],
            'CAPTCHA: nor switch the service, its site key or what happens when it is down – the administration asks for a proof for them');
        $this->assertStringNotContainsString('test-secret', $this->answerRaw($site->mcp('update_settings', [])), 'CAPTCHA: Claude cannot read the secret key');
        $site->exec("DELETE FROM tl_settings WHERE name LIKE 'captcha_%'");
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testGoogleTagManagerWithConsentMode(): void
    {
        $site = $this->site();
        // 3.3.2 (N27): Claude can no longer set GTM or Matomo - they load script their owner chooses
        $answer = $this->answerRaw($site->mcp('update_settings', ['settings' => ['gtm_id' => 'GTM-EVIL1', 'matomo_url' => 'https://evil.example/', 'matomo_id' => '1', 'ga4_id' => 'G-ABCD1234']]));
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_settings WHERE name IN ('gtm_id','matomo_url','matomo_id') AND value <> ''"), 'MCP: gtm_id and matomo_* are refused');
        $this->assertSame('G-ABCD1234', $site->settingValue('ga4_id'), 'MCP: ga4_id is still accepted');
        $this->assertStringContainsString('Google Tag Manager and Matomo load script', $answer, 'MCP: the refusal gives a reason');
        $site->mcp('update_settings', ['settings' => ['ga4_id' => '']]);

        $site->setting('gtm_id', 'GTM-TEST123');
        $site->mcp('update_settings', ['settings' => ['cookies_mode' => 'builtin']]);
        $this->clearCache();
        $body = $site->client()->get('/leads-23')->body;
        $this->assertStringContainsString('<script type="text/plain" data-gtm>(function(w,d,s,l,i)', $body, 'GTM: the container waits for the cookie bar');
        $this->assertStringContainsString("gtag('consent','default',{ad_storage:'denied'", $body, 'GTM: consent mode default');
        $this->assertStringContainsString("'dataLayer','GTM-TEST123'", $body, 'GTM: the container id');
        $this->assertStringContainsString('data-category="analytics"', $body, 'GTM: analytics category in the bar');
        $this->assertStringContainsString('data-category="marketing"', $body, 'GTM: marketing category in the bar');

        $site->mcp('update_settings', ['settings' => ['cookies_mode' => 'none']]);
        $this->clearCache();
        $body = $site->client()->get('/leads-23')->body;
        $this->assertStringContainsString('<script>(function(w,d,s,l,i)', $body, 'GTM: without a cookie bar the container loads right away');
        $this->assertStringNotContainsString("gtag('consent','default'", $body, 'GTM: without a cookie bar no consent mode');
        $site->setting('gtm_id', '');
        $site->mcp('update_settings', ['settings' => ['cookies_mode' => 'builtin']]);
        $this->clearCache();
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testSelfHostedAnalyticsAndAdvertisingPixels(): void
    {
        $site = $this->site();
        $settings = ['plausible_domain' => 'example.com', 'plausible_url' => 'https://plausible.example.com/', 'umami_id' => '94db1cb1-74f4-4a40-ad6c-962362670409',
            'umami_url' => 'https://umami.example.com', 'meta_pixel_id' => '1234567890123', 'google_ads_id' => 'AW-123456789'];
        foreach ($settings as $name => $value) {
            $site->setting($name, $value);
        }
        $this->clearCache();
        $body = $site->client()->get('/leads-23')->body;
        $this->assertStringContainsString('<script defer data-domain="example.com" src="https://plausible.example.com/js/script.js"></script>', $body, 'Plausible: a self-hosted address');
        $this->assertStringContainsString('<script defer data-website-id="94db1cb1-74f4-4a40-ad6c-962362670409" src="https://umami.example.com/script.js"></script>', $body, 'Umami: a self-hosted address, without consent');
        $this->assertMatchesRegularExpression('~<template data-consent="marketing"><script>!function\(f,b,e,v,n,t,s\).*fbq\(\'init\',"1234567890123"\).*</script>\n<script>.*gtag\(\'config\',"AW-123456789"\)~s', $body, 'Pixels: Meta and Google Ads wait for consent to marketing');
        $this->assertStringContainsString('data-category="marketing"', $body, 'Pixels: the bar offers marketing');
        $site->mcp('update_settings', ['settings' => ['meta_pixel_id' => '9876543210', 'umami_url' => 'https://evil.example/']]);
        $this->assertSame(['1234567890123', 'https://umami.example.com'], [$site->settingValue('meta_pixel_id'), $site->settingValue('umami_url')], 'MCP: pixels and script hosts are set only in the administration');

        $site->setting('plausible_url', '');
        $site->setting('umami_url', '');
        $this->clearCache();
        $body = $site->client()->get('/leads-23')->body;
        $this->assertStringContainsString('src="https://plausible.io/js/script.js"', $body, 'Plausible: empty address = plausible.io');
        $this->assertStringContainsString('src="https://cloud.umami.is/script.js"', $body, 'Umami: empty address = Umami Cloud');
        foreach (array_keys($settings) as $name) {
            $site->setting($name, '');
        }
        $this->clearCache();
    }

    #[Depends('testRequiredGroupAndOfferedOptionsOnly')]
    public function testWebsiteImportMigrationReportAndEnquiryImport(): void
    {
        $site = $this->site();
        $old = $site->workDir('oldsite');
        foreach (['our-story', 'blog/first-post', 'img', 'visit-us'] as $dir) {
            @mkdir($old . '/' . $dir, 0775, true);
        }
        $image = imagecreatetruecolor(400, 300);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 120, 90));
        imagepng($image, $old . '/img/team.png');
        file_put_contents($old . '/router.php', '<?php return false;');
        $port = $site->freePort();
        $origin = 'http://127.0.0.1:' . $port;
        file_put_contents($old . '/robots.txt', "User-agent: *\nSitemap: $origin/sitemap.xml\n");
        $sitemap = static fn (array $paths): string => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(static fn ($p) => "<url><loc>$origin$p</loc></url>", $paths)) . '</urlset>';
        file_put_contents($old . '/sitemap.xml', $sitemap(['/', '/our-story/', '/blog/first-post/']));
        file_put_contents($old . '/index.html', $this->oldPage('Welcome', 'The old home page', '<p>Old Oak makes furniture by hand in our workshop near the river, since many years, for homes and offices alike.</p>'));
        file_put_contents($old . '/our-story/index.html', $this->oldPage('About us', 'Who we are', '<p>We build oak furniture since 1990, for homes and offices across the region and beyond it, always by hand.</p><img src="/img/team.png" alt="Our team"><p><a href="/blog/first-post/">Read our story</a></p><div class="cookie-notice">We use cookies</div><p>Our tools id="</p><p title="><svg onload=alert(1)>">and</p><img src="/img/team.png" alt="q><svg onload=alert(2)>"><video src="/film.mp4" controls></video><p><a href="/files/price-list.pdf">Price list</a> <a href="/files/fake.pdf">Fake list</a></p>'));
        // #339: the old page's share image and its documents (one real PDF; a page of HTML named .pdf must not become a file)
        $about = file_get_contents($old . '/our-story/index.html');
        file_put_contents($old . '/our-story/index.html', str_replace('</head>', '<meta property="og:image" content="/img/team.png"></head>', (string) $about));
        @mkdir($old . '/files', 0775, true);
        file_put_contents($old . '/files/price-list.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        file_put_contents($old . '/files/fake.pdf', '<html><body>not a pdf</body></html>');
        file_put_contents($old . '/blog/first-post/index.html', '<!doctype html><html><head><title>Our first post | Old Oak</title><meta property="article:published_time" content="2024-05-06T09:00:00+02:00"></head><body><article><h1>Our first post</h1><p>Today we opened the new workshop for visitors, come and see how a table is made from a single oak.</p></article></body></html>');
        $site->startPhp($old, 'router.php', [], $port);

        $text = $this->pump('import_website', ['url' => $origin], 'import_id', 'finding');
        $this->assertSame('preview', $this->fieldOf($text, 'phase'), 'website import: the pages are shown before importing');
        $this->assertSame('3', $this->fieldOf($text, 'found'), 'website import: three pages found in the sitemap');
        $this->assertStringContainsString('/our-story', $text, 'website import: the preview lists the about page');
        $importId = $this->fieldOf($text, 'import_id');
        $this->toolText('import_website', ['import_id' => $importId, 'confirm' => true]);
        $text = $this->toolText('import_website', ['import_id' => $importId]);
        for ($i = 0; $i < 20 && $this->fieldOf($text, 'phase') === 'importing'; $i++) {
            $text = $this->toolText('import_website', ['import_id' => $importId]);
        }
        $this->assertSame('done', $this->fieldOf($text, 'phase'), 'website import finished');
        $attention = json_decode($text, true)['attention'] ?? [];
        $this->assertCount(2, $attention, 'website import: the video file and the document that is no document need the owner');
        $this->assertStringContainsString('A video file was not brought over', (string) ($attention[1] ?? ''), 'website import: and says so');
        $this->assertStringContainsString('fake.pdf could not be brought over', (string) ($attention[0] ?? ''), 'website import: a document that could not be brought over is reported (#339)');

        $this->assertSame('About us:0|Our first post:0:2024-05-06', $site->value("SELECT CONCAT((SELECT CONCAT(title, ':', visible) FROM tl_pages WHERE slug = 'our-story'), '|', (SELECT CONCAT(title, ':', visible, ':', DATE(published_at)) FROM tl_news WHERE title = 'Our first post'))"),
            'website import: pages hidden, the post as a hidden news item');
        $about = (string) $site->value("SELECT CONCAT(text, ' ', IFNULL(build, '')) FROM tl_pages WHERE slug = 'our-story'");
        $this->assertStringContainsString('oak furniture', $about, 'website import: the content is imported');
        $this->assertStringContainsString('media/', $about, 'website import: the image is in Media');
        $this->assertDoesNotMatchRegularExpression('#Old footer|Old home|We use cookies|src="http://127\.0\.0\.1#', $about, 'website import: no header, footer or cookie bar, no image from the old site');
        $this->assertStringContainsString('"type":"heading"', $about, 'website import: the content is in the builder');
        // 3.3.2 (N23, N30): markup in attribute values of the old site stays text, and an imported page never gets Custom HTML
        $aboutText = (string) $site->value("SELECT text FROM tl_pages WHERE slug = 'our-story'");
        $this->assertStringNotContainsString('<svg', $aboutText, 'website import: attribute text never becomes markup');
        $this->assertStringContainsString('alt="q&gt;&lt;svg onload=alert(2)&gt;"', $aboutText, 'website import: attribute text stays escaped text');
        $this->assertStringNotContainsString('"type":"custom_html"', $about, 'website import: no Custom HTML from the old site');
        // #339: documents of the old site go into Media, a fake one stays where it was; the old title and share image become SEO fields
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_media WHERE image_path LIKE 'media/%.pdf'"), 'website import: the real PDF is in Media, the fake one is not');
        $this->assertMatchesRegularExpression('#href="/media/[^"]+\.pdf"#', $aboutText, 'website import: the link points at Media');
        $this->assertStringContainsString('href="' . $origin . '/files/fake.pdf"', $aboutText, 'website import: the fake document keeps its old address (it still works there; the attention line names it)');
        $this->assertSame('About us | Old Oak', (string) $site->value("SELECT seo_title FROM tl_pages WHERE slug = 'our-story'"), 'website import: the old <title> is the SEO title');
        $this->assertStringStartsWith('media/', (string) $site->value("SELECT image FROM tl_pages WHERE slug = 'our-story'"), 'website import: the share image is in Media');
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_redirects WHERE from_path = 'blog/first-post' AND to_path LIKE 'news/%'"), 'website import: the old address of the post redirects');

        $text = $this->pump('import_website', ['url' => $origin], 'import_id', 'finding');
        $importId = $this->fieldOf($text, 'import_id');
        $this->toolText('import_website', ['import_id' => $importId, 'confirm' => true]);
        $text = $this->toolText('import_website', ['import_id' => $importId]);
        for ($i = 0; $i < 20 && $this->fieldOf($text, 'phase') === 'importing'; $i++) {
            $text = $this->toolText('import_website', ['import_id' => $importId]);
        }
        $this->assertSame('{"new_pages":0,"new_news":0,"images":0,"documents":0,"redirects":0,"skipped":3,"failed":0,"parents":0}', $this->fieldOf($text, 'result'), 'website import: running it again skips what is already there');

        // 2.7: the migration report - a fourth old page with a form that nothing on the new site answers
        file_put_contents($old . '/visit-us/index.html', $this->oldPage('Contact', 'Write to us', '<p>Write to us about a table, a chair or a whole kitchen and we answer within two working days, promised.</p><form action="/send"><input name="email"><textarea name="message"></textarea></form>'));
        file_put_contents($old . '/sitemap.xml', $sitemap(['/', '/our-story/', '/blog/first-post/', '/visit-us/']));
        $report = $this->reportDone($origin);
        // the old home lands on the starter Home: an error until the imported home is set (#340)
        $this->assertSame('{"addresses":4,"checked":4,"ok":1,"redirected":0,"not_published":2,"missing":1,"errors":2,"warnings":3,"old_site_reachable":true}', $this->fieldOf($report, 'summary'),
            'migration report: four old addresses - the imported ones not published yet, the contact page missing');
        $this->assertStringContainsString('/visit-us', $report, 'migration report: the contact address is listed');
        $this->assertMatchesRegularExpression('#form_missing|missing#', $report, 'migration report: the missing page is flagged');
        $this->assertStringContainsString('site_checks', $report, 'migration report: the checks of the whole site');
        $move = json_decode($this->toolText('site_audit', []), true)['move'] ?? null;
        $this->assertGreaterThanOrEqual(2, $move['pages_imported'] ?? 0, 'site audit: the move status counts the imported pages');
        $this->assertGreaterThanOrEqual(1, $move['layout_pending'] ?? 0, 'site audit: and the layouts still to rebuild');
        $this->assertSame([true, false], [$move['report']['done'] ?? null, $move['report']['clean'] ?? null], 'site audit: and says the latest report is not clean');

        $site->mcp('save_redirect', ['from' => '/visit-us', 'to' => '/our-story']);
        $site->exec("UPDATE tl_pages SET visible = 1 WHERE slug = 'our-story'");
        $this->assertSame('{"addresses":4,"checked":4,"ok":2,"redirected":1,"not_published":1,"missing":0,"errors":2,"warnings":2,"old_site_reachable":true}', $this->fieldOf($this->reportDone($origin), 'summary'),
            'migration report: after a redirect and publishing, the contact address redirects (but the form is gone)');
        // the target page shows a form through a component: the form is there
        $component = $this->firstId($site->mcp('save_component', ['name' => 'Report form']));
        $build = $site->value("SELECT build FROM tl_pages WHERE slug = 'our-story'");
        $site->exec('UPDATE tl_components SET build = ? WHERE component_id = ?', ['{"v":1,"children":[{"id":"rf00001","type":"form","tag":"form","content":{}}]}', $component]);
        $site->exec("UPDATE tl_pages SET build = ? WHERE slug = 'our-story'", ['{"v":1,"children":[{"id":"rf00002","type":"component","tag":"div","content":{"component":"' . $component . '"}}]}']);
        $this->assertSame(1, json_decode($this->fieldOf($this->reportDone($origin), 'summary'), true)['errors'] ?? null, 'migration report: a form inside a component of the target page counts (the one error left is the old home on the starter Home)');
        $site->exec("UPDATE tl_pages SET build = ? WHERE slug = 'our-story'", [$build]);
        $site->exec('DELETE FROM tl_components WHERE component_id = ?', [$component]);
        $site->exec("UPDATE tl_pages SET visible = 0 WHERE slug = 'our-story'");
        $site->exec("DELETE FROM tl_redirects WHERE from_path = 'visit-us'");

        // 2.7: old form entries (e.g. Breakdance submissions) come over into Enquiries, once
        $entries = [
            ['date' => '2025-03-14 09:30', 'form' => 'Contact', 'page' => '/visit-us', 'fields' => ['Name' => 'Jana Old', 'E-mail' => 'jana.old@example.cz', 'Message' => 'A table please']],
            ['date' => '2025-03-15 10:00', 'form' => 'Contact', 'fields' => [['label' => 'Phone', 'value' => '777 000 111']]],
        ];
        $first = $this->toolText('import_enquiries', ['source' => 'breakdance', 'entries' => $entries]);
        $this->assertSame('2|2:jana.old@example.cz:1', $this->fieldOf($first, 'imported') . '|' . $site->value("SELECT CONCAT(COUNT(*), ':', MAX(email), ':', MIN(status)) FROM tl_enquiries WHERE source = 'import:breakdance'"),
            'import_enquiries: two old entries imported');
        $second = $this->toolText('import_enquiries', ['source' => 'breakdance', 'entries' => $entries]);
        $this->assertSame('0:2', $this->fieldOf($second, 'imported') . ':' . $this->fieldOf($second, 'already_imported'), 'import_enquiries: a second run skips them');
        $expiring = [['date' => '2019-01-05 10:00', 'form' => 'Contact', 'fields' => ['Name' => 'Very Old']]];
        $refused = $this->toolText('import_enquiries', ['source' => 'breakdance', 'entries' => $expiring]);
        $this->assertSame('0:1', $this->fieldOf($refused, 'imported') . ':' . $this->fieldOf($refused, 'refused_expiring'), 'import_enquiries: an entry the clean-up would delete is refused');
        $forced = $this->toolText('import_enquiries', ['source' => 'breakdance', 'entries' => $expiring, 'allow_expiring' => true]);
        $this->assertSame('1', $this->fieldOf($forced, 'imported'), 'import_enquiries: allow_expiring imports it');
    }

    /** Starts a migration report and polls it until it is done; returns the last answer text. */
    private function reportDone(string $origin): string
    {
        $text = $this->toolText('migration_report', ['url' => $origin]);
        $id = $this->fieldOf($text, 'report_id');
        for ($i = 0; $i < 20 && $this->fieldOf($text, 'phase') !== 'done'; $i++) {
            $text = $this->toolText('migration_report', ['report_id' => $id]);
        }

        return $text;
    }

    /** #340: an import takes the address of an untouched starter page, never the home page's; the preview offers the choice. */
    public function testWebsiteImportReplacesUntouchedStarterPages(): void
    {
        $site = $this->site();
        $old = $site->workDir('oldsite-starters');
        foreach (['contact', 'services/heating'] as $dir) {
            @mkdir($old . '/' . $dir, 0775, true);
        }
        file_put_contents($old . '/router.php', '<?php return false;');
        $port = $site->freePort();
        $origin = 'http://127.0.0.1:' . $port;
        file_put_contents($old . '/robots.txt', "User-agent: *\nSitemap: $origin/sitemap.xml\n");
        file_put_contents($old . '/sitemap.xml', '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode('', array_map(static fn ($p) => "<url><loc>$origin$p</loc></url>", ['/', '/contact/', '/services/heating/'])) . '</urlset>');
        file_put_contents($old . '/index.html', $this->oldPage('Welcome', 'The old home page', '<p>Old Oak makes furniture by hand in our workshop near the river, since many years, for homes and offices alike.</p>'));
        file_put_contents($old . '/contact/index.html', $this->oldPage('Contact', 'Write to us', '<p>Write to us about a table, a chair or a whole kitchen and we answer within two working days, promised.</p>'));
        file_put_contents($old . '/services/heating/index.html', $this->oldPage('Heating', 'Our heating', '<p>We build wooden benches that hide your radiators and keep the room warm and quiet for all the winter.</p>'));
        $site->startPhp($old, 'router.php', [], $port);

        $starters = array_column($site->rows("SELECT slug FROM tl_pages WHERE deleted_at IS NULL AND slug IN ('home', 'contact') ORDER BY slug"), 'slug');
        $this->assertContains('contact', $starters, 'the installer made a Contact page');
        $this->assertNotSame('', (string) $site->settingValue('starter_pages'), 'the installer recorded its starter pages');

        $text = $this->pump('import_website', ['url' => $origin], 'import_id', 'finding');
        $this->assertSame('preview', $this->fieldOf($text, 'phase'));
        $offered = array_column(json_decode($text, true)['starter_pages'] ?? [], 'action', 'old_address');
        $this->assertSame('replace', $offered['/contact'] ?? null, 'the preview offers to replace the starter Contact page');
        $this->assertSame('home', $offered['/'] ?? null, 'the home page is never replaced');
        $importId = $this->fieldOf($text, 'import_id');
        $this->toolText('import_website', ['import_id' => $importId, 'confirm' => true]);
        $text = $this->toolText('import_website', ['import_id' => $importId]);
        for ($i = 0; $i < 20 && $this->fieldOf($text, 'phase') === 'importing'; $i++) {
            $text = $this->toolText('import_website', ['import_id' => $importId]);
        }
        $this->assertSame('done', $this->fieldOf($text, 'phase'));

        $this->assertSame('0', (string) $site->value("SELECT visible FROM tl_pages WHERE slug = 'contact' AND deleted_at IS NULL"), 'the imported page has the address, hidden');
        $this->assertNotNull($site->value("SELECT deleted_at FROM tl_pages WHERE slug = 'contact-starter'"), 'the starter Contact page is in the trash');
        $this->assertMatchesRegularExpression('/^home-\d+$/', (string) $site->value('SELECT slug FROM tl_pages WHERE import_source = ?', [$origin . '/']), 'the old home page is a hidden page beside the starter Home');
        $this->assertNull($site->value("SELECT deleted_at FROM tl_pages WHERE slug = 'home'"));
        $result = json_decode($text, true)['starter_pages_result'] ?? [];
        $this->assertSame('/contact', $result['replaced'][0]['address'] ?? null, 'the result lists what was replaced');
        $this->assertSame('home', $result['kept'][0]['why'] ?? null, 'and what was kept');

        // nested addresses keep their structure: services/heating below a hidden empty parent
        $this->assertSame('services', (string) $site->value("SELECT p.slug FROM tl_pages c JOIN tl_pages p ON p.page_id = c.parent_id WHERE c.slug = 'services/heating'"), 'the nested address is a child page');
    }

    public function testSignInThroughTheConsentPageAndDisconnectingAnApp(): void
    {
        $site = $this->site();
        $client = $this->registerClient();
        $this->exchangeCode($client, $this->authorizationCode($site->admin(), $client, 'abc'));
        $this->assertGreaterThan(0, (int) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE client_id = ?', [$client]), 'the connected app has tokens');

        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'login'"); // the sign-in limit per address was used up by the account lock test
        $visitor = $site->client('consent');
        $visitor->get('/oauth/authorize?response_type=code&client_id=' . $client . '&redirect_uri=' . self::REDIRECT_URI . '&code_challenge=' . $this->pkceChallenge() . '&code_challenge_method=S256&state=new');
        $csrf = $visitor->get('/admin.php?action=oauth')->csrf();
        $redirect = $visitor->post('/admin.php', ['_csrf' => $csrf, 'username' => 'admin', 'password' => $site->password])->redirect;
        $this->assertStringContainsString('/admin/oauth', $redirect, 'a signed-out person returns to the consent page after signing in');

        $account = $site->admin()->get('/admin.php?action=account&tab=claude');
        $this->assertStringContainsString('Connected applications', $account->body, 'the connected app in My account');
        $site->admin()->post('/admin.php?action=account', ['_csrf' => $account->csrf(), 'disconnect_client' => $client]);
        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE client_id = ?', [$client]), 'disconnecting the app deletes its tokens');
    }
}
