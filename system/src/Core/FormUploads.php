<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Elements\Form;

/**
 * What a public form can take in files (#364): the form's own 10 MB per file, cut down by the server's upload_max_filesize and
 * post_max_size. A request over post_max_size arrives empty (no form, no fields), so the form names itself in its address
 * (`/form?form=<element id>`), Front\Forms sends the visitor back with the result code `too_large`, and the page shows the message
 * here. The result codes `file_large`, `file_type` and `file_required` (with `&field=<n>`) say what is wrong with one file.
 * Texts come from here, never from the URL.
 */
final class FormUploads
{
    /** The result codes about one file field: the text at the field and the marked field are chosen by them. */
    public const array FILE_CODES = ['file_large', 'file_type', 'file_required'];

    /**
     * @return array{0: int, 1: int} bytes one file can have through this server, and all files of one request together (0 = no limit)
     */
    public static function limits(): array
    {
        $total = Files::iniBytes((string) ini_get('post_max_size'));
        $one = Form::MAX_ATTACHMENT;
        foreach ([Files::iniBytes((string) ini_get('upload_max_filesize')), $total] as $limit) {
            $one = $limit > 0 ? min($one, $limit) : $one;
        }

        return [$one, $total];
    }

    /** The message after a request the server dropped for its size: both limits. */
    public static function tooLarge(): string
    {
        [$one, $total] = self::limits();

        return $total > 0
            ? t('The files are too large to send. One file can have up to %s, all files together up to %s.', self::size($one), self::size($total))
            : t('The file is too large to send. One file can have up to %s.', self::size($one));
    }

    /** "10 MB", "1 MB", "1.5 MB": a size for visitors, whole megabytes without a decimal. */
    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 && $bytes % 1048576 === 0 ? ($bytes / 1048576) . ' MB' : Files::size($bytes);
    }

    /** The text at the field of a file the server or the form refused (a code of FILE_CODES), '' for another code. */
    public static function fieldMessage(string $code): string
    {
        return match ($code) {
            'file_large' => t('This file is too large. One file can have up to %s.', self::size(self::limits()[0])),
            'file_type' => t('This type of file is not accepted.'),
            'file_required' => t('Please choose a file.'),
            default => '',
        };
    }

    /**
     * Why a form that takes files up to its own limit would refuse some, or null. The form says "up to 10 MB" and a visitor trusts it;
     * a server that takes less loses the whole request.
     */
    public static function problem(): ?string
    {
        [$one] = self::limits();
        if ($one >= Form::MAX_ATTACHMENT) {
            return null;
        }

        return t('This form accepts files up to %s, but the server takes only %s per file (upload_max_filesize %s, post_max_size %s) – larger files are refused. Ask your hosting provider to raise the limits, or tell visitors the smaller limit.',
            self::size(Form::MAX_ATTACHMENT), self::size($one), (string) ini_get('upload_max_filesize'), (string) ini_get('post_max_size'));
    }

    /** Has this form a field for a file? @param array<string, mixed> $content the Form element's content */
    public static function hasFileField(array $content): bool
    {
        return in_array('file', array_column(is_array($content['fields'] ?? null) ? $content['fields'] : [], 'type'), true);
    }
}
