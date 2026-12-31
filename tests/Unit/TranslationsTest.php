<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Admin\Dashboard;
use Talea\Builder\ElementSchema;
use Talea\Core\Language;
use Talea\Core\MailServices;
use Talea\Core\PendingReview;
use Talea\Core\Scheduler;
use Talea\Core\Settings;
use Talea\Tests\Support\FakeSettings;

final class TranslationsTest extends TestCase
{
    /**
     * Source strings whose German spelling is identical to English (proper names, acronyms, file names, established loanwords).
     * Keep this list short: every genuine English text must have an entry in the German dictionaries.
     */
    private const array SAME_IN_GERMAN = [
        '2FA', 'AI', 'Administration', 'Alias', 'Chat', 'Claude', 'Claude (%s)', 'Firewall', 'GitHub',
        'HTML', 'Installation', 'Layout', 'Logo', 'Monitoring', 'Newsletter', 'Online', 'Original',
        'PHP', 'Port', 'Server', 'Spam', 'Tablet', 'Tabs', 'Team', 'Text', 'Version %s', 'Video',
        'Website', 'WhatsApp', '[Name]', 'feed.json', 'llms.txt', 'robots.txt', 'rss.xml', 'sitemap.xml',
    ];

    /** Public front-end scripts that read translations from the site dictionary (Front\Seo::*SCRIPT_TEXTS), not admin-de.js. */
    private const array FRONT_SCRIPTS = [
        'image/captcha.js', 'image/forms.js', 'image/lists.js', 'image/reservation.js', 'image/slider.js', 'image/web.js',
    ];

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setSiteRegister('');
        Language::setAdminRegister('');
    }

    /** Every PHP and JS dictionary preserves sprintf placeholder counts so translated format strings cannot crash sprintf. */
    public function testDictionaryPlaceholdersMatchSource(): void
    {
        $placeholders = static function (string $text): array {
            preg_match_all('/%(?:\d+\$)?[sd]/', $text, $m);
            sort($m[0]);

            return $m[0];
        };

        $broken = [];
        foreach (glob(TALEA_ROOT . '/system/languages/*.php') ?: [] as $file) {
            $name = basename($file);
            $dictionary = require $file;
            if (!is_array($dictionary)) {
                continue;
            }
            foreach ($dictionary as $key => $translation) {
                if (!is_string($key) || !is_string($translation) || $key === 'datum_format' || $key === 'date_in_words') {
                    continue;
                }
                if ($placeholders($key) !== $placeholders($translation)) {
                    $broken[] = $name . ': "' . $key . '"';
                }
            }
        }

        foreach (glob(TALEA_ROOT . '/image/languages/*.js') ?: [] as $file) {
            $name = basename($file);
            preg_match_all('/^\t("(?:[^"\\\\]|\\\\.)*"):\s*("(?:[^"\\\\]|\\\\.)*"),?$/m', (string) file_get_contents($file), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $key = json_decode($match[1]);
                $translation = json_decode($match[2]);
                if (is_string($key) && is_string($translation) && $placeholders($key) !== $placeholders($translation)) {
                    $broken[] = $name . ': "' . $key . '"';
                }
            }
        }

        $this->assertSame([], $broken, 'Every dictionary entry keeps the same %s/%d placeholders as its English source');
    }

    /** Runtime German register selection (formal/informal), restoration after runWith, and visitorAddress resolution. */
    public function testGermanRegisterRuntime(): void
    {
        $this->assertSame([
            'Geben Sie mindestens 3 Zeichen ein.',
            'Gib mindestens 3 Zeichen ein.',
            'Gib mindestens 3 Zeichen ein.',
            'Enter at least 3 characters.',
            'xformal',
            'Gib mindestens 3 Zeichen ein.',
        ], [
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), '', 'formal'),
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), '', 'informal'),
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), 'admin-', 'informal'),
            Language::runWith('en', fn (): string => t('Enter at least 3 characters.'), '', 'informal'),
            Language::runWith('de', fn (): string => Language::runWith('de', fn (): string => 'x', '', 'informal') . Language::register(), '', 'formal'),
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), '', 'nonsense'),
        ], 'Register picks the right overlay, restores after nested runWith, and English ignores it');

        Language::setSiteRegister('informal');
        Language::setAdminRegister('formal');
        $this->assertSame(['Gib mindestens 3 Zeichen ein.', 'Geben Sie mindestens 3 Zeichen ein.'], [
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.')),
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), 'admin-'),
        ]);

        Language::setSiteRegister('');
        Language::setAdminRegister('');
        $this->assertSame(['Gib mindestens 3 Zeichen ein.', 'Gib mindestens 3 Zeichen ein.'], [
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.')),
            Language::runWith('de', fn (): string => t('Enter at least 3 characters.'), 'admin-'),
        ]);

        $this->assertSame(['informal', 'informal', 'informal', null, 'informal', 'formal'], [
            Language::visitorAddress(FakeSettings::site(['site_language' => 'de', 'german_register' => 'informal'])),
            Language::visitorAddress(FakeSettings::site(['site_language' => 'de'])),
            Language::visitorAddress(FakeSettings::site(['site_language' => 'cs', 'additional_languages' => 'de', 'german_register' => 'informal', 'extensions' => 'languages'])),
            Language::visitorAddress(FakeSettings::site(['site_language' => 'en', 'german_register' => 'informal'])),
            Language::normalizeRegister('x'),
            Language::visitorAddress(FakeSettings::site(['site_language' => 'de', 'german_register' => 'formal'])),
        ]);
    }

    /**
     * Every t() call in PHP, T() call in JS, and key dynamic UI registries (MailServices, Scheduler, ElementSchema,
     * translated Settings defaults) must have a German translation in the dictionary loaded at runtime, unless explicitly
     * listed in SAME_IN_GERMAN.
     */
    public function testEveryTranslationCallHasGermanEntry(): void
    {
        $site = require TALEA_ROOT . '/system/languages/de.php';
        $admin = require TALEA_ROOT . '/system/languages/admin-de.php';
        $install = require TALEA_ROOT . '/system/languages/install-de.php';
        $all = $site + $admin + $install;
        $adminJs = [];
        if (preg_match('/window\.TALEA_TRANSLATIONS = (\{.*\});/s', (string) file_get_contents(TALEA_ROOT . '/image/languages/admin-de.js'), $m) === 1) {
            $adminJs = (array) json_decode((string) preg_replace('/,\s*\}$/', '}', $m[1]), true);
        }
        $allowed = array_fill_keys(self::SAME_IN_GERMAN, true);
        $needsTranslation = static fn (string $key): bool => preg_match('/\p{L}{2}/u', $key) === 1 && !isset($allowed[$key]);

        $missing = [];

        // 1. PHP t() and Language::t() calls (single- and double-quoted literals, plus ternary/match/array literal branches)
        $siteScopedFiles = [
            'system/views/admin/settings/hours_sign.php' => true,
            'system/src/Builder/SiteTemplates.php' => true,
            'system/src/Core/BookingMails.php' => true,
            'system/src/Core/ReservationMails.php' => true,
            'system/src/Core/Testimonials.php' => true,
            'system/src/Core/FormLinks.php' => true,
        ];
        foreach (['system', 'extensions'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TALEA_ROOT . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = substr($file->getPathname(), strlen(TALEA_ROOT) + 1);
                if (!str_ends_with($rel, '.php') || str_starts_with($rel, 'system/languages/')) {
                    continue;
                }
                $dict = match (true) {
                    isset($siteScopedFiles[$rel]) || str_starts_with($rel, 'system/views/front/') || str_starts_with($rel, 'system/views/email/') => $site,
                    str_starts_with($rel, 'system/views/admin/') || str_starts_with($rel, 'system/src/Admin/') => $admin,
                    str_starts_with($rel, 'system/views/install/') => $install,
                    default => $all,
                };
                foreach (self::extractTKeys((string) file_get_contents($file->getPathname())) as $key) {
                    if ($needsTranslation($key) && !isset($dict[$key])) {
                        $missing[] = $rel . ': ' . str_replace("\n", '\\n', $key);
                    }
                }
            }
        }

        // 2. JavaScript T() calls (front-end scripts read from de.php, admin/builder scripts from admin-de.js)
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TALEA_ROOT . '/image', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = substr($file->getPathname(), strlen(TALEA_ROOT) + 1);
            if (!str_ends_with($rel, '.js') || str_starts_with($rel, 'image/languages/') || str_starts_with($rel, 'image/vendor/')) {
                continue;
            }
            $dict = in_array($rel, self::FRONT_SCRIPTS, true) ? $site : $adminJs;
            preg_match_all('/\bT\(\s*(?:\'((?:[^\\\\\'\n]|\\\\.)+)\'|"((?:[^\\\\"\n]|\\\\.)+)")/u', (string) file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $key = stripcslashes($match[1] !== '' ? $match[1] : $match[2]);
                if ($needsTranslation($key) && !isset($dict[$key])) {
                    $missing[] = $rel . ': ' . $key;
                }
            }
        }

        // 3. Dynamic registries rendered through t() / T()
        foreach (MailServices::PROVIDERS as $provider => $info) {
            foreach (['user', 'password', 'dns'] as $field) {
                if (!isset($admin[$info[$field]])) {
                    $missing[] = "MailServices::PROVIDERS[{$provider}][{$field}]: {$info[$field]}";
                }
            }
        }
        foreach (Scheduler::JOBS as $job => $info) {
            if (!isset($admin[$info[2]])) {
                $missing[] = "Scheduler::JOBS[{$job}]: {$info[2]}";
            }
        }
        foreach (PendingReview::KINDS as $kind => $info) {
            if (!isset($admin[$info[0]])) {
                $missing[] = "PendingReview::KINDS[{$kind}]: {$info[0]}";
            }
        }
        $dashboardRef = new \ReflectionClass(Dashboard::class);
        foreach (['OPEN_COUNT_HEADLINES', 'SEO_PAGE_TITLES'] as $constName) {
            foreach ((array) $dashboardRef->getConstant($constName) as $count => $label) {
                if (is_string($label) && !isset($admin[$label])) {
                    $missing[] = "Dashboard::{$constName}[{$count}]: {$label}";
                }
            }
        }
        foreach (['maintenance_text', 'cookies_text', 'newsletter_footer'] as $settingKey) {
            $default = Settings::DEFAULTS[$settingKey];
            if (!isset($site[$default])) {
                $missing[] = "Settings::DEFAULTS[{$settingKey}] (de.php): {$default}";
            }
            if (!isset($admin[$default])) {
                $missing[] = "Settings::DEFAULTS[{$settingKey}] (admin-de.php): {$default}";
            }
        }
        foreach (self::extractElementSchemaKeys() as $key) {
            if ($needsTranslation($key) && !isset($adminJs[$key])) {
                $missing[] = 'ElementSchema (admin-de.js): ' . $key;
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Every UI text must have a German translation');
    }

    /** Key German texts render in both formal (Sie) and informal (du) registers without falling back to English. */
    public function testGermanFormalAndInformalRegisterCoverage(): void
    {
        $formal = fn (string $text, string $set = 'admin-'): string => Language::runWith('de', fn (): string => t($text), $set, 'formal');
        $informal = fn (string $text, string $set = 'admin-'): string => Language::runWith('de', fn (): string => t($text), $set, 'informal');

        // Visitor default in Settings → Mail (admin dictionary)
        $footer = Settings::DEFAULTS['newsletter_footer'];
        $this->assertSame('Sie erhalten diese E-Mail, weil Sie unseren Newsletter abonniert haben.', $formal($footer));
        $this->assertSame('Du erhältst diese E-Mail, weil du unseren Newsletter abonniert hast.', $informal($footer));

        // Button name ("Open" / "Öffnen") matches the edit-page hint in both registers
        $hostHint = 'To change the host names of this site, open it first (Open in the list) and use Address and visibility there.';
        $this->assertStringContainsString('„Öffnen“', $formal($hostHint));
        $this->assertStringContainsString('öffnen Sie', $formal($hostHint));
        $this->assertStringContainsString('„Öffnen“', $informal($hostHint));
        $this->assertStringContainsString('öffne sie', $informal($hostHint));

        // Customer mails (site dictionary): BookingMails "Where", Testimonials, FormLinks, Front\Forms
        $this->assertSame('Wo', $formal('Where', ''));
        $testimonial = "Hello,\n\nthank you for working with us. Would you write a few words about your experience? It takes a minute, and we publish it only with your consent:\n\n{link}\n\nThe link works for {days} days.\n\n{site name}";
        $this->assertStringContainsString('Würden Sie', $formal($testimonial, ''));
        $this->assertStringContainsString('Würdest du', $informal($testimonial, ''));

        $formLink = "Hello,\n\nplease fill in this short form:\n\n%s\n\nThe link works for %d days.\n\n%s";
        $this->assertStringContainsString('füllen Sie', $formal($formLink, ''));
        $this->assertStringContainsString('füll dieses', $informal($formLink, ''));

        $submission = "A new submission is waiting for your review. Nothing is published until you do.\n\n%s";
        $this->assertStringContainsString('Ihre Prüfung', $formal($submission, ''));
        $this->assertStringContainsString('deine Prüfung', $informal($submission, ''));

        // Mail service help texts in both registers
        $brevoDns = MailServices::PROVIDERS['brevo']['dns'];
        $this->assertStringContainsString('Authentifizieren Sie', $formal($brevoDns));
        $this->assertStringContainsString('Authentifiziere', $informal($brevoDns));

        // Redesigned Home dashboard (TALEA-206) in both registers
        $this->assertSame('Ihre Website ist online.', $formal('Your website is online.'));
        $this->assertSame('Deine Website ist online.', $informal('Your website is online.'));
        $this->assertSame('Neu für Sie', $formal('New for you'));
        $this->assertSame('Neu für dich', $informal('New for you'));
        $this->assertSame('Zeigen Sie, was gerade bei Ihnen passiert.', $formal('Show what is happening right now.'));
        $this->assertSame('Zeig, was gerade bei dir passiert.', $informal('Show what is happening right now.'));

        // Unified site address and primary host name (TALEA-210) in both registers
        $lockedMsg = 'The primary host name and site address are set by the server (TALEA_SITE_URL). They are applied when the site starts: change TALEA_SITE_URL in the hosting and restart the site.';
        $this->assertStringContainsString('Ändern Sie TALEA_SITE_URL', $formal($lockedMsg));
        $this->assertStringContainsString('Ändere TALEA_SITE_URL', $informal($lockedMsg));
        $derivedHint = 'Derived from the primary host name. Change it in';
        $this->assertStringContainsString('Ändern Sie', $formal($derivedHint));
        $this->assertStringContainsString('Ändere', $informal($derivedHint));
        $mismatchMsg = 'The stored site address (%s) does not match the primary host name (%s). Links in e-mails, feeds, the sitemap and canonical addresses still use %s until you confirm or change the primary host name.';
        $this->assertStringContainsString('bis Sie den Haupt-Hostnamen', $formal($mismatchMsg));
        $this->assertStringContainsString('bis du den Haupt-Hostnamen', $informal($mismatchMsg));
    }

    /**
     * Extracts literal translation keys passed as the first argument to t() or Language::t(), including literal branches of
     * ternary/array expressions, while skipping concatenated fragments such as t('on ' . $day).
     *
     * @return list<string>
     */
    private static function extractTKeys(string $source): array
    {
        $tokens = \PhpToken::tokenize($source);
        $count = count($tokens);
        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->id !== T_STRING || $tokens[$i]->text !== 't') {
                continue;
            }
            $prev = $i - 1;
            while ($prev >= 0 && $tokens[$prev]->isIgnorable()) {
                $prev--;
            }
            if ($prev >= 0 && in_array($tokens[$prev]->id, [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            if ($prev >= 0 && $tokens[$prev]->id === T_DOUBLE_COLON) {
                $owner = $prev - 1;
                while ($owner >= 0 && $tokens[$owner]->isIgnorable()) {
                    $owner--;
                }
                if ($owner < 0 || $tokens[$owner]->text !== 'Language') {
                    continue;
                }
            }
            $open = $i + 1;
            while ($open < $count && $tokens[$open]->isIgnorable()) {
                $open++;
            }
            if ($open >= $count || $tokens[$open]->text !== '(') {
                continue;
            }
            $depth = 0;
            $arg = [];
            for ($k = $open + 1; $k < $count; $k++) {
                $tok = $tokens[$k];
                if ($tok->text === '(' || $tok->text === '[' || $tok->text === '{') {
                    $depth++;
                } elseif ($tok->text === ')' || $tok->text === ']' || $tok->text === '}') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($tok->text === ',' && $depth === 0) {
                    break;
                }
                if (!$tok->isIgnorable()) {
                    $arg[] = $tok;
                }
            }
            if ($arg === []) {
                continue;
            }
            if (count($arg) === 1 && $arg[0]->id === T_CONSTANT_ENCAPSED_STRING) {
                $keys[] = self::decodePhpString($arg[0]->text);
                continue;
            }
            for ($m = 0; $m < count($arg); $m++) {
                if ($arg[$m]->id !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                $before = $m > 0 ? $arg[$m - 1]->text : '';
                $after = $m + 1 < count($arg) ? $arg[$m + 1]->text : '';
                if (in_array($before, ['?', ':', '=>'], true) && $after !== '=>' && $after !== '.') {
                    $keys[] = self::decodePhpString($arg[$m]->text);
                }
            }
        }

        return $keys;
    }

    private static function decodePhpString(string $literal): string
    {
        return $literal[0] === "'"
            ? str_replace(['\\\\', "\\'"], ['\\', "'"], substr($literal, 1, -1))
            : stripcslashes(substr($literal, 1, -1));
    }

    /** @return list<string> */
    private static function extractElementSchemaKeys(): array
    {
        $schema = ElementSchema::schema(true, 'en', true, null);
        $keys = [];
        $walkProps = static function (array $props) use (&$walkProps, &$keys): void {
            foreach ($props as $pv) {
                if (!is_array($pv)) {
                    continue;
                }
                foreach (['label', 'help', 'placeholder', 'note'] as $field) {
                    if ($field === 'label' && ($pv['type'] ?? '') === 'form_logic') {
                        continue; // form_logic.label is MCP builder_schema documentation; form-logic.js renders its own UI
                    }
                    if (!empty($pv[$field]) && is_string($pv[$field])) {
                        $keys[] = $pv[$field];
                    }
                }
                if (isset($pv['options']) && is_array($pv['options'])) {
                    foreach ($pv['options'] as $option) {
                        if (is_string($option) && $option !== '' && preg_match('/^<[a-z0-9]+>$/', $option) !== 1) {
                            $keys[] = $option;
                        }
                    }
                }
                if (isset($pv['fields']) && is_array($pv['fields'])) {
                    $walkProps($pv['fields']);
                }
            }
        };
        foreach ($schema['elements'] as $el) {
            foreach (['name', 'group', 'description'] as $field) {
                if (!empty($el[$field]) && is_string($el[$field])) {
                    $keys[] = $el[$field];
                }
            }
            $walkProps((array) ($el['properties'] ?? []));
        }
        foreach ($schema['style_groups'] ?? [] as $groupLabel) {
            $keys[] = (string) $groupLabel;
        }
        foreach ($schema['style'] ?? [] as $sv) {
            if (!empty($sv['label'])) {
                $keys[] = (string) $sv['label'];
            }
            foreach ($sv['options'] ?? [] as $option) {
                if (is_string($option)) {
                    $keys[] = $option;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** TALEA-223: shipped blueprints show German titles and descriptions in both registers, English stays English. */
    public function testShippedBlueprintsTranslateInGermanAndKeepEnglish(): void
    {
        $blueprints = \Talea\Core\Blueprint::available();
        $this->assertCount(20, $blueprints);

        $enNames = [];
        $enDescs = [];
        Language::set('en', 'admin-');
        foreach ($blueprints as $key => $m) {
            $enNames[$key] = \Talea\Core\Blueprint::text($m['name']);
            $enDescs[$key] = \Talea\Core\Blueprint::text($m['description']);
            $this->assertSame($m['name'], $enNames[$key]);
            $this->assertSame($m['description'], $enDescs[$key]);
        }

        foreach (['formal', 'informal'] as $register) {
            Language::setAdminRegister($register);
            Language::set('de', 'admin-');
            foreach ($blueprints as $key => $m) {
                $deName = \Talea\Core\Blueprint::text($m['name']);
                $deDesc = \Talea\Core\Blueprint::text($m['description']);
                $this->assertNotSame($enNames[$key], $deName, "Blueprint $key name must be translated in German ($register)");
                $this->assertNotSame($enDescs[$key], $deDesc, "Blueprint $key description must be translated in German ($register)");
            }
        }

        // Formal vs informal register check for descriptions containing an address form
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');
        $agencyFormal = \Talea\Core\Blueprint::text($blueprints['agency']['description']);
        Language::setAdminRegister('informal');
        Language::set('de', 'admin-');
        $agencyInformal = \Talea\Core\Blueprint::text($blueprints['agency']['description']);
        $this->assertNotSame($agencyFormal, $agencyInformal, 'Blueprint descriptions with address forms distinguish Sie and du');
    }

    /** TALEA-226a/b: German says Sammlung instead of Collection, and inspector.js has no Czech 'jaro' placeholder. */
    public function testCollectionTranslationAndNoCzechPlaceholderInInspector(): void
    {
        $adminDeJs = (string) file_get_contents(TALEA_ROOT . '/image/languages/admin-de.js');
        $this->assertStringContainsString('"a collection (as a hidden draft item)": "eine Sammlung (als verborgener Entwurf)"', $adminDeJs);

        $adminDePhp = require TALEA_SYSTEM . '/languages/admin-de.php';
        $this->assertSame('eine Sammlung (als verborgener Entwurf)', $adminDePhp['a collection (as a hidden draft item)'] ?? null);

        $inspector = (string) file_get_contents(TALEA_ROOT . '/image/builder/inspector.js');
        $this->assertDoesNotMatchRegularExpression('/\bjaro\b/', $inspector, 'inspector.js must not contain Czech placeholder jaro');
    }
}
