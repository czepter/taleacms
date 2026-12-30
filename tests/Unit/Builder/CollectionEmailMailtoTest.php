<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Admin\EnquiryInbox;
use Talea\Builder\Collections;
use Talea\Builder\EmailSignature;
use Talea\Builder\FormRecords;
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
}
