<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Admin\EnquiryInbox;
use Talea\Admin\SettingValues;
use Talea\Builder\CollectionSchema;
use Talea\Builder\Collections;
use Talea\Builder\Elements\Reservation as ReservationElement;
use Talea\Builder\EmailSignature;
use Talea\Builder\FormRecords;
use Talea\Core\Facts;
use Talea\Core\Language;
use Talea\Core\Mail;

/**
 * Verifies unified email validation and RFC 6068 mailto encoding across collection sinks
 * (EmailSignature, Collections::fill) and starter form generation (FormRecords::collectionStarter).
 */
final class CollectionEmailMailtoTest extends TestCase
{
    /** @var list<string> */
    private const array INVALID_EMAILS = [
        'alice&bob@example.test',
        'alice&amp;bob@example.test',
        'info?subject=Test&cc=copy%40example.org&x=@example.com',
        'user%20name@example.test',
        'user@ex&ample.test',
        'user@ex%20ample.test',
        'a?b@x.de',
        'a,b@x.de',
        ' max@example.de',
        'max@example.de ',
        "max@example.de\n",
    ];

    /** @var array<string, string> */
    private const array VALID_EMAILS = [
        'max.muster+tag@example.de' => 'max.muster%2Btag@example.de',
        "o'brien@example.test" => 'o%27brien@example.test',
        'info@müller.de' => 'info@m%C3%BCller.de',
    ];

    protected function setUp(): void
    {
        Language::set('en', 'admin-');
    }

