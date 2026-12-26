<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\TestCase;

final class CompanyTest extends TestCase
{
    public function testOpeningHours(): void
    {
        $this->assertSame([
            ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'from' => '08:00', 'to' => '17:00'],
            ['days' => ['Tuesday'], 'from' => '08:00', 'to' => '12:00'], ['days' => ['Tuesday'], 'from' => '13:00', 'to' => '17:00'],
        ], \Talea\Front\Company::parseOpeningHours("Mo–Fr 8:00–17:00\nTu 8-12, 13-17\nSu closed"), 'Company::hours: day range, several periods, closed');
        $this->assertSame([null, null], [\Talea\Front\Company::parseOpeningHours('every day 8-17'), \Talea\Front\Company::parseOpeningHours('Mo 8-25')], 'Company::hours: an unintelligible line is rejected');
        $this->assertSame(implode('|', array_keys(\Talea\Front\Company::TYPES)), (new \ReflectionClassConstant(\Talea\Admin\Modules\Settings::class, 'COMPANY_TYPES'))->getValue(), 'Company: the types in Settings match Company::TYPES');
    }

    public function testDayNamesOfTheSiteLanguage(): void
    {
        $days = fn (string $line, string $language): ?array => \Talea\Front\Company::parseOpeningHours($line, $language)[0]['days'] ?? null;
        $week = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $lines = [
            'de' => ['Mo 9-17', 'Di 9-17', 'Mittwochs 9-17', 'Do. 9-17', 'Freitag 9-17', 'Sa 9-17', 'So 9-17'],
            'cs' => ['Po 9-17', 'Út 9-17', 'St 9-17', 'Čt 9-17', 'Pá 9-17', 'So 9-17', 'Ne 9-17'], // check-english: allow
            'sk' => ['Po 9-17', 'Ut 9-17', 'St 9-17', 'Št 9-17', 'Piatok 9-17', 'So 9-17', 'Nedeľa 9-17'], // check-english: allow
            'pl' => ['Pn 9-17', 'Wt 9-17', 'Śr 9-17', 'Czw 9-17', 'Pt 9-17', 'Sobota 9-17', 'Nd 9-17'], // check-english: allow
            'es' => ['Lunes 9-17', 'Ma 9-17', 'Miércoles 9-17', 'Ju 9-17', 'Vi 9-17', 'Sábados 9-17', 'Do 9-17'], // check-english: allow
            'fr' => ['Lun 9-17', 'Mardi 9-17', 'Me 9-17', 'Je 9-17', 'Ven 9-17', 'Sam 9-17', 'Di 9-17'],
            'it' => ['Lunedì 9-17', 'Ma 9-17', 'Me 9-17', 'Gio 9-17', 'Venerdi 9-17', 'Sa 9-17', 'Domenica 9-17'], // check-english: allow
        ];
        foreach ($lines as $language => $perDay) {
            $this->assertSame($week, array_map(fn (string $line): string => $days($line, $language)[0] ?? '?', $perDay), $language);
            $this->assertSame($week, $days('Mo-Su 9-17', $language), 'English stays understood on a ' . $language . ' site');
        }
        $this->assertSame(['Tuesday', 'Wednesday', 'Thursday'], $days('Di-Do 9-17', 'de'));
        $this->assertSame(['Tuesday', 'Wednesday', 'Thursday'], $days('Di–Do 9-17', 'de-at'), 'a regional version reads the names of its language');
        $this->assertSame(['Saturday', 'Sunday', 'Monday'], $days('Sa. - Mo.: 9-12', 'de'), 'a range past Sunday');
        $closed = ['de' => 'So geschlossen', 'cs' => 'Ne zavřeno', 'sk' => 'Ne zatvorené', 'pl' => 'Nd nieczynne', 'es' => 'Do cerrado', 'fr' => 'Di fermé', 'it' => 'Do chiuso']; // check-english: allow
        foreach ($closed as $language => $line) {
            $this->assertSame([], \Talea\Front\Company::parseOpeningHours($line, $language), $line);
            $this->assertSame([], \Talea\Front\Company::parseOpeningHours('Su closed', $language), $language);
        }
        // the names are read only on a site in that language: the same letters mean another day elsewhere
        $this->assertSame([null, null, null], [$days('Di-Do 9-17', ''), $days('Di-Do 9-17', 'en'), \Talea\Front\Company::parseOpeningHours('So geschlossen', 'en')]);
        $this->assertSame([['Saturday'], ['Sunday']], [$days('So 9-12', 'cs'), $days('So 9-12', 'de')]);
        $this->assertSame([null, null], [$days('Sonntga 9-12', 'de'), \Talea\Front\Company::parseOpeningHours('Mo geschlosen', 'de')], 'a typo is refused, not read as another day');
    }

    public function testSettingsValidationUsesTheSiteLanguage(): void
    {
        $this->assertSame("Di-Do 9-17\nSo geschlossen", \Talea\Admin\SettingValues::sanitize('hours', "Di-Do 9-17\nSo geschlossen", false, 'de'));
        $this->assertNull(\Talea\Admin\SettingValues::sanitize('hours', 'Di-Do 9-17', false, 'en'));
        $this->assertNull(\Talea\Admin\SettingValues::sanitize('hours', 'Di-Do 9-17', false));
    }

    public function testAPersonIssuerIsNoOrganisation(): void
    {
        $person = ['@type' => 'Person', '@id' => 'https://example.com/#owner', 'name' => 'Jane Doe'];
        $item = ['name' => 'X', 'slug' => 'x', 'created_at' => '2026-10-02 10:00:00', 'valid_until' => null, 'data' => ['a' => 'Leeds']];
        $node = fn (string $type, string $property, array $issuer): ?array => \Talea\Builder\CollectionSchema::forItem(['slug' => 'c', 'detail' => 1,
            'fields' => [['key' => 'a', 'label' => 'A', 'type' => 'text']], 'schema_org' => json_encode(['type' => $type, 'fields' => [$property => 'a']])], $item, 'https://example.com/c/x', '', '', $person['@id'], $issuer);
        $links = fn (array $issuer): array => [$node('JobPosting', 'jobLocation', $issuer) !== null, isset($node('Person', 'jobTitle', $issuer)['worksFor']), isset($node('LocalBusiness', 'address', $issuer)['parentOrganization']),
            isset($node('Service', 'serviceType', $issuer)['provider'])];

        $this->assertSame([true, true, true, true], $links(['@type' => 'Organization'] + $person), 'CollectionSchema: an organisation hires, employs, has branches and provides');
        $this->assertSame([false, false, false, true], $links($person), 'CollectionSchema: a person has no job postings, worksFor or parentOrganization – but still provides a service');
    }

    /** @param array<string, string> $values */
    private function settings(array $values): \Talea\Core\Settings
    {
        $settings = (new \ReflectionClass(\Talea\Core\Settings::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\Talea\Core\Settings::class, 'values'))->setValue($settings, $values);

        return $settings;
    }

    /** TALEA-145: without an entry the company has no country – not the Czech Republic */
    public function testWithoutAnEntryTheCompanyHasNoCountry(): void
    {
        $settings = $this->settings([]);
        $this->assertSame('', \Talea\Core\Settings::DEFAULTS['company_country'], 'the default is empty');
        $this->assertSame('', $settings->get('company_country'), 'a site that never saved the company details has no country');
        $this->assertSame([], \Talea\Front\Company::address($settings), 'no country in the address lines');

        $node = \Talea\Front\Company::schema($settings, 'https://example.com/', fn (string $u): string => $u);
        $this->assertArrayNotHasKey('address', $node, 'a PostalAddress without any entry is left out');

        $withStreet = \Talea\Front\Company::schema($this->settings(['company_street' => '12 Long Street', 'company_city' => 'London']), 'https://example.com/', fn (string $u): string => $u);
        $this->assertSame(['@type' => 'PostalAddress', 'streetAddress' => '12 Long Street', 'addressLocality' => 'London'], $withStreet['address'], 'the structured data name no country');
    }

    /** TALEA-145: a country somebody chose is kept and shown like every other one – Czech included */
    public function testAChosenCountryIsShownLikeAnyOther(): void
    {
        foreach (['CZ', 'DE', 'GB'] as $country) {
            $settings = $this->settings(['company_street' => 'Street 1', 'company_postcode' => '11000', 'company_city' => 'Town', 'company_country' => $country]);
            $this->assertSame(['Street 1', '11000 Town', $country], \Talea\Front\Company::address($settings), $country . ' in the address lines');
            $node = \Talea\Front\Company::schema($settings, 'https://example.com/', fn (string $u): string => $u);
            $this->assertSame($country, $node['address']['addressCountry'], $country . ' in the structured data');
        }
    }

    /** TALEA-145: the form (and MCP) may save an empty country, so the field can be cleared again */
    public function testTheCountryFieldAcceptsAnEmptyValue(): void
    {
        $fields = (new \ReflectionClassConstant(\Talea\Admin\Modules\Settings::class, 'FIELDS'))->getValue();
        $type = $fields['company']['company_country'];
        $this->assertSame('', \Talea\Admin\SettingValues::sanitize($type, '', false), 'empty is saved as empty');
        $this->assertSame('CZ', \Talea\Admin\SettingValues::sanitize($type, 'CZ', false), 'CZ is saved when chosen');
        $this->assertSame('DE', \Talea\Admin\SettingValues::sanitize($type, 'DE', false));
        $this->assertNull(\Talea\Admin\SettingValues::sanitize($type, 'Germany', false), 'a name is not a code');
        $this->assertNull(\Talea\Admin\SettingValues::sanitize($type, 'D', false), 'one letter is not a code');
        $this->assertSame('DE', \Talea\Admin\SettingValues::sanitize($type, 'de', false), 'TALEA-161: lower case is saved in capitals');
        $this->assertSame('AT', \Talea\Admin\SettingValues::sanitize($type, ' at ', false));
        $this->assertNull(\Talea\Admin\SettingValues::sanitize($type, 'd', false), 'one letter stays refused in lower case too');
        $this->assertSame('DE', \Talea\Admin\Modules\Settings::verifyValue('company_country', 'de'), 'MCP update_settings saves it in capitals too');
        $this->assertNull(\Talea\Admin\Modules\Settings::verifyValue('company_country', 'D'), 'and refuses one letter');
    }

    /** TALEA-161: a country without street, postcode and city is no address – on the site nor in the structured data, for any country */
    public function testACountryAloneIsNoAddress(): void
    {
        foreach (['DE', 'CZ', 'GB', 'US'] as $country) {
            $settings = $this->settings(['company_country' => $country]);
            $this->assertFalse(\Talea\Front\Company::hasAddress($settings), $country);
            $this->assertSame([], \Talea\Front\Company::address($settings), $country . ': no address lines');
            $node = \Talea\Front\Company::schema($settings, 'https://example.com/', fn (string $u): string => $u);
            $this->assertArrayNotHasKey('address', $node, $country . ': no PostalAddress with only addressCountry');
        }
        foreach (['company_street' => 'Main Street 1', 'company_postcode' => '10115', 'company_city' => 'Berlin'] as $key => $value) {
            $settings = $this->settings([$key => $value, 'company_country' => 'DE']);
            $this->assertSame([$value, 'DE'], \Talea\Front\Company::address($settings), $key . ' with the country: shown as before');
            $node = \Talea\Front\Company::schema($settings, 'https://example.com/', fn (string $u): string => $u);
            $this->assertSame('DE', $node['address']['addressCountry'] ?? null, $key . ' with the country in the structured data');
        }
    }
}
