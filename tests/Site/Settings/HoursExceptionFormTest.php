<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Settings;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-93: "Add the exception" sits inside the Business details form. It saves what else was typed there (the same path as
 * "Save"), refuses days that are over, and keeps what was typed when something is refused. The three other buttons of the
 * exceptions (delete, apply, discard) ask first when the form holds unsaved changes.
 */
#[Group('site')]
final class HoursExceptionFormTest extends SiteTestCase
{
    private const string ADD = '/admin.php?module=business&action=hours_add';

    protected function setUp(): void
    {
        parent::setUp();
        $site = $this->site();
        $site->exec('DELETE FROM tl_hours_exceptions');
        $site->exec("DELETE FROM tl_settings WHERE name IN ('company_phone', 'company_city', 'company_hours', 'company_gps')");
        $site->exec("REPLACE INTO tl_settings (name, value) VALUES ('time_zone', 'Europe/Prague')");
    }

    private function day(int $offset): string
    {
        return date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' day'));
    }

    /** The value of an input of the page, whatever the order of its attributes. */
    private function typed(Response $page, string $name): string
    {
        return preg_match('/<input[^>]*\sname="' . preg_quote($name, '/') . '"[^>]*\svalue="([^"]*)"/', $page->body, $m) === 1 ? html_entity_decode($m[1]) : '';
    }

    /** The message the next page shows (a flash) and the form of Business details. */
    private function afterAdd(array $fields): Response
    {
        $post = $this->adminPost(self::ADD, $fields, '/admin.php?module=business');
        $this->assertSame(302, $post->status, 'the form answers with a redirect');

        return $this->assertPage('/admin.php?module=business', 200);
    }

    public function testAddingAnExceptionSavesTheOtherChangesToo(): void
    {
        $site = $this->site();
        $page = $this->afterAdd(['company_phone' => '+420 123 456 789', 'company_city' => 'Brno', 'exception_from' => $this->day(3), 'exception_closed' => '1', 'exception_note' => 'Stocktaking', 'exception_notice' => '7']);

        $this->assertSame('+420 123 456 789|Brno', $site->value("SELECT CONCAT((SELECT value FROM tl_settings WHERE name = 'company_phone'), '|', (SELECT value FROM tl_settings WHERE name = 'company_city'))"), 'the other business details typed in the form are saved with the exception');
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_hours_exceptions WHERE note = 'Stocktaking'"), 'and the exception is saved');
        $this->assertStringContainsString('The business details and the exception are saved.', $page->text(), 'the message says what was saved');
    }

    public function testARefusedExceptionKeepsEverythingTypedAndSaysWhatWasSaved(): void
    {
        $site = $this->site();
        $past = $this->day(-3);
        $page = $this->afterAdd(['company_phone' => '+420 999 888 777', 'exception_from' => $past, 'exception_to' => $this->day(-2), 'exception_closed' => '', 'exception_hours' => '9-12', 'exception_note' => 'Too late', 'exception_notice' => '3']);

        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_hours_exceptions'), 'a day that is over is refused');
        $this->assertSame('+420 999 888 777', (string) $site->value("SELECT value FROM tl_settings WHERE name = 'company_phone'"), 'the details are saved all the same');
        $text = $page->text();
        $this->assertStringContainsString('The business details are saved, but the exception was not', $text, 'the message says what was saved and what was not');
        $this->assertStringContainsString('already passed', $text, 'and why: the days are over');
        $this->assertSame([$past, $this->day(-2), '9-12', 'Too late', '3'], [$this->typed($page, 'exception_from'), $this->typed($page, 'exception_to'), $this->typed($page, 'exception_hours'), $this->typed($page, 'exception_note'), $this->typed($page, 'exception_notice')], 'what was typed for the exception stays in the form');
        $this->assertDoesNotMatchRegularExpression('/name="exception_closed" value="1" checked/', $page->body, 'also the unchecked "Closed all day"');
        $this->assertSame(1, preg_match('/id="exception_from"[^>]*aria-invalid="true"/', $page->body), 'the refused date is marked');
    }

    public function testARefusedFieldDoesNotLoseTheExceptionOrTheOtherFields(): void
    {
        $site = $this->site();
        $page = $this->afterAdd(['company_phone' => 'not a phone', 'company_city' => 'Plzen', 'exception_from' => $this->day(5), 'exception_closed' => '1', 'exception_note' => 'Fair']);

        $this->assertSame('1|Plzen', $site->value("SELECT CONCAT((SELECT COUNT(*) FROM tl_hours_exceptions WHERE note = 'Fair'), '|', (SELECT value FROM tl_settings WHERE name = 'company_city'))"), 'the exception and the valid field are saved');
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_settings WHERE name = 'company_phone' AND value = 'not a phone'"), 'the invalid field is not');
        $this->assertSame('not a phone', $this->typed($page, 'company_phone'), 'and stays in the form');
        $text = $page->text();
        $this->assertStringContainsString('invalid format', $text, 'the message names the refused field');
        $this->assertStringContainsString('The exception is saved.', $text, 'and says that the exception is saved');
    }

    public function testAnExceptionAndAFieldRefusedTogether(): void
    {
        $page = $this->afterAdd(['company_phone' => 'not a phone', 'exception_from' => $this->day(-1), 'exception_hours' => '', 'exception_closed' => '1', 'exception_note' => 'Both']);
        $text = $page->text();
        $this->assertStringContainsString('invalid format', $text);
        $this->assertStringContainsString('The exception was not saved', $text);
        $this->assertSame(['not a phone', $this->day(-1), 'Both'], [$this->typed($page, 'company_phone'), $this->typed($page, 'exception_from'), $this->typed($page, 'exception_note')], 'both stay in the form');
    }

    public function testTheTypedValuesAreShownOnlyOnce(): void
    {
        $this->afterAdd(['exception_from' => $this->day(-1), 'exception_closed' => '1', 'exception_note' => 'Once']);
        $this->assertSame('', $this->typed($this->assertPage('/admin.php?module=business', 200), 'exception_from'), 'the retained values are used by the next page only');
    }

    public function testAnEditorSavesNothingOfTheLegalFieldsOnThisWayEither(): void
    {
        $site = $this->site();
        $site->exec("REPLACE INTO tl_settings (name, value) VALUES ('company_id', '12345678')");
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'name' => 'Hours editor', 'username' => 'hours-editor', 'password' => $site->password, 'admin' => 1], '/admin.php?module=users');
        $editor = $site->client('hours-editor');
        $site->signIn($editor, 'hours-editor');
        $csrf = $editor->get('/admin.php?module=business')->csrf();
        $this->assertNotSame('', $csrf, 'the editor opens Business details');
        $editor->post(self::ADD, ['_csrf' => $csrf, 'company_id' => '99999999', 'company_city' => 'Ostrava', 'exception_from' => $this->day(4), 'exception_closed' => '1', 'exception_note' => 'By editor']);

        $this->assertSame('12345678|Ostrava|1', $site->value("SELECT CONCAT((SELECT value FROM tl_settings WHERE name = 'company_id'), '|', (SELECT value FROM tl_settings WHERE name = 'company_city'), '|', (SELECT COUNT(*) FROM tl_hours_exceptions WHERE note = 'By editor'))"),
            'an editor saves the other fields and the exception, but never the legal identifiers (as with Save)');
    }

    public function testDaysThatAreOverAreRefusedOverMcpToo(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('already passed', $site->mcpText('save_hours_exception', ['from' => $this->day(-5), 'to' => $this->day(-1)]), 'MCP gets the same refusal');
        $this->assertStringNotContainsString('already passed', $site->mcpText('save_hours_exception', ['from' => $this->day(-5), 'to' => $this->day(0), 'note' => 'Running']));
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_hours_exceptions WHERE note = 'Running'"), 'a period that began in the past and ends today stays allowed');
        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_hours_exceptions WHERE date_to < ?', [$this->day(0)]), 'nothing that is over was stored');
    }

    public function testTheDayIsTheDayOfTheSiteZone(): void
    {
        $site = $this->site();
        $east = (new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d'); // UTC+14
        $west = (new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Pago_Pago')))->format('Y-m-d'); // UTC-11: one or two days behind
        $this->assertLessThan($east, $west, 'the zones are a day apart');

        $site->exec("REPLACE INTO tl_settings (name, value) VALUES ('time_zone', 'Pacific/Kiritimati')");
        $this->assertStringContainsString('already passed', $site->mcpText('save_hours_exception', ['from' => $west, 'note' => 'East']), 'in the east the day of the west is over');
        $site->exec("REPLACE INTO tl_settings (name, value) VALUES ('time_zone', 'Pacific/Pago_Pago')");
        $site->mcpText('save_hours_exception', ['from' => $west, 'note' => 'West']);
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_hours_exceptions WHERE note = 'West'"), 'in the west the same day is still today');
        $site->exec("REPLACE INTO tl_settings (name, value) VALUES ('time_zone', 'Europe/Prague')");
    }

    public function testTheButtonsThatLeaveTheFormAskWhenSomethingIsUnsaved(): void
    {
        $site = $this->site();
        $this->site()->mcpText('save_hours_exception', ['from' => $this->day(6), 'note' => 'Listed']);
        $site->exec("INSERT INTO tl_hours_exceptions (date_from, date_to, closed, hours, note, notice_days, proposed, created_at) VALUES (?, ?, 1, '', 'Proposal', 0, 1, NOW())", [$this->day(8), $this->day(8)]);
        $body = $this->assertPage('/admin.php?module=business', 200)->body;
        preg_match_all('/<button[^>]*formaction="[^"]*(hours_delete|hours_apply|hours_discard)[^"]*"[^>]*>/', $body, $buttons);
        $this->assertSame(['hours_delete', 'hours_apply', 'hours_discard'], $buttons[1], 'delete, apply and discard are on the page');
        foreach ($buttons[0] as $button) {
            $this->assertStringContainsString('data-confirm-unsaved="', $button, 'each of them asks when the form has unsaved changes: ' . $button);
            $this->assertStringNotContainsString(' data-confirm="', $button, 'but not when it has none');
        }
    }
}
