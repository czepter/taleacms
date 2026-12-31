<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\Language;
use Talea\Core\Settings;

/**
 * Company details from "Settings → Business details": address, company ID, phone, opening hours, map. Used by
 * the Company details element (site) and by schema.org structured data (Organization / LocalBusiness, or Person for a
 * personal site) for search engines and AI assistants.
 *
 * Opening hours are entered in human form, line by line ("Mon–Fri 8:00–17:00", "Sat 9–12", "Sun closed"); the site prints
 * them as written, for structured data they are parsed.
 */
final class Company
{
    /** The fragment of the owner node's @id (site address + fragment): Seo, the Google reviews element and collection items point at it. */
    public const string ID = '#owner';

    /** schema.org business types (key => label in Settings). */
    public const array TYPES = [
        'Organization' => 'company without premises for customers',
        'LocalBusiness' => 'business premises (general)',
        'HomeAndConstructionBusiness' => 'crafts and construction',
        'ProfessionalService' => 'professional services (consulting, agency)',
        'LegalService' => 'legal services',
        'AccountingService' => 'accounting and tax',
        'MedicalBusiness' => 'health and care',
        'AutomotiveBusiness' => 'car service and cars',
        'Store' => 'shop',
        'FoodEstablishment' => 'restaurant, café',
        'LodgingBusiness' => 'accommodation',
        'SportsActivityLocation' => 'sport and fitness',
        'EducationalOrganization' => 'school and courses',
        'Person' => 'person (personal site, freelancer)',
    ];

    /** Organisation properties schema.org does not define for a Person (also facts: Core\Facts::SCHEMA_PROPS): a personal site leaves them out. */
    private const array ORGANIZATION_ONLY = ['legalName', 'logo', 'vatID', 'identifier', 'geo', 'hasMap', 'openingHoursSpecification',
        'foundingDate', 'numberOfEmployees', 'priceRange', 'slogan', 'areaServed', 'founder'];

    /** Days of the week: the first two letters of the English name → schema.org. */
    private const array DAYS = [
        'mo' => 'Monday', 'tu' => 'Tuesday', 'we' => 'Wednesday', 'th' => 'Thursday', 'fr' => 'Friday', 'sa' => 'Saturday', 'su' => 'Sunday',
    ];

    /**
     * Day names of the site's own language, Monday first: the word, its plural and its usual abbreviations, lower case. A
     * list is read only on a site in that language, because the same letters mean another day elsewhere (German "So" is
     * Sunday, Czech "So" Saturday). A word is compared as written first and only then without diacritics.
     */
    private const array DAY_NAMES = [
        'cs' => ['pondělí po pon pond', 'úterý út', 'středa středy st stř', 'čtvrtek čtvrtky čt čtv', 'pátek pátky pá pát', 'sobota soboty so sob', 'neděle ne ned'], // check-english: allow
        'de' => ['montag montags mo mon', 'dienstag dienstags di die', 'mittwoch mittwochs mi mit', 'donnerstag donnerstags do don', 'freitag freitags fr fre', 'samstag samstags sonnabend sonnabends sa sam', 'sonntag sonntags so son'],
        'es' => ['lunes lu lun', 'martes ma mar', 'miércoles mi mié', 'jueves ju jue', 'viernes vi vie', 'sábado sábados sá sáb', 'domingo domingos do dom'], // check-english: allow
        'fr' => ['lundi lundis lu lun', 'mardi mardis ma mar', 'mercredi mercredis me mer', 'jeudi jeudis je jeu', 'vendredi vendredis ve ven', 'samedi samedis sa sam', 'dimanche dimanches di dim'],
        'it' => ['lunedì lu lun', 'martedì ma mar', 'mercoledì me mer', 'giovedì gi gio', 'venerdì ve ven', 'sabato sabati sa sab', 'domenica domeniche do dom'], // check-english: allow
        'pl' => ['poniedziałek poniedziałki po pon pn', 'wtorek wtorki wt wto', 'środa środy śr śro', 'czwartek czwartki cz czw', 'piątek piątki pt pią', 'sobota soboty sb so sob', 'niedziela niedziele nd ndz nie niedz'], // check-english: allow
        'sk' => ['pondelok pondelky po pon pond', 'utorok utorky ut uto', 'streda stredy st str stred', 'štvrtok štvrtky št štv', 'piatok piatky pi pia', 'sobota soboty so sob', 'nedeľa nedele ne ned'], // check-english: allow
    ];

