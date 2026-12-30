<?php

declare(strict_types=1);

namespace Talea\Builder;

/**
 * Structured data of collection item pages (1.9): a collection says which schema.org type its items are – a service,
 * a person, a product, an event, a question with an answer, a local business (a branch, 2.11), a job opening or an
 * article / blog post – and which of its fields
 * fill which properties. Item pages then carry that JSON-LD next to the site and company data (Front\Seo). Nothing is
 * guessed: a property without a field is left out, and an offer needs both a price and a currency.
 *
 * Stored in collections.schema_org as {"type": "Service", "fields": {"price": "cena", …}, "currency": "EUR"}.
 */
final class CollectionSchema
{
    /** type => [label, property => label] – the name, the address, the description and the image come from the item itself */
    public const array TYPES = [
        'Service' => ['Service', ['serviceType' => 'Kind of service', 'areaServed' => 'Area served', 'price' => 'Price']],
        'Person' => ['Person', ['jobTitle' => 'Job title', 'email' => 'Email', 'telephone' => 'Phone', 'sameAs' => 'Profile link']],
        'Product' => ['Product', ['brand' => 'Brand', 'sku' => 'Product code (SKU)', 'price' => 'Price']],
        'Event' => ['Event', ['startDate' => 'Start', 'endDate' => 'End', 'location' => 'Place', 'address' => 'Address of the place', 'online' => 'Online link', 'price' => 'Price']],
        'FAQPage' => ['Question and answer', ['answer' => 'Answer']],
        // 2.11: validThrough comes from the item's "true until", the hiring organization from Business details (Core\Jobs)
        'JobPosting' => ['Job opening', ['description' => 'Description', 'employmentType' => 'Employment type', 'jobLocation' => 'Location (town)',
            'baseSalary' => 'Salary from', 'baseSalaryMax' => 'Salary to', 'salaryUnit' => 'Salary unit (per month / per hour)',
            'streetAddress' => 'Street address', 'postalCode' => 'Postal code', 'jobLocationType' => 'Workplace (on site, hybrid or remote)']],
        // a branch or store: the geo comes from a location field, the hours from a text written like the company hours
        'LocalBusiness' => ['Local business (branch, store)', ['address' => 'Address', 'telephone' => 'Phone', 'email' => 'Email', 'geo' => 'Location (latitude, longitude)', 'openingHours' => 'Opening hours']],
        // an item page that is an article: the headline, url, description and image come from the item, the author and publisher are the site owner
        'Article' => ['Article', ['datePublished' => 'Date published', 'articleSection' => 'Section']],
        'BlogPosting' => ['Blog post', ['datePublished' => 'Date published', 'articleSection' => 'Section']],
    ];

    /** schema.org employment types by words in the text of the field (Czech, Slovak, German, Polish, French, Spanish, Italian, English), checked in this order. */
    private const array EMPLOYMENT_TYPES = [
        'INTERN' => '/intern|staz|praktik|stage|tirocin|practic/',
        'TEMPORARY' => '/tempor|brigad|docasn|befristet|zeitlich|tymczas|dorywcz|interim/',
        'CONTRACTOR' => '/contract|kontrakt|freelanc|zivnost|\bico\b|werkvertrag|selbstst|freiberuf|\bb2b\b|umowa|autonom/',
        'PART_TIME' => '/part|zkracen|castecn|polovic|skraten|teilzeit|niepeln|partiel|parcial|medio tiempo/',
        'FULL_TIME' => '/full|plny|\bhpp\b|vollzeit|pelny|plein|completo|pieno/',
    ];

    /** Words that say a job is done remotely (Czech, Slovak, German, Polish, French, Spanish, Italian, English); "hybrid" is checked apart. */
    private const string REMOTE = '/remote|telecommut|home.?office|from home|na dalku|z domova|vzdalen|fernarbeit|mobiles arbeiten|zdaln|remoto|teletrabajo|a distance|teletravail|smart working|telelavoro/'; // check-english: allow

    /** schema.org unitText of a salary by words in the text of the field; anything else is left out. */
    private const array SALARY_UNITS = [
        'HOUR' => '/hour|hodin|stund|godzin|heure|\bhora|\bora\b|orari/',
        'DAY' => '/\bday|\bden\b|denn|\btag\b|dzien|dniow|jour|\bdia\b|giorn/',
        'WEEK' => '/week|tyden|tydn|woche|tygod|semaine|semana|settiman/',
        'MONTH' => '/month|mesic|mesac|monat|miesi|mois|\bmes\b|mensual|mese\b|mensil/',
        'YEAR' => '/year|\brok\b|rocn|jahr|rocz|\ban\b|annee|annuel|\bano\b|anual|anno|annu|\bp\.\s?a\./',
    ];

