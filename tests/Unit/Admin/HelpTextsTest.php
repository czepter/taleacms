<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\Language;

/**
 * The help texts of the administration that were worded again (TALEA-149, TALEA-144) and the examples that no longer name the Czech Republic:
 * the English text in the view, the German text in both registers (Sie and du), and the dictionary of the scripts where it has an entry.
 */
final class HelpTextsTest extends TestCase
{
    protected function tearDown(): void
    {
        Language::set('en'); // a language a test switched to does not leak into the next test
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: bool}> view => English text, German text, view file, in the dictionary of the scripts */
    public static function texts(): array
    {
        return [
            'automatic backups' => ['Daily if something has changed, otherwise weekly. Runs through cron, and depending on the server also on visits to the website. The last 10 are kept.',
                'Täglich, wenn sich etwas geändert hat, sonst wöchentlich. Läuft über Cron, je nach Server auch bei Besuchen der Website. Die letzten 10 bleiben erhalten.', 'settings/backups.php', false],
            'opening hours' => ['One line per day or period, weekdays in the language of the website: “Mon–Fri 8:00–17:00”, “Tue 8–12, 13–17”, “Sun closed”. Empty = no opening hours.',
                'Eine Zeile pro Tag oder Zeitraum, Wochentage in der Sprache der Website: „Mo–Fr 8:00–17:00“, „Di 8–12, 13–17“, „So geschlossen“. Leer = keine Öffnungszeiten.', 'settings/company.php', true],
            'news webhook' => ['Address at Make, Zapier, IFTTT or n8n. It receives the title, teaser, link and image of newly published news. Protected news and news blocked for search engines are not sent.',
                'Adresse bei Make, Zapier, IFTTT oder n8n. Sie erhält Titel, Teaser, Link und Bild neu veröffentlichter News. Geschützte und für Suchmaschinen gesperrte News werden nicht gesendet.', 'settings/webhooks.php', true],
            'enquiry webhook' => ['Address that every new form enquiry except spam goes to: form name, filled-in fields and the sender’s e-mail address.',
                'Adresse, an die jede neue Formularanfrage außer Spam geht: Formularname, ausgefüllte Felder und E-Mail-Adresse des Absenders.', 'settings/webhooks.php', true],
            'anonymise' => ['anonymise: all details, notes and attachments are removed. Date, form, kind and status stay for statistics',
                'anonymisieren: alle Angaben, Notizen und Anhänge werden entfernt. Datum, Formular, Art und Status bleiben für die Statistik', 'settings/enquiries.php', false],
            'coordinates' => ['Latitude and longitude, e.g. 52.5200, 13.4050 – a more precise location for maps and search engines.',
                'Breiten- und Längengrad, z. B. 52.5200, 13.4050 – ein genauerer Standort für Karten und Suchmaschinen.', 'settings/company.php', true],
            'currency code' => ['A three-letter code (EUR, CHF, USD). Without it the price is not passed on.',
                'Ein dreistelliger Code (EUR, CHF, USD). Ohne ihn wird der Preis nicht weitergegeben.', 'collections/form.php', false],
            'phone' => ['With country code, e.g. +49 30 1234567.', 'Mit Ländervorwahl, z. B. +49 123 456789.', 'settings/company.php', true],
            'amount' => ['A number is shown with the thousands separator of the language, a date in its format, an amount as 1 500 EUR (enter 1500 EUR).',
                'Eine Zahl wird mit dem Tausendertrennzeichen der Sprache gezeigt, ein Datum in deren Format, ein Betrag als 1.500 EUR (Eingabe 1500 EUR).', 'facts/edit.php', false],
            'price' => ['e.g. from 45 EUR', 'z. B. ab 45 EUR', 'bookings/service_edit.php', false],
            'country code' => ['Two-letter code: DE, AT, GB…', 'Zweistelliger Code: DE, AT, CH …', 'settings/company.php', true],
            'VAT ID' => ['VAT payers only, e.g. DE123456789.', 'Nur für umsatzsteuerpflichtige Unternehmen, z. B. DE123456789.', 'settings/company.php', true],
        ];
    }

    public function testTheTextsAreInTheViewAndInBothGermanRegisters(): void
    {
        foreach (self::texts() as $name => [$english, $german, $view]) {
            $this->assertStringContainsString($english, (string) file_get_contents(TALEA_SYSTEM . '/views/admin/' . $view), $name . ': the English text is the one in the view');
            foreach (['formal', 'informal'] as $register) {
                Language::set('de', 'admin-', $register);
                $this->assertSame($german, t($english), $name . ': German (' . $register . ')');
            }
            Language::set('en', 'admin-');
            $this->assertSame($english, t($english), $name . ': English is the source');
        }
    }

    public function testTheDictionaryOfTheScriptsHasTheSameTexts(): void
    {
        $scripts = (string) file_get_contents(TALEA_ROOT . '/image/languages/admin-de.js');
        $entry = static fn (string $key, string $value): string => json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ': ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (self::texts() as $name => [$english, $german, , $inScripts]) {
            if (!$inScripts) {
                continue;
            }
            // the script dictionary may word a German text a little differently (VAT ID, phone); the two that were reworded, and the country code, are the same text
            if (in_array($name, ['VAT ID', 'phone'], true)) {
                $this->assertStringContainsString(json_encode($english, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':', $scripts, $name . ': the key is the new English text');
                continue;
            }
            $this->assertStringContainsString($entry($english, $german), $scripts, $name . ': the script dictionary');
        }
    }

    public function testNoExampleNamesTheCzechRepublic(): void
    {
        $files = [TALEA_SYSTEM . '/languages/admin-de.php', TALEA_SYSTEM . '/languages/admin-de-du.php', TALEA_ROOT . '/image/languages/admin-de.js', TALEA_ROOT . '/image/languages/admin-de-du.js'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TALEA_SYSTEM . '/views/admin', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
        foreach ($files as $file) {
            // CZK, a Czech phone number, the coordinates of Prague, a Czech VAT ID, the country list that starts with CZ, SK
            $this->assertSame(0, preg_match('/\bCZK\b|\+420|50\.0875|14\.421[34]|CZ12345678|CZ, SK/u', (string) file_get_contents($file), $m), substr($file, strlen(TALEA_ROOT) + 1) . ' has a Czech example: ' . ($m[0] ?? ''));
        }
    }
}
