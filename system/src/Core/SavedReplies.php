<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Saved replies for enquiries (#364): short texts the owner answers with, one list per language version ('' = the default
 * language), at most 30 each. Administrators and editors write them (Admin\Modules\Enquiries, replies); everyone with Enquiries uses
 * them, and Claude reads them (MCP list_saved_replies) but never changes them. A reply may hold {name} (the customer's name),
 * {topic} (what the form was about) and {company} (the company name); using one fills them in and puts the result in the
 * enquiry's drafted reply, where a person reads it before sending – Talea never sends it. Not a task or follow-up system.
 */
final class SavedReplies
{
    /** At most this many replies per language version. */
    public const int MAX = 30;
    public const int NAME_MAX = 120;
    public const int BODY_MAX = 5000;

    /** The placeholders and what they stand for (the text shown beside the form). */
    public const array PLACEHOLDERS = ['name' => 'the customer’s name', 'topic' => 'what the form was about', 'company' => 'your company name'];

    /** Names of fields that hold the customer's name, compared in lower case (the technical name or the label of the answer). */
    private const array NAME_FIELDS = ['name', 'full name', 'your name', 'fullname', 'first name', 'firstname', 'vorname', 'name und vorname', 'jméno', 'jmeno', 'nombre', 'nom', 'prénom', 'nome', 'imię', 'meno']; // check-english: allow

    /** @return list<array<string, mixed>> the replies of one language version in their order */
    public static function all(Db $db, string $language): array
    {
        return $db->all('SELECT reply_id, public_id, language, name, body, position FROM {saved_replies} WHERE language = ? ORDER BY position, reply_id', [$language]);
    }

    /** The language versions a reply can be written for: the default one ('') and the site's further ones. @return list<string> */
    public static function languages(Settings $s): array
    {
        return ['', ...Language::additional($s)];
    }

    /** The lock that serialises adding a reply to one language version of this site (the table prefix: the sites of one database each have their list). */
    public static function lockName(Db $db, string $language): string
    {
        return 'saved-replies-' . $db->prefix . $language;
    }

    /**
     * Adds ($publicId empty) or changes a reply. Returns an error text for t(), or null when saved. Adding counts and inserts under a lock,
     * so two people saving at the same moment cannot pass the limit; $wait is how many seconds to wait for it.
     */
    public static function save(Db $db, Settings $s, string $language, string $publicId, string $name, string $body, int $wait = 5): ?string
    {
        $name = mb_substr(trim($name), 0, self::NAME_MAX);
        $body = mb_substr(trim(str_replace("\r\n", "\n", $body)), 0, self::BODY_MAX);
        if (!in_array($language, self::languages($s), true)) {
            return 'This language version does not exist.';
        }
        if ($name === '' || $body === '') {
            return 'A saved reply needs a name and a text.';
        }
        if ($publicId === '') {
            $lock = self::lockName($db, $language);
            if (!$db->lock($lock, $wait)) {
                return 'Another person is saving a reply right now – try again in a moment.';
            }
            try {
                if ((int) $db->value('SELECT COUNT(*) FROM {saved_replies} WHERE language = ?', [$language]) >= self::MAX) {
                    return t('There can be %d saved replies for each language version.', self::MAX);
                }
                $db->insert('saved_replies', ['language' => $language, 'name' => $name, 'body' => $body,
                    'position' => (int) $db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM {saved_replies} WHERE language = ?', [$language]), 'created_at' => date('Y-m-d H:i:s')]);
            } finally {
                $db->unlock($lock);
            }

            return null;
        }
        $row = $db->byPublicId('saved_replies', $publicId);
        if ($row === null) {
            return 'The saved reply does not exist.';
        }
        $db->update('saved_replies', ['name' => $name, 'body' => $body, 'updated_at' => date('Y-m-d H:i:s')], ['reply_id' => $row['reply_id']]);

        return null;
    }

    public static function delete(Db $db, string $publicId): bool
    {
        $row = $db->byPublicId('saved_replies', $publicId);

        return $row !== null && $db->run('DELETE FROM {saved_replies} WHERE reply_id = ?', [$row['reply_id']])->rowCount() > 0;
    }

    /** The reply with its placeholders filled in. @param array{name: string, topic: string, company: string} $values */
    public static function fill(string $body, array $values): string
    {
        $filled = (string) preg_replace_callback('/\{(name|topic|company)\}/', static fn (array $m): string => $values[$m[1]], $body);

        return (string) preg_replace('/ +([,.!?;:])/', '$1', $filled); // "Hello {name}," without a name: no stray space before the comma
    }

    /**
     * What the placeholders stand for in one enquiry.
     *
     * @param array<string, mixed> $enquiry a row of enquiries
     * @return array{name: string, topic: string, company: string}
     */
    public static function valuesFor(Settings $s, array $enquiry): array
    {
        $name = '';
        foreach (json_decode((string) ($enquiry['data'] ?? ''), true) ?: [] as $answer) {
            if (is_array($answer) && trim((string) ($answer[1] ?? '')) !== '' && !isset($answer[2])
                && (in_array(mb_strtolower(trim((string) ($answer['name'] ?? ''))), self::NAME_FIELDS, true) || in_array(mb_strtolower(trim((string) ($answer[0] ?? ''))), self::NAME_FIELDS, true))) {
                $name = mb_substr(trim((string) $answer[1]), 0, 100);
                break;
            }
        }
        $company = trim($s->get('company_name'));

        return ['name' => $name, 'topic' => (string) ($enquiry['topic'] ?? ''), 'company' => $company !== '' ? $company : trim($s->get('site_name'))];
    }

    /**
     * The language version an enquiry most likely is in: the first part of the address of its page when it names one of the site's
     * further languages, otherwise the default language ('').
     */
    public static function languageOf(Settings $s, string $page, string $basePath = ''): string
    {
        $path = ltrim($basePath !== '' && str_starts_with($page, $basePath) ? substr($page, strlen($basePath)) : $page, '/');
        $first = strtolower(explode('/', explode('?', $path)[0])[0]);

        return in_array($first, Language::additional($s), true) ? $first : '';
    }
}
