<?php

declare(strict_types=1);

namespace Talea\Tests\Site\EnglishInstall;

use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Group;

/** The installer wizard: a step is checked when it is sent, a look card shows the real preview, the preview answers 404 for unknown keys, the last step installs. */
#[Group('site')]
final class InstallerWizardTest extends SiteTestCase
{
    protected static function siteOptions(): array
    {
        return ['freshInstall' => true, 'language' => 'en', 'siteName' => 'Acme', 'doneText' => 'Done, your website is running', 'extensions' => [], 'enabledExtensions' => '', 'login' => false];
    }

    /** The installer deletes itself and writes config.php; put it back. */
    protected function setUp(): void
    {
        parent::setUp();
        @unlink($this->site()->path('config.php'));
        copy(dirname(__DIR__, 3) . '/install.php', $this->site()->path('install.php'));
    }

    /** @param array<string, mixed> $fields */
    private function post(array $fields): string
    {
        return $this->site()->client('installer')->post('/install.php', ['language' => 'en', 'register' => 'informal'] + $fields)->body;
    }

    public function testStepIsCheckedWhenSent(): void
    {
        $body = $this->post(['step' => 'website', 'go' => 'next', 'site_name' => '', 'site_language' => 'en', 'time_zone' => 'Europe/London']);
        $this->assertStringContainsString('Fill in the site name.', $body, 'an empty site name is reported on the step');
        $this->assertStringContainsString('name="step" value="website"', $body, 'and the wizard stays on it');
        $body = $this->post(['step' => 'website', 'go' => 'next', 'site_name' => 'Acme', 'site_language' => 'en', 'time_zone' => 'Europe/London']);
        $this->assertStringContainsString('name="step" value="business"', $body, 'a valid step leads to the next one');
        $this->assertStringContainsString('name="site_name" value="Acme"', $body, 'and its answers travel in hidden fields');
    }

    public function testSwitchingLanguageInStepOneUpdatesDefaultSiteNameWithoutOverwritingCustomInput(): void
    {
        $switchedDefault = $this->post([
            'step' => 'website',
            'switch' => 'de:informal',
            'site_name' => 'My website',
            'site_language' => 'en',
            'time_zone' => 'Europe/London',
        ]);
        $this->assertStringContainsString('name="site_name" class="textfield wide" value="Meine Website"', $switchedDefault, 'untouched English default becomes German default');

        $switchedCustom = $this->post([
            'step' => 'website',
            'switch' => 'de:informal',
            'site_name' => 'Atelier Nord',
            'site_language' => 'en',
            'time_zone' => 'Europe/London',
        ]);
        $this->assertStringContainsString('name="site_name" class="textfield wide" value="Atelier Nord"', $switchedCustom, 'user-entered site name must not be overwritten');
    }

    public function testTheBusinessStepOffersAMoveFromAnotherPlatform(): void
    {
        $body = $this->post(['step' => 'website', 'go' => 'next', 'site_name' => 'Acme', 'site_language' => 'en', 'time_zone' => 'Europe/London']);
        $this->assertStringContainsString('value="move"', $body, 'the business step lists the move');
        $this->assertStringContainsString('Move a site here from WordPress or another platform', $body);
        $body = $this->post(['step' => 'business', 'go' => 'next', 'blueprint' => 'move', 'site_name' => 'Acme', 'site_language' => 'en']);
        $this->assertStringNotContainsString('Choose what kind of business it is.', $body, 'the move is a valid choice');
        $this->assertStringContainsString('name="step" value="look"', $body, 'it goes on to the look');
    }

    public function testLookCardShowsThePreview(): void
    {
        $body = $this->post(['step' => 'look', 'blueprint' => 'restaurant', 'look' => 'noir', 'site_name' => 'Acme', 'site_language' => 'en']);
        $this->assertStringContainsString('name="step" value="look"', $body, 'a look card keeps the step');
        $this->assertStringContainsString('value="noir" formnovalidate aria-pressed="true"', $body, 'the pressed card is Noir');
        $this->assertStringContainsString('preview=noir', $body, 'the frame points at the preview of that look');
        $body = $this->post(['step' => 'look', 'go' => 'next', 'blueprint' => 'restaurant', 'look_kept' => 'brasserie', 'site_name' => 'Acme']);
        $this->assertStringContainsString('name="step" value="features"', $body);
        $this->assertStringContainsString('name="look" value="brasserie"', $body, 'the look travels on');
    }

    public function testPreviewIsTheRealHomePage(): void
    {
        $client = $this->site()->client('installer');
        $page = $client->get('/install.php?preview=harbor&language=en');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('/image/template.css', $page->body, 'rendered by the site\'s own pipeline');
        $this->assertStringContainsString('--tl-color-primary', $page->body, 'with the look\'s design tokens');
        $this->assertSame(404, $client->get('/install.php?preview=nope&language=en')->status);
        $this->assertSame(404, $client->get('/install.php?preview=harbor&language=zz')->status);
        $this->assertSame(404, $client->get('/install.php?preview=harbor&language=en&register=casual')->status, 'an unknown register');
        $this->assertSame(200, $client->get('/install.php?preview=harbor&language=de&register=formal')->status);
    }

