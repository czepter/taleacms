<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Language;
use Talea\Core\Response;
use Talea\Core\Whitespace;
use Talea\Core\WpContent;

/**
 * Collections – custom content types (references, team, products, branches…): field definitions, items and values for the builder.
 *
 * In the builder the Collection list element lists them: its inside repeats for each item and the {{field}} placeholders
 * in texts, images and links are replaced by the item's values. {{name}}, {{url}} (item page) and {{date}} are always available.
 */
final class Collections
{
    /** Field types (key => label). */
    public const array FIELD_TYPES = ['text' => 'short text', 'lines' => 'longer text', 'html' => 'formatted text', 'image' => 'image', 'link' => 'link', 'number' => 'number', 'date' => 'date',
        'datetime' => 'date and time', 'file' => 'file', 'location' => 'location (latitude, longitude)', 'radio' => 'choice from options',
        'parameters' => 'parameters (Name: value per line)', 'variants' => 'variants (name | code | price per line)', 'item' => 'item of another collection',
        'gallery' => 'gallery (photos from Media)'];

    /** Widths of a field in the item form, on a grid of six columns: full = 6, half = 3, third = 2 (a phone stacks them). */
    public const array FIELD_WIDTHS = ['full', 'half', 'third'];

    /** Field types whose input shows a placeholder. */
    public const array PLACEHOLDER_TYPES = ['text', 'lines', 'link', 'number', 'location', 'parameters', 'variants'];

    /** Photos a gallery field keeps at most. */
    public const int GALLERY_MAX = 300;

    /** A file or an image: an https address or a path in Media. */
    public const string MEDIA_PATTERN = '#^(https://[^\s"\'<>]{1,500}|/?([A-Za-z0-9_.-]+/){0,3}media/[A-Za-z0-9/_.-]{1,300})$#';

    /** An item link (2.10) stores the address (seo_link) of the linked item – the same in every language version. */
    public const string ITEM_LINK_PATTERN = '/^[a-z0-9][a-z0-9-]{0,119}$/';

    /** @var array<string, array<string, array{0: string, 1: string}>> linked items for this request: "prefix|collection|language" => slug => [name, path] */
    private static array $linked = [];

    /** An address changed in this request: the next linked() reads again. */
    public static function forgetLinked(): void
    {
        self::$linked = [];
    }

    /** Built-in values of every item – custom fields must not use them. */
    public const array BUILT_IN = ['name', 'url', 'date', 'seo'];

