<?php

declare(strict_types=1);

namespace Talea\Builder;

/**
 * The news box of a form (field type `news`): one optional checkbox, worded by the owner (the field's label), never pre-ticked and never required.
 * A tick only makes the site send the sign-up confirmation e-mail (Front\Subscription::fromForm, double opt-in); the person is a subscriber only
 * after the link in it. The box needs an e-mail field to take the address from, and a form that sends enquiries (not one that adds to a collection).
 */
final class FormNews
{
    public const string TYPE = 'news';

    /**
     * The fields of a form with its news box put right: the first one stays (not required), more are removed, and without an e-mail field
     * there is none. What was changed is reported.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, string> $errors
     * @return list<array<string, mixed>>
     */
    public static function sanitize(array $fields, string $place, array &$errors, bool $enquiry = true): array
    {
        $hasEmail = in_array('email', array_column($fields, 'type'), true);
        $seen = false;
        foreach ($fields as $i => $field) {
            if (($field['type'] ?? '') !== self::TYPE) {
                continue;
            }
            if ($seen || !$enquiry || !$hasEmail || trim((string) ($field['label'] ?? '')) === '') {
                $errors[$place . '.fields.' . $i . '.type'] = $seen ? 'A form has one news box; the second one was removed.' : (!$enquiry ? 'The news box works only in a form that sends enquiries; it was removed.'
                    : (!$hasEmail ? 'The news box needs an e-mail field in the form to take the address from; it was removed.' : 'The news box needs its wording (the label); it was removed.'));
                unset($fields[$i]);
                continue;
            }
            $seen = true;
            if (!empty($field['required'])) {
                $errors[$place . '.fields.' . $i . '.required'] = 'The news box is always optional; "Required" was switched off.';
            }
            $fields[$i]['required'] = false;
            $fields[$i]['options'] = '';
        }

        return array_values($fields);
    }
}