    public function testLastStepInstalls(): void
    {
        $site = $this->site();
        // a database of its own: index names are not prefixed on PostgreSQL and SQLite, so a second set of tables in the site's database collides
        $database = $site->database . '_wz';
        $sqliteFile = $site->path('storage/database/' . $database . '.sqlite'); // the installer creates an SQLite file there itself
        $admin = TestDatabase::isSqlite() ? null : TestDatabase::admin();
        if ($admin !== null) {
            TestDatabase::create($admin, $database);
        }
        try {
            $fields = ['step' => 'account', 'go' => 'next', 'site_name' => 'Wizard Ltd', 'site_language' => 'en', 'time_zone' => 'Europe/London', 'blueprint' => 'restaurant', 'look' => 'brasserie',
                'username' => 'wizard', 'name' => 'Wiz', 'email' => '', 'password' => $site->password, 'password2' => 'other-password', 'extensions' => ['news'],
                'db_driver' => TestDatabase::driver(), 'db_host' => TestDatabase::server()['host'], 'db_port' => TestDatabase::server()['port'], 'db_name' => $database . (TestDatabase::isSqlite() ? '.sqlite' : ''),
                'db_user' => TestDatabase::server()['username'], 'db_password' => TestDatabase::server()['password'], 'db_prefix' => 'wz_'];
            $this->assertStringContainsString('The passwords do not match.', $this->post($fields), 'the account step reports mismatching passwords');
            $this->assertStringContainsString('Done, your website is running', $this->post(['password2' => $site->password] + $fields), 'the last step installs');
            $pdo = $admin === null ? new \PDO('sqlite:' . $sqliteFile) : TestDatabase::connect($database);
            $this->assertSame('Wizard Ltd', $pdo->query("SELECT value FROM wz_settings WHERE name = 'site_name'")->fetchColumn());
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM wz_collections WHERE preset = 'menu'")->fetchColumn(), 'the blueprint made its collections');
        } finally {
            unset($pdo);
            if ($admin !== null) {
                TestDatabase::drop($admin, $database);
            }
            array_map('unlink', glob($sqliteFile . '*') ?: []);
        }
    }

    public function testACraftedLastStepCannotSkipEarlierSteps(): void
    {
        $site = $this->site();
        $fields = ['step' => 'account', 'go' => 'next', 'site_name' => 'Acme', 'site_language' => 'en', 'time_zone' => 'Europe/London', 'blueprint' => '', 'username' => 'wizard', 'password' => $site->password, 'password2' => $site->password,
            'db_driver' => TestDatabase::driver(), 'db_name' => $site->database . (TestDatabase::isSqlite() ? '.sqlite' : ''), 'db_prefix' => 'cr_'];
        $body = $this->post(['site_name' => ''] + $fields);
        $this->assertStringContainsString('name="step" value="website"', $body, 'an empty site name sends the wizard back to the website step');
        $this->assertStringContainsString('Fill in the site name.', $body);
        $body = $this->post(['blueprint' => 'nope'] + $fields);
        $this->assertStringContainsString('name="step" value="business"', $body, 'an unknown business type sends it back to that step');
        $this->assertStringContainsString('Choose what kind of business it is.', $body);
        $this->assertStringNotContainsString('Done, your website is running', $body);
    }

    public function testBackAndTheSidebarNeverJumpAheadAndALanguageSwitchKeepsTheAnswers(): void
    {
        $base = ['step' => 'business', 'site_name' => 'Acme', 'site_language' => 'en', 'time_zone' => 'Europe/London', 'blueprint' => 'clinic'];
        $this->assertStringContainsString('name="step" value="website"', $this->post(['go' => 'prev'] + $base), 'Back goes one step back');
        $this->assertStringContainsString('name="step" value="business"', $this->post(['go' => 'account'] + $base), 'the sidebar cannot lead ahead');
        $this->assertStringContainsString('name="step" value="website"', $this->post(['go' => 'website'] + $base), 'but it leads back');
        $body = $this->post(['switch' => 'de:formal'] + $base);
        $this->assertStringContainsString('name="step" value="business"', $body, 'a language switch keeps the step');
        $this->assertStringContainsString('Um welche Art von Unternehmen geht es?', $body, 'in the new language');
        $this->assertStringContainsString('value="clinic" checked', $body, 'with the answer');
        $this->assertStringContainsString('name="register" value="formal"', $body);
    }

    public function testWithoutAPreviewTheLookStepStillWorks(): void
    {
        $folder = $this->site()->path('storage/cache/install-preview');
        is_dir($folder) && rename($folder, $folder . '.away');
        file_put_contents($folder, 'not a folder'); // the preview cannot be built here
        try {
            $body = $this->post(['step' => 'look', 'go' => 'next', 'blueprint' => '', 'look_kept' => '', 'site_name' => 'Acme']);
            $this->assertStringContainsString('name="step" value="features"', $body, 'the step goes on');
            $body = $this->post(['step' => 'look', 'blueprint' => '', 'look' => 'noir', 'site_name' => 'Acme']);
            $this->assertStringNotContainsString('<iframe', $body, 'and shows no frame');
            $this->assertStringContainsString('aria-pressed="true"', $body);
        } finally {
            unlink($folder);
            is_dir($folder . '.away') && rename($folder . '.away', $folder);
        }
    }
}