    /** The word for closed after a day in the same languages, without diacritics; "closed" and a dash work everywhere. */
    private const array CLOSED_WORDS = [
        'cs' => 'zavreno', 'de' => 'geschlossen|ruhetag', 'es' => 'cerrado|cerrada', 'fr' => 'ferme|fermee', 'it' => 'chiuso|chiusa',
        'pl' => 'zamkniete|nieczynne', 'sk' => 'zatvorene|zavrete',
    ];

    /** Is there an address at all: a street, a postcode or a city? A country alone is none (TALEA-161). */
    public static function hasAddress(Settings $s): bool
    {
        return trim($s->get('company_street') . $s->get('company_postcode') . $s->get('company_city')) !== '';
    }

    /** Address in lines (street; postcode and city; country, when there is one); none without street, postcode and city. @return list<string> */
    public static function address(Settings $s): array
    {
        return !self::hasAddress($s) ? [] : array_values(array_filter([
            $s->get('company_street'),
            trim($s->get('company_postcode') . ' ' . $s->get('company_city')),
            $s->get('company_country'),
        ], fn (string $r): bool => $r !== ''));
    }

    /** @return list<string> opening hours lines as the administrator entered them */
    public static function openingHoursLines(Settings $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $s->get('company_hours')) ?: []), fn (string $r): bool => $r !== ''));
    }

    /**
     * Parses opening hours as written in Business details, one rule per line ("Mo-Fr 8:00-17:00", "Sa 9-12", "Su closed").
     * Day names and the word for closed: English everywhere, those of $language (DAY_NAMES) as well. An unknown line =
     * null (Settings rejects it with a message).
     *
     * @param string $language the language the text is written in: the site's default language for Business details
     * @return list<array{days: list<string>, from: string, to: string}>|null
     */
    public static function parseOpeningHours(string $text, string $language = ''): ?array
    {
        $language = Language::base($language);
        $closed = 'closed|-' . (isset(self::CLOSED_WORDS[$language]) ? '|' . self::CLOSED_WORDS[$language] : '');
        $result = [];
        foreach (array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])) as $row) {
            $r = mb_strtolower(str_replace(['–', '—', '−'], '-', $row));
            if (!preg_match('/^(\p{L}+)\.?\s*(?:-\s*(\p{L}+)\.?)?\s*:?\s+(.+)$/u', $r, $m)) {
                return null;
            }
            $from = self::dayNamed($m[1], $language);
            $to = $m[2] === '' ? $from : self::dayNamed($m[2], $language);
            if ($from === null || $to === null) {
                return null;
            }
            $hours = trim(remove_diacritics($m[3]));
            if (preg_match('/^(' . $closed . ')$/', $hours)) {
                continue;
            }
            foreach (preg_split('/\s*[,;]\s*/', $hours) ?: [] as $segment) {
                if (!preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*-\s*(\d{1,2})(?:[:.](\d{2}))?$/', $segment, $c) || (int) $c[1] > 24 || (int) $c[3] > 24) {
                    return null;
                }
                $result[] = ['days' => self::dayRange($from, $to), 'from' => sprintf('%02d:%s', $c[1], $c[2] !== '' ? $c[2] : '00'), 'to' => sprintf('%02d:%s', $c[3], ($c[4] ?? '') !== '' ? $c[4] : '00')];
            }
        }

        return $result;
    }

    /**
     * The day a lower-case word names, 0 = Monday; null = none. The list of the language first, then English by the first
     * two letters ("Mo", "Mon", "Monday"): no English pair means another day in any of the listed languages.
     */
    private static function dayNamed(string $word, string $language): ?int
    {
        foreach ([false, true] as $plain) { // as written first: Slovak "st" is Wednesday, only "št" is Thursday // check-english: allow
            foreach (self::DAY_NAMES[$language] ?? [] as $day => $names) {
                if (in_array($plain ? remove_diacritics($word) : $word, explode(' ', $plain ? remove_diacritics($names) : $names), true)) {
                    return $day;
                }
            }
        }
        $english = array_search(substr(remove_diacritics($word), 0, 2), array_keys(self::DAYS), true);

        return $english === false ? null : $english;
    }

    /** @return list<string> the days from one to another, by their position in the week; a range may wrap past Sunday */
    private static function dayRange(int $from, int $to): array
    {
        $order = array_values(self::DAYS);

        return $to >= $from ? array_slice($order, $from, $to - $from + 1) : array_merge(array_slice($order, $from), array_slice($order, 0, $to + 1));
    }

    /**
     * Company for schema.org (publisher of the site as well as a separate node on the home page). A Person is named by
     * the name in Business details (else the site name), with the logo as the portrait and no organisation properties.
     *
     * @param callable(string): string $absoluteUrl converts an image URL to an absolute one
     * @param array<string, mixed> $facts further properties (facts with a schema property, Core\Facts::schema)
     * @return array<string, mixed>
     */
    public static function schema(Settings $s, string $siteSettings, callable $absoluteUrl, array $facts = []): array
    {
        $type = self::type($s);
        $person = $type === 'Person';
        $url = array_filter(['@type' => 'PostalAddress', 'streetAddress' => $s->get('company_street'), 'addressLocality' => $s->get('company_city'),
            'postalCode' => $s->get('company_postcode'), 'addressCountry' => $s->get('company_country')]);
        [$lat, $lng] = array_map('trim', explode(',', $s->get('company_gps'), 2)) + [1 => ''];

        $node = array_filter([
            '@type' => $type,
            '@id' => $siteSettings . self::ID,
            'name' => $person && $s->get('company_name') !== '' ? $s->get('company_name') : $s->get('site_name'),
            'legalName' => $s->get('company_name'),
            'url' => $siteSettings,
            'logo' => $s->get('logo') !== '' ? $absoluteUrl($s->get('logo')) : null,
            'image' => $s->get('logo') !== '' && $type !== 'Organization' ? $absoluteUrl($s->get('logo')) : null,
            'description' => $s->get('site_description'),
            'email' => ($companyEmail = $s->get('company_email')) !== '' && \Talea\Core\Mail::isValidAddress($companyEmail) ? $companyEmail : '',
            'telephone' => $s->get('company_phone'),
            'vatID' => $s->get('company_vat_id'),
            'identifier' => $s->get('company_id') !== '' ? ['@type' => 'PropertyValue', 'propertyID' => 'Company ID', 'value' => $s->get('company_id')] : null,
            'address' => self::hasAddress($s) ? $url : null, // never a PostalAddress with only the country
            'geo' => is_numeric($lat) && is_numeric($lng) ? ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lng] : null,
            'hasMap' => $s->get('company_map'),
            'openingHoursSpecification' => $type !== 'Organization' ? (\Talea\Core\Hours::specification($s->get('company_hours'), Language::defaults($s)) ?: null) : null,
            'sameAs' => array_values(array_filter(array_map($s->get(...), ['social_facebook', 'social_instagram', 'social_x', 'social_youtube', 'social_linkedin']))) ?: null,
        ], fn (mixed $v): bool => $v !== null && $v !== '') + $facts;

        return $person ? array_diff_key($node, array_flip(self::ORGANIZATION_ONLY)) : $node;
    }

    /** The schema.org type from Business details; an unknown value is an Organization. */
    public static function type(Settings $s): string
    {
        return isset(self::TYPES[$s->get('company_type')]) ? $s->get('company_type') : 'Organization';
    }
}
