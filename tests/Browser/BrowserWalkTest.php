<?php

declare(strict_types=1);

namespace Talea\Tests\Browser;

use Talea\Tests\Site\Support\Site;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A clean English install walked through in Chrome by tools/test-browser.mjs (admin, builder, editors, public site); fails on any
 * script error and on admin content that spills out of its box (in English and once more in German). Skipped without Node, Chrome (CHROME=/path) or the network for `npm i playwright-core`. Not part of the `site` suite.
 */
#[Group('browser')]
final class BrowserWalkTest extends TestCase
{
    public function testAdminBuilderAndPublicSiteRunWithoutScriptErrors(): void
    {
        [$chrome, $modules] = $this->playwright();

        try {
            $site = Site::boot([
                'web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'doneText' => 'Done, your website is running',
                'extensions' => ['news', 'enquiries', 'newsletter_signup', 'bookings', 'stats', 'redirects', 'claude'],
                'enabledExtensions' => 'news,enquiries,newsletter_signup,bookings,stats,redirects,claude',
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }

        try {
            // a bookable service on a public page (/booking-test): the browser picks a day
            $site->exec("INSERT INTO tl_booking_services (id, name, duration_min) VALUES (900, 'Browser consultation', 60)");
            $site->exec("INSERT INTO tl_booking_staff (id, name) VALUES (900, 'Browser Staff')");
            $site->exec('INSERT INTO tl_booking_staff_services VALUES (900, 900)');
            for ($day = 1; $day <= 7; $day++) {
                $site->exec("INSERT INTO tl_booking_hours (staff_id, weekday, time_from, time_to) VALUES (900, ?, '09:00', '17:00')", [$day]);
            }
            $build = ['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'tag' => 'section',
                'content' => ['width' => 'content', 'background_video' => '', 'on_scroll' => '', 'text_at_top' => ''],
                'children' => [['id' => 'bk1', 'type' => 'booking', 'tag' => 'form', 'content' => ['service' => 0, 'staff_member' => 0, 'button_text' => 'Book', 'thank_you' => 'Thank you.', 'consent' => 'I agree.']]]]]];
            $site->exec("INSERT INTO tl_pages (slug, title, text, in_menu, build) VALUES ('booking-test', 'Booking test', '', 0, ?)", [json_encode($build)]);

            // a page with galleries in several layouts (/gallery-test): real small photos in Media, so width and height are known
            @mkdir($site->path('media/2026/05'), 0775, true);
            $photos = [['gt-a', 400, 300], ['gt-b', 300, 400], ['gt-c', 500, 300], ['gt-d', 300, 300]];
            $photoList = [];
            foreach ($photos as [$name, $w, $h]) {
                $image = imagecreatetruecolor($w, $h);
                imagejpeg($image, $site->path("media/2026/05/$name.jpg"));
                $site->exec("INSERT INTO tl_media (image_path, thumb_path, name, image_width, image_height, created_at) VALUES (?, '', ?, ?, ?, NOW())", ["media/2026/05/$name.jpg", "Photo $name", $w, $h]);
                $photoList[] = ['src' => "media/2026/05/$name.jpg", 'alt' => "Photo $name"];
            }
            // a file the Media picker offers as an image (the photos above have no thumbnail, so the picker lists them as attachments): the background popover picks it
            $site->exec("INSERT INTO tl_media (image_path, thumb_path, name, image_width, image_height, created_at) VALUES ('media/2026/05/gt-b.jpg', 'media/2026/05/gt-b.jpg', 'Pick gt-b', 300, 400, NOW())");
            $gallery = fn (string $id, string $layout): array => ['id' => $id, 'type' => 'gallery', 'tag' => 'div', 'content' => ['photos' => $photoList, 'layout' => $layout, 'label' => "Gallery $layout", 'ratio' => '4 / 3', 'caption' => '', 'folder' => '']];
            $build = ['v' => 1, 'children' => [['id' => 's2', 'type' => 'section', 'tag' => 'section',
                'content' => ['width' => 'content', 'background_video' => '', 'on_scroll' => '', 'text_at_top' => ''],
                'children' => [$gallery('gj', 'justified'), $gallery('gs', 'slideshow'), $gallery('gf', 'fullscreen')]]]];
            $site->exec("INSERT INTO tl_pages (slug, title, text, in_menu, build) VALUES ('gallery-test', 'Gallery test', '', 0, ?)", [json_encode($build)]);

            // pages for the compose scenarios (direct manipulation on the canvas): two sections, a row of three columns, a row of two with a
            // button in the first, and an image; the same build for each scenario – the mouse, the keyboard, touch, the editing steps (#232) and
            // the steps about conflicts and saving
            $section = fn (string $id, array $children): array => ['id' => $id, 'type' => 'section', 'tag' => 'section', 'content' => ['width' => 'content', 'background_video' => '', 'on_scroll' => '', 'text_at_top' => ''], 'style' => ['base' => ['padding_y' => 'm']], 'children' => $children];
            $paragraph = fn (string $id, string $text): array => ['id' => $id, 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>' . $text . '</p>']];
            $column = fn (string $id, array $children): array => ['id' => $id, 'type' => 'container', 'tag' => 'div', 'content' => ['link' => ''], 'children' => $children];
            $row = fn (string $id, string $columns, array $children): array => ['id' => $id, 'type' => 'grid', 'tag' => 'div', 'content' => [], 'style' => ['base' => ['display' => 'grid', 'columns' => $columns, 'gap' => 'm']], 'children' => $children];
            $composeBuild = ['v' => 1, 'children' => [
                $section('cs1', [['id' => 'ch1', 'type' => 'heading', 'tag' => 'h1', 'content' => ['text' => 'Compose test']]]),
                $section('cs2', [$row('cg3', '3', [$column('col1', [$paragraph('txt1', 'One')]), $column('col2', [$paragraph('txt2', 'Two')]), $column('col3', [$paragraph('txt3', 'Three')])])]),
                $section('cs3', [$row('cg2', '2', [$column('cola', [$paragraph('txt4', 'Left'), ['id' => 'btn1', 'type' => 'button', 'tag' => 'a', 'content' => ['text' => 'Go', 'link' => '/contact']]]), $column('colb', [$paragraph('txt5', 'Right')])])]),
                $section('cs4', [['id' => 'cimg', 'type' => 'image', 'tag' => 'figure', 'content' => ['src' => 'media/2026/05/gt-a.jpg', 'alt' => 'A photo', 'caption' => '', 'link' => '', 'priority' => false], 'style' => ['base' => ['width' => '100%']]]]),
            ]];
            // free placement (compose phase B): a section that is still a stack, with a paragraph and an image; the scenario converts it
            $freeBuild = ['v' => 1, 'children' => [
                $section('cf1', [$paragraph('cfa', 'Free text'), ['id' => 'cfb', 'type' => 'image', 'tag' => 'figure', 'content' => ['src' => 'media/2026/05/gt-a.jpg', 'alt' => 'A photo', 'caption' => '', 'link' => '', 'priority' => false]]]),
            ]];
            $site->exec("INSERT INTO tl_pages (slug, title, text, in_menu, build) VALUES ('compose-free', 'Compose free', '', 0, ?)", [json_encode($freeBuild)]);
            $composeIds = ['free' => (string) $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ['compose-free'])];
            foreach (['mouse', 'keys', 'touch', 'editing', 'conflict', 'shared', 'session', 'settle'] as $kind) {
                $site->exec("INSERT INTO tl_pages (slug, title, text, in_menu, build) VALUES (?, ?, '', 0, ?)", ["compose-$kind", "Compose $kind", json_encode($composeBuild)]);
                $composeIds[$kind] = (string) $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ["compose-$kind"]);
            }

            // an item template with one element, for the display condition on the value of a choice field (the jobs preset has the choice "remote")
            $site->mcpResult('create_collection', ['name' => 'Job openings', 'preset' => 'jobs']);
            $saved = $site->mcpResult('save_build', ['collection' => 'job-openings', 'build' => ['v' => 1, 'children' => [['id' => 'cs1', 'type' => 'section', 'children' => [
                ['id' => 'cond1', 'type' => 'text', 'content' => ['html' => '<p>Only some jobs</p>']],
            ]]]]]);
            $this->assertEmpty($saved['errors'] ?? null, json_encode($saved['errors'] ?? null));
            $choiceCollection = (string) $site->value('SELECT public_id FROM tl_collections WHERE slug = ?', ['job-openings']);

            // forms and typed text across an ended sign-in: an enquiry with a drafted reply, saved replies and a second account
            $site->exec("INSERT INTO tl_users (public_id, username, password, admin, name, email) VALUES ('7a1e5c04-1111-4c11-8111-000000000001', 'typed-other', ?, 1, 'Typed Other', '')", [password_hash($site->password, PASSWORD_DEFAULT)]);
            // the editors' browser copies of unsaved texts (TALEA-134): this account may write news and pages, 'typed-nobody' may open neither
            $site->exec("INSERT INTO tl_user_permissions (user_id, module) SELECT user_id, 'news' FROM tl_users WHERE username = 'typed-other'");
            $site->exec("INSERT INTO tl_user_permissions (user_id, module) SELECT user_id, 'pages' FROM tl_users WHERE username = 'typed-other'");
            $site->exec("INSERT INTO tl_users (public_id, username, password, admin, name, email) VALUES ('7a1e5c04-1111-4c11-8111-000000000004', 'typed-nobody', ?, 1, 'Typed Nobody', '')", [password_hash($site->password, PASSWORD_DEFAULT)]);
            $site->exec("INSERT INTO tl_enquiries (public_id, created_at, form, source, page, email, data, status, suggested_reply) VALUES ('7a1e5c04-1111-4c11-8111-000000000002', NOW(), 'Contact', 'page:1', '/contact', 'typed@example.com', ?, 1, 'Dear customer')",
                ['[["Message","Can you do 40 windows by spring? We need a price."]]']);
            $site->exec("INSERT INTO tl_saved_replies (public_id, language, name, body, position, created_at) VALUES ('7a1e5c04-1111-4c11-8111-000000000003', '', 'Thanks', 'Thank you for your message.', 1, NOW())");
            $typedEnquiry = (string) $site->value('SELECT public_id FROM tl_enquiries WHERE email = ?', ['typed@example.com']);

            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-browser.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $more['BASE'] ?? $site->base, 'PASSWORD' => $site->password, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'COMPOSE_PAGES' => json_encode($composeIds), 'CHOICE_COLLECTION' => $choiceCollection, 'TYPED_ENQUIRY' => $typedEnquiry]));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $exit = proc_close($process);

            $this->assertSame(0, $exit, $output);
            $log = $site->path('storage/log/errors.log');
            $this->assertSame('', is_file($log) ? (string) file_get_contents($log) : '', 'application error log');
        } finally {
            $site->close();
        }
    }
    /** @return array{0: string, 1: string} Chrome and the folder with playwright-core; skips the test without them */
    private function playwright(): array
    {
        $chrome = getenv('CHROME') ?: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        if (!is_file($chrome)) {
            $this->markTestSkipped('No Chrome (set CHROME=/path/to/chrome).');
        }
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('No node.');
        }
        $modules = sys_get_temp_dir() . '/talea-playwright';
        if (!is_dir($modules . '/node_modules/playwright-core')) {
            @mkdir($modules, 0775, true);
            exec('npm i --silent --prefix ' . escapeshellarg($modules) . ' playwright-core@1 2>&1', $out, $code);
            if ($code !== 0) {
                $this->markTestSkipped('npm i playwright-core failed (no network?): ' . implode(' ', array_slice($out, -3)));
            }
        }

        return [$chrome, $modules];
    }

    /**
     * The builder's logic overlay (tools/test-logic-overlay.mjs): a legacy condition shows as a rule, a rule and a result are added by
     * picking from the lists, Try it shows what try_form says, and the saved draft has the rules and no old condition pair.
     */
    public function testLogicOverlay(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['enquiries', 'claude'], 'enabledExtensions' => 'enquiries,claude']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $site->mcpResult('create_page', ['title' => 'Quote', 'slug' => 'quote', 'visible' => true]);
            $id = (string) $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ['quote']);
            $saved = $site->mcpResult('save_build', ['id' => $id, 'build' => ['v' => 1, 'children' => [['id' => 'sq1', 'type' => 'section', 'children' => [
                ['id' => 'frm1', 'type' => 'form', 'content' => ['name' => 'Quote', 'thank_you_page' => '/contact', 'fields' => [
                    ['key' => 'kloc0', 'label' => 'Location', 'type' => 'radio', 'choices' => "Home\nAbroad"],
                    ['key' => 'kgue0', 'label' => 'Guests', 'type' => 'number', 'unit_price' => '10'],
                    ['key' => 'kext0', 'label' => 'Extras', 'type' => 'text', 'show_when_field' => 'Location', 'show_when_value' => 'Home'],
                    ['key' => 'kest0', 'label' => 'Estimate', 'type' => 'estimate', 'base_price' => '100'],
                    ['key' => 'kmai0', 'label' => 'Email', 'type' => 'email'],
                ]]],
            ]]]]]);
            $this->assertEmpty($saved['errors'] ?? null, json_encode($saved['errors'] ?? null));

            $out = sys_get_temp_dir() . '/talea-logic-overlay-' . getmypid() . '.json';
            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-logic-overlay.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $site->base, 'PASSWORD' => $site->password, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'PAGE' => $id, 'OUT' => $out]));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $exit = proc_close($process);
            $seen = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;
            @unlink($out);
            $this->assertSame(0, $exit, $output);

            // Try it showed what try_form says for the same answers
            $try = $site->mcpResult('try_form', ['id' => $id, 'element' => 'frm1', 'answers' => $seen['answers']]);
            $this->assertSame(str_replace("\u{a0}", ' ', $try['shown']), $seen['shown'], $output);
            $this->assertEqualsWithDelta(260.0, $try['total'], 0.001, 'base 100 + 10 guests x 10, abroad x 1.3');

            $form = $site->mcpResult('get_build', ['id' => $id])['build']['children'][0]['children'][0]['content'];
            $rules = $form['logic']['rules'];
            $this->assertCount(2, $rules, json_encode($form['logic']));
            $this->assertSame([['field' => 'kloc0', 'op' => 'is', 'value' => 'Home']], $rules[0]['when'], 'the legacy condition became a rule');
            $this->assertSame([['do' => 'show_when', 'field' => 'kext0']], $rules[0]['then']);
            $this->assertSame([['field' => 'kloc0', 'op' => 'is', 'value' => 'Abroad']], $rules[1]['when']);
            $this->assertSame([['do' => 'multiply', 'by' => 1.3]], $rules[1]['then']);
            $this->assertSame('Personal offer', $form['logic']['results'][0]['heading'] ?? null);
            $this->assertSame('after_contact', $form['calculation']);
            $this->assertSame([''], array_values(array_unique(array_map(fn (array $f): string => (string) ($f['show_when_field'] ?? ''), $form['fields']))), 'the old condition pairs are cleared');
        } finally {
            $site->close();
        }
    }

    /**
     * The buttons of the opening-hours exceptions (tools/test-hours-form.mjs, TALEA-93): they post the whole Business details form but
     * save none of it, so they ask first while something on the page is unsaved, and do not ask when nothing is.
     */
    public function testHoursExceptionButtonsAskWhenSomethingIsUnsaved(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $site->mcpResult('save_hours_exception', ['from' => date('Y-m-d', strtotime('+3 day')), 'note' => 'First']);
            $site->mcpResult('save_hours_exception', ['from' => date('Y-m-d', strtotime('+5 day')), 'note' => 'Second']);
            $process = proc_open(['node', dirname(__DIR__, 2) . '/tools/test-hours-form.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
                array_merge(getenv(), ['BASE' => $site->base, 'PASSWORD' => $site->password, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
            $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_hours_exceptions'), 'both exceptions are deleted');
            $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_settings WHERE name = 'company_phone'"), 'what was typed and not saved is lost, as the question said');
        } finally {
            $site->close();
        }
    }

    /**
     * The port of the own SMTP server follows the security (tools/test-smtp-port.mjs, TALEA-150): SSL/TLS moves 587 to 465 and STARTTLS
     * 465 to 587 while the port is empty or one of the two standard ones; an own port and "none" leave it alone; a saved combination is
     * shown as saved.
     */
    public function testSmtpPortFollowsTheSecurity(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $process = proc_open(['node', dirname(__DIR__, 2) . '/tools/test-smtp-port.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
                array_merge(getenv(), ['BASE' => $site->base, 'PASSWORD' => $site->password, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
        } finally {
            $site->close();
        }
    }

    /**
     * The confirmation dialog of protected changes (tools/test-reauth-dialog.mjs, TALEA-148): it opens when the form is sent, never leads into
     * a dead end after a wrong password, keeps everything that was typed, and a browser without scripts can still confirm.
     */
    public function testProtectedChangesAskInADialog(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $this->reauthWalk($site, $chrome, $modules, 'settings');
        } finally {
            $site->close();
        }
    }

    /** Restoring a backup and renewing the webhook secret, two buttons of the settings forms, confirm in a dialog of their own (TALEA-148). */
    public function testRestoreAndNewWebhookSecretAskInADialogOfTheirOwn(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            // originals for the media ZIP, one of them large enough to arrive in pieces
            mkdir($site->path('media/walk'), 0775, true);
            file_put_contents($site->path('media/walk/note.txt'), 'A file for the media ZIP.');
            file_put_contents($site->path('media/walk/large.bin'), random_bytes(3 * 1024 * 1024));
            $this->reauthWalk($site, $chrome, $modules, 'actions', ['ROOT' => $site->root]);
        } finally {
            $site->close();
        }
    }

    /** An empty confirmation followed by Esc or Cancel never blocks the next save (TALEA-160): Mail on desktop and phone, and the Bing connector. */
    public function testAnEmptyConfirmationNeverBlocksTheNextSave(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $this->reauthWalk($site, $chrome, $modules, 'emptyconfirm');
        } finally {
            $site->close();
        }
    }

    /** The user form asks only for what the server would ask for (new password, e-mail, 2FA reset, administrator, every section). */
    public function testTheUserFormAsksForProofOnlyWhereTheServerDoes(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $site->exec("INSERT INTO tl_users (username, password, name, email, admin, totp_secret, last_login_at, confirmed_at) VALUES ('plain-author', ?, 'Plain author', 'plain@example.test', 0, 'JBSWY3DPEHPK3PXP', NOW(), NOW())", [password_hash($site->password, PASSWORD_DEFAULT)]);
            $this->reauthWalk($site, $chrome, $modules, 'users');
        } finally {
            $site->close();
        }
    }

    /** Import, export and restore of a site (several owners): the dialog opens on the send, a chosen file stays, a download does not ask. */
    public function testSiteImportExportAndRestoreAskInADialog(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_OWNERS' => '1', 'TALEA_SECRET_KEY' => 'browser-walk-secret-key-0123456789', 'TALEA_TRUSTED_PROXIES' => '127.0.0.1']]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        $archive = tempnam(sys_get_temp_dir(), 'talea-archive-');
        try {
            // the installed template knows no sites yet: the migration registers the host of site 1
            $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 TALEA_OWNERS=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
            file_put_contents($archive, '{"format":"talea-site","version":1}');
            $this->reauthWalk($site, $chrome, $modules, 'sites', ['ARCHIVE' => $archive]);
        } finally {
            @unlink($archive);
            $site->close();
        }
    }

    /** @param array<string, string> $more */
    private function reauthWalk(Site $site, string $chrome, string $modules, string $mode, array $more = []): void
    {
        $process = proc_open(['node', dirname(__DIR__, 2) . '/tools/test-reauth-dialog.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
            array_merge(getenv(), ['BASE' => $site->base, 'PASSWORD' => $site->password, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'MODE' => $mode, 'SHOTS' => getenv('SHOTS') ?: ''], $more));
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $output);
    }

    /** Enter in the public booking form (tools/test-booking-enter.mjs), with and without the script, never puts name or e-mail into an address */
    public function testEnterInTheBookingFormNeverPutsContactDataInTheAddress(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['bookings'], 'enabledExtensions' => 'bookings']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $site->exec("INSERT INTO tl_booking_services (id, name, duration_min) VALUES (900, 'Browser consultation', 60), (901, 'Browser check-up', 30)");
            $site->exec("INSERT INTO tl_booking_staff (id, name) VALUES (900, 'Browser Staff')");
            $site->exec('INSERT INTO tl_booking_staff_services VALUES (900, 900), (900, 901)');
            for ($day = 1; $day <= 7; $day++) {
                $site->exec("INSERT INTO tl_booking_hours (staff_id, weekday, time_from, time_to) VALUES (900, ?, '09:00', '17:00')", [$day]);
            }
            $build = ['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'tag' => 'section',
                'content' => ['width' => 'content', 'background_video' => '', 'on_scroll' => '', 'text_at_top' => ''],
                'children' => [['id' => 'bk1', 'type' => 'booking', 'tag' => 'form', 'content' => ['service' => 0, 'staff_member' => 0, 'button_text' => 'Book', 'thank_you' => 'Thank you.', 'consent' => 'I agree.']]]]]];
            $site->exec("INSERT INTO tl_pages (slug, title, text, in_menu, build) VALUES ('booking-test', 'Booking test', '', 0, ?)", [json_encode($build)]);

            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-booking-enter.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
            $this->assertSame(2, (int) $site->value("SELECT COUNT(*) FROM tl_bookings WHERE email LIKE 'zed-%'"), 'both bookings sent by Enter were saved' . "\n" . $output);
        } finally {
            $site->close();
        }
    }

    /** the script mirrors the server: same hidden questions, same total and estimate, and the quiz flow works (tools/test-form-logic.mjs) */
    public function testFormLogicMatchesTheServer(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['enquiries', 'claude'], 'enabledExtensions' => 'enquiries,claude']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $publish = function (string $slug, array $content) use ($site): void {
                $site->mcpResult('create_page', ['title' => $slug, 'slug' => $slug, 'visible' => true]);
                $saved = $site->mcpResult('save_build', ['id' => $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]), 'publish' => true,
                    'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => $content]]]]]]);
                $this->assertEmpty($saved['errors'] ?? null, $slug . ': ' . json_encode($saved['errors'] ?? null));
            };
            $estimate = ['key' => 'kest9', 'label' => 'Estimate', 'type' => 'estimate', 'base_price' => '10', 'range_below' => 10, 'range_above' => 20, 'round_to' => 5, 'unit_suffix' => '€'];
            $cases = [];
            foreach (json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/form-logic.json'), true) as $n => $case) {
                // every fixture as it is (visibility), and once more as a live form with an estimate, which the server evaluates
                foreach ([false, true] as $live) {
                    $content = $case['content'];
                    if (($content['calculation'] ?? '') === 'live' && !$live) {
                        continue; // a live fixture is run in its live form below
                    }
                    if ($live) {
                        $content['calculation'] = 'live';
                        $content['fields'] = array_values(array_filter($content['fields'], fn (array $f): bool => $f['type'] !== 'estimate'));
                    }
                    if (!in_array('estimate', array_column($content['fields'], 'type'), true)) {
                        $content['fields'][] = $estimate; // a form that shows its result later needs one too
                    }
                    $answers = [];
                    foreach ($case['answers'] as $index => $value) {
                        $answers[(int) $index] = $value;
                    }
                    $server = \Talea\Builder\FormLogic::evaluate($content, $answers);
                    $slug = 'logic-' . $n . ($live ? '-live' : '');
                    $publish($slug, $content);
                    $cases[] = ['name' => $case['name'] . ($live ? ' (live)' : ''), 'slug' => $slug, 'fields' => $content['fields'], 'answers' => $case['answers'],
                        'visible' => array_values(array_map('boolval', $server['visible'])), 'total' => $live ? $server['total'] : null,
                        'shown' => $live ? str_replace("\u{a0}", ' ', $server['shown']) : null, 'variant' => $live ? $server['variant'] : null];
                }
            }
            $publish('quiz', ['name' => 'Roof quiz', 'fields' => [
                ['key' => 'kroo0', 'label' => 'Roof', 'type' => 'radio', 'choices' => "Pitched\nFlat", 'advance' => true],
                ['label' => 'Details', 'type' => 'step'],
                ['key' => 'kdet0', 'label' => 'Detail', 'type' => 'text'],
                ['label' => 'Contact', 'type' => 'step'],
                ['key' => 'kmai0', 'label' => 'Email', 'type' => 'email'],
            ], 'logic' => ['rules' => [['label' => 'Flat', 'match' => 'all', 'when' => [['field' => 'kroo0', 'op' => 'is', 'value' => 'Flat']], 'then' => [['do' => 'skip', 'field' => 'kdet0']]]], 'results' => []]]);

            // a form with a hidden field of its own (the basket): the stored answers never bring back its value
            $publish('basket', ['name' => 'Basket form', 'fields' => [
                ['key' => 'kbas0', 'label' => 'Products', 'type' => 'basket'],
                ['key' => 'knot0', 'label' => 'Note', 'type' => 'text'],
            ]]);

            $file = sys_get_temp_dir() . '/talea-form-logic-' . getmypid() . '.json';
            file_put_contents($file, json_encode(['cases' => $cases, 'quiz' => ['slug' => 'quiz'], 'basket' => ['slug' => 'basket']]));
            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-form-logic.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'CASES' => $file]));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $exit = proc_close($process);
            @unlink($file);
            $this->assertSame(0, $exit, $output);
        } finally {
            $site->close();
        }
    }

    /** text selected on a shared draft is quoted in the comment form and stored with the comment (tools/test-draft-comment.mjs) */
    public function testSelectedTextIsQuotedInADraftComment(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['claude'], 'enabledExtensions' => 'claude']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $site->mcpResult('create_page', ['title' => 'Comment draft', 'slug' => 'comment-draft', 'visible' => false]);
            $id = (string) $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ['comment-draft']);
            $saved = $site->mcpResult('save_build', ['id' => $id, 'build' => ['v' => 1, 'children' => [['id' => 'sc1', 'type' => 'section', 'children' => [
                ['id' => 'txtc1', 'type' => 'text', 'content' => ['html' => '<p>Quotable</p>']],
            ]]]]]);
            $this->assertEmpty($saved['errors'] ?? null, json_encode($saved['errors'] ?? null));
            $link = (string) $site->mcpResult('preview_link', ['id' => $id, 'comments' => true])['preview'];

            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-draft-comment.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['LINK' => $link, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
            $this->assertSame([['quote' => 'Quotable', 'element' => 'txtc1', 'text' => 'Please reword this']],
                $site->rows('SELECT quote, element, text FROM tl_draft_comments'), $output);
        } finally {
            $site->close();
        }
    }

    /**
     * Forms with a CAPTCHA widget wait for its token, send once, and say so when it does not come (tools/test-form-captcha.mjs). The provider's
     * script is the fake of tests/Fixtures/captcha, its verification a local server (TALEA_CAPTCHA_VERIFY).
     */
    public function testFormsWaitForTheCaptchaToken(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            // the local proxy is trusted: each scenario of the script is a visitor of its own (X-Forwarded-For), so the limits per address stay apart
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['enquiries', 'newsletter_signup', 'bookings', 'reservations', 'claude'], 'enabledExtensions' => 'enquiries,newsletter_signup,bookings,reservations,claude',
                'env' => ['TALEA_TRUSTED_PROXIES' => '127.0.0.1']]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $fixtures = dirname(__DIR__) . '/Fixtures/captcha';
            $verify = $site->workDir('captcha-verify');
            copy($fixtures . '/verify.php', $verify . '/verify.php');
            $site->startPhp($verify, 'verify.php', [], $site->port('captcha'));
            // dark_mode auto: the screenshots (SHOTS) show the waiting state and the message in both appearances
            foreach (['captcha_provider' => 'turnstile', 'captcha_site_key' => 'test-site', 'captcha_secret' => 'test-secret', 'dark_mode' => 'auto'] as $name => $value) {
                $site->setting($name, $value);
            }
            $contact = fn (string $name): array => ['type' => 'form', 'content' => ['name' => $name, 'fields' => [
                ['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true],
                ['label' => 'Message', 'type' => 'textarea', 'name' => 'message'],
                ['label' => 'Plan', 'type' => 'file', 'name' => 'plan'],
                ['label' => 'Topic', 'type' => 'radio', 'name' => 'topic', 'choices' => "Offer\nQuestion"],
                ['label' => 'I agree to the processing of my data.', 'type' => 'checkbox', 'name' => 'consent', 'required' => true],
            ]]];
            $publish = function (string $slug, array $children) use ($site): void {
                $site->mcpResult('create_page', ['title' => $slug, 'slug' => $slug, 'visible' => true]);
                $saved = $site->mcpResult('save_build', ['id' => $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]), 'publish' => true,
                    'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]]]);
                $this->assertEmpty($saved['errors'] ?? null, $slug . ': ' . json_encode($saved['errors'] ?? null));
            };
            $publish('captcha-form', [$contact('Contact')]);
            $publish('captcha-two', [$contact('First'), $contact('Second')]);
            $publish('captcha-news', [['type' => 'newsletter_signup']]);
            $publish('captcha-lazy', [['type' => 'text', 'content' => ['html' => str_repeat('<p>A long text before the form.</p>', 120)]], $contact('Far below')]);
            $publish('captcha-news-two', [['type' => 'newsletter_signup'], ['type' => 'text', 'content' => ['html' => '<p>Between the two sign-ups.</p>']], ['type' => 'newsletter_signup']]);
            // image/captcha.js names the providers' script addresses itself: the page of that scenario of the walk
            $publish('captcha-addresses', [['type' => 'custom_html', 'content' => ['code' => '<form method="post" action="/nowhere"><div class="tl-captcha" data-captcha="turnstile" data-sitekey="test-site" data-field="cf-turnstile-response" data-script="https://other.invalid/api.js"></div><label>Question <input name="q"></label><button>Ask</button></form>']]]);
            $publish('captcha-thanks', [['type' => 'text', 'content' => ['html' => '<p>Thank you, we have your message.</p>']]]);
            $publish('captcha-thanked', [['type' => 'form', 'content' => ['name' => 'With a thank-you page', 'thank_you_page' => '/captcha-thanks', 'fields' => [['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true]]]]]);
            // a pop-up with a form, opened by time on its own page: its widget is rendered only when it opens
            $publish('captcha-popup', [['type' => 'text', 'content' => ['html' => '<p>The pop-up opens in a moment.</p>']]]);
            $popup = (string) $site->mcpResult('save_popup', ['template' => 'blank', 'name' => 'Captcha window'])['id'];
            $site->mcpResult('save_build', ['popup' => $popup, 'publish' => true, 'build' => ['v' => 1, 'children' => [
                ['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Ask us']],
                ['type' => 'form', 'content' => ['name' => 'From the window', 'fields' => [['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true]]]],
            ]]]);
            $site->mcpResult('save_popup', ['id' => $popup, 'type' => 'window', 'trigger' => 'time', 'value' => 3, 'frequency' => 'session', 'active' => true,
                'rules' => ['where' => 'selected', 'pages' => [$site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ['captcha-popup'])]]]);
            // bookable services: two, so the service and the person are choices (the booking's own page is never cached: the free times change)
            $site->exec("INSERT INTO tl_booking_services (id, name, duration_min) VALUES (900, 'Browser consultation', 60), (901, 'Second consultation', 30)");
            $site->exec("INSERT INTO tl_booking_staff (id, name) VALUES (900, 'Browser Staff'), (901, 'Other Staff')");
            $site->exec('INSERT INTO tl_booking_staff_services VALUES (900, 900), (900, 901), (901, 901)');
            for ($day = 1; $day <= 7; $day++) {
                foreach ([900, 901] as $staff) {
                    $site->exec("INSERT INTO tl_booking_hours (staff_id, weekday, time_from, time_to) VALUES (?, ?, '09:00', '17:00')", [$staff, $day]);
                }
            }
            // a table reservation (sent by fetch): one area open every day
            $admin = $site->admin();
            $csrf = $admin->get('/admin.php?module=reservations&action=area_edit')->csrf();
            $admin->post('/admin.php?module=reservations&action=area_save', ['_csrf' => $csrf, 'id' => '', 'name' => 'Dining room', 'active' => '1', 'capacity' => '10', 'max_per_slot' => '', 'slot_step_min' => '30', 'duration_min' => '90',
                'min_party' => '1', 'max_party' => '12', 'confirm_from_party' => '6', 'lead_min' => '0', 'horizon_days' => '365', 'cancel_hours' => '1', 'notify' => '1', 'notify_email' => 'host@example.org',
                'hours' => array_fill(1, 7, '12:00-14:00, 18:00-22:00')]);
            $this->assertNotSame('', (string) $site->value("SELECT public_id FROM tl_reservation_areas WHERE name = 'Dining room'"), 'the reservation area');
            $publish('reserve-test', [['id' => 'rs1', 'type' => 'reservation', 'content' => new \stdClass()]]);
            $publish('booking-test', [['id' => 'bk1', 'type' => 'booking', 'content' => ['button_text' => 'Book', 'thank_you' => 'Thank you.', 'consent' => 'I agree.']]]);

            $project = dirname(__DIR__, 2);
            foreach (['turnstile', 'hcaptcha'] as $provider) {
                $site->setting('captcha_provider', $provider);
                $site->clearPageCache();
                $process = proc_open(['node', $project . '/tools/test-form-captcha.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                    array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'FAKE' => $fixtures . '/fake-widget.js', 'PROVIDER' => $provider, 'SHOTS' => getenv('SHOTS') ?: '']));
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($process), $provider . ":\n" . $output . "\nverification log:\n" . @file_get_contents($verify . '/verify.log'));
            }
            // the waiting status in view: long pages under a sticky header of two rows, with a sign-up in the footer (added last, so the scenarios
            // above see their pages as they are)
            $long = ['type' => 'text', 'content' => ['html' => str_repeat('<p>A long text around the form, as on many pages.</p>', 60)]];
            $publish('view-form', [$long, ['id' => 'cf9', 'type' => 'form', 'content' => ['name' => 'In view', 'fields' => [
                ['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true], ['label' => 'Message', 'type' => 'textarea', 'name' => 'message'],
                ['label' => 'I agree to the processing of my data.', 'type' => 'checkbox', 'name' => 'consent', 'required' => true]]]], $long]);
            $publish('view-news', [$long, ['id' => 'nl9', 'type' => 'newsletter_signup'], $long]);
            $publish('view-booking', [$long, ['id' => 'bk9', 'type' => 'booking', 'content' => ['button_text' => 'Book', 'thank_you' => 'Thank you.', 'consent' => 'I agree.']], $long]);
            $site->mcpResult('save_build', ['part' => 'header', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'header',
                'style' => ['base' => ['position' => 'sticky', 'top' => '0', 'z_index' => '10', 'background' => 'background', 'padding_y' => 'm', 'min_height' => '13rem']], 'children' => [
                    ['type' => 'text', 'content' => ['html' => '<p>Open Monday to Friday, 9 to 17 – call us any time</p>']],
                    ['type' => 'heading', 'tag' => 'p', 'content' => ['text' => 'Browser Test Ltd']],
                ]]]]]);
            $site->mcpResult('save_build', ['part' => 'footer', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'footer', 'children' => [['id' => 'nlf', 'type' => 'newsletter_signup']]]]]]);
            $site->setting('captcha_provider', 'turnstile');
            $site->clearPageCache();
            $process = proc_open(['node', $project . '/tools/test-form-captcha.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'FAKE' => $fixtures . '/fake-widget.js', 'PROVIDER' => 'turnstile', 'PHASE' => 'view']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), "view:\n" . $output);
            $this->assertStringNotContainsString('refused short-', (string) file_get_contents($verify . '/verify.log'), 'an expired token was never sent');
            $log = $site->path('storage/log/errors.log');
            $this->assertSame('', is_file($log) ? (string) file_get_contents($log) : '', 'application error log');
        } finally {
            $site->close();
        }
    }

    /**
     * The newsletter sign-up under the product's own minimum time of the bot protection (no TALEA_ANTISPAM_MIN): sent at once it waits and
     * signs up once; a refusal as too fast says so and keeps the address (tools/test-newsletter-signup.mjs).
     */
    public function testNewsletterSignUps(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['enquiries', 'newsletter_signup', 'claude'], 'enabledExtensions' => 'enquiries,newsletter_signup,claude',
                'env' => ['TALEA_TRUSTED_PROXIES' => '127.0.0.1', 'TALEA_ANTISPAM_MIN' => '']]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            // no page cache: a stored page carries the time it was drawn, so its four seconds may be over before it is opened
            foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => '', 'page_cache' => '0'] as $name => $value) {
                $site->setting($name, $value);
            }
            $publish = function (string $slug, array $children) use ($site): void {
                $site->mcpResult('create_page', ['title' => $slug, 'slug' => $slug, 'visible' => true]);
                $saved = $site->mcpResult('save_build', ['id' => $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]), 'publish' => true,
                    'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]]]);
                $this->assertEmpty($saved['errors'] ?? null, $slug . ': ' . json_encode($saved['errors'] ?? null));
            };
            $publish('signup-one', [['type' => 'newsletter_signup']]);
            // three sign-ups and a contact form: above and below the form, and one in the footer
            $publish('signup-many', [['type' => 'newsletter_signup'], ['type' => 'form', 'content' => ['name' => 'Contact', 'fields' => [['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true]]]], ['type' => 'newsletter_signup']]);
            $site->mcpResult('save_build', ['part' => 'footer', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'footer', 'children' => [['type' => 'newsletter_signup']]]]]]);
            $site->clearPageCache();
            $this->assertStringContainsString('data-wait="4"', $site->client()->get('/signup-one')->body, 'the product’s four seconds');

            $project = dirname(__DIR__, 2);
            $process = proc_open(['node', $project . '/tools/test-newsletter-signup.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules']));
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
            $count = fn (string $email): int => (int) $site->value('SELECT COUNT(*) FROM tl_subscribers WHERE email = ?', [$email]);
            $this->assertSame([1, 1, 0, 1], [$count('quick@example.org'), $count('again@example.org'), $count('nojs@example.org'), $count('footer@example.org')], 'one sign-up each, none without the wait');
            $log = $site->path('storage/log/errors.log');
            $this->assertSame('', is_file($log) ? (string) file_get_contents($log) : '', 'application error log');
        } finally {
            $site->close();
        }
    }

    /**
     * The answer to a sent form (a refusal, a file too large, the thanks) is in view under a sticky site header of two rows, after the send and
     * after a reload, and a refusal takes the focus (tools/test-form-answer.mjs); without a sticky header an anchor link keeps its usual gap.
     */
    public function testTheAnswerOfASentFormIsInView(): void
    {
        [$chrome, $modules] = $this->playwright();
        try {
            $site = Site::boot(['web' => 'business', 'siteName' => 'Browser Test Ltd', 'language' => 'en', 'extensions' => ['enquiries', 'newsletter_signup', 'bookings', 'reservations', 'claude'], 'enabledExtensions' => 'enquiries,newsletter_signup,bookings,reservations,claude']);
        } catch (\PDOException $e) {
            $this->markTestSkipped('No MySQL reachable: ' . $e->getMessage());
        }
        try {
            $long = ['type' => 'text', 'content' => ['html' => str_repeat('<p>A long text before the form, as on many pages.</p>', 60)]];
            $publish = function (string $slug, array $children) use ($site): void {
                $site->mcpResult('create_page', ['title' => $slug, 'slug' => $slug, 'visible' => true]);
                $saved = $site->mcpResult('save_build', ['id' => $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]), 'publish' => true,
                    'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]]]);
                $this->assertEmpty($saved['errors'] ?? null, $slug . ': ' . json_encode($saved['errors'] ?? null));
            };
            $header = fn (bool $sticky): array => ['part' => 'header', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'header',
                'style' => ['base' => ($sticky ? ['position' => 'sticky', 'top' => '0', 'z_index' => '10'] : []) + ['background' => 'background', 'padding_y' => 'm', 'min_height' => '13rem']], 'children' => [
                    ['type' => 'text', 'content' => ['html' => '<p>Open Monday to Friday, 9 to 17 – call us any time</p>']],
                    ['type' => 'heading', 'tag' => 'p', 'content' => ['text' => 'Browser Test Ltd']],
                ]]]]];
            $site->mcpResult('save_build', $header(true));
            $site->mcpResult('save_build', ['part' => 'footer', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'footer', 'children' => [['id' => 'nlf', 'type' => 'newsletter_signup']]]]]]);
            $publish('answer-form', [['type' => 'heading', 'tag' => 'h2', 'anchor' => 'topic', 'content' => ['text' => 'A heading to link to']], $long, ['id' => 'cf1', 'type' => 'form', 'content' => ['name' => 'Contact', 'fields' => [
                ['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true], ['label' => 'Plan', 'type' => 'file', 'name' => 'plan'],
                ['label' => 'I agree to the processing of my data.', 'type' => 'checkbox', 'name' => 'consent', 'required' => true]]]]]);
            $publish('answer-news', [$long, ['id' => 'nl2', 'type' => 'newsletter_signup'], $long]);
            $site->exec("INSERT INTO tl_booking_services (id, name, duration_min) VALUES (900, 'Browser consultation', 60)");
            $site->exec("INSERT INTO tl_booking_staff (id, name) VALUES (900, 'Browser Staff')");
            $site->exec('INSERT INTO tl_booking_staff_services VALUES (900, 900)');
            $publish('answer-booking', [$long, ['id' => 'bk2', 'type' => 'booking', 'content' => ['button_text' => 'Book', 'thank_you' => 'Thank you.', 'consent' => 'I agree.']]]);
            $booking = \Talea\Builder\Elements\Booking::anchor(['id' => 'bk2']);
            // a table reservation answers in the page (sent by fetch): one area open every day
            $admin = $site->admin();
            $csrf = $admin->get('/admin.php?module=reservations&action=area_edit')->csrf();
            $admin->post('/admin.php?module=reservations&action=area_save', ['_csrf' => $csrf, 'id' => '', 'name' => 'Dining room', 'active' => '1', 'capacity' => '10', 'max_per_slot' => '', 'slot_step_min' => '30', 'duration_min' => '90',
                'min_party' => '1', 'max_party' => '12', 'confirm_from_party' => '6', 'lead_min' => '0', 'horizon_days' => '365', 'cancel_hours' => '1', 'notify' => '1', 'notify_email' => 'host@example.org',
                'hours' => array_fill(1, 7, '12:00-14:00, 18:00-22:00')]);
            $this->assertNotSame('', (string) $site->value("SELECT public_id FROM tl_reservation_areas WHERE name = 'Dining room'"), 'the reservation area');
            $publish('answer-reserve', [$long, ['id' => 'rs2', 'type' => 'reservation', 'content' => new \stdClass()], $long]);
            $answers = [
                ['name' => 'contact form, refused', 'url' => '/answer-form?form=cf1&result=captcha#form-cf1', 'selector' => '.tl-form-error', 'refused' => true],
                ['name' => 'contact form, file too large', 'url' => '/answer-form?form=cf1&result=too_large#form-cf1', 'selector' => '.tl-form-error', 'refused' => true],
                ['name' => 'contact form, sent', 'url' => '/answer-form?form=cf1&result=ok#form-cf1', 'selector' => '.tl-form-done', 'refused' => false],
                ['name' => 'sign-up, refused', 'url' => '/answer-news?subscription=error&signup=nl-nl2#nl-nl2', 'selector' => '#nl-nl2 .tl-newsletter-notice', 'refused' => true],
                ['name' => 'sign-up, sent', 'url' => '/answer-news?subscription=ok&signup=nl-nl2#nl-nl2', 'selector' => '#nl-nl2 .tl-newsletter-notice', 'refused' => false],
                ['name' => 'footer sign-up, refused', 'url' => '/answer-news?subscription=expired&signup=nl-nlf#nl-nlf', 'selector' => '#nl-nlf .tl-newsletter-notice', 'refused' => true],
                ['name' => 'footer sign-up, sent', 'url' => '/answer-news?subscription=ok&signup=nl-nlf#nl-nlf', 'selector' => '#nl-nlf .tl-newsletter-notice', 'refused' => false],
                ['name' => 'booking, refused', 'url' => '/answer-booking?booking=bk2&result=captcha#' . $booking, 'selector' => '.tl-booking-error', 'refused' => true],
                ['name' => 'booking, sent', 'url' => '/answer-booking?booking=bk2&result=ok#' . $booking, 'selector' => '.tl-booking-done', 'refused' => false],
            ];
            $site->clearPageCache();
            $project = dirname(__DIR__, 2);
            foreach (['sticky', 'static'] as $phase) {
                if ($phase === 'static') {
                    $site->mcpResult('save_build', $header(false));
                    $site->clearPageCache();
                }
                $process = proc_open(['node', $project . '/tools/test-form-answer.mjs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project,
                    array_merge(getenv(), ['BASE' => $site->base, 'CHROME' => $chrome, 'NODE_PATH' => $modules . '/node_modules', 'ANSWERS' => json_encode($answers), 'PHASE' => $phase]));
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                if (getenv('MEASURES')) {
                    fwrite(STDERR, $output);
                }
                $this->assertSame(0, proc_close($process), $phase . ":\n" . $output);
            }
            $log = $site->path('storage/log/errors.log');
            $this->assertSame('', is_file($log) ? (string) file_get_contents($log) : '', 'application error log');
        } finally {
            $site->close();
        }
    }
}
