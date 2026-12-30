<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Admin\EnquiryInbox;
use Talea\Core\Db;
use Talea\Core\EnquiryStatus;
use Talea\Core\Language;
use Talea\Core\Mail;
use Talea\Core\Settings;

#[CoversClass(EnquiryInbox::class)]
final class EnquiryInboxTest extends TestCase
{
    protected function setUp(): void
    {
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
    }

    protected function tearDown(): void
    {
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
    }

    private function settings(array $values = []): Settings
    {
        $db = Db::fromConfig(['driver' => 'sqlite', 'name' => ':memory:']);
        $db->run('CREATE TABLE {settings} (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        foreach ($values as $k => $v) {
            $db->run('INSERT INTO {settings} (name, value) VALUES (?, ?)', [$k, $v]);
        }

        return new Settings($db);
    }

    public function testNormalizeFilterDefaultsToOpenAndAcceptsKnownValues(): void
    {
        $this->assertSame('open', EnquiryInbox::normalizeFilter(''));
        $this->assertSame('open', EnquiryInbox::normalizeFilter('open'));
        $this->assertSame('open', EnquiryInbox::normalizeFilter('unknown'));
        $this->assertSame('waiting', EnquiryInbox::normalizeFilter('waiting'));
        $this->assertSame('resolved', EnquiryInbox::normalizeFilter('resolved'));
        $this->assertSame('spam', EnquiryInbox::normalizeFilter('spam'));
        $this->assertSame('trash', EnquiryInbox::normalizeFilter('trash'));
        $this->assertSame('all', EnquiryInbox::normalizeFilter('all'));
        $this->assertSame('mine', EnquiryInbox::normalizeFilter('mine'));
    }

    public function testHeadlineCountsInEnglishAndGerman(): void
    {
        $this->assertSame('Nobody is waiting for you', EnquiryInbox::headline(0));
        $this->assertSame('1 enquiry is waiting for you', EnquiryInbox::headline(1));
        $this->assertSame('2 enquiries are waiting for you', EnquiryInbox::headline(2));
        $this->assertSame('Nobody is waiting for you', EnquiryInbox::headline(-5));
    }

    public function testWaitingDurationFormattingAndUrgencyThreshold(): void
    {
        $now = strtotime('2026-12-30 14:00:00');

        $justNow = EnquiryInbox::waitingDuration('2026-12-30 13:59:30', $now);
        $this->assertSame('just now', $justNow['text']);
        $this->assertFalse($justNow['urgent']);

        $oneMin = EnquiryInbox::waitingDuration('2026-12-30 13:59:00', $now);
        $this->assertSame('for 1 minute', $oneMin['text']);
        $this->assertFalse($oneMin['urgent']);

        $mins = EnquiryInbox::waitingDuration('2026-12-30 13:45:00', $now);
        $this->assertSame('for 15 minutes', $mins['text']);
        $this->assertFalse($mins['urgent']);

        $oneHour = EnquiryInbox::waitingDuration('2026-12-30 13:00:00', $now);
        $this->assertSame('for 1 hour', $oneHour['text']);
        $this->assertFalse($oneHour['urgent']);

        $hours = EnquiryInbox::waitingDuration('2026-12-30 11:00:00', $now);
        $this->assertSame('for 3 hours', $hours['text']);
        $this->assertFalse($hours['urgent']);

        $almostDay = EnquiryInbox::waitingDuration('2026-12-29 14:01:00', $now);
        $this->assertSame('for 23 hours', $almostDay['text']);
        $this->assertFalse($almostDay['urgent']);

        $oneDay = EnquiryInbox::waitingDuration('2026-12-29 14:00:00', $now);
        $this->assertSame('for 1 day', $oneDay['text']);
        $this->assertTrue($oneDay['urgent']);

        $twoDays = EnquiryInbox::waitingDuration('2026-12-28 10:00:00', $now);
        $this->assertSame('for 2 days', $twoDays['text']);
        $this->assertTrue($twoDays['urgent']);

        $empty = EnquiryInbox::waitingDuration(null, $now);
        $this->assertSame('—', $empty['text']);
        $this->assertFalse($empty['urgent']);
    }

