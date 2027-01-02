<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Collections;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\CollectionSubmission;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Forms;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Spaces and line breaks around any input are removed, then the value is checked and stored. Inside an address they are
 * refused like any other character that does not belong there; a required field holding nothing else is empty.
 */
#[Group('integration')]
final class TrimmedInputTest extends DatabaseTestCase
{
    /** @var array<string, array{0: string, 1: string}> type => [value as sent, value as stored] */
    private const array TYPED = [
        'email' => [" \tmax@example.de \r\n", 'max@example.de'],
        'text' => ["  Anna Muster\n", 'Anna Muster'],
        'textarea' => ["\r\n Hello\r\nthere \r\n", "Hello\nthere"],
        'tel' => [' +49 3641 123456 ', '+49 3641 123456'],
        'number' => [" 12\n", '12'],
        'date' => [' 2026-01-02 ', '2026-01-02'],
        'select' => [' Red ', 'Red'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite('trimmed_input_');
        Cache::clear();
        Language::set('en', 'admin-');
        $s = new Settings($this->db());
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('t', 64));
        Extensions::save($s, ['enquiries', 'collections']);
    }

    protected function tearDown(): void
    {
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    public function testPublicFormStoresEveryFieldTypeTrimmed(): void
    {
        $send = $this->form(['name' => 'Typed', 'recipient' => '', 'fields' => $this->typedFields()]);

        $this->assertStringContainsString('result=ok', $send(array_map(static fn (array $v): string => $v[0], self::TYPED), 1));

        $row = $this->db()->one('SELECT email, data FROM {enquiries}');
        $this->assertSame('max@example.de', $row['email'] ?? null);
        $this->assertSame(array_values(array_map(static fn (array $v): string => $v[1], self::TYPED)), array_column(json_decode((string) $row['data'], true), 1));
    }

    #[DataProvider('types')]
    public function testRequiredFieldOfBlanksOnlyIsEmpty(string $type): void
    {
        $send = $this->form(['name' => 'Blank', 'recipient' => '', 'fields' => $this->typedFields()]);
        $valid = array_map(static fn (array $v): string => $v[1], self::TYPED);
        $index = array_search($type, array_keys(self::TYPED), true);

        foreach (['   ', "\t", "\r\n \n"] as $n => $blank) {
            $this->assertStringContainsString('result=field&field=' . $index, $send([$type => $blank] + $valid, 10 + $n), json_encode($blank));
        }
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {enquiries}'));
    }

    public static function types(): array
    {
        return array_map(static fn (string $type): array => [$type], array_combine(array_keys(self::TYPED), array_keys(self::TYPED)));
    }

    public function testBlanksInsideAnAddressAreRefused(): void
    {
        $send = $this->form(['name' => 'Inner', 'recipient' => '', 'fields' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]]]);
        foreach (['max muster@example.de', "max@exam\nple.de", "max@example.de\r\nBcc: eve@evil.test", 'a&b@example.de', 'a%20b@example.de'] as $n => $bad) {
            $this->assertStringContainsString('result=field&field=0', $send(['email' => $bad], 20 + $n), json_encode($bad));
        }
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {enquiries}'));
    }

    public function testCollectionFormAndTryFormStoreAddressesTrimmed(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', [
            'name' => 'Branches', 'slug' => 'trimmed', 'preset' => '', 'detail' => 0, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'email', 'label' => 'Email', 'type' => 'text'], ['key' => 'second_email', 'label' => 'Second', 'type' => 'text'], ['key' => 'website', 'label' => 'Website', 'type' => 'link']]),
        ]);
        $content = [
            'name' => 'Suggest', 'recipient' => '', 'destination' => 'collection', 'collection' => $db->publicId('collections', $collectionId), 'item_name' => '{Name}',
            'mapping' => [['target' => 'email', 'template' => '{Email}'], ['target' => 'second_email', 'template' => '{Local}{Domain}'], ['target' => 'website', 'template' => '{Link}']],
            'fields' => [
                ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['key' => 'email', 'label' => 'Email', 'type' => 'textarea', 'required' => false],
                ['key' => 'local', 'label' => 'Local', 'type' => 'text', 'required' => false],
                ['key' => 'domain', 'label' => 'Domain', 'type' => 'text', 'required' => false],
                ['key' => 'link', 'label' => 'Link', 'type' => 'text', 'required' => false],
            ],
        ];
        $answers = ['name' => ' Jena ', 'email' => " max@example.de\n", 'local' => ' anna ', 'domain' => "@example.de \r\n", 'link' => " mailto:info@example.de\n"];
        $expected = ['email' => 'max@example.de', 'second_email' => 'anna@example.de', 'website' => 'mailto:info@example.de'];

        $preview = CollectionSubmission::preview($db, $content, $answers);
        $this->assertSame([], $preview['refused'] ?? null, 'try_form');
        $this->assertSame($expected, $preview['values'] ?? null, 'try_form');

        $send = $this->form($content);
        $this->assertStringContainsString('result=ok', $send($answers, 30));
        $row = $db->one('SELECT name, data FROM {collection_items} WHERE collection_id = ?', [$collectionId]);
        $this->assertSame('Jena', $row['name'] ?? null);
        $this->assertSame($expected, json_decode((string) $row['data'], true));

        foreach (['max muster@example.de', ',max@example.de,'] as $n => $bad) {
            $this->assertStringContainsString('result=field&field=1', $send(['email' => $bad] + $answers, 31 + $n), $bad);
            $this->assertContains('email', CollectionSubmission::preview($db, $content, ['email' => $bad] + $answers)['refused'], $bad);
        }
    }

    public function testRequiredAnswerOfBlanksOnlyForACollectionLinkStoresNothing(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', [
            'name' => 'Partners', 'slug' => 'partners', 'preset' => '', 'detail' => 0, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'website', 'label' => 'Website', 'type' => 'link'], ['key' => 'profile', 'label' => 'Profile', 'type' => 'link'], ['key' => 'shop', 'label' => 'Shop', 'type' => 'link']]),
        ]);
        $send = $this->form([
            'name' => 'Partner', 'recipient' => '', 'destination' => 'collection', 'collection' => $db->publicId('collections', $collectionId), 'item_name' => '{Name}',
            'mapping' => [['target' => 'website', 'template' => '{Website}'], ['target' => 'profile', 'template' => '{Profile}'], ['target' => 'shop', 'template' => '{Shop}']],
            'fields' => [
                ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['key' => 'homepage', 'label' => 'Website', 'type' => 'text', 'required' => true],
                ['key' => 'profile', 'label' => 'Profile', 'type' => 'textarea', 'required' => true],
                ['key' => 'shop', 'label' => 'Shop', 'type' => 'text', 'required' => false],
            ],
        ]);
        $valid = ['name' => 'Anna', 'homepage' => 'https://example.de/', 'profile' => 'https://example.de/anna', 'shop' => ''];

        $visitor = 40;
        foreach (['homepage' => 1, 'profile' => 2] as $key => $index) {
            foreach (['   ', "\t\t", "\r\n\r\n", " \t\r\n "] as $blank) {
                $this->assertStringContainsString('result=field&field=' . $index, $send([$key => $blank] + $valid, $visitor++), $key . ' ' . json_encode($blank));
            }
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items}'));

        $this->assertStringContainsString('result=ok', $send($valid, $visitor));
        $this->assertSame(['website' => 'https://example.de/', 'profile' => 'https://example.de/anna', 'shop' => ''],
            json_decode((string) $db->value('SELECT data FROM {collection_items}'), true));
    }

    public function testUnicodeSpacesAreBlankInAPublicForm(): void
    {
        $send = $this->form(['name' => 'Unicode', 'recipient' => '', 'fields' => [
            ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true], ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true]]]);
        $valid = ['name' => 'Anna', 'message' => 'Hello'];

        $visitor = 60;
        foreach (['name' => 0, 'message' => 1] as $key => $index) {
            foreach (["\u{00A0}\u{00A0}", "\u{2003}", "\u{3000}", "\u{202F}", "\u{200B}", " \u{00A0}\n\u{200B} "] as $blank) {
                $this->assertStringContainsString('result=field&field=' . $index, $send([$key => $blank] + $valid, $visitor++), $key . ' ' . json_encode($blank));
            }
        }
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {enquiries}'));

        $this->assertStringContainsString('result=ok', $send(['name' => "\u{3000}Anna\u{00A0}Berg\u{200B}", 'message' => "\u{00A0}Hello\u{2003}there\n"], $visitor));
        $this->assertSame(["Anna\u{00A0}Berg", "Hello\u{2003}there"], array_column(json_decode((string) $this->db()->value('SELECT data FROM {enquiries}'), true), 1));
    }

    public function testABlankHiddenValueIsLeftOutAndDoesNotHoldTheVisitorUp(): void
    {
        $hidden = static fn (string $key, string $value): array => ['key' => $key, 'label' => ucfirst($key), 'type' => 'hidden', 'required' => true, 'value' => $value];
        $send = $this->form(['name' => 'Hidden', 'recipient' => '', 'fields' => [
            ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
            $hidden('empty', ''), $hidden('space', " \u{00A0}"), $hidden('topic', "\u{00A0}Roof\u{00A0}")]]);

        $this->assertStringContainsString('result=ok', $send(['name' => 'Anna'], 80));

        $this->assertSame([['Name', 'Anna'], ['Topic', 'Roof']], array_map(static fn (array $entry): array => [$entry[0], $entry[1]],
            json_decode((string) $this->db()->value('SELECT data FROM {enquiries}'), true)));
    }

    public function testStoredValuesOfEveryCollectionFieldTypeAreTrimmed(): void
    {
        $fields = [['key' => 'email', 'label' => 'Email', 'type' => 'text'], ['key' => 'site', 'label' => 'Site', 'type' => 'link'],
            ['key' => 'note', 'label' => 'Note', 'type' => 'lines'], ['key' => 'count', 'label' => 'Count', 'type' => 'number'], ['key' => 'day', 'label' => 'Day', 'type' => 'date']];
        $errors = [];
        $clean = Collections::sanitizeData($fields, ['email' => " a@example.de\n", 'site' => " https://example.de/ \n", 'note' => "\n one\r\ntwo \n", 'count' => ' 5 ', 'day' => " 2026-01-02\n"], $errors, ['fields' => $fields]);

        $this->assertSame([], $errors);
        $this->assertSame(['email' => 'a@example.de', 'site' => 'https://example.de/', 'note' => "one\ntwo", 'count' => '5', 'day' => '2026-01-02'], $clean);
    }

    /** @return list<array<string, mixed>> */
    private function typedFields(): array
    {
        return array_map(static fn (string $type): array => ['key' => $type, 'label' => ucfirst($type), 'type' => $type, 'required' => true]
            + ($type === 'select' ? ['options' => "Red\nBlue"] : []), array_keys(self::TYPED));
    }

    /**
     * A published page with the form, and a sender of answers to it.
     *
     * @param array<string, mixed> $content
     * @return \Closure(array<string, string>, int): string the address the visitor is sent to
     */
    private function form(array $content): \Closure
    {
        $db = $this->db();
        $pageId = $db->insert('pages', [
            'slug' => 'trimmed-form', 'title' => 'Form', 'text' => '', 'visible' => 1, 'updated_at' => date('Y-m-d H:i:s'),
            'build' => json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 'f1', 'type' => 'form', 'content' => $content]]]]]),
        ]);
        $source = 'page:' . $db->publicId('pages', $pageId);
        $time = (string) (time() - 10);
        $signature = hash_hmac('sha256', 'form|' . $source . '|f1|' . $time, (new Antispam($db, new Settings($db)))->key());

        return function (array $answers, int $visitor) use ($source, $time, $signature): string {
            $post = ['source' => $source, 'element' => 'f1', 'back' => '/trimmed-form', 'as_time' => $time, 'as_signature' => $signature, 'website' => ''] + $answers;
            $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
                'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.' . $visitor, 'SCRIPT_NAME' => '/index.php',
            ]), null, $this->db());
            $app->request->setOrigin('https://example.test');

            return (string) ((new Forms($app))->process()->headers['Location'] ?? '');
        };
    }
}