    /**
     * The setting from a form or from Claude, checked against the collection's fields; null = no structured data.
     *
     * @param list<array{key: string, label: string, type: string}> $fields
     * @return array{type: string, fields: array<string, string>, currency: string}|null
     */
    public static function sanitize(mixed $input, array $fields): ?array
    {
        $type = is_array($input) && is_string($input['type'] ?? null) ? $input['type'] : '';
        if (!isset(self::TYPES[$type])) {
            return null;
        }
        $keys = array_column($fields, 'key');
        $map = [];
        foreach (self::TYPES[$type][1] as $property => $_) {
            $key = $input['fields'][$property] ?? '';
            if (is_string($key) && in_array($key, $keys, true)) {
                $map[$property] = $key;
            }
        }
        $currency = is_string($input['currency'] ?? null) ? strtoupper(trim($input['currency'])) : '';

        return ['type' => $type, 'fields' => $map, 'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : ''];
    }

    /** @return array{type: string, fields: array<string, string>, currency: string}|null the stored setting of a collection row */
    public static function of(array $collection): ?array
    {
        $stored = json_decode((string) ($collection['schema_org'] ?? ''), true);

        return is_array($stored) ? self::sanitize($stored, (array) ($collection['fields'] ?? [])) : null;
    }

    /**
     * JSON-LD node of one item page, or null when the collection has no type.
     *
     * @param array<string, mixed> $collection with decoded "fields"
     * @param array<string, mixed> $item with decoded "data" (the whole row: a job posting reads datum and valid_until)
     * @param string $issuerId @id of the company node (the provider of a service, the organiser of an event)
     * @param array<string, mixed> $issuer the company node itself (Front\Company::schema) – the hiring organization of a job posting;
     *        a Person issuer gives no job posting (it needs an organisation, Core\Audit says so) and no worksFor/parentOrganization
     * @param bool $directApply the item page carries an application form (a job posting then says directApply)
     * @param string $language the site's default language: the day names a branch's opening hours may use (the item's own language first)
     */
    public static function forItem(array $collection, array $item, string $url, string $description, string $image, string $issuerId, array $issuer = [], bool $directApply = false, string $language = ''): ?array
    {
        $schema = self::of($collection);
        if ($schema === null) {
            return null;
        }
        $value = function (string $property) use ($schema, $item): string {
            $key = $schema['fields'][$property] ?? '';
            $v = $key === '' ? '' : (string) ($item['data'][$key] ?? '');

            return trim(html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5));
        };
        $name = (string) $item['name'];
        $organization = ($issuer['@type'] ?? '') !== 'Person';
        if ($schema['type'] === 'JobPosting') {
            return !$organization ? null : self::jobPosting($schema, $item, $value, $url, $description, $image, $issuer, $directApply);
        }
        if ($schema['type'] === 'FAQPage') {
            $answer = $value('answer');

            return $answer === '' ? null : ['@type' => 'FAQPage', 'url' => $url, 'mainEntity' => [
                ['@type' => 'Question', 'name' => $name, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]],
            ]];
        }
        if ($schema['type'] === 'Article' || $schema['type'] === 'BlogPosting') {
            // the owner of the site is author and publisher (an organisation and a person are both linked by @id); no date is invented
            return array_filter([
                '@type' => $schema['type'],
                'headline' => mb_substr($name, 0, 110),
                'url' => $url,
                'mainEntityOfPage' => $url,
                'description' => $description,
                'image' => $image,
                'datePublished' => self::date($value('datePublished')),
                'dateModified' => self::date((string) ($item['updated_at'] ?? '')),
                'articleSection' => $value('articleSection'),
                'author' => ['@id' => $issuerId],
                'publisher' => ['@id' => $issuerId],
                'inLanguage' => \Talea\Core\Language::tag((string) ($item['language'] ?? '') ?: \Talea\Core\Language::code()),
            ], fn (mixed $v): bool => $v !== ''); // every value is a string or an @id link: only empty strings go
        }
        if ($schema['type'] === 'Event' && self::date($value('startDate')) === '') {
            return null; // an event without a start is not an event for search engines
        }
        $price = str_replace([' ', ','], ['', '.'], $value('price'));
        $offer = is_numeric($price) && $schema['currency'] !== '' ? ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => $schema['currency'], 'url' => $url] : null;
        $node = ['@type' => $schema['type'], 'name' => $name, 'url' => $url, 'description' => $description, 'image' => $image];

        $language = (string) ($item['language'] ?? '') ?: $language;
        $emailKey = $schema['fields']['email'] ?? '';
        $rawEmail = $emailKey === '' ? '' : (string) ($item['data'][$emailKey] ?? '');
        $validEmail = \Talea\Core\Mail::isValidAddress($rawEmail) ? $rawEmail : '';

        return array_filter($node + match ($schema['type']) {
            'Service' => ['serviceType' => $value('serviceType'), 'areaServed' => $value('areaServed'), 'provider' => ['@id' => $issuerId], 'offers' => $offer],
            'Person' => ['jobTitle' => $value('jobTitle'), 'email' => $validEmail, 'telephone' => $value('telephone'),
                'sameAs' => preg_match('#^https?://#', $value('sameAs')) ? $value('sameAs') : '', 'worksFor' => $organization ? ['@id' => $issuerId] : null],
            'Product' => ['brand' => $value('brand') !== '' ? ['@type' => 'Brand', 'name' => $value('brand')] : null, 'sku' => $value('sku'), 'offers' => $offer],
            'Event' => ['startDate' => self::date($value('startDate')), 'endDate' => self::date($value('endDate')), 'eventStatus' => 'https://schema.org/EventScheduled'] + self::eventPlace($value('location'), $value('address'), $value('online'))
                + ['organizer' => ['@id' => $issuerId], 'offers' => $offer],
            // the branch belongs to the company; hours that do not parse are left out rather than guessed
            'LocalBusiness' => ['address' => $value('address'), 'telephone' => $value('telephone'), 'email' => $validEmail, 'geo' => self::geo($value('geo')),
                'openingHoursSpecification' => \Talea\Core\Hours::specification($value('openingHours'), $language) ?: null, 'parentOrganization' => $organization ? ['@id' => $issuerId] : null],
        }, fn (mixed $v): bool => $v !== '' && $v !== null);
    }

    /**
     * Where an event happens (2.11): a Place by its name and address, a VirtualLocation by its link, or both – with the
     * attendance mode search engines expect. Nothing known = nothing said.
     *
     * @return array<string, mixed>
     */
    private static function eventPlace(string $name, string $address, string $online): array
    {
        $place = $name !== '' || $address !== '' ? ['@type' => 'Place', 'name' => $name !== '' ? $name : $address, 'address' => $address !== '' ? $address : $name] : null;
        $virtual = preg_match('#^https://#', $online) === 1 ? ['@type' => 'VirtualLocation', 'url' => $online] : null;
        if ($place === null && $virtual === null) {
            return [];
        }

        return [
            'eventAttendanceMode' => 'https://schema.org/' . ($place !== null && $virtual !== null ? 'Mixed' : ($virtual !== null ? 'Online' : 'Offline')) . 'EventAttendanceMode',
            'location' => $place !== null && $virtual !== null ? [$place, $virtual] : ($place ?? $virtual),
        ];
    }

    /**
     * A job posting (2.11) as Google reads it: title, datePosted, validThrough (the item's "true until" – without it search
     * engines cannot tell an open job from an expired one, so the site audit asks for it), the hiring organization from
     * Business details, the place from the location field and the company country, the salary as a MonetaryAmount with the
     * collection currency. A page with an application form says directApply; a workplace that says remote makes it
     * TELECOMMUTE for applicants from the company country (hybrid is not remote); the street and the postal code complete the
     * address. Whatever is missing is left out – nothing is guessed.
     *
     * @param array{type: string, fields: array<string, string>, currency: string} $schema
     * @param array<string, mixed> $item the item row
     * @param callable(string): string $value plain text of the field mapped to a property
     * @param array<string, mixed> $issuer the company node (Front\Company::schema)
     * @return array<string, mixed>
     */
    private static function jobPosting(array $schema, array $item, callable $value, string $url, string $description, string $image, array $issuer, bool $directApply): array
    {
        $organization = array_filter(['@type' => 'Organization', 'name' => (string) ($issuer['legalName'] ?? $issuer['name'] ?? ''), 'sameAs' => (string) ($issuer['url'] ?? ''), 'logo' => (string) ($issuer['logo'] ?? '')]);
        $locality = $value('jobLocation');
        $street = $value('streetAddress');
        $postal = $value('postalCode');
        $remote = self::remote($value('jobLocationType'));
        $country = (string) ($issuer['address']['addressCountry'] ?? '');
        $address = array_filter(['@type' => 'PostalAddress', 'streetAddress' => $street, 'addressLocality' => $locality, 'postalCode' => $postal, 'addressCountry' => $country]);
        $min = self::number($value('baseSalary'));
        $max = self::number($value('baseSalaryMax'));
        $salary = null;
        if (($min !== null || $max !== null) && $schema['currency'] !== '') {
            // one figure is a value, two are a range; the unit only when the text says per month, per hour…
            $amount = $min !== null && $max !== null && $min !== $max ? ['minValue' => $min, 'maxValue' => $max] : ['value' => $min ?? $max];
            $salary = ['@type' => 'MonetaryAmount', 'currency' => $schema['currency'], 'value' => ['@type' => 'QuantitativeValue'] + $amount + array_filter(['unitText' => self::salaryUnit($value('salaryUnit'))])];
        }

        return array_filter([
            '@type' => 'JobPosting',
            'title' => (string) $item['name'],
            'url' => $url,
            'description' => $value('description') !== '' ? $value('description') : $description,
            'image' => $image,
            'datePosted' => self::date((string) ($item['created_at'] ?? '')),
            'validThrough' => self::date((string) ($item['valid_until'] ?? '')),
            'employmentType' => self::employmentType($value('employmentType')),
            'hiringOrganization' => isset($organization['name']) ? $organization : null,
            'directApply' => $directApply ? true : null,
            'jobLocation' => $locality !== '' || $street !== '' || $postal !== '' ? ['@type' => 'Place', 'address' => $address] : null,
            'jobLocationType' => $remote ? 'TELECOMMUTE' : null,
            'applicantLocationRequirements' => $remote && $country !== '' ? ['@type' => 'Country', 'name' => $country] : null,
            'baseSalary' => $salary,
        ], fn (mixed $v): bool => $v !== '' && $v !== null);
    }

    /** True when the workplace text says the job is done remotely; hybrid work is not remote. Pure. */
    public static function remote(string $text): bool
    {
        $normalized = mb_strtolower(remove_diacritics(trim($text)));

        return $normalized !== '' && preg_match(self::REMOTE, $normalized) === 1 && !str_contains($normalized, 'hybri');
    }

    /** The schema.org employment type when the field text is recognisable, otherwise the text itself (schema.org allows Text); '' when empty. */
    public static function employmentType(string $text): string
    {
        $normalized = mb_strtolower(remove_diacritics(trim($text)));
        foreach (self::EMPLOYMENT_TYPES as $type => $pattern) {
            if ($normalized !== '' && preg_match($pattern, $normalized) === 1) {
                return $type;
            }
        }

        return trim($text);
    }

    /** MONTH, HOUR, DAY, WEEK or YEAR when the unit text says so; '' when it cannot be told (then no unit is published). */
    public static function salaryUnit(string $text): string
    {
        $normalized = mb_strtolower(remove_diacritics(trim($text)));
        foreach (self::SALARY_UNITS as $unit => $pattern) {
            if ($normalized !== '' && preg_match($pattern, $normalized) === 1) {
                return $unit;
            }
        }

        return '';
    }

    /** A number field ("35 000", "35000,50") as a float for schema.org; null when empty or not a number. */
    private static function number(string $v): ?float
    {
        $v = str_replace([' ', "\u{a0}", ','], ['', '', '.'], $v);

        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * GeoCoordinates from a location field ("latitude, longitude", Collections::cleanLocation); null when it is empty or not a location.
     *
     * @return array{'@type': string, latitude: float, longitude: float}|null
     */
    public static function geo(string $location): ?array
    {
        $clean = Collections::cleanLocation($location);
        if ($clean === null || $clean === '') {
            return null;
        }
        [$lat, $lng] = explode(', ', $clean);

        return ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lng];
    }

    /** A date field (YYYY-MM-DD) or a full date and time for schema.org; anything else is left out. */
    private static function date(string $v): string
    {
        $time = preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? strtotime($v) : false;

        return $time === false ? '' : (strlen($v) === 10 ? $v : date('c', $time));
    }
}
