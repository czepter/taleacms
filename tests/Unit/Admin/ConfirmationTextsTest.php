<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

/**
 * The texts of the confirmation dialog (TALEA-148) and of the SMTP security option (TALEA-150) are in the German administration, in both
 * registers: formal (Sie) from admin-de.php, informal (du) from the overlay admin-de-du.php where the address differs.
 */
final class ConfirmationTextsTest extends TestCase
{
    /** English source => German (Sie); the du overlay says the same, where it speaks to the reader it has its own line. */
    private const array TEXTS = [
        'SSL/TLS – port 465' => 'SSL/TLS – Port 465',
        'Confirm the change' => 'Änderung bestätigen',
        'These settings are especially protected.' => 'Diese Einstellungen sind besonders geschützt.',
        'Confirm the action' => 'Aktion bestätigen',
        'This action is especially protected.' => 'Diese Aktion ist besonders geschützt.',
        'The password is not correct.' => 'Das Passwort stimmt nicht.',
    ];

    public function testTheTextsAreTranslated(): void
    {
        $german = require TALEA_SYSTEM . '/languages/admin-de.php';
        $overlay = require TALEA_SYSTEM . '/languages/admin-de-du.php';
        $missing = [];
        foreach (self::TEXTS as $english => $expected) {
            if (($german[$english] ?? null) !== $expected) {
                $missing[] = $english;
            }
            // the informal register may only differ where the sentence addresses the reader, and never in meaning
            if (isset($overlay[$english]) && preg_match('/\b(du|dein|deine|deinen|deinem|deiner|dir|dich)\b/iu', $overlay[$english]) !== 1) {
                $missing[] = 'overlay without a form of address: ' . $english;
            }
        }
        $this->assertSame([], $missing, 'German (Sie and du) for every text of the confirmation');
    }
}
