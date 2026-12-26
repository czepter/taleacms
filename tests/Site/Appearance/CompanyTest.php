<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Appearance;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/** Company details in the settings, in structured data and on the contact page (was: the company section of tools/test.sh). */
#[Group('site')]
final class CompanyTest extends SiteTestCase
{
    /** @return array<string, string> */
    private function company(string $hours): array
    {
        return [
            'tab' => 'company', 'company_name' => 'Test Company Ltd.', 'company_type' => 'HomeAndConstructionBusiness', 'company_id' => '12345678',
            'company_vat_id' => 'GB123456789', 'company_street' => '12 Long Street', 'company_city' => 'London', 'company_postcode' => 'SW1A 1AA', 'company_country' => 'GB',
            'company_phone' => '+44 20 7946 0958', 'company_hours' => $hours, 'company_map' => 'https://maps.example.com/abc', 'company_gps' => '50.0875, 14.4213',
        ];
    }

    /** TALEA-145: a site that never saved a country has none – the form is empty and the structured data name no country */
    public function testAFreshSiteHasNoCountry(): void
    {
        $form = $this->assertPage('/admin.php?module=business', 200, 'name="company_country"', message: 'settings/company');
        $this->assertSame(1, preg_match('/<input[^>]*name="company_country"[^>]*>/', $form->body, $input), 'the country field');
        $this->assertStringContainsString('value=""', $input[0], 'the field is empty, not CZ');
        $this->assertSame('', $this->site()->settingValue('company_country'), 'nothing is stored for the country');

        $this->site()->clearPageCache();
        $this->assertStringNotContainsString('addressCountry', $this->site()->client()->get('/')->body, 'the structured data of the home page name no country');
    }

    public function testTheSettingsScreenOffersTheOpeningHours(): void
    {
        $this->assertPage('/admin.php?module=business', 200, 'name="company_hours"', message: 'settings/company');
    }

    public function testCompanyDetailsAreSaved(): void
    {
        $this->adminPost('/admin.php?module=settings&action=save', $this->company("Mon–Fri 8:00–17:00\nSat 9–12"), '/admin.php?module=business');

        $this->assertSame('12345678', $this->site()->settingValue('company_id'), 'company details saved');
    }

