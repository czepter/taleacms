<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\FormsLook\SiteHelpers;
use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A file that is too large must not cost the visitor the form (#364): PHP drops the whole body when it is larger than post_max_size,
 * then the visitor is sent back to the form with a message that names the limits and nothing is stored or mailed. A file over
 * upload_max_filesize, a file of a type the form does not take and a required file that is missing each say so at the field.
 * The server runs with 1 MB per file and 3 MB for the whole request (an ini file added to the scan directory).
 */
#[Group('site')]
final class FormUploadLimitTest extends SiteTestCase
{
    use SiteHelpers;

    private static string $page = '';

    protected static function siteOptions(): array
    {
        $dir = sys_get_temp_dir() . '/tl-upload-limits-' . getmypid();
        is_dir($dir) || mkdir($dir, 0775, true);
        file_put_contents($dir . '/limits.ini', "upload_max_filesize = 1M\npost_max_size = 3M\ndisplay_errors = 0\nlog_errors = 0\n");

        return ['env' => ['PHP_INI_SCAN_DIR' => (PHP_CONFIG_FILE_SCAN_DIR !== '' ? PHP_CONFIG_FILE_SCAN_DIR . ':' : '') . $dir]];
    }

    /** @return array{0: \Talea\Tests\Site\Support\Http, 1: \Talea\Tests\Site\Support\Response, 2: list<string>} */
    private function open(): array
    {
        $this->site()->clearPageCache();
        $visitor = $this->site()->client();
        $page = $visitor->get('/upload-form');

        return [$visitor, $page, FormNames::of($page->body)];
    }

    /** @param array<string, string> $files */
    private function send(array $answers, array $files = []): string
    {
        [$visitor, $page, $names] = $this->open();
        sleep(1); // the antispam minimum time
        $fields = ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => '/upload-form', 'as_time' => $page->field('as_time'), 'as_signature' => $page->field('as_signature'),
            $names[0] => 'Jane', $names[1] => 'jane@example.org', $names[3] => '1'] + $answers;
        $files = array_combine(array_map(static fn (string $key): string => $names[(int) $key], array_keys($files)), $files);

        return $visitor->upload('/form', $fields, $files)->redirect;
    }

    private function file(string $name, int $bytes): string
    {
        $path = $this->site()->workDir('uploads') . '/' . $name;
        file_put_contents($path, str_repeat('a', $bytes));

        return $path;
    }

    public function testAFormWithAFileFieldIsPublished(): void
    {
        $site = $this->site();
        $site->setting('site_email', 'owner@example.test');
        $created = $this->call('create_page', ['title' => 'Upload form', 'slug' => 'upload-form', 'visible' => true]);
        self::$page = (string) $created['id'];
        $this->call('save_build', ['id' => self::$page, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => [
            'name' => 'Upload', 'fields' => [
                ['label' => 'Name', 'type' => 'text', 'required' => true, 'name' => 'who'],
                ['label' => 'Email', 'type' => 'email', 'required' => true, 'name' => 'mail'],
                ['label' => 'Document', 'type' => 'file', 'required' => true, 'accept' => 'any', 'name' => 'document'],
                ['label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'name' => 'consent'],
            ],
        ]]]]]]]);
        $html = $site->client()->get('/upload-form')->body;
        $this->assertSame(['who', 'mail', 'document', 'consent'], FormNames::of($html));
        $this->assertStringContainsString('name="document" type="file"', $html);
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testARequestOverPostMaxSizeSendsTheVisitorBackWithTheLimitsAndStoresNothing(): void
    {
        [$visitor, $page] = $this->open();
        $element = $page->field('element');
        $this->assertStringContainsString('action="/form?form=' . $element . '"', $page->body, 'the form tells the server which form it was, because an oversize body arrives empty');
        $site = $this->site();
        $before = [(int) $site->value('SELECT COUNT(*) FROM tl_enquiries'), (int) $site->value('SELECT COUNT(*) FROM tl_mail')];

        $response = $visitor->post('/form?form=' . $element, str_repeat('a', 3 * 1024 * 1024 + 4096), ['Referer: ' . $site->base . '/upload-form?utm_source=x']);
        $this->assertSame(303, $response->status, 'the visitor is sent back, not shown an error page');
        $this->assertMatchesRegularExpression('~^/upload-form\?form=' . $element . '&result=too_large#form-' . $element . '$~', preg_replace('~^' . preg_quote($site->base, '~') . '~', '', $response->redirect), 'back to the page with the code only');

        $again = $visitor->get('/upload-form?form=' . $element . '&result=too_large');
        $this->assertStringContainsString('class="tl-form-error"', $again->body);
        $this->assertStringContainsString('One file can have up to 1 MB, all files together up to 3 MB', $again->body, 'the message names both limits');
        $this->assertSame($before, [(int) $site->value('SELECT COUNT(*) FROM tl_enquiries'), (int) $site->value('SELECT COUNT(*) FROM tl_mail')], 'nothing is stored or mailed');
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testARequestOverTheLimitFromAnotherSiteOrWithoutAFormGoesHome(): void
    {
        [$visitor, $page] = $this->open();
        $big = str_repeat('a', 3 * 1024 * 1024 + 4096);
        $foreign = $visitor->post('/form?form=' . $page->field('element'), $big, ['Referer: https://evil.example/upload-form']);
        $this->assertStringNotContainsString('evil.example', $foreign->redirect, 'a foreign referer is never followed');
        $anonymous = $visitor->post('/form', $big, ['Referer: ' . $this->site()->base . '/upload-form']);
        $this->assertStringNotContainsString('result=', $anonymous->redirect, 'without the form named there is no result code to show');
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testAFileOverTheServerLimitSaysSoAtTheField(): void
    {
        $location = $this->send([], ['2' => $this->file('big.pdf', 1024 * 1024 + 512)]);
        $this->assertMatchesRegularExpression('/result=file_large&field=2#/', $location);
        $page = $this->site()->client()->get('/upload-form?form=' . $this->formElement() . '&result=file_large&field=2')->body;
        $this->assertStringContainsString('This file is too large. One file can have up to 1 MB.', $page, 'the field says it is too large');
        $this->assertStringContainsString('aria-invalid="true"', $page);
        $this->assertSame('0', $this->sql('SELECT COUNT(*) FROM tl_enquiries'));
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testAFileOfATypeTheFormDoesNotTakeAndAMissingFileEachSaySo(): void
    {
        $this->assertMatchesRegularExpression('/result=file_type&field=2#/', $this->send([], ['2' => $this->file('run.exe', 100)]));
        $page = $this->site()->client()->get('/upload-form?form=' . $this->formElement() . '&result=file_type&field=2')->body;
        $this->assertStringContainsString('This type of file is not accepted.', $page);

        $this->assertMatchesRegularExpression('/result=file_required&field=2#/', $this->send([]));
        $page = $this->site()->client()->get('/upload-form?form=' . $this->formElement() . '&result=file_required&field=2')->body;
        $this->assertStringContainsString('Please choose a file.', $page);
        $this->assertSame('0', $this->sql('SELECT COUNT(*) FROM tl_enquiries'));
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testASmallFileOfAnAcceptedTypeIsSent(): void
    {
        $this->assertMatchesRegularExpression('/result=ok#/', $this->send([], ['2' => $this->file('ok.txt', 100)]));
        $this->assertSame('1', $this->sql('SELECT COUNT(*) FROM tl_enquiries'));
    }

    #[Depends('testASmallFileOfAnAcceptedTypeIsSent')]
    public function testDownloadingAFormFileIsLoggedWithWhoAndWhich(): void
    {
        $site = $this->site();
        $enquiry = (int) $site->value('SELECT enquiry_id FROM tl_enquiries');
        $field = array_search('Document', array_column(json_decode((string) $site->value('SELECT data FROM tl_enquiries WHERE enquiry_id = ?', [$enquiry]), true), 0), true);
        $response = $site->admin()->get('/admin.php?module=enquiries&action=attachment&id=' . $site->publicId('enquiries', $enquiry) . '&field=' . $field);
        $this->assertSame(200, $response->status);
        $this->assertSame(str_repeat('a', 100), $response->body);
        $this->assertSame('Tester|enquiries|downloaded form file|Document · ' . $site->publicId('enquiries', $enquiry),
            $this->sqlRow("SELECT CONCAT(user_name, '|', module, '|', action, '|', description) FROM tl_change_log WHERE action = 'downloaded form file'"), 'the change log says who downloaded which file from which record');
    }

    #[Depends('testAFormWithAFileFieldIsPublished')]
    public function testTheFormHandsTheLimitsToTheBrowserAndTheAuditWarnsAboutThem(): void
    {
        [, $page] = $this->open();
        $this->assertMatchesRegularExpression('/<form[^>]* data-max-total="3145728"/', $page->body, 'the whole request limit goes to the script');
        $this->assertMatchesRegularExpression('/type="file"[^>]* data-max="1048576"[^>]* data-too-large="[^"]*1 MB/', $page->body, 'the file field carries its limit and the text');

        $this->assertStringContainsString('accepts files up to 10 MB', $this->site()->mcpText('site_audit', []), 'the audit says the form allows larger files than the server takes');
        $read = $this->call('get_build', ['form' => $this->sql('SELECT public_id FROM tl_forms')]);
        $this->assertStringContainsString('accepts files up to 10 MB', (string) json_encode($read['check'] ?? []), 'the check Claude gets for a form says so too');
    }

    /** A storage/ the server cannot write to (typically after a move) must not cost the enquiry: it is kept, e-mailed and says which file is missing. */
    #[Depends('testDownloadingAFormFileIsLoggedWithWhoAndWhich')]
    public function testAnAttachmentThatCannotBeStoredKeepsTheEnquiry(): void
    {
        $site = $this->site();
        $folder = $site->path('storage/attachments');
        rename($folder, $folder . '-kept');
        file_put_contents($folder, 'a file where the folder should be: nothing can be written into it');
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'form'");
        $site->exec('DELETE FROM tl_mail');
        try {
            $this->assertMatchesRegularExpression('/result=ok#/', $this->send([], ['2' => $this->file('cv.txt', 100)]), 'the visitor gets the usual answer, not an error page');
        } finally {
            unlink($folder);
            rename($folder . '-kept', $folder);
        }

        $this->assertSame('2', $this->sql('SELECT COUNT(*) FROM tl_enquiries'), 'the enquiry is stored');
        $answers = json_decode((string) $site->value('SELECT data FROM tl_enquiries ORDER BY enquiry_id DESC LIMIT 1'), true);
        $document = array_values(array_filter($answers, static fn (array $a): bool => $a[0] === 'Document'))[0];
        $this->assertStringContainsString('cv.txt', $document[1]);
        $this->assertStringContainsString('the file could not be stored', $document[1], 'the file is named at its field');
        $this->assertArrayNotHasKey(2, $document, 'no path to a file that is not there');
        $this->assertStringContainsString('the file could not be stored', (string) $site->value("SELECT body FROM tl_mail WHERE recipient = 'owner@example.test' ORDER BY mail_id DESC LIMIT 1")
            . $site->value("SELECT subject FROM tl_mail WHERE recipient = 'owner@example.test' ORDER BY mail_id DESC LIMIT 1"), 'the notification says so too');
        $event = $site->rows("SELECT severity, message, data FROM tl_events WHERE type = 'enquiry.attachment_failed'");
        $this->assertCount(1, $event);
        $this->assertSame('error', $event[0]['severity']);
        $this->assertStringNotContainsString('cv.txt', $event[0]['message'] . $event[0]['data'], 'the event names no file and no sender');
    }

    private function formElement(): string
    {
        return $this->open()[1]->field('element');
    }
}