    public function testExtractDataFindsSenderMessageSummaryWithoutMiddleDot(): void
    {
        $settings = $this->settings(['site_name' => 'Studio Nordlicht']);
        $row = [
            'email' => 'marie.schulz@example.com',
            'form' => 'Contact',
            'topic' => 'Hochzeit am 12.06.2027',
            'data' => json_encode([
                ['Name', 'Marie Schulz', 'name' => 'name'],
                ['E-Mail', 'marie.schulz@example.com', 'name' => 'email'],
                ['Telefon', '+49 170 123456'],
                ['Nachricht', "Hallo, wir heiraten am 12.06.2027 in Jena.\nHabt ihr an dem Tag noch Zeit?"],
                ['Anhang', 'zeitplan.pdf (120 KB)', '2026/12/abcdef0123456789abcdef01.pdf'],
            ]),
        ];

        $out = EnquiryInbox::extractData($row, $settings);
        $this->assertSame('Marie Schulz', $out['sender']);
        $this->assertSame('marie.schulz@example.com', $out['email']);
        $this->assertSame('Hochzeit am 12.06.2027', $out['summary']);
        $this->assertStringNotContainsString('·', $out['summary']);
        $this->assertSame("Hallo, wir heiraten am 12.06.2027 in Jena.\nHabt ihr an dem Tag noch Zeit?", $out['message']);
        $this->assertSame(3, $out['message_index']);
        $this->assertCount(4, $out['details']);
        $this->assertSame('2026/12/abcdef0123456789abcdef01.pdf', $out['details'][3]['attachment']);
        $this->assertSame(4, $out['details'][3]['field']);

        // Without name field: falls back to email; without topic: uses single-line message
        $noName = EnquiryInbox::extractData([
            'email' => 'jonas@example.com',
            'form' => 'Contact',
            'topic' => '',
            'data' => json_encode([['Message', "Family photos\nin spring"]]),
        ], $settings);
        $this->assertSame('jonas@example.com', $noName['sender']);
        $this->assertSame('Family photos in spring', $noName['summary']);
        $this->assertStringNotContainsString('·', $noName['summary']);
    }

    public function testMailtoUsesCrlfPercentEncodingAndEnforces1800CharLimit(): void
    {
        $short = EnquiryInbox::mailto(
            'marie@example.com',
            "Re: Hochzeit\nJena",
            "Hallo Marie,\n\nGrüße aus Thüringen!",
        );
        $this->assertFalse($short['too_long']);
        $this->assertSame($short['full'], $short['href']);
        $this->assertStringStartsWith('mailto:marie@example.com?subject=Re%3A%20Hochzeit%20Jena&body=', $short['href']);
        $this->assertStringContainsString('%0D%0A%0D%0A', $short['href'], 'newlines are normalized to CRLF');
        $this->assertStringNotContainsString('+', $short['href'], 'spaces are encoded as %20, never +');
        $this->assertStringContainsString('Gr%C3%BC%C3%9Fe', $short['href'], 'UTF-8 umlauts are percent-encoded');

        // Umlauts expand to 6 ASCII bytes each (%C3%A4), easily exceeding 1800 bytes
        $longBody = str_repeat("Viele Grüße aus Thüringen!\n", 70);
        $long = EnquiryInbox::mailto('marie@example.com', 'Re: Anfrage', $longBody);
        $this->assertTrue($long['too_long']);
        $this->assertGreaterThan(EnquiryInbox::MAILTO_MAX_LENGTH, $long['length']);
        $this->assertSame($long['base'], $long['href'], 'href omits body when over 1800 chars');
        $this->assertStringNotContainsString('body=', $long['href']);
        $this->assertStringContainsString('body=', $long['full']);

        // Empty email produces empty mailto
        $empty = EnquiryInbox::mailto('  ', 'Re: Test', 'Hello');
        $this->assertSame('', $empty['href']);
        $this->assertFalse($empty['too_long']);
    }

    public function testSubjectForAndWaitingSince(): void
    {
        $this->assertSame('Re: Wedding 2027', EnquiryInbox::subjectFor(['topic' => "Wedding\n2027", 'form' => 'Contact']));
        $this->assertSame('Re: Contact', EnquiryInbox::subjectFor(['topic' => '', 'form' => 'Contact']));
        $this->assertSame('Re: Enquiry', EnquiryInbox::subjectFor(['topic' => '', 'form' => '']));

        $this->assertSame(
            '2026-12-29 10:00:00',
            EnquiryInbox::waitingSince(['status' => EnquiryStatus::WAITING, 'waiting_since' => '2026-12-29 10:00:00', 'created_at' => '2026-12-20 08:00:00']),
        );
        $this->assertSame(
            '2026-12-20 08:00:00',
            EnquiryInbox::waitingSince(['status' => EnquiryStatus::WAITING, 'waiting_since' => null, 'created_at' => '2026-12-20 08:00:00']),
        );
        $this->assertSame(
            '2026-12-20 08:00:00',
            EnquiryInbox::waitingSince(['status' => EnquiryStatus::NEW, 'waiting_since' => '2026-12-29 10:00:00', 'created_at' => '2026-12-20 08:00:00']),
        );
    }