    public const string PLACEHOLDER_PATTERN = '/\{\{([a-z][a-z0-9_]{0,30})\}\}/';

    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,30}$/';

    /** Where a hidden item's page may redirect: '' (404), a path on the site (/team) or an https address; null = not valid. */
    public static function cleanRedirect(string $value): ?string
    {
        $value = trim($value);

        return $value === '' || preg_match('#^/[^\s"<>]{0,250}$#', $value) === 1 || (preg_match('#^https://[^\s"<>]{3,250}$#i', $value) === 1) ? $value : null;
    }

    /**
     * Where the address of an item that is not shown leads in a collection with a redirect of hidden items; null = a 404 (no
     * redirect is set, or no item has the address). An item of this language version that is only scheduled gets a 302 that is
     * not stored: a browser keeps a 301 for good and would never see the published item.
     *
     * @param array<string, mixed> $collection
     */
    public static function hiddenRedirect(App $app, array $collection, string $slug): ?Response
    {
        $db = $app->db();
        $to = (string) ($collection['hidden_redirect'] ?? '');
        if ($to === '' || $db->value('SELECT 1 FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$collection['collection_id'], $slug]) === null) {
            return null;
        }
        $to = str_starts_with($to, 'https://') ? $to : $app->url(ltrim($to, '/'));
        // an item in the trash is never published (Notifications::process), whatever date it kept
        $scheduled = $db->value('SELECT 1 FROM {collection_items} WHERE collection_id = ? AND slug = ? AND language = ? AND visible = FALSE AND publish_at IS NOT NULL AND deleted_at IS NULL',
            [$collection['collection_id'], $slug, Language::siteColumn()]) !== null;

        return $scheduled ? new Response('', 302, ['Location' => $to, 'Cache-Control' => 'no-store']) : Response::redirect($to, 301);
    }

    /**
     * A date and time field (2.11): YYYY-MM-DD HH:MM, or only the day (an all-day event); the T of a date-time input and
     * midnight are accepted ("…T00:00" = the whole day). '' stays empty, null = not valid.
     */
    public static function cleanDateTime(string $value): ?string
    {
        $value = trim(str_replace('T', ' ', $value));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?: (\d{1,2}):(\d{2})(?::\d{2})?)?$/', $value, $m) !== 1 || !checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))) {
            return null;
        }
        if (!isset($m[2]) || ((int) $m[2] === 0 && (int) $m[3] === 0)) {
            return $m[1];
        }

        return (int) $m[2] > 23 || (int) $m[3] > 59 ? null : sprintf('%s %02d:%02d', $m[1], (int) $m[2], (int) $m[3]);
    }

    /** A location (2.11): "latitude, longitude" in degrees, kept with up to six decimals. '' stays empty, null = not valid. */
    public static function cleanLocation(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^(-?\d{1,2}(?:[.]\d+)?)\s*[,;]\s*(-?\d{1,3}(?:[.]\d+)?)$/', $value, $m) !== 1 || abs((float) $m[1]) > 90 || abs((float) $m[2]) > 180) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $m[1], 6, '.', ''), '0'), '.') . ', ' . rtrim(rtrim(number_format((float) $m[2], 6, '.', ''), '0'), '.');
    }

    /**
     * A gallery field: photos from Media, one per line as "path | description". Takes lines, a list of paths or of
     * {src, alt}, or formatted text with <img> tags (a gallery written into a formatted text field before keeps working
     * when the field becomes a gallery). '' stays empty, null = not valid (a photo that is not a path in Media or https).
     */
    public static function cleanGallery(mixed $value): ?string
    {
        $out = [];
        $invalid = false;
        foreach (self::galleryPhotos($value, $invalid) as $photo) {
            $out[] = $photo['src'] . ($photo['alt'] !== '' ? ' | ' . $photo['alt'] : '');
        }

        return $invalid ? null : implode("\n", $out);
    }

    /**
     * Photos of a gallery value (see cleanGallery), at most GALLERY_MAX; a line that is not a photo is left out.
     *
     * @param-out bool $invalid
     * @return list<array{src: string, alt: string}>
     */
    public static function galleryPhotos(mixed $value, bool &$invalid = false): array
    {
        $invalid = false;
        $entries = [];
        if (is_array($value)) {
            foreach ($value as $entry) {
                $entries[] = is_array($entry) ? [(string) (is_scalar($entry['src'] ?? null) ? $entry['src'] : ''), (string) (is_scalar($entry['alt'] ?? null) ? $entry['alt'] : '')]
                    : [is_scalar($entry) ? (string) $entry : '', ''];
            }
        } elseif (is_scalar($value) && str_contains((string) $value, '<img')) {
            preg_match_all('/<img\b[^>]*>/i', (string) $value, $tags);
            foreach ($tags[0] as $tag) {
                $attribute = fn (string $name): string => preg_match('/\s' . $name . '\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $m) === 1 ? html_entity_decode($m[2] !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5) : '';
                $entries[] = [$attribute('src'), $attribute('alt')];
            }
        } elseif (is_scalar($value)) {
            foreach (preg_split('/\R/u', (string) $value) ?: [] as $line) {
                $entries[] = array_pad(explode('|', $line, 2), 2, '');
            }
        }
        $photos = [];
        foreach ($entries as [$src, $alt]) {
            $src = Whitespace::trim($src);
            if ($src === '') {
                continue;
            }
            if (preg_match(self::MEDIA_PATTERN, $src) !== 1 || str_contains($src, '..')) {
                $invalid = true;
                continue;
            }
            $photos[] = ['src' => $src, 'alt' => mb_substr(Whitespace::trim(strip_tags(str_replace(["\r", "\n"], ' ', $alt))), 0, 300)];
        }

        return array_slice($photos, 0, self::GALLERY_MAX);
    }

    /**
     * Photos of the first gallery field of an item (its placeholder values, Collections::values): what a Gallery element with
     * no photos and no folder shows in an item template or a Collection list; null = the collection has no gallery field.
     *
     * @param array<string, array{0: string, 1: string}> $values
     * @return list<array{src: string, alt: string}>|null
     */
    public static function itemGallery(array $values): ?array
    {
        foreach ($values as [$value, $type]) {
            if ($type === 'gallery') {
                return self::galleryPhotos($value);
            }
        }

        return null;
    }

        /** A gallery value as formatted text: one figure per photo (in a Text element; the Gallery element shows it as a gallery). */
    public static function galleryHtml(string $value): string
    {
        return implode("\n", array_map(fn (array $photo): string => '<figure><img src="' . e($photo['src']) . '" alt="' . e($photo['alt']) . '" loading="lazy"></figure>', self::galleryPhotos($value)));
    }

    /** A date and time field for visitors: the day in the site's format, with the time when it has one. */
    public static function formatDateTime(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return strlen($value) > 10 ? format_date($value, true) : format_date($value);
    }

    /** Columns of a collection row without the template build blobs (build, build_draft). */
    public const string META_COLUMNS = 'collection_id, public_id, name, slug, fields, detail, admin_menu, hidden_redirect, preset, schema_org, updated_at';

    /** @return list<array<string, mixed>> */
    public static function all(Db $db): array
    {
        return array_map(self::extract(...), $db->all('SELECT * FROM {collections} ORDER BY name'));
    }

    /** All collections with decoded fields, without the template build blobs (build, build_draft). @return list<array<string, mixed>> */
    public static function meta(Db $db): array
    {
        return array_map(self::extract(...), $db->all('SELECT ' . self::META_COLUMNS . ' FROM {collections} ORDER BY name'));
    }

    /** @return array<string, mixed>|null */
    public static function bySlug(Db $db, string $seo): ?array
    {
        $r = $db->one('SELECT * FROM {collections} WHERE slug = ?', [$seo]);

        return $r === null ? null : self::extract($r);
    }

    /** @return array<string, mixed>|null */
    public static function byId(Db $db, int $idk): ?array
    {
        $r = $db->one('SELECT * FROM {collections} WHERE collection_id = ?', [$idk]);

        return $r === null ? null : self::extract($r);
    }

    /**
     * Item template in a language version: the collection whose build and draft belong to the language (template_language). The default
     * language ('') has its template in collections, other languages in collection_templates; a language without its own template has
     * both build and draft null.
     *
     * @param array<string, mixed> $collection @return array<string, mixed>
     */
    public static function inLanguage(Db $db, array $collection, string $language): array
    {
        $collection['template_language'] = $language;
        if ($language === '') {
            return $collection;
        }
        $r = $db->one('SELECT build, build_draft, updated_at FROM {collection_templates} WHERE collection_id = ? AND language = ?', [$collection['collection_id'], $language]);

        return ['build' => $r['build'] ?? null, 'build_draft' => $r['build_draft'] ?? null, 'updated_at' => $r['updated_at'] ?? null] + $collection;
    }

    /**
     * Writes the columns of the language template returned by inLanguage (the default into collections, another language creates a row).
     *
     * @param array<string, mixed> $columns
     */
    public static function writeTemplate(Db $db, array $collection, array $columns): void
    {
        $language = (string) ($collection['template_language'] ?? '');
        if ($language === '') {
            $db->update('collections', $columns, ['collection_id' => $collection['collection_id']]);
        } elseif ($db->value('SELECT 1 FROM {collection_templates} WHERE collection_id = ? AND language = ?', [$collection['collection_id'], $language]) !== null) {
            $db->update('collection_templates', $columns, ['collection_id' => $collection['collection_id'], 'language' => $language]);
        } else {
            $db->insert('collection_templates', $columns + ['collection_id' => $collection['collection_id'], 'language' => $language]);
        }
    }

    /** Key of the template's versions and signed preview: collection:<id>, for another language collection:<id>:<language>. */
    public static function templateKey(array $collection): string
    {
        $language = (string) ($collection['template_language'] ?? '');

        return 'collection:' . (int) $collection['collection_id'] . ($language !== '' ? ':' . $language : '');
    }

    /**
     * The draft the builder opens a language's template with until anyone saves it: another language starts with a copy of the
     * default language's template, the default language with a template assembled from the collection fields.
     */
    public static function initialTemplateDraft(Db $db, array $collection): string
    {
        if (($collection['template_language'] ?? '') !== '') {
            $defaults = (array) self::byId($db, (int) $collection['collection_id']);
            if (($defaults['build_draft'] ?? $defaults['build'] ?? null) !== null) {
                return (string) ($defaults['build_draft'] ?? $defaults['build']);
            }
        }

        return Build::toJson(self::defaultTemplate($collection));
    }

    private static function extract(array $r): array
    {
        $r['fields'] = json_decode((string) $r['fields'], true) ?: [];

        return $r;
    }

    /**
     * Field definitions from the form or from AI: the key only lowercase letters, digits and underscore (made from the label), a known type.
     *
     * @return list<array{key: string, label: string, type: string, collection?: string, options?: list<string>}>
     */
    public static function sanitizeFields(mixed $input): array
    {
        $field = [];
        $keys = [];
        foreach (is_array($input) ? $input : [] as $p) {
            $labelText = mb_substr(trim(strip_tags((string) ($p['label'] ?? ''))), 0, 80);
            if ($labelText === '') {
                continue;
            }
            $key = (string) ($p['key'] ?? '');
            $key = preg_match('/^[a-z][a-z0-9_]{0,30}$/', $key) ? $key : substr(str_replace('-', '_', slugify($labelText, 30)), 0, 30);
            if (!preg_match('/^[a-z]/', $key)) {
                $key = 'field_' . $key;
            }
            while (in_array($key, self::BUILT_IN, true) || isset($keys[$key])) {
                $key .= '_2';
            }
            $keys[$key] = true;
            $type = isset(self::FIELD_TYPES[$p['type'] ?? '']) ? $p['type'] : 'text';
            // a link to an item of another collection (2.10) knows which collection; without one it is a short text
            $target = (string) ($p['collection'] ?? '');
            if ($type === 'item' && preg_match('/^[a-z0-9][a-z0-9-]{0,109}$/', $target) !== 1) {
                $type = 'text';
            }
            // a choice (2.11) keeps its options: up to 30 short texts, one per line in the form
            $options = $type === 'radio' ? self::cleanOptions($p['options'] ?? []) : [];
            if ($type === 'radio' && $options === []) {
                $type = 'text';
            }
            // how the item form shows it: the width on its grid of six columns, a description under it, the grey placeholder
            // of an empty text field and whether an item can be saved without it; only what differs from the default is kept
            $width = in_array($p['width'] ?? '', self::FIELD_WIDTHS, true) && $p['width'] !== 'full' ? $p['width'] : '';
            $help = mb_substr(trim(strip_tags(is_scalar($p['help'] ?? null) ? (string) $p['help'] : '')), 0, 300);
            $placeholder = in_array($type, self::PLACEHOLDER_TYPES, true) && is_scalar($p['placeholder'] ?? null)
                ? mb_substr(trim(strip_tags(str_replace(["\r", "\n"], ' ', (string) $p['placeholder']))), 0, 120) : '';
            $field[] = ['key' => $key, 'label' => $labelText, 'type' => $type] + ($type === 'item' ? ['collection' => $target] : []) + ($type === 'radio' ? ['options' => $options] : [])
                + ($width !== '' ? ['width' => $width] : []) + ($help !== '' ? ['help' => $help] : []) + ($placeholder !== '' ? ['placeholder' => $placeholder] : [])
                + (filter_var($p['required'] ?? false, FILTER_VALIDATE_BOOL) ? ['required' => true] : []);
        }

        return array_slice($field, 0, 30);
    }

    /** The labels of the required fields an item leaves empty (sanitized data). @param list<array<string, mixed>> $fields @return list<string> */
    public static function missingRequired(array $fields, array $data): array
    {
        $missing = [];
        foreach ($fields as $f) {
            $value = $data[$f['key']] ?? '';
            $blank = is_string($value) ? (($f['type'] ?? '') === 'html' ? Whitespace::isBlankHtml($value) : Whitespace::isBlank($value)) : $value === [];
            if (!empty($f['required']) && $blank) {
                $missing[] = (string) $f['label'];
            }
        }

        return $missing;
    }

    /** Options of a choice field: a list or lines of text, trimmed, without tags and duplicates, at most 30 of 80 characters. @return list<string> */
    public static function cleanOptions(mixed $input): array
    {
        $lines = is_array($input) ? $input : preg_split('/\R/u', (string) (is_scalar($input) ? $input : ''));
        $out = [];
        foreach ((array) $lines as $line) {
            $line = Whitespace::trim(mb_substr(Whitespace::trim(strip_tags(is_scalar($line) ? (string) $line : '')), 0, 80));
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }

        return array_slice($out, 0, 30);
    }

    /**
     * Item values by the field definitions. An invalid value is discarded and reported.
     *
     * @param list<array{key: string, label: string, type: string, collection?: string, options?: list<string>}> $field
     * @param array<string, string> $errors
     * @param array<string, mixed>|null $collection collection row (null for component properties, where collection email heuristics do not apply)
     * @param bool $factLinks whether a link may be "mailto:{{fact.…}}": true for admin, MCP and imports, false for what a visitor sends
     * @return array<string, string>
     */
    public static function sanitizeData(array $field, array $input, array &$errors = [], ?array $collection = null, bool $factLinks = true): array
    {
        $data = [];
        foreach ($field as $p) {
            $h = Whitespace::trim(is_scalar($input[$p['key']] ?? null) ? (string) $input[$p['key']] : '');
            if ($collection !== null && self::isEmailField($collection, $p)) {
                $clean = $h === '' ? '' : (\Talea\Core\Mail::isValidAddress($h) && mb_strlen($h) <= 190 ? $h : null);
            } else {
                $clean = match ($p['type']) {
                    'gallery' => self::cleanGallery($input[$p['key']] ?? ''), // a list of photos (from MCP or an import) or lines
                    // trimmed again: removing tags and cutting to length can leave blanks at an edge
                    'text' => Whitespace::trim(mb_substr(strip_tags(str_replace(["\r", "\n"], ' ', $h)), 0, 500)),
                    'lines' => Whitespace::trim(mb_substr(strip_tags(str_replace("\r\n", "\n", $h)), 0, 5000)),
                    'html' => Whitespace::trim(WpContent::safeHtml(mb_substr($h, 0, 100000))),
                    'image' => $h === '' || preg_match('#^(https://[^\s"\'<>]{1,500}|/?([A-Za-z0-9_.-]+/){0,3}media/[A-Za-z0-9/_.-]{1,300})$#', $h) ? $h : null,
                    'link' => self::cleanLink($h, $factLinks),
                    'number' => $h === '' || is_numeric(str_replace([' ', ','], ['', '.'], $h)) ? str_replace(' ', '', $h) : null,
                    'date' => $h === '' || (preg_match('/^\d{4}-\d{2}-\d{2}$/', $h) && strtotime($h) !== false) ? $h : null,
                    'datetime' => self::cleanDateTime($h),
                    'file' => $h === '' || (preg_match(self::MEDIA_PATTERN, $h) === 1 && !str_contains($h, '..')) ? $h : null,
                    'location' => self::cleanLocation($h),
                    // options saved before blanks of every kind were trimmed still match
                    'radio' => $h === '' || in_array($h, array_map(static fn (mixed $o): string => Whitespace::trim((string) $o), (array) ($p['options'] ?? [])), true) ? $h : null,
                    'parameters' => \Talea\Builder\Products::cleanParameters($h),
                    'variants' => \Talea\Builder\Products::cleanVariants($h),
                    'item' => $h === '' || preg_match(self::ITEM_LINK_PATTERN, $h) === 1 ? $h : null,
                    default => '',
                };
            }
            if ($clean === null) {
                $errors[$p['key']] = $p['label'];
                $clean = '';
            }
            $data[$p['key']] = $clean;
        }

        return $data;
    }

    /**
     * Validates a trimmed collection link field value; mailto: values must match Mail::isValidAddress() without whitespace/control characters in the scheme or query parts.
     * With $factLinks a business fact may stand for the whole address.
     */
    private static function cleanLink(string $candidate, bool $factLinks): ?string
    {
        if ($candidate === '') {
            return '';
        }
        if (\Talea\Core\Mail::isMailtoScheme($candidate)) {
            $address = substr($candidate, 7);

            return stripos($candidate, 'mailto:') === 0 && mb_strlen($candidate) <= 500
                && (\Talea\Core\Mail::isValidAddress($address) || $factLinks && \Talea\Core\Mail::isFactAddress($address))
                ? $candidate
                : null;
        }

        return WpContent::isSafeUrl($candidate) && !preg_match('/[\s"<>]/', $candidate) ? mb_substr($candidate, 0, 500) : null;
    }

    /** Columns of a collection item for public listings: omits the search_text blob and admin-only SEO/audit fields. */
    public const string ITEM_LIST_COLUMNS = 'item_id, public_id, collection_id, name, slug, data, seo_title, description, image, noindex, sort_order, visible, publish_at, valid_until, language, created_at, updated_at';

    /**
     * Visible items of a collection in the site language: filter by field value, sorting (also by a custom field) and pagination.
     *
     * @param array{0: string, 1: string}|null $filter [field key, value]
     * @param array{0: string, 1: string, 2: string}|null $period [PERIODS key, start field, end field] (2.11)
     * @param int $exceptId the item_id of an item to leave out (the one being shown), 0 = none
     * @param bool $countTotal when false, skips SELECT COUNT(*) and returns count($items) as the total
     * @return array{0: list<array<string, mixed>>, 1: int} [items, total]
     */
    public static function items(Db $db, int $idk, string $language, int $count, string $sort = 'order', ?array $filter = null, int $pageNumber = 1, string $sortField = '', ?array $period = null, int $exceptId = 0, bool $countTotal = true): array
    {
        $field = fn (string $key): string => $db->dialect()->jsonExtract('data', '$.' . $key); // the key passed KEY_PATTERN
        $whereParts = 'collection_id = ? AND visible = TRUE AND language = ? AND ' . \Talea\Core\Members::notGated('item', 'item_id'); // gated items are never in a list (Core\Members)
        $params = [$idk, $language];
        if ($filter !== null && preg_match(self::KEY_PATTERN, $filter[0]) && $filter[1] !== '') {
            $whereParts .= ' AND ' . $field($filter[0]) . ' = ?';
            $params[] = $filter[1];
        }
        if ($period !== null && ($condition = self::periodCondition($db->dialect(), $period[0], $period[1], $period[2], date('Y-m-d H:i'))) !== null) {
            $whereParts .= ' AND ' . $condition[0];
            $params = [...$params, ...$condition[1]];
        }
        if ($exceptId > 0) {
            $whereParts .= ' AND item_id <> ?'; // in the shared conditions, so the total and the pages agree
            $params[] = $exceptId;
        }
        $byField = preg_match(self::KEY_PATTERN, $sortField) === 1;
        // every order ends with the key: rows with equal values must not move between one page (LIMIT/OFFSET) and the next
        $order = match (true) {
            $sort === 'name' => 'name, item_id',
            $sort === 'newest' => 'created_at DESC, item_id DESC',
            // numbers sort as numbers, everything else as text
            $sort === 'field' && $byField => $db->dialect()->toNumber($field($sortField)) . ' ASC, ' . $field($sortField) . ' ASC, name, item_id',
            $sort === 'field_descending' && $byField => $db->dialect()->toNumber($field($sortField)) . ' DESC, ' . $field($sortField) . ' DESC, name, item_id',
            default => 'sort_order, name, item_id',
        };
        $count = max(1, min(100, $count));
        $pageNumber = max(1, $pageNumber);
        $offset = ($pageNumber - 1) * $count;
        $items = array_map(function (array $r): array {
            $r['data'] = json_decode((string) $r['data'], true) ?: [];

            return $r;
        }, $db->all('SELECT ' . self::ITEM_LIST_COLUMNS . ' FROM {collection_items} WHERE ' . $whereParts . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?', [...$params, $count, $offset]));
        if (!$countTotal) {
            $total = count($items);
        } elseif (count($items) < $count && ($pageNumber === 1 || $items !== [])) {
            $total = $offset + count($items);
        } else {
            $total = (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE ' . $whereParts, $params);
        }

        return [$items, $total];
    }

    /** Which items a list shows by their dates (2.11): events that are still to come, notices that are posted now, the archive. */
    public const array PERIODS = ['' => 'all items', 'upcoming' => 'upcoming – not ended yet', 'current' => 'current – started and not ended', 'past' => 'past – ended'];

    /**
     * The SQL condition of a period over a start field and an optional end field (date, or date and time; a day without a
     * time starts at 00:00 and lasts until 23:59):
     *
     *  - upcoming: has a start and has not ended – it ends at its end, or at its start when it has none (an event);
     *  - past: has ended by the same rule (the archive);
     *  - current: has started (or has no start) and has not ended – without an end it never ends, so a notice with no
     *    takedown date stays up; without an end field the start's day is the whole period. An item with no dates is never current.
     *
     * null = no condition (an unknown period or field key).
     *
     * @return array{0: string, 1: list<string>}|null
     */
    public static function periodCondition(\Talea\Core\Dialect\Dialect $dialect, string $period, string $startKey, string $endKey, string $now): ?array
    {
        if ($period === '' || !isset(self::PERIODS[$period]) || preg_match(self::KEY_PATTERN, $startKey) !== 1 || ($endKey !== '' && preg_match(self::KEY_PATTERN, $endKey) !== 1)) {
            return null;
        }
        $value = fn (string $key): string => "COALESCE(" . $dialect->jsonExtract('data', '$.' . $key) . ", '')";
        $endOfDay = fn (string $v): string => 'CASE WHEN LENGTH(' . $v . ") = 10 THEN CONCAT(" . $v . ", ' 23:59') ELSE " . $v . ' END';
        $start = $value($startKey);
        $startOfDay = 'CASE WHEN LENGTH(' . $start . ") = 10 THEN CONCAT(" . $start . ", ' 00:00') ELSE " . $start . ' END';
        $ends = $endKey !== '' ? 'COALESCE(NULLIF(' . $value($endKey) . ", ''), " . $start . ')' : $start; // upcoming and past
        $end = $endKey !== '' ? $value($endKey) : $start; // current

        return match ($period) {
            'upcoming' => ['(' . $start . " <> '' AND " . $endOfDay($ends) . ' >= ?)', [$now]],
            'past' => ['(' . $ends . " <> '' AND " . $endOfDay($ends) . ' < ?)', [$now]],
            default => ['((' . $start . " <> '' OR " . $end . " <> '') AND (" . $start . " = '' OR " . $startOfDay . ' <= ?) AND (' . $end . " = '' OR " . $endOfDay($end) . ' >= ?))', [$now, $now]],
        };
    }

    /** Distinct values of a field among the visible items (filter buttons in the list). @return list<string> */
    public static function fieldValues(Db $db, int $idk, string $language, string $key): array
    {
        if (!preg_match(self::KEY_PATTERN, $key)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', array_column($db->all(
            "SELECT DISTINCT " . $db->dialect()->jsonExtract('data', '$.' . $key) . " AS h FROM {collection_items} WHERE collection_id = ? AND visible = TRUE AND language = ? AND " . \Talea\Core\Members::notGated('item', 'item_id') . " ORDER BY h LIMIT 30",
            [$idk, $language],
        ), 'h')), fn (string $h): bool => $h !== '' && $h !== 'null'));
    }

    /**
     * A number field for visitors: the thousands separator and decimal mark of the page language, with as many decimals as
     * were stored (a price 4.20 keeps both, 1490 gets none). Anything that is not a number stays as it is.
     */
    public static function displayNumber(string $value): string
    {
        $plain = str_replace([' ', "\u{00A0}"], '', trim($value));
        if (!preg_match('/^-?\d+(?:[.,](\d+))?$/D', $plain, $m)) {
            return $value;
        }

        return format_count((float) str_replace(',', '.', $plain), strlen($m[1] ?? ''));
    }

    /**
     * Values for the placeholders: key => [value, type].
     *
     * @param callable(string): string $url url within the site
     * @param array<string, array<string, int>>|null $courseCounts preloaded course counts keyed by slug (Registrations::countsMany)
     * @return array<string, array{0: string, 1: string}|array{0: string, 1: string, 2: int, 3: bool, 4: bool}>
     */
    public static function values(array $collection, array $item, callable $url, ?Db $db = null, ?array $courseCounts = null): array
    {
        $h = [
            'name' => [(string) $item['name'], 'text'],
            'url' => [$collection['detail'] ? $url($collection['slug'] . '/' . $item['slug']) : '', 'link'],
            'date' => [format_date((string) $item['created_at']), 'text'],
            'seo' => [(string) $item['slug'], 'text'],
        ];
        if (isset($item['item_id'])) {
            $h['_item_id'] = [(string) $item['item_id'], 'text']; // internal (no {{tag}} can name it): the lists tell the item and its rows by it
        }
        foreach ($collection['fields'] as $p) {
            $value = (string) ($item['data'][$p['key']] ?? '');
            if ($p['type'] === 'item') {
                // {{branch}} = the name of the linked item, {{branch_url}} its page, {{branch_seo}} its address (for related lists)
                $linked = $db !== null && $value !== '' ? (self::linked($db, (string) ($p['collection'] ?? ''))[$value] ?? null) : null;
                $h[$p['key']] = [$linked[0] ?? '', 'text'];
                $h[$p['key'] . '_url'] ??= [$linked !== null && $linked[1] !== '' ? $url($linked[1]) : '', 'link'];
                $h[$p['key'] . '_seo'] ??= [$value, 'text'];
                continue;
            }
            if ($p['type'] === 'datetime') {
                // {{start}} = the day (and time) for visitors, {{start_iso}} = as stored, for machines (a time element, iCal)
                $h[$p['key']] = [self::formatDateTime($value), 'text'];
                $h[$p['key'] . '_iso'] ??= [$value, 'text'];
                continue;
            }
            if ($p['type'] === 'file') {
                // {{datasheet}} = the file's address (a link or a button), {{datasheet_name}} = its file name
                $h[$p['key']] = [$value, 'link'];
                $h[$p['key'] . '_name'] ??= [$value !== '' ? rawurldecode(basename((string) parse_url($value, PHP_URL_PATH))) : '', 'text'];
                continue;
            }
            if ($p['type'] === 'parameters' || $p['type'] === 'variants') {
                // a table for visitors (2.11): parameters to compare, variants with their code and price
                $h[$p['key']] = [$p['type'] === 'parameters' ? Products::parametersTable($value) : Products::variantsTable($value), 'html'];
                continue;
            }
            if ($p['type'] === 'number') {
                // {{price}} = the number as visitors read it (1,490 / 1.490 / 1 490, 4.20 stays 4.20), {{price_raw}} = as stored,
                // for a link, a data attribute or a calculation
                $h[$p['key']] = [self::displayNumber($value), 'text'];
                $h[$p['key'] . '_raw'] ??= [$value, 'text'];
                $h[$p['key'] . '_line'] ??= [$value !== '' ? $p['label'] . ': ' . self::displayNumber($value) : '', 'text']; // {{price_line}} = "Price: 1,490", empty without a value
                continue;
            }
            if ($p['type'] === 'gallery') {
                // {{photos}} = the photos as figures in a text (a Gallery element shows them without a tag); {{photos_count}} = how many
                $h[$p['key']] = [$value, 'gallery'];
                $h[$p['key'] . '_count'] ??= [(string) count(self::galleryPhotos($value)), 'text'];
                continue;
            }
            if ($p['type'] === 'radio') {
                $h[$p['key']] = [$value !== '' ? t($value) : '', 'text']; // a preset's options are English keys with site translations
                $h['_choice_' . $p['key']] = [$value, 'text']; // the stored option (like _registration, no {{tag}} can name it): fillChoice()
                continue;
            }
            $h[$p['key']] = [$value, $p['type']];
        }
        if ($db !== null && ($collection['preset'] ?? '') !== '') {
            $slug = (string) ($item['slug'] ?? '');
            $itemCounts = $courseCounts !== null && $slug !== '' ? ($courseCounts[$slug] ?? null) : null;
            $calendar = \Talea\Core\Calendar::values($db, $collection, $item, $url, date('Y-m-d H:i'), $itemCounts); // an event's when, where, status, iCal (2.11)
            $h += $calendar;
            if (isset($calendar['waiting_list'])) {
                $h['waiting_list'] = $calendar['waiting_list']; // the placeholder says whether the list is open; _choice_waiting_list keeps the field's on/off for conditions
            }
            $h += Products::values($collection, $item); // a product for the enquiry basket and comparison (2.11)
        }
        foreach (\Talea\Core\Notices::placeholders($collection, $item) as $key => $value) {
            $h[$key] ??= $value; // {{notice_status}} of an official notice board (2.11) – a field with that key wins
        }

        return $h;
    }

    /**
     * Every key an item of the collection has for {{tags}} and "filled" conditions: its fields, the built-in values and what
     * values() and Documents::values() add for this kind of collection (events, notice board, document library).
     *
     * @param array<string, mixed> $collection
     * @return list<string>
     */
    public static function knownKeys(array $collection): array
    {
        return array_values(array_unique([
            ...Check::itemKeys((array) $collection['fields'], true),
            ...(\Talea\Core\Calendar::fields($collection) !== null ? \Talea\Core\Calendar::KEYS : []),
            ...(\Talea\Core\Notices::isBoard($collection) ? \Talea\Core\Notices::KEYS : []),
            ...(\Talea\Core\Documents::fileField($collection) !== null && !empty($collection['detail']) ? \Talea\Core\Documents::KEYS : []),
        ]));
    }

    /**
     * A written text with {{tags}} as the option of a choice field: the text filled with the stored options when that is one of
     * the options (a preset's options are English keys, the shown text is translated), otherwise filled with the shown values as before.
     *
     * @param list<string> $options
     * @param array<string, array{0: string, 1: string}> $values
     */
    public static function fillChoice(string $written, array $options, array $values): string
    {
        $stored = [];
        foreach ($values as $key => $value) {
            // the stored option wherever there is one (not {{waiting_list}} of an event: Core\Calendar shows its own text there)
            $option = $values['_choice_' . $key][0] ?? '';
            $stored[$key] = $option !== '' && !($key === 'waiting_list' && isset($values['_registration'])) ? $values['_choice_' . $key] : $value;
        }
        $text = trim(self::fill($written, 'text', $stored));

        return in_array($text, $options, true) ? $text : self::fill($written, 'text', $values);
    }

    /**
     * Visible items of a collection for item links (2.10): address => [name, path of its page ('' without item pages)], in the
     * language version of the site with the default language where the version has no own item.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function linked(Db $db, string $collectionSlug, ?string $language = null): array
    {
        $language ??= \Talea\Core\Language::siteColumn();
        $key = $db->prefix . '|' . $collectionSlug . '|' . $language; // per site: an MCP call on a sibling shares the process
        if (isset(self::$linked[$key])) {
            return self::$linked[$key];
        }
        $collection = $collectionSlug !== '' ? self::bySlug($db, $collectionSlug) : null;
        $out = [];
        if ($collection !== null) {
            foreach ($db->all("SELECT name, slug, language FROM {collection_items} WHERE collection_id = ? AND visible = TRUE AND deleted_at IS NULL AND language IN ('', ?) AND " . \Talea\Core\Members::notGated('item', 'item_id') . " ORDER BY language = '' DESC, name",
                [(int) $collection['collection_id'], $language]) as $r) {
                $out[(string) $r['slug']] = [(string) $r['name'], $collection['detail'] ? $collection['slug'] . '/' . $r['slug'] : '']; // a translation overwrites the default
            }
        }

        return self::$linked[$key] = $out;
    }

    /**
     * Items of a collection to choose from in the admin (all, also hidden ones), name => address.
     *
     * @return array<string, string> address => name
     */
    public static function choices(Db $db, string $collectionSlug): array
    {
        $collection = $collectionSlug !== '' ? self::bySlug($db, $collectionSlug) : null;

        return $collection === null ? [] : $db->pairs("SELECT slug, name FROM {collection_items} WHERE collection_id = ? AND language = '' AND deleted_at IS NULL ORDER BY name", [(int) $collection['collection_id']]);
    }

    /** Sample values for the editor when the collection has no items yet: field labels in square brackets. */
    public static function sample(array $collection): array
    {
        $h = ['name' => ['[' . t('Name') . ']', 'text'], 'url' => ['#', 'link'], 'date' => [format_date(date('Y-m-d H:i:s')), 'text'], 'seo' => ['', 'text']];
        foreach ($collection['fields'] as $p) {
            if ($p['type'] === 'radio') {
                $h['_choice_' . $p['key']] = ['', 'text']; // no item, no stored option
            }
            $h[$p['key']] = [in_array($p['type'], ['image', 'link', 'file', 'gallery'], true) ? '' : '[' . $p['label'] . ']', $p['type'] === 'file' ? 'link' : (in_array($p['type'], ['datetime', 'radio', 'location', 'parameters', 'variants'], true) ? 'text' : $p['type'])];
        }
        if (\Talea\Core\Notices::isBoard($collection)) {
            $h['notice_status'] ??= ['[' . t('Notice status') . ']', 'text'];
        }

        return $h;
    }

    /**
     * Whether a collection field unambiguously holds an e-mail address: type "email",
     * mapped as schema.org "email" on the collection, or exact key email / e_mail / mail / *_email / *_mail.
     *
     * @param array<string, mixed> $collection
     * @param array<string, mixed> $field
     */
    public static function isEmailField(array $collection, array $field): bool
    {
        $type = (string) ($field['type'] ?? '');
        if ($type === 'email') {
            return true;
        }
        if ($type !== 'text') {
            return false;
        }
        $key = (string) ($field['key'] ?? '');
        if ($key === '') {
            return false;
        }
        $schema = CollectionSchema::of($collection);
        if ($schema !== null && ($schema['fields']['email'] ?? null) === $key) {
            return true;
        }
        $normalized = strtolower(str_replace('-', '_', trim($key)));

        return preg_match('/^(?:.+_)?(?:email|e_mail|mail)$/', $normalized) === 1;
    }

    /**
     * Fills values into an element's content field by the type of the target field (text is escaped only when rendering, inline and html right away).
     *
     * @param array<string, array{0: string, 1: string}> $values
     */
    public static function fill(string $text, string $target, array $values, bool $knownOnly = false): string
    {
        // $knownOnly: a {{key}} without a value stays as written (the news item wrapper), otherwise it is left out
        if (!str_contains($text, '{{') || $knownOnly && !(preg_match_all(self::PLACEHOLDER_PATTERN, $text, $used) && array_intersect($used[1], array_keys($values)) !== [])) {
            return $text;
        }
        // one pass: a filled-in value is not scanned again ({{…}} tags written in a field's text stay text)
        $htmlTag = substr(self::PLACEHOLDER_PATTERN, 1, -1);
        $pattern = $target === 'html' ? '#<p>\s*' . $htmlTag . '\s*</p>|' . $htmlTag . '#' : self::PLACEHOLDER_PATTERN;
        // a right-to-left page (Arabic): a value inside a sentence is its own direction island, so a Latin product name with
        // "(5 cm)" or a price keeps its order among the Arabic words around it
        $isolate = in_array($target, ['html', 'inline_text'], true) && \Talea\Core\Language::isRtl(\Talea\Core\Language::code())
            ? static fn (string $html): string => $html === '' ? '' : '<bdi>' . $html . '</bdi>'
            : static fn (string $html): string => $html;
        $replace = static function (string $source, bool $encodeQuery = false) use ($pattern, $target, $values, $isolate, $knownOnly): string {
            return (string) preg_replace_callback($pattern, function (array $m) use ($target, $values, $isolate, $knownOnly, $encodeQuery): string {
                $key = ($m[1] ?? '') !== '' ? $m[1] : $m[2];
                if ($knownOnly && !isset($values[$key])) {
                    return $m[0];
                }
                [$h, $type] = $values[$key] ?? ['', 'text'];
                if ($target === 'html' && ($m[1] ?? '') !== '') {
                    // a paragraph with only a tag of formatted or longer text is replaced whole (otherwise <p><p>…</p></p> would result)
                    return match ($type) {
                        'html' => $h,
                        'gallery' => self::galleryHtml($h),
                        'lines' => $h === '' ? '' : '<p>' . nl2br(e($h), false) . '</p>',
                        default => $h === '' ? '' : '<p>' . e($h) . '</p>',
                    };
                }
                $plain = $type === 'html' ? trim(html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)) : $h;
                if ($type === 'gallery') {
                    // figures in formatted text and Custom HTML; a Gallery element shows the photos by itself (itemGallery)
                    return in_array($target, ['html', 'code'], true) ? self::galleryHtml($h) : '';
                }
                if ($encodeQuery) {
                    return rawurlencode($plain);
                }

                return match ($target) {
                    'html' => $type === 'html' ? $h : $isolate($type === 'lines' ? nl2br(e($h), false) : e($h)),
                    'inline_text' => $isolate($type === 'lines' ? nl2br(e($h), false) : e($plain)),
                    // Custom HTML is output as it is (the code filter ran on save, the filling only now): the value must not bring tags
                    'code' => $type === 'html' ? \Talea\Core\Html::safe($h) : ($type === 'lines' ? nl2br(e($h), false) : e($h)),
                    default => $plain,
                };
            }, $source);
        };
        if ($target === 'link' && stripos($text, 'mailto:') === 0) {
            return \Talea\Core\Mail::fillMailtoUri($text, $replace, static fn (string $q): string => $replace($q, true));
        }
        $held = []; // mark => the escaped value of an attribute, put in last
        if (in_array($target, ['html', 'inline_text', 'code'], true) && str_contains($text, '<')) {
            $text = self::fillHtmlAttributes($text, $values, $knownOnly, $replace, $held);
        }
        $result = strtr($replace($text), $held);
        if ($target === 'link' && $result !== '') {
            if (\Talea\Core\Mail::isMailtoScheme($result)) {
                $encoded = stripos($result, 'mailto:') === 0 ? \Talea\Core\Mail::mailtoTarget(substr($result, 7)) : '';

                return $encoded === '' ? '' : 'mailto:' . $encoded;
            }
            if (!WpContent::isSafeUrl($result)) {
                return '';
            }
        }
        if ($target === 'image' && $result !== '' && !preg_match(self::MEDIA_PATTERN, $result)) {
            return '';
        }

        return $result;
    }

    /**
     * Every attribute of an HTML, inline_text or code template that holds a placeholder gets its value here, before the
     * placeholders between the tags are filled: as plain text, whatever the type of the value, so it stays inside the attribute.
     * In a URL attribute (href, src, action, xlink:href …) the address is checked as well: mailto: is validated and encoded, any
     * other has to pass WpContent::isSafeUrl(). A refused address goes with its attribute; a link without one leaves its content
     * behind. Where the later replacement writes exactly that value, escaped, and no unquoted attribute can break out, the markup
     * stays as written; otherwise the attribute holds a mark, so that nothing in the value is read as a placeholder.
     *
     * @param array<string, array{0: string, 1: string}> $values
     * @param \Closure(string): string $replace the replacement of the placeholders between the tags
     * @param array<string, string> $held mark => escaped value
     * @param array<string, true> $unsafeKeys placeholder keys whose attribute value cannot stand unquoted
     */
    private static function fillHtmlAttributes(string $html, array $values, bool $knownOnly, \Closure $replace, array &$held, array &$unsafeKeys = []): string
    {
        $changed = false;
        $output = \Talea\Core\Html::transform($html, static function (\Dom\HTMLElement $body) use ($values, $knownOnly, $replace, &$held, &$changed, &$unsafeKeys): void {
            $walk = static function (\Dom\Node $node) use (&$walk, $values, $knownOnly, $replace, &$held, &$changed, &$unsafeKeys): void {
                foreach (iterator_to_array($node->childNodes) as $child) {
                    if (!$child instanceof \Dom\Element) {
                        continue;
                    }
                    $walk($child);
                    if ($child->localName === 'template') {
                        // the parser keeps what a template holds apart from its child nodes
                        $inner = $child->innerHTML;
                        if (($checked = self::fillHtmlAttributes($inner, $values, $knownOnly, $replace, $held, $unsafeKeys)) !== $inner) {
                            $child->innerHTML = $checked;
                            $changed = true;
                        }
                    }
                    foreach (iterator_to_array($child->attributes) as $attr) {
                        $rawVal = $attr->value;
                        if (!str_contains($rawVal, '{{')) {
                            continue;
                        }
                        if ($knownOnly && !(preg_match_all(self::PLACEHOLDER_PATTERN, $rawVal, $used) && array_intersect($used[1], array_keys($values)) !== [])) {
                            continue;
                        }
                        $isUrl = \Talea\Core\Html::isUrlAttribute($attr->name);
                        $value = self::fill($rawVal, 'text', $values, $knownOnly);
                        if ($isUrl && (\Talea\Core\Mail::isMailtoScheme($rawVal) || \Talea\Core\Mail::isMailtoScheme($value))) {
                            $value = self::fill($rawVal, 'link', $values, $knownOnly);
                        } elseif ($isUrl && $value !== '' && !WpContent::isSafeUrl($value)) {
                            $value = '';
                        } elseif ($replace(e($rawVal)) === e($value)) {
                            if (!self::fitsUnquotedAttribute($value) && preg_match_all(self::PLACEHOLDER_PATTERN, $rawVal, $used)) {
                                foreach ($used[1] as $key) {
                                    if (!$knownOnly || isset($values[$key])) {
                                        $unsafeKeys[$key] = true;
                                    }
                                }
                            }
                            continue;
                        }
                        $changed = true;
                        if (!$isUrl || $value !== '') {
                            $mark = "\u{E000}" . bin2hex(random_bytes(8)) . "\u{E001}"; // no value can name it
                            $held[$mark] = e($value);
                            $attr->value = $mark;
                            continue;
                        }
                        $attrLower = strtolower($attr->name);
                        $child->removeAttributeNode($attr);
                        if ($child->localName === 'a' && ($attrLower === 'href' || str_ends_with($attrLower, ':href')) && $child->parentNode !== null) {
                            $hasOtherHref = false;
                            foreach ($child->attributes as $remaining) {
                                $remLower = strtolower($remaining->name);
                                if ($remLower === 'href' || str_ends_with($remLower, ':href')) {
                                    $hasOtherHref = true;
                                    break;
                                }
                            }
                            if (!$hasOtherHref) {
                                while ($child->firstChild !== null) {
                                    $child->parentNode->insertBefore($child->firstChild, $child);
                                }
                                $child->remove();
                                break;
                            }
                        }
                    }
                }
            };
            $walk($body);
        });
        if (!$changed && preg_match('/=[\t\n\f\r ]*[^\t\n\f\r "\'>]/', $html) === 1 && preg_match_all(self::PLACEHOLDER_PATTERN, $html, $allUsed)) {
            foreach (array_unique($allUsed[1]) as $key) {
                if ((!$knownOnly || isset($values[$key])) && !isset($unsafeKeys[$key]) && !self::fitsUnquotedAttribute(self::fill('{{' . $key . '}}', 'text', $values, $knownOnly))) {
                    $unsafeKeys[$key] = true;
                }
            }
            $changed = self::hasUnquotedPlaceholder($html, $unsafeKeys);
        }

        return $changed ? $output : $html;
    }

    /** Whether a value may stand as an unquoted HTML attribute value (non-empty, without whitespace or " ' = < > `). */
    private static function fitsUnquotedAttribute(string $value): bool
    {
        return $value !== '' && preg_match('/[\x00-\x20\s"\'=<>`]/u', $value) !== 1;
    }

    /**
     * Whether any {{key}} of $keys sits inside an unquoted attribute of $html: replacing it with "x <probe>=1" makes the HTML
     * parser serialize <probe>="…" as an attribute of its own there (inside <template> too), and nowhere else.
     *
     * @param array<string, true> $keys
     */
    private static function hasUnquotedPlaceholder(string $html, array $keys): bool
    {
        if ($keys === []) {
            return false;
        }
        $probe = 'tlprobe' . bin2hex(random_bytes(8));
        $probed = (string) preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static fn (array $m): string => isset($keys[$m[1]]) ? 'x ' . $probe . '=1' : $m[0],
            $html,
        );
        if ($probed === $html) {
            return false;
        }
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $probed . '</body></html>', LIBXML_NOERROR, 'UTF-8');

        return str_contains($doc->saveHtml(), ' ' . $probe . '="');
    }

    /**
     * Item template until the administrator edits it in the builder: heading, image and all fields one below another. A field the
     * item leaves empty leaves no line behind ("Phone:" over nothing): its element has the display condition "filled".
     */
    public static function defaultTemplate(array $collection): array
    {
        $n = Build::fresh(...);
        $children = [['tag' => 'h1'] + $n('heading', ['text' => '{{name}}'])];
        foreach ($collection['fields'] as $p) {
            $children[] = ['conditions' => ['filled' => [$p['key']]]] + match ($p['type']) {
                'image' => $n('image', ['src' => '{{' . $p['key'] . '}}', 'alt' => '{{name}}']),
                'link' => $n('button', ['text' => $p['label'], 'link' => '{{' . $p['key'] . '}}', 'variant' => 'outline']),
                'file' => $n('button', ['text' => $p['label'] . ' ({{' . $p['key'] . '_name}})', 'link' => '{{' . $p['key'] . '}}', 'variant' => 'outline']),
                'html', 'lines' => $n('text', ['html' => '{{' . $p['key'] . '}}']),
                'gallery' => $n('gallery', ['layout' => 'masonry', 'label' => $p['label']]),
                default => $n('text', ['html' => '<p><strong>' . e($p['label']) . ':</strong> {{' . $p['key'] . '}}</p>']),
            };
        }

        return Build::sanitize(['v' => Build::VERSION, 'children' => [$n('section', ['width' => 'narrow'], [
            ['style' => ['base' => ['display' => 'flex', 'direction' => 'column', 'gap' => 'm']]] + $n('container', [], $children),
        ])]])[0];
    }

    /* ---------- items as full pages (1.9) ---------- */

    /** Columns of an item that make up one version in the history (tl_build_revisions, cast item:<idp>). */
    public const array VERSIONED = ['name', 'slug', 'data', 'seo_title', 'description', 'image', 'noindex'];

    /**
     * SEO fields and scheduled publishing of an item from a form or from Claude. A hidden item with a future time
     * publishes itself then (Notifications::process); a past time publishes it at once.
     *
     * @param array{seo_title?: mixed, description?: mixed, image?: mixed, noindex?: mixed, publish_at?: mixed} $input
     * @return array{seo_title: string, description: string, image: string, noindex: int, publish_at: ?string, visible: int}
     */
    public static function pageFields(array $input, bool $visible): array
    {
        $text = fn (string $key, int $max): string => mb_substr(trim(is_scalar($input[$key] ?? null) ? (string) $input[$key] : ''), 0, $max);
        $image = $text('image', 255);
        $from = is_string($input['publish_at'] ?? null) && trim($input['publish_at']) !== '' ? (strtotime(str_replace('T', ' ', trim($input['publish_at']))) ?: null) : null;

        return [
            'seo_title' => $text('seo_title', 200), 'description' => $text('description', 300),
            'image' => preg_match('#^(/?media/|https://)[^\s"\'<>]+$#', $image) && !str_contains($image, '..') ? $image : '',
            'noindex' => filter_var($input['noindex'] ?? false, FILTER_VALIDATE_BOOL) ? 1 : 0,
            'publish_at' => !$visible && $from !== null && $from > time() ? date('Y-m-d H:i:s', $from) : null,
            'visible' => $visible || ($from !== null && $from <= time()) ? 1 : 0,
        ];
    }

    /**
     * Keeps the item as it was before a save in its history (the last Publisher::VERSIONS_KEPT) – and, for a document
     * whose file changes, the previous file for good (2.11, Core\Documents).
     */
    public static function saveVersion(\Talea\Core\App $app, array $previous, array $new): void
    {
        \Talea\Core\Documents::keepVersion($app, $previous, $new);
        $snapshot = fn (array $r): string => (string) json_encode(array_intersect_key($r, array_flip(self::VERSIONED)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $old = $snapshot($previous);
        $new = $snapshot(array_replace($previous, $new));
        Publisher::version($app, ['part' => 'item:' . (int) $previous['item_id']], $old, $new, $previous['updated_at'] ?? $previous['created_at'] ?? null);
    }

    /** @return array<string, mixed>|null the item columns stored in one version */
    public static function loadVersion(Db $db, int $idp, int $idr): ?array
    {
        $stored = json_decode((string) Publisher::load($db, ['part' => 'item:' . $idp], $idr), true);

        return is_array($stored) ? array_intersect_key($stored, array_flip(self::VERSIONED)) : null;
    }
}