    #[Depends('testCompanyDetailsAreSaved')]
    public function testAnIncomprehensibleOpeningHoursTextIsRejected(): void
    {
        $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'company', 'company_type' => 'LocalBusiness', 'company_country' => 'GB', 'company_hours' => 'anytime'], '/admin.php?module=business');

        $this->assertSame('1', (string) $this->site()->value("SELECT value LIKE '%8:00%' AND value NOT LIKE '%anytime%' FROM tl_settings WHERE name = 'company_hours'"), 'an incomprehensible opening hours text is rejected');
    }

    #[Depends('testAnIncomprehensibleOpeningHoursTextIsRejected')]
    public function testTheCompanyIsInTheStructuredDataOfTheHomePage(): void
    {
        $this->adminPost('/admin.php?module=settings&action=save', $this->company('Mon–Fri 8:00–17:00'), '/admin.php?module=business');
        $this->site()->clearPageCache();

        $home = $this->site()->client()->get('/');

        foreach (['"@type":"HomeAndConstructionBusiness"', '"openingHoursSpecification"', '"latitude":50.0875', '"vatID":"GB123456789"'] as $needle) {
            $this->assertStringContainsString($needle, $home->body, 'the company in structured data (LocalBusiness, opening hours, coordinates)');
        }
    }

    #[Depends('testTheCompanyIsInTheStructuredDataOfTheHomePage')]
    public function testTheContactPageListsTheCompanyDetails(): void
    {
        $contact = $this->site()->client()->get('/contact');

        foreach (['12 Long Street<br>SW1A 1AA London', 'href="tel:+442079460958"', '<li>Mon–Fri 8:00–17:00</li>', 'Company ID 12345678, VAT ID GB123456789'] as $needle) {
            $this->assertStringContainsString($needle, $contact->body, 'the contact page lists the company details from the settings');
        }
    }

    #[Depends('testTheContactPageListsTheCompanyDetails')]
    public function testAnInvalidTypeOverMcpNamesTheAllowedValues(): void
    {
        $result = $this->site()->mcpResult('update_settings', ['settings' => ['company_type' => 'Robot']]);

        $this->assertStringContainsString('Allowed: Organization, LocalBusiness,', (string) ($result['errors']['company_type'] ?? ''), 'an invalid choice lists the allowed values');
        $this->assertStringContainsString(', Person', (string) $result['errors']['company_type']);
    }

    #[Depends('testAnInvalidTypeOverMcpNamesTheAllowedValues')]
    public function testAPersonalSiteIsAPersonForSearchEngines(): void
    {
        $site = $this->site();
        $this->assertSame('Person', $site->mcpResult('update_settings', ['settings' => ['company_type' => 'Person', 'company_name' => 'Jane Doe']])['saved']['company_type'] ?? null, 'Person over MCP');
        $this->assertPage('/admin.php?module=business', 200, '<span class="company-person">', message: 'the admin names the field for a person');
        $site->clearPageCache();

        $home = $site->client()->get('/');

        foreach (['"@type":"Person","@id":"' . $site->base . '/#owner","name":"Jane Doe"', '"publisher":{"@id":"' . $site->base . '/#owner"}', '"telephone":"+44 20 7946 0958"'] as $needle) {
            $this->assertStringContainsString($needle, $home->body, 'the person in structured data, the publisher of the site');
        }
        preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $home->body, $m);
        $person = array_values(array_filter(json_decode($m[1] ?? '{}', true)['@graph'] ?? [], fn (array $n): bool => ($n['@type'] ?? '') === 'Person'))[0] ?? [];
        $this->assertSame('Jane Doe', $person['name'] ?? null, 'the Person node in the graph');
        $this->assertSame([], array_intersect(['legalName', 'logo', 'vatID', 'identifier', 'openingHoursSpecification', 'geo', 'hasMap'], array_keys($person)), 'no organisation properties on a person');
    }

    #[Depends('testCompanyDetailsAreSaved')]
    public function testOpeningHoursInTheSiteLanguage(): void
    {
        $this->site()->exec("UPDATE tl_settings SET value = 'de' WHERE name = 'site_language'");
        $this->adminPost('/admin.php?module=settings&action=save', $this->company("Di-Do 9-17\nSo geschlossen"), '/admin.php?module=business');
        $this->assertSame("Di-Do 9-17\nSo geschlossen", str_replace("\r", '', $this->site()->settingValue('company_hours')), 'German day names are accepted on a German site');
        $this->site()->clearPageCache();
        $home = $this->site()->client()->get('/')->body;
        $this->assertStringContainsString('"dayOfWeek":["Tuesday","Wednesday","Thursday"],"opens":"09:00","closes":"17:00"', $home);

        // the language changes and the stored names are no longer understood: Business details says so
        $this->site()->exec("UPDATE tl_settings SET value = 'en' WHERE name = 'site_language'");
        $this->assertPage('/admin.php?module=business', 200, 'does not understand the day names', message: 'unreadable hours are named');
        $this->adminPost('/admin.php?module=settings&action=save', $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
    }

    /** TALEA-145: the country can be cleared again; a chosen one – Czech included – is kept and printed like every other */
    #[Depends('testOpeningHoursInTheSiteLanguage')]
    public function testTheCountryCanBeClearedAndACzechOneIsKeptAndShown(): void
    {
        $this->adminPost('/admin.php?module=settings&action=save', ['company_country' => ''] + $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->assertSame('', $this->site()->settingValue('company_country'), 'an empty country is saved as empty');
        $this->site()->clearPageCache();
        $this->assertStringNotContainsString('addressCountry', $this->site()->client()->get('/')->body, 'no country in the structured data after clearing it');
        $this->assertStringNotContainsString('London<br>', $this->site()->client()->get('/contact')->body, 'no country line in the address');

        $this->adminPost('/admin.php?module=settings&action=save', ['company_country' => 'CZ'] + $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->assertSame('CZ', $this->site()->settingValue('company_country'), 'CZ is saved when it is chosen');
        $this->site()->clearPageCache();
        $this->assertStringContainsString('"addressCountry":"CZ"', $this->site()->client()->get('/')->body, 'CZ in the structured data');
        $this->assertStringContainsString('SW1A 1AA London<br>CZ', $this->site()->client()->get('/contact')->body, 'the address shows CZ like any other country');

        $result = $this->site()->mcpResult('update_settings', ['settings' => ['company_country' => '']]);
        $this->assertSame([], (array) ($result['errors'] ?? []), 'a Claude connection may clear the country as well');
        $this->assertSame('', $this->site()->settingValue('company_country'));

        $this->adminPost('/admin.php?module=settings&action=save', $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
    }

    /** TALEA-161: a lower-case country is saved in capitals (admin and MCP), one letter stays refused; a country alone is no address */
    #[Depends('testTheCountryCanBeClearedAndACzechOneIsKeptAndShown')]
    public function testALowerCaseCountryIsSavedInCapitalsAndAloneIsNoAddress(): void
    {
        $this->adminPost('/admin.php?module=settings&action=save', ['company_country' => 'de'] + $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->assertSame('DE', $this->site()->settingValue('company_country'), 'the form saves "de" as DE');
        $this->adminPost('/admin.php?module=settings&action=save', ['company_country' => 'D'] + $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->assertSame('DE', $this->site()->settingValue('company_country'), '"D" is refused, the stored value stays');

        $this->site()->mcpResult('update_settings', ['settings' => ['company_country' => 'at']]);
        $this->assertSame('AT', $this->site()->settingValue('company_country'), 'update_settings saves "at" as AT');
        $refused = $this->site()->mcpText('update_settings', ['settings' => ['company_country' => 'D']]);
        $this->assertStringContainsString('company_country', $refused, 'update_settings names the refused value');
        $this->assertSame('AT', $this->site()->settingValue('company_country'));

        // street, postcode and city empty: no address on the contact page and no PostalAddress, only the country left
        $this->adminPost('/admin.php?module=settings&action=save', ['company_street' => '', 'company_postcode' => '', 'company_city' => '', 'company_country' => 'DE'] + $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->site()->clearPageCache();
        $home = $this->site()->client()->get('/')->body;
        $this->assertStringNotContainsString('PostalAddress', $home, 'no PostalAddress with only the country');
        $this->assertStringNotContainsString('addressCountry', $home);
        $this->assertDoesNotMatchRegularExpression('~>DE<~', $this->site()->client()->get('/contact')->body, 'no address of only the country on the contact page');

        $this->adminPost('/admin.php?module=settings&action=save', $this->company('Mon-Fri 8-17'), '/admin.php?module=business');
        $this->site()->clearPageCache();
        $this->assertStringContainsString('"addressCountry":"GB"', $this->site()->client()->get('/')->body, 'with a street the country is shown as before');
    }
}
