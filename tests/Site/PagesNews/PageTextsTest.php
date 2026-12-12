<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/** "Change the texts" (#400): the texts of a built page as a form for a phone, saved and published like in the builder. */
#[Group('site')]
final class PageTextsTest extends SiteTestCase
{
    private const BUILD = '{"v":1,"children":[{"id":"seca","type":"section","tag":"section","content":{},"children":['
        . '{"id":"heada","type":"heading","tag":"h2","content":{"text":"Our services"}},'
        . '{"id":"texta","type":"text","tag":"div","content":{"html":"<p><strong>Gardens</strong> and <a href=\"/contact\">advice</a>.</p><ul><li>Design</li></ul>"}},'
        . '{"id":"butta","type":"button","tag":"a","content":{"text":"Write to us","link":"/contact"}},'
        . '{"id":"lista","type":"list","tag":"ul","content":{"items":"One\nTwo"}}]}]}';

    private function page(string $slug, bool $visible = true): string
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => $visible, 'in_menu' => false, 'content' => '<p>Text</p>']);
        $site->exec('UPDATE tl_pages SET build = ?, build_draft = NULL WHERE slug = ?', [self::BUILD, $slug]);

        return $site->publicId('pages', (int) $site->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]));
    }

    private static function address(string $id): string
    {
        return '/admin.php?module=pages&action=texts&id=' . $id;
    }

    /**
     * What a browser would send from the form as it stands.
     *
     * @return array<string, mixed>
     */
    private function form(Http $client, string $id): array
    {
        $html = $client->get(self::address($id))->body;
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $doc->querySelector('form.page-texts');
        $this->assertNotNull($form, 'the screen holds the form');
        $fields = [];
        foreach ($form->querySelectorAll('input[name], textarea[name]') as $input) {
            $value = $input->localName === 'textarea' ? $input->textContent : (string) $input->getAttribute('value');
            preg_match('/^texts\[(.+)\]$/', (string) $input->getAttribute('name'), $m) === 1 ? $fields['texts'][$m[1]] = $value : $fields[(string) $input->getAttribute('name')] = $value;
        }

        return $fields;
    }

    private function row(string $slug): array
    {
        return $this->site()->rows('SELECT build, build_draft FROM tl_pages WHERE slug = ?', [$slug])[0];
    }

    private function user(string $name, int $level, bool $pages): Http
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_users (username, password, name, admin, last_login_at, confirmed_at) VALUES (?, ?, ?, ?, NOW(), NOW())', [$name, password_hash($site->password, PASSWORD_DEFAULT), $name, $level]);
        if ($pages) {
            $site->exec("INSERT INTO tl_user_permissions (user_id, module) SELECT user_id, 'pages' FROM tl_users WHERE username = ?", [$name]);
        }
        $client = $site->client($name);
        $site->signIn($client, $name);

        return $client;
    }

    public function testThePhoneNoticeOfTheBuilderOffersTheTexts(): void
    {
        $id = $this->page('notice');
        $builder = $this->site()->admin()->get('/admin.php?module=pages&action=builder&id=' . $id);
        $this->assertStringContainsString('Change the texts', $builder->body);
        $this->assertStringContainsString('href="/admin/pages/texts/' . $id . '"', $builder->body, 'the link leads to the form');
    }

    public function testOnlyTheEditedTextIsWrittenAndAsADraft(): void
    {
        $id = $this->page('services');
        $admin = $this->site()->admin();
        $form = $this->form($admin, $id);
        $this->assertSame(['heada.text', 'texta.html', 'butta.text', 'lista.items'], array_keys($form['texts']));

        $unchanged = $admin->post(self::address($id), $form);
        $this->assertNotSame(200, $unchanged->status, 'saved, nothing to correct');
        $this->assertSame(['build' => self::BUILD, 'build_draft' => null], $this->row('services'), 'the form sent back as it was writes nothing');

        $form['texts']['butta.text'] = 'Call us';
        $admin->post(self::address($id), $form);
        $row = $this->row('services');
        $this->assertSame(self::BUILD, $row['build'], 'the published page is not touched');
        $draft = json_decode((string) $row['build_draft'], true)['children'][0]['children'];
        $this->assertSame('Call us', $draft[2]['content']['text']);
        $this->assertSame('/contact', $draft[2]['content']['link'], 'the link of the button stays');
        $this->assertSame("<p><strong>Gardens</strong> and <a href=\"/contact\">advice</a>.</p>\n<ul><li>Design</li></ul>", $draft[1]['content']['html'], 'formatting, links and lists stay');
    }

    public function testSaveAndPublishPutsTheTextsOnTheSite(): void
    {
        $id = $this->page('publish-me');
        $admin = $this->site()->admin();
        $form = $this->form($admin, $id);
        $form['texts']['heada.text'] = 'New services';
        $form['publish'] = '1';
        $admin->post(self::address($id), $form);
        $row = $this->row('publish-me');
        $this->assertNull($row['build_draft']);
        $this->assertStringContainsString('New services', (string) $row['build']);
        $this->site()->clearPageCache();
        $this->assertPage('/publish-me', 200, 'New services', as: $this->site()->client());
    }

    public function testAChangeMadeMeanwhileIsNotOverwritten(): void
    {
        $id = $this->page('conflict');
        $admin = $this->site()->admin();
        $form = $this->form($admin, $id);
        $theirs = str_replace('Write to us', 'Their button', self::BUILD);
        $this->site()->exec('UPDATE tl_pages SET build_draft = ? WHERE slug = ?', [$theirs, 'conflict']);

        $form['texts']['butta.text'] = 'My button';
        $form['publish'] = '1';
        $answer = $admin->post(self::address($id), $form);
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('Nothing was saved yet.', $answer->body);
        $this->assertStringContainsString('My button', $answer->body, 'what was typed stays in the form');
        $this->assertStringContainsString('Their button', $answer->body, 'and the other person’s text is shown');
        $this->assertSame(['build' => self::BUILD, 'build_draft' => $theirs], $this->row('conflict'), 'nothing written, nothing published');
    }

    public function testATextTheSanitizerWouldCutSavesNothing(): void
    {
        $id = $this->page('cut');
        $admin = $this->site()->admin();
        $form = $this->form($admin, $id);
        $form['texts']['butta.text'] = 'under <5 kg';
        $form['texts']['lista.items'] = 'Three';
        $answer = $admin->post(self::address($id), $form);
        $this->assertStringContainsString('correct the marked texts', $answer->body);
        $this->assertSame(['build' => self::BUILD, 'build_draft' => null], $this->row('cut'));
    }

    public function testAnAuthorSavesADraftButCannotPublish(): void
    {
        $id = $this->page('authors');
        $author = $this->user('texts-author', 0, true);
        $form = $this->form($author, $id);
        $this->assertStringNotContainsString('Save and publish', $author->get(self::address($id))->body);
        $form['texts']['butta.text'] = 'By the author';
        $form['publish'] = '1';
        $author->post(self::address($id), $form);
        $row = $this->row('authors');
        $this->assertSame(self::BUILD, $row['build'], 'not published');
        $this->assertStringContainsString('By the author', (string) $row['build_draft']);
    }

    public function testWithoutTheRightToPagesTheFormIsClosed(): void
    {
        $id = $this->page('closed');
        $other = $this->user('texts-nobody', 0, false);
        $this->assertSame(403, $other->get(self::address($id))->status);
        $other->post(self::address($id), ['_csrf' => $this->site()->csrf($other), 'texts' => ['butta.text' => 'x'], 'seen' => '{"butta.text":"plain:0"}', 'version' => substr(md5(self::BUILD), 0, 16)]);
        $this->assertSame(['build' => self::BUILD, 'build_draft' => null], $this->row('closed'));
    }

    public function testATranslationHasItsOwnTexts(): void
    {
        $original = $this->page('about-us');
        $this->site()->setting('languages', 'cs');
        $czech = $this->page('o-nas');
        $this->site()->exec("UPDATE tl_pages SET language = 'cs', translation_of = (SELECT page_id FROM (SELECT page_id FROM tl_pages WHERE slug = 'about-us') original) WHERE slug = 'o-nas'");

        $admin = $this->site()->admin();
        $this->assertStringContainsString('href="/admin/pages/texts/' . $original . '"', $admin->get(self::address($czech))->body, 'the other language version is one tap away');
        $form = $this->form($admin, $czech);
        $form['texts']['heada.text'] = 'Naše služby'; // check-english: allow
        $admin->post(self::address($czech), $form);
        $this->assertStringContainsString('Naše služby', (string) $this->row('o-nas')['build_draft']); // check-english: allow
        $this->assertNull($this->row('about-us')['build_draft'], 'the original is not touched');
    }
}
