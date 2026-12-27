<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Language;
use Talea\Tests\Support\FakeSettings;

final class TranslationsTest extends TestCase
{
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
}
