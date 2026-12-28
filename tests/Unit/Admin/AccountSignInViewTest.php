<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\View;
use Talea\Tests\Support\FakeSettings;

/** Two-factor sign-in and passkeys rendering on My account (TALEA-173, TALEA-174). */
final class AccountSignInViewTest extends TestCase
{
    private string $stubDir = '';

    protected function setUp(): void
    {
        $this->stubDir = sys_get_temp_dir() . '/talea-account-view-' . bin2hex(random_bytes(4));
        mkdir($this->stubDir . '/admin', 0o777, true);
        file_put_contents($this->stubDir . '/admin/fresh_proof.php', '<div class="row"><label>proof</label></div>');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
        if ($this->stubDir !== '' && is_file($this->stubDir . '/admin/fresh_proof.php')) {
            unlink($this->stubDir . '/admin/fresh_proof.php');
            rmdir($this->stubDir . '/admin');
            rmdir($this->stubDir);
        }
    }

    /** @param list<array<string, mixed>> $keys */
    private function renderSignInTab(string $totpSecret, array $keys, int $codesLeft, string $lang, string $register): string
    {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([$this->stubDir, TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_url' => 'https://example.test']));

        return Language::runWith($lang, fn (): string => $view->render('admin/account', [
            'app' => $app,
            'username' => ['username' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test', 'admin' => 2, 'totp_secret' => $totpSecret],
            'csrf' => '<input type="hidden" name="_csrf" value="tok">',
            'tab' => 'sign-in',
            'backupCodes' => [],
            'newSecret' => '',
            'uri' => '',
            'codesLeft' => $codesLeft,
            'claude' => false,
            'keys' => $keys,
            'passkeyOnlyWanted' => false,
            'siteRequires' => false,
            'workingKeys' => count($keys),
            'remembered' => 0,
            'tokens' => [],
            'apps' => [],
            'newToken' => '',
            'mcpUrl' => 'https://example.test/mcp',
        ]), 'admin-', $register);
    }

    /** @return list<array<string, mixed>> */
    private function makeKeys(int $count): array
    {
        $keys = [];
        for ($i = 1; $i <= $count; $i++) {
            $keys[] = [
                'public_id' => sprintf('00000000-0000-4000-8000-00000000000%d', $i),
                'name' => $i === 1 ? 'MacBook Pro' : 'Phone',
                'created_at' => '2026-12-27 10:00:00',
                'used_at' => null,
                'rp_id' => 'example.test',
                'discoverable' => 1,
            ];
        }

        return $keys;
    }

    /** Extracts the HTML of the fieldset whose legend matches $legend. */
    private function fieldsetByLegend(string $html, string $legend): string
    {
        $pattern = '#<fieldset><legend>' . preg_quote($legend, '#') . '</legend>.*?</fieldset>#s';
        $this->assertSame(1, preg_match($pattern, $html, $m), "fieldset '{$legend}' is rendered once");

        return $m[0];
    }

    public function testBackupCodeCountAppearsOnceAndTwoFactorStatusMatchesAcrossLanguages(): void
    {
        $locales = [
            'en' => [
                'lang' => 'en', 'register' => '', 'twoFa' => 'Two-factor sign-in', 'backup' => 'Backup codes',
                'badge' => 'on', 'codes' => 'Backup codes left: 8.',
                'passkeys' => 'Your passkeys protect the sign-in.',
                'app' => 'Your authenticator app protects the sign-in.',
                'both' => 'Your passkeys and authenticator app protect the sign-in.',
            ],
            'de-formal' => [
                'lang' => 'de', 'register' => 'formal', 'twoFa' => 'Zwei-Faktor-Anmeldung', 'backup' => 'Backup-Codes',
                'badge' => 'aktiviert', 'codes' => 'Verbleibende Backup-Codes: 8.',
                'passkeys' => 'Ihre Passkeys schützen die Anmeldung.',
                'app' => 'Ihre Authenticator-App schützt die Anmeldung.',
                'both' => 'Ihre Passkeys und Ihre Authenticator-App schützen die Anmeldung.',
            ],
            'de-informal' => [
                'lang' => 'de', 'register' => 'informal', 'twoFa' => 'Zwei-Faktor-Anmeldung', 'backup' => 'Backup-Codes',
                'badge' => 'aktiviert', 'codes' => 'Verbleibende Backup-Codes: 8.',
                'passkeys' => 'Deine Passkeys schützen die Anmeldung.',
                'app' => 'Deine Authenticator-App schützt die Anmeldung.',
                'both' => 'Deine Passkeys und deine Authenticator-App schützen die Anmeldung.',
            ],
        ];

        $states = [
            'passkeys' => ['', $this->makeKeys(1)],
            'app' => ['JBSWY3DPEHPK3PXP', []],
            'both' => ['JBSWY3DPEHPK3PXP', $this->makeKeys(2)],
        ];

        foreach ($locales as $localeName => $l) {
            foreach ($states as $stateName => [$secret, $keys]) {
                $html = $this->renderSignInTab($secret, $keys, 8, $l['lang'], $l['register']);

                $this->assertSame(1, substr_count($html, $l['codes']), "{$localeName}/{$stateName}: backup codes count appears exactly once");

                $twoFaBox = $this->fieldsetByLegend($html, $l['twoFa']);
                $backupBox = $this->fieldsetByLegend($html, $l['backup']);

                $this->assertStringNotContainsString($l['codes'], $twoFaBox, "{$localeName}/{$stateName}: Two-factor box does not repeat backup code count");
                $this->assertStringContainsString('<span class="badge badge-published">' . $l['badge'] . '</span> ' . $l[$stateName], $twoFaBox, "{$localeName}/{$stateName}: Two-factor box shows status and short sentence");
                $this->assertStringContainsString($l['codes'], $backupBox, "{$localeName}/{$stateName}: Backup codes box shows remaining count");
            }

            // Neither TOTP nor passkey: no Backup codes box and no count anywhere
            $noneHtml = $this->renderSignInTab('', [], 0, $l['lang'], $l['register']);
            $this->assertStringNotContainsString('<legend>' . $l['backup'] . '</legend>', $noneHtml, "{$localeName}/none: no Backup codes box");
            $this->assertStringNotContainsString($l['codes'], $noneHtml, "{$localeName}/none: no backup code count");
        }
    }

    public function testPasskeyTableAndSpacingRule(): void
    {
        $noneHtml = $this->renderSignInTab('', [], 0, 'en', '');
        $oneHtml = $this->renderSignInTab('', $this->makeKeys(1), 8, 'en', '');
        $twoHtml = $this->renderSignInTab('', $this->makeKeys(2), 8, 'en', '');

        $this->assertStringNotContainsString('<div class="tab-wrap">', $noneHtml, 'no passkey renders no table wrapper');
        $this->assertStringContainsString('<div class="tab-wrap">', $oneHtml, 'one passkey renders the table wrapper');
        $this->assertStringContainsString('<div class="tab-wrap">', $twoHtml, 'multiple passkeys render the table wrapper');
        $this->assertGreaterThan(
            strpos($oneHtml, '<div class="tab-wrap">'),
            strpos($oneHtml, 'for="passkey-name"'),
            'Device name row follows the passkey table wrapper',
        );

        $css = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $this->assertMatchesRegularExpression('/\.form\s+\.tab-wrap:has\(~\s*\.row\)\s*\{\s*margin-bottom:\s*\d+px;\s*\}/', $css, 'admin.css separates a form table from following field rows');
    }
}