    public function testMailMailtoAddressMatchesSharedFixture(): void
    {
        /** @var list<array{email: string, valid: bool, mailto: string}> $cases */
        $cases = json_decode((string) file_get_contents(TALEA_ROOT . '/tests/Fixtures/email-addresses.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($cases);

        foreach ($cases as $case) {
            $label = json_encode($case['email'], JSON_UNESCAPED_UNICODE);
            $this->assertSame($case['mailto'], Mail::mailtoAddress($case['email']), 'Mail::mailtoAddress for ' . $label);
            $this->assertSame($case['mailto'], EnquiryInbox::mailtoAddress($case['email']), 'EnquiryInbox::mailtoAddress parity for ' . $label);
        }
        $this->assertSame('', Mail::mailtoAddress('info?subject=Test&cc=copy%40example.org&x=@example.com'));
    }

    public function testEmailSignatureRenderValidatesAndEncodesMailtoLinks(): void
    {
        $collection = [
            'fields' => [
                ['key' => 'photo', 'label' => 'Photo', 'type' => 'image'],
                ['key' => 'role', 'label' => 'Role', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
            ],
            'schema_org' => json_encode(['type' => 'Person', 'fields' => ['jobTitle' => 'role', 'email' => 'email']]),
        ];
        $site = [
            'name' => 'Studio Test',
            'url' => 'https://example.test/',
            'base' => 'https://example.test',
            'phone' => '',
            'address' => '',
            'color' => '#2255aa',
            'text_font' => 'Arial, sans-serif',
            'heading_font' => 'Arial, sans-serif',
            'logo' => '',
        ];

        foreach (self::INVALID_EMAILS as $invalid) {
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);
            $out = EmailSignature::render($collection, ['name' => 'Alex', 'data' => ['role' => 'Lead', 'email' => $invalid]], $site);
            $this->assertStringNotContainsString('href="mailto:', $out['html'], 'EmailSignature omits mailto link for ' . $label);
        }

        foreach (self::VALID_EMAILS as $valid => $encoded) {
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $out = EmailSignature::render($collection, ['name' => 'Alex', 'data' => ['role' => 'Lead', 'email' => $valid]], $site);
            $this->assertStringContainsString('href="mailto:' . $encoded . '"', $out['html'], 'EmailSignature encodes mailto href for ' . $label);
            $this->assertStringContainsString('>' . e($valid) . '</a>', $out['html'], 'EmailSignature renders escaped display text for ' . $label);
            $this->assertStringContainsString($valid, $out['text'], 'EmailSignature plain text contains ' . $label);
        }
    }

    public function testCollectionsFillValidatesAndEncodesMailtoLinks(): void
    {
        foreach (self::INVALID_EMAILS as $invalid) {
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);
            $this->assertSame('', Collections::fill('mailto:{{email}}', 'link', ['email' => [$invalid, 'text']]), 'Collections::fill rejects mailto:{{email}} for ' . $label);
            $this->assertSame('', Collections::fill('MAILTO:{{email}}', 'link', ['email' => [$invalid, 'text']]), 'Collections::fill rejects MAILTO:{{email}} for ' . $label);
            $this->assertSame('', Collections::fill('{{contact}}', 'link', ['contact' => ['mailto:' . $invalid, 'link']]), 'Collections::fill rejects link field mailto for ' . $label);
        }
        $this->assertSame('', Collections::fill('mailto:{{email}}', 'link', ['email' => ['', 'text']]), 'Collections::fill rejects empty mailto:{{email}}');

        foreach (self::VALID_EMAILS as $valid => $encoded) {
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $this->assertSame('mailto:' . $encoded, Collections::fill('mailto:{{email}}', 'link', ['email' => [$valid, 'text']]), 'Collections::fill encodes valid mailto for ' . $label);
            $this->assertSame('mailto:' . $encoded, Collections::fill('MAILTO:{{email}}', 'link', ['email' => [$valid, 'text']]), 'Collections::fill normalizes MAILTO scheme for ' . $label);
        }

        // Non-mailto links keep working unchanged
        $this->assertSame('https://example.test/page', Collections::fill('{{url}}', 'link', ['url' => ['https://example.test/page', 'link']]));
        $this->assertSame('/contact', Collections::fill('{{url}}', 'link', ['url' => ['/contact', 'link']]));
    }

    public function testCollectionsFillPreservesTemplateMailtoQueryAndEncodesInsertedValues(): void
    {
        // Template query with valid address is preserved and address is encoded via Mail::mailtoAddress()
        foreach (self::VALID_EMAILS as $valid => $encoded) {
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(
                'mailto:' . $encoded . '?subject=Anfrage',
                Collections::fill('mailto:{{email}}?subject=Anfrage', 'link', ['email' => [$valid, 'text']]),
                'Template mailto query preserved for ' . $label,
            );
            $this->assertSame(
                'mailto:' . $encoded . '?subject=Anfrage',
                Collections::fill('MAILTO:{{email}}?subject=Anfrage', 'link', ['email' => [$valid, 'text']]),
                'Template MAILTO scheme normalized with query for ' . $label,
            );
        }

        // Inserted values inside the template query are percent-encoded
        $this->assertSame(
            'mailto:max.muster%2Btag@example.de?subject=Angebot%20%26%20Frage%3F%20%C3%9Cberblick&body=Hallo%26bcc%3Dcopy%40example.org%0AZeile%202',
            Collections::fill(
                'mailto:{{email}}?subject={{title}}&body={{note}}',
                'link',
                [
                    'email' => ['max.muster+tag@example.de', 'text'],
                    'title' => ['Angebot & Frage? Überblick', 'text'],
                    'note' => ["Hallo&bcc=copy@example.org\nZeile 2", 'text'],
                ],
            ),
        );

        // Static valid address in template with placeholder in query
        $this->assertSame(
            'mailto:info@example.de?subject=Termin%20f%C3%BCr%20M%C3%BCller',
            Collections::fill('mailto:info@example.de?subject={{title}}', 'link', ['title' => ['Termin für Müller', 'text']]),
        );

        // A query part must never originate from a substituted value (?cc=, ?bcc=, ?subject=)
        foreach ([
            'alice@example.de?cc=copy@example.org',
            'alice@example.de?bcc=copy@example.org',
            'alice@example.de?subject=Injected',
            ...self::INVALID_EMAILS,
        ] as $bad) {
            $label = json_encode($bad, JSON_UNESCAPED_UNICODE);
            $this->assertSame('', Collections::fill('mailto:{{email}}?subject=Anfrage', 'link', ['email' => [$bad, 'text']]), 'Template query rejects invalid address ' . $label);
            $this->assertSame('', Collections::fill('mailto:{{email}}', 'link', ['email' => [$bad, 'text']]), 'mailto:{{email}} rejects value with query/invalid chars ' . $label);
            $this->assertSame('', Collections::fill('{{contact}}', 'link', ['contact' => ['mailto:' . $bad, 'link']]), 'Link field rejects mailto value with query/invalid chars ' . $label);
        }

        // Valid plain mailto link stored in a link field (without query) stays valid; leading-space invalid mailto is rejected
        $this->assertSame('mailto:max.muster%2Btag@example.de', Collections::fill('{{contact}}', 'link', ['contact' => ['mailto:max.muster+tag@example.de', 'link']]));
        $this->assertSame('', Collections::fill('{{contact}}', 'link', ['contact' => [' mailto:alice&bob@example.test', 'link']]));
    }

    public function testCollectionsFillNormalizesMailtoSchemeDetectionInLinkTarget(): void
    {
        $withControls = [
            "mail\tto:alice&bob@example.test",
            "ma\nilto:alice&bob@example.test",
            "mail\r\nto:alice@example.de?cc=copy@example.org",
            "mail\x00to:alice&bob@example.test",
            "mail\x0bto:alice&bob@example.test",
            'mail to:alice&bob@example.test',
            "mail\tto:max@example.de",
            "ma\nilto:max@example.de",
            "\tmailto:max@example.de",
            "\nmailto:max@example.de",
            ' mailto:max@example.de',
        ];
        foreach ($withControls as $raw) {
            $label = json_encode($raw, JSON_UNESCAPED_UNICODE);
            $this->assertSame('', Collections::fill('{{contact}}', 'link', ['contact' => [$raw, 'link']]), 'Link placeholder rejects mailto with whitespace/control characters ' . $label);
        }

        $this->assertSame('', Collections::fill('{{scheme}}:{{email}}', 'link', ['scheme' => ["mail\tto", 'text'], 'email' => ['alice&bob@example.test', 'text']]));
        $this->assertSame('', Collections::fill('{{scheme}}:{{email}}', 'link', ['scheme' => ['mailto', 'text'], 'email' => ['alice@example.de?cc=copy@example.org', 'text']]));
    }

    public function testCollectionsFillValidatesAndEncodesMailtoLinksInHtmlTargets(): void
    {
        // Valid emails in html, inline_text and code targets
        foreach (self::VALID_EMAILS as $valid => $encoded) {
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(
                '<p>Kontakt: <a href="mailto:' . $encoded . '">' . e($valid) . '</a></p>',
                Collections::fill('<p>Kontakt: <a href="mailto:{{email}}">{{email}}</a></p>', 'html', ['email' => [$valid, 'text']]),
                'html target encodes mailto href for ' . $label,
            );
            $this->assertSame(
                '<p><a href="mailto:' . $encoded . '?subject=Anfrage">Schreiben</a></p>',
                Collections::fill('<p><a href="mailto:{{email}}?subject=Anfrage">Schreiben</a></p>', 'html', ['email' => [$valid, 'text']]),
                'html target preserves template query for ' . $label,
            );
            $this->assertSame(
                'Kontakt: <a href="mailto:' . $encoded . '?subject=Anfrage">' . e($valid) . '</a>',
                Collections::fill('Kontakt: <a href="mailto:{{email}}?subject=Anfrage">{{email}}</a>', 'inline_text', ['email' => [$valid, 'text']]),
                'inline_text target encodes mailto href for ' . $label,
            );
            $this->assertSame(
                '<a href="mailto:' . $encoded . '?subject=Anfrage">' . e($valid) . '</a>',
                Collections::fill('<a href="mailto:{{email}}?subject=Anfrage">{{email}}</a>', 'code', ['email' => [$valid, 'text']]),
                'code target encodes mailto href for ' . $label,
            );
        }

        // Template query with placeholders in html and code targets: values are percent-encoded and & is HTML-escaped
        $this->assertSame(
            '<p><a href="mailto:max.muster%2Btag@example.de?subject=Angebot%20%26%20Frage%3F%20%C3%9Cberblick&amp;body=Hallo%26bcc%3Dcopy%40example.org%0AZeile%202">Schreiben</a></p>',
            Collections::fill(
                '<p><a href="mailto:{{email}}?subject={{title}}&amp;body={{note}}">Schreiben</a></p>',
                'html',
                [
                    'email' => ['max.muster+tag@example.de', 'text'],
                    'title' => ['Angebot & Frage? Überblick', 'text'],
                    'note' => ["Hallo&bcc=copy@example.org\nZeile 2", 'text'],
                ],
            ),
        );
        $this->assertSame(
            '<p><a href="mailto:info@example.de?subject=Termin%20f%C3%BCr%20M%C3%BCller">Schreiben</a></p>',
            Collections::fill('<p><a href="mailto:info@example.de?subject={{title}}">Schreiben</a></p>', 'html', ['title' => ['Termin für Müller', 'text']]),
        );

        // Invalid emails or query-carrying values produce no link; inner text remains escaped
        foreach ([
            'alice@example.de?cc=copy@example.org',
            'alice@example.de?bcc=copy@example.org',
            'alice@example.de?subject=Injected',
            ...self::INVALID_EMAILS,
        ] as $bad) {
            $label = json_encode($bad, JSON_UNESCAPED_UNICODE);
            $htmlOut = Collections::fill('<p>Kontakt: <a href="mailto:{{email}}">{{email}}</a></p>', 'html', ['email' => [$bad, 'text']]);
            $this->assertStringNotContainsString('href=', $htmlOut, 'html target drops invalid mailto link for ' . $label);
            $this->assertSame('<p>Kontakt: ' . e($bad) . '</p>', $htmlOut, 'html target keeps escaped display text for ' . $label);

            $queryOut = Collections::fill('<p><a href="mailto:{{email}}?subject=Anfrage">Schreiben</a></p>', 'html', ['email' => [$bad, 'text']]);
            $this->assertSame('<p>Schreiben</p>', $queryOut, 'html target with template query drops invalid mailto link for ' . $label);

            $inlineOut = Collections::fill('Kontakt: <a href="mailto:{{email}}">{{email}}</a>', 'inline_text', ['email' => [$bad, 'text']]);
            $this->assertSame('Kontakt: ' . e($bad), $inlineOut, 'inline_text target drops invalid mailto link for ' . $label);

            $codeOut = Collections::fill('<div class="box"><a href="mailto:{{email}}?subject=Anfrage">{{email}}</a></div>', 'code', ['email' => [$bad, 'text']]);
            $this->assertSame('<div class="box">' . e($bad) . '</div>', $codeOut, 'code target drops invalid mailto link for ' . $label);
        }

        // Character references, whitespace/control characters, and placeholder hrefs inside HTML
        $this->assertSame(
            '<p><a href="mailto:max.muster%2Btag@example.de">Mail</a></p>',
            Collections::fill('<p><a href="&#109;ailto:{{email}}">Mail</a></p>', 'html', ['email' => ['max.muster+tag@example.de', 'text']]),
        );
        $this->assertSame(
            '<p>Mail</p>',
            Collections::fill('<p><a href="&#109;ailto:{{email}}">Mail</a></p>', 'html', ['email' => ['alice&bob@example.test', 'text']]),
        );
        $this->assertSame(
            '<p>Mail</p>',
            Collections::fill('<p><a href="mail&#9;to:{{email}}">Mail</a></p>', 'html', ['email' => ['max@example.de', 'text']]),
        );
        $this->assertSame(
            '<p><a href="mailto:max.muster%2Btag@example.de">Kontakt</a></p>',
            Collections::fill('<p><a href="{{contact}}">Kontakt</a></p>', 'html', ['contact' => ['mailto:max.muster+tag@example.de', 'link']]),
        );
        $this->assertSame(
            '<p>Kontakt</p>',
            Collections::fill('<p><a href="{{contact}}">Kontakt</a></p>', 'html', ['contact' => ["mail\tto:alice&bob@example.test", 'link']]),
        );
        $this->assertSame(
            '<p>Kontakt</p>',
            Collections::fill('<p><a href="{{contact}}">Kontakt</a></p>', 'html', ['contact' => ['mailto:alice@example.de?cc=copy@example.org', 'link']]),
        );
        $this->assertSame(
            '<p><a href="https://example.test/page">Web</a></p>',
            Collections::fill('<p><a href="{{url}}">Web</a></p>', 'html', ['url' => ['https://example.test/page', 'link']]),
        );

        // RTL mode does not corrupt href with <bdi> or HTML entities while keeping <bdi> in display text
        $rtlHtml = Language::runWith('ar', static fn (): string => Collections::fill('<p><a href="mailto:{{email}}">{{email}}</a></p>', 'html', ['email' => ["o'brien@example.test", 'text']]));
        $this->assertSame('<p><a href="mailto:o%27brien@example.test"><bdi>o&#039;brien@example.test</bdi></a></p>', $rtlHtml);

        // $knownOnly keeps unknown mailto placeholders untouched
        $this->assertSame(
            '<p><a href="mailto:{{email}}">Mail</a></p>',
            Collections::fill('<p><a href="mailto:{{email}}">Mail</a></p>', 'html', ['other' => ['x', 'text']], true),
        );
    }

    public function testCollectionStarterUsesEmailFieldTypeForCollectionEmailFields(): void
    {
        $people = [
            'fields' => [
                ['key' => 'photo', 'label' => 'Photo', 'type' => 'image'],
                ['key' => 'role', 'label' => 'Roles', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
            ],
            'schema_org' => json_encode(['type' => 'Person', 'fields' => ['jobTitle' => 'role', 'email' => 'email', 'telephone' => 'phone']]),
        ];
        $peopleBuild = FormRecords::collectionStarter($people, '11111111-1111-4111-8111-111111111111', false);
        $this->assertNotNull($peopleBuild);
        $peopleFields = array_column(FormRecords::definition($peopleBuild)['content']['fields'], 'type', 'label');
        $this->assertSame('email', $peopleFields['Email'] ?? null, 'People preset Email field becomes form type email');
        $this->assertSame('text', $peopleFields['Roles'] ?? null);
        $this->assertSame('text', $peopleFields['Phone'] ?? null);

        $branches = [
            'fields' => [
                ['key' => 'address', 'label' => 'Address', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
                ['key' => 'note', 'label' => 'Note', 'type' => 'text'],
            ],
            'schema_org' => json_encode(['type' => 'LocalBusiness', 'fields' => ['address' => 'address', 'telephone' => 'phone', 'email' => 'email']]),
        ];
        $branchesBuild = FormRecords::collectionStarter($branches, '22222222-2222-4222-8222-222222222222', true);
        $this->assertNotNull($branchesBuild);
        $branchesFields = array_column(FormRecords::definition($branchesBuild)['content']['fields'], 'type', 'label');
        $this->assertSame('email', $branchesFields['Email'] ?? null, 'Branches preset Email field becomes form type email');
        $this->assertSame('text', $branchesFields['Address'] ?? null);
        $this->assertSame('text', $branchesFields['Note'] ?? null);

        // Custom collection without schema_org, recognized by key/label
        $custom = [
            'fields' => [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text'],
                ['key' => 'contact_mail', 'label' => 'E-Mail-Adresse', 'type' => 'text'],
            ],
        ];
        $customBuild = FormRecords::collectionStarter($custom, '33333333-3333-4333-8333-333333333333', false);
        $this->assertNotNull($customBuild);
        $customFields = array_column(FormRecords::definition($customBuild)['content']['fields'], 'type', 'label');
        $this->assertSame('email', $customFields['E-Mail-Adresse'] ?? null, 'Custom email text field becomes form type email');
        $this->assertSame('text', $customFields['Title'] ?? null);
    }

    public function testCollectionSchemaOmitsInvalidEmailsInPersonAndLocalBusiness(): void
    {
        $personCollection = [
            'fields' => [
                ['key' => 'role', 'label' => 'Role', 'type' => 'text'],
                ['key' => 'contact', 'label' => 'Contact', 'type' => 'text'],
            ],
            'schema_org' => json_encode(['type' => 'Person', 'fields' => ['jobTitle' => 'role', 'email' => 'contact']]),
        ];
        $branchCollection = [
            'fields' => [
                ['key' => 'address', 'label' => 'Address', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
            ],
            'schema_org' => json_encode(['type' => 'LocalBusiness', 'fields' => ['address' => 'address', 'email' => 'email']]),
        ];

        $invalidCases = [
            'mailto:alice&bob@example.test',
            'mailto:max@example.de',
            ...self::INVALID_EMAILS,
        ];
        foreach ($invalidCases as $bad) {
            $label = json_encode($bad, JSON_UNESCAPED_UNICODE);
            $personNode = CollectionSchema::forItem(
                $personCollection,
                ['name' => 'Alex', 'data' => ['role' => 'Lead', 'contact' => $bad]],
                'https://example.test/team/alex',
                '',
                '',
                'https://example.test/#owner',
            );
            $this->assertIsArray($personNode);
            $this->assertArrayNotHasKey('email', $personNode, 'Person JSON-LD omits invalid email ' . $label);

            $branchNode = CollectionSchema::forItem(
                $branchCollection,
                ['name' => 'HQ', 'data' => ['address' => 'Main St 1', 'email' => $bad]],
                'https://example.test/branches/hq',
                '',
                '',
                'https://example.test/#owner',
            );
            $this->assertIsArray($branchNode);
            $this->assertArrayNotHasKey('email', $branchNode, 'LocalBusiness JSON-LD omits invalid email ' . $label);
        }

        foreach (array_keys(self::VALID_EMAILS) as $valid) {
            $personNode = CollectionSchema::forItem(
                $personCollection,
                ['name' => 'Alex', 'data' => ['role' => 'Lead', 'contact' => $valid]],
                'https://example.test/team/alex',
                '',
                '',
                'https://example.test/#owner',
            );
            $this->assertSame($valid, $personNode['email'] ?? null, 'Person JSON-LD keeps valid email ' . $valid);

            $branchNode = CollectionSchema::forItem(
                $branchCollection,
                ['name' => 'HQ', 'data' => ['address' => 'Main St 1', 'email' => $valid]],
                'https://example.test/branches/hq',
                '',
                '',
                'https://example.test/#owner',
            );
            $this->assertSame($valid, $branchNode['email'] ?? null, 'LocalBusiness JSON-LD keeps valid email ' . $valid);
        }
    }

    public function testSanitizeDataAndSharedValidatorsEnforceStrictEmailRule(): void
    {
        $collection = [
            'fields' => [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text'],
                ['key' => 'contact', 'label' => 'Contact', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
                ['key' => 'website', 'label' => 'Website', 'type' => 'link'],
            ],
            'schema_org' => json_encode(['type' => 'Person', 'fields' => ['email' => 'contact']]),
        ];

        foreach (self::INVALID_EMAILS as $bad) {
            $label = json_encode($bad, JSON_UNESCAPED_UNICODE);
            $errors = [];
            $clean = Collections::sanitizeData(
                $collection['fields'],
                ['title' => 'Item', 'contact' => $bad, 'email' => $bad, 'website' => 'mailto:' . $bad],
                $errors,
                $collection,
            );
            $this->assertSame('', $clean['contact'], 'sanitizeData clears invalid schema-mapped email ' . $label);
            $this->assertSame('', $clean['email'], 'sanitizeData clears invalid named email ' . $label);
            $this->assertSame('', $clean['website'], 'sanitizeData clears invalid mailto link ' . $label);
            $this->assertArrayHasKey('contact', $errors, 'sanitizeData reports invalid schema-mapped email ' . $label);
            $this->assertArrayHasKey('email', $errors, 'sanitizeData reports invalid named email ' . $label);
            $this->assertArrayHasKey('website', $errors, 'sanitizeData reports invalid mailto link ' . $label);

            $this->assertNull(SettingValues::sanitize('email', $bad, false), 'SettingValues rejects invalid email ' . $label);
            $this->assertNull(Facts::clean('email', $bad), 'Facts::clean rejects invalid email ' . $label);
        }

        // Link field with control characters in mailto scheme or query parameters is rejected
        foreach (["mail\tto:max@example.de", 'mailto:alice@example.de?cc=copy@example.org'] as $badLink) {
            $errors = [];
            $clean = Collections::sanitizeData($collection['fields'], ['website' => $badLink], $errors, $collection);
            $this->assertSame('', $clean['website']);
            $this->assertArrayHasKey('website', $errors);
        }

        foreach (array_keys(self::VALID_EMAILS) as $valid) {
            $errors = [];
            $clean = Collections::sanitizeData(
                $collection['fields'],
                ['title' => 'Item', 'contact' => $valid, 'email' => $valid, 'website' => 'mailto:' . $valid],
                $errors,
                $collection,
            );
            $this->assertSame([], $errors, 'sanitizeData accepts valid email ' . $valid);
            $this->assertSame($valid, $clean['contact']);
            $this->assertSame($valid, $clean['email']);
            $this->assertSame('mailto:' . $valid, $clean['website']);
            $this->assertSame($valid, SettingValues::sanitize('email', $valid, false), 'SettingValues accepts valid email ' . $valid);
            $this->assertSame($valid, Facts::clean('email', $valid), 'Facts::clean accepts valid email ' . $valid);
        }
    }

    public function testReservationWithContactUsesMailMailtoAddress(): void
    {
        $this->assertSame(
            'Call <a href="mailto:max.muster%2Btag@example.de">max.muster+tag@example.de</a>.',
            ReservationElement::withContact('Call {{contact}}.', 'max.muster+tag@example.de'),
        );
        $this->assertSame(
            'Call alice&amp;bob@example.test.',
            ReservationElement::withContact('Call {{contact}}.', 'alice&bob@example.test'),
        );
    }
}