    public function testEnquiriesPanelAutosavePausesDuringOpenDialogAndClearsStaleSavedLabel(): void
    {
        $js = (string) file_get_contents(TALEA_ROOT . '/image/enquiries.js');
        $this->assertMatchesRegularExpression(
            "/onInput\s*:\s*function\s*\([^)]*\)\s*\{[^}]*stateEl\.textContent\s*=\s*''/s",
            $js,
            'typing in the reply field clears any stale Saved label immediately',
        );
        $this->assertMatchesRegularExpression(
            "/dialog\[open\]/",
            $js,
            'pending autosave must pause while a confirmation dialog (e.g. discard changes) is open',
        );
    }

    public function testEnquiriesPanelMovesFocusToEmptyStateWhenLastRowLeavesTab(): void
    {
        $js = (string) file_get_contents(TALEA_ROOT . '/image/enquiries.js');
        $this->assertMatchesRegularExpression(
            "/empty\.setAttribute\('tabindex',\s*'-1'\)[\s\S]*?nextFocus\s*=\s*empty;/",
            $js,
            'when the last enquiry leaves the active tab, focus moves to the empty-state container instead of falling back to body',
        );
    }

    public function testEnquiriesTableMobileCssResetsListingCardsCaptionAndSelectPositioning(): void
    {
        $css = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $pos = strpos($css, '/* Mobile stacked block layout for Enquiries list');
        $this->assertIsInt($pos, 'Enquiries mobile CSS section must exist');
        $mobileCss = substr($css, $pos);

        $this->assertMatchesRegularExpression(
            '/table\.enquiries-table\b[^{]*td::before\s*\{[^}]*display:\s*none/s',
            $mobileCss,
            'Enquiries mobile table must suppress table.listing-cards td::before captions with higher specificity',
        );
        $this->assertMatchesRegularExpression(
            '/table\.enquiries-table\b[^{]*td\.cell-select\s*\{[^}]*position:\s*static/s',
            $mobileCss,
            'Enquiries mobile table must reset table.listing-cards td.cell-select absolute positioning with higher specificity',
        );
    }

    public function testEmailValidationAndMailtoFollowSharedFixture(): void
    {
        /** @var list<array{email: string, valid: bool, mailto: string}> $cases */
        $cases = json_decode((string) file_get_contents(TALEA_ROOT . '/tests/Fixtures/email-addresses.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($cases);

        foreach ($cases as $case) {
            $email = $case['email'];
            $label = json_encode($email, JSON_UNESCAPED_UNICODE);

            $this->assertSame($case['valid'], Mail::isValidAddress($email), 'Mail::isValidAddress for ' . $label);
            $this->assertSame($case['mailto'], EnquiryInbox::mailtoAddress($email), 'EnquiryInbox::mailtoAddress for ' . $label);

            $built = EnquiryInbox::mailto($email, 'Re: Enquiry', 'Hello');
            if ($case['valid']) {
                $this->assertSame('mailto:' . $case['mailto'] . '?subject=Re%3A%20Enquiry&body=Hello', $built['href'], 'EnquiryInbox::mailto for ' . $label);
            } else {
                $this->assertSame('', $built['href'], 'EnquiryInbox::mailto rejects ' . $label);
            }
        }
    }

    public function testLocalPageHrefChecksLocalPathsAndAppliesSubfolderBasePath(): void
    {
        // Root installation
        $this->assertSame('/contact', EnquiryInbox::localPageHref('/contact', ''));
        $this->assertSame('/', EnquiryInbox::localPageHref('/', ''));

        // Subfolder installation (/sub): prefixes stored paths without prefix and avoids double-prefixing
        $this->assertSame('/sub/contact', EnquiryInbox::localPageHref('/contact', '/sub'));
        $this->assertSame('/sub/', EnquiryInbox::localPageHref('/', '/sub'));
        $this->assertSame('/sub/contact', EnquiryInbox::localPageHref('/sub/contact', '/sub'));
        $this->assertSame('/sub', EnquiryInbox::localPageHref('/sub', '/sub'));
        $this->assertSame('/sub?tab=1', EnquiryInbox::localPageHref('/sub?tab=1', '/sub'));
        $this->assertSame('/sub/sub2/contact', EnquiryInbox::localPageHref('/sub2/contact', '/sub'));

        // Non-local paths and malformed paths are rejected
        foreach ([
            '',
            'https://example.invalid/contact',
            'http://example.invalid/contact',
            '//example.invalid/contact',
            'javascript:alert(1)',
            'contact',
            '/path with spaces',
            '/path\\slash',
            "/contact\n",
        ] as $invalid) {
            $this->assertSame('', EnquiryInbox::localPageHref($invalid, ''), 'root rejects ' . json_encode($invalid));
            $this->assertSame('', EnquiryInbox::localPageHref($invalid, '/sub'), 'subfolder rejects ' . json_encode($invalid));
        }
    }
}
