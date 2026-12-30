<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Admin\Modules\Media;
use Talea\Builder\Build;
use Talea\Builder\DesignSystem;
use Talea\Builder\Looks;

/**
 * Unsaved onboarding state kept in the administrator's session (TALEA-205): site name, optional temporary logo
 * (PNG, JPG, SVG, WebP under storage/onboarding/), topic, features, look, accent palette, button corners, button
 * style and font choice. Bound strictly to one owner, site prefix, site id and user id so a multisite installation
 * never leaks preview values across sites or accounts. Nothing is written to the database or public media/ until
 * onboarding finishes.
 */
final class OnboardingPreview
{
    public const string SESSION_KEY = '_onboarding_preview';
    public const string STORAGE_DIR = 'storage/onboarding';
    public const int LOGO_MAX_BYTES = 5 * 1024 * 1024;
    public const int LOGO_MAX_SIDE = 1200;
    public const int LOGO_TTL_SECONDS = 86400;

    /** Allowed logo formats for onboarding uploads. */
    public const array LOGO_EXTENSIONS = ['png', 'jpg', 'webp', 'svg'];

    /** Font choices offered in Step 3: 'look' keeps the look's own fonts; 'serif' and 'sans' use bundled library fonts. */
    public const array FONT_CHOICES = [
        'look' => 'As in look',
        'serif' => 'Serif',
        'sans' => 'Sans-serif',
    ];

    /** Button corner options offered in Step 3 (keys into DesignSystem::RADII). */
    public const array BUTTON_CORNERS = [
        '0' => 'Sharp',
        's' => 'Soft',
        'full' => 'Round',
    ];

    /** Short preview headlines by topic (translated in the site language). */
    public const array TOPIC_HEADLINES = [
        'photography' => 'Pictures that stay.',
        'design' => 'Clear form, lasting impression.',
        'education' => 'Knowledge that moves people forward.',
        'consulting' => 'Clarity for your next decision.',
        'art' => 'Works with space to breathe.',
        'health' => 'Time for your well-being.',
        'marketing' => 'Messages that reach the right people.',
        'tech' => 'Reliable software, clearly built.',
        'construction' => 'Planned cleanly, built to last.',
        'clothing' => 'Made to be worn every day.',
        'music' => 'Sound you remember.',
        'real-estate' => 'Spaces that fit your life.',
        'beauty' => 'Care tailored to you.',
        'travel' => 'Journeys worth remembering.',
        'weddings' => 'Your day, just as it was.',
        'restaurant' => 'Freshly cooked, every day.',
        'other' => 'Welcome to our website.',
    ];

    /** Navigation and section labels per onboarding feature ('' = no nav item of its own). */
    public const array FEATURE_NAV = [
        'contact' => 'Contact',
        'bookings' => 'Bookings',
        'services' => 'Services',
        'work' => 'Our work',
        'blog' => 'News',
        'newsletter' => '',
        'members' => 'Members',
    ];

    /** Extensions controlled by onboarding feature checkboxes (used for in-memory preview overrides). */
    private const array FEATURE_EXTENSIONS = ['enquiries', 'bookings', 'news', 'newsletter_signup', 'members'];

    /** Scope key isolating one site of one owner inside the admin session. */
    public static function siteScope(App $app): string
    {
        $db = $app->db();
        $siteId = Sites::enabled() ? (int) ($app->site['site_id'] ?? 1) : 1;

        return $db->ownerPrefix . '|' . $db->prefix . '|' . $siteId;
    }

    /** @return array{owner: string, prefix: string, site_id: int, user_id: int} */
    private static function binding(App $app): array
    {
        $db = $app->db();

        return [
            'owner' => $db->ownerPrefix,
            'prefix' => $db->prefix,
            'site_id' => Sites::enabled() ? (int) ($app->site['site_id'] ?? 1) : 1,
            'user_id' => (int) $app->auth()->id(),
        ];
    }

    /** @param array<string, mixed> $entry */
    private static function matchesBinding(array $entry, App $app): bool
    {
        $b = self::binding($app);

        return ($entry['owner'] ?? null) === $b['owner']
            && ($entry['prefix'] ?? null) === $b['prefix']
            && (int) ($entry['site_id'] ?? -1) === $b['site_id']
            && (int) ($entry['user_id'] ?? 0) === $b['user_id']
            && $b['user_id'] > 0;
    }

    /**
     * Initial onboarding state derived from the current site's stored settings.
     *
     * @return array<string, mixed>
     */
    public static function defaults(App $app): array
    {
        $s = $app->settings();
        $ds = Look::designSystem($s);
        $looks = Looks::all();
        $firstLook = (string) (array_key_first($looks) ?? 'atelier');
        $currentLook = array_search($ds['colors']['primary'] ?? '', array_map(fn (array $l): string => $l['design_system']['colors']['primary'], $looks), true);
        $lookKey = is_string($currentLook) && isset($looks[$currentLook]) ? $currentLook : $firstLook;
        $enabled = Extensions::enabled($s);
        $features = ['services', 'work'];
        if (in_array('enquiries', $enabled, true)) {
            array_unshift($features, 'contact');
        }
        if (in_array('bookings', $enabled, true)) {
            $features[] = 'bookings';
        }
        if (in_array('newsletter_signup', $enabled, true)) {
            $features[] = 'newsletter';
        }
        if (in_array('members', $enabled, true)) {
            $features[] = 'members';
        }

        return [
            'name' => $s->get('site_name'),
            'topic' => 'photography',
            'features' => array_values(array_unique($features)),
            'look' => $lookKey,
            'palette' => 0,
            'button_radius' => isset(self::BUTTON_CORNERS[$ds['button_radius'] ?? '']) ? (string) $ds['button_radius'] : 's',
            'button_style' => isset(DesignSystem::BUTTON_STYLES[$ds['button_style'] ?? '']) ? (string) $ds['button_style'] : 'filled',
            'font_choice' => 'look',
            'logo_token' => '',
            'logo_name' => '',
            'logo_ext' => '',
            'logo_removed' => false,
        ];
    }

    /**
     * Reads the unsaved onboarding state for the current admin and current site, or null when none exists or the binding does not match.
     *
     * @return array<string, mixed>|null
     */
    public static function read(App $app): ?array
    {
        if (!$app->auth()->isAdmin()) {
            return null;
        }
        $bag = $app->session->get(self::SESSION_KEY);
        $scope = self::siteScope($app);
        if (!is_array($bag) || !is_array($bag[$scope] ?? null)) {
            return null;
        }
        $entry = $bag[$scope];
        if (!self::matchesBinding($entry, $app) || !is_array($entry['data'] ?? null)) {
            return null;
        }

        return self::sanitize($entry['data'], self::defaults($app));
    }

    /** @return array<string, mixed> current session state or initial site defaults */
    public static function state(App $app): array
    {
        return self::read($app) ?? self::defaults($app);
    }

    /**
     * Merges and stores unsaved onboarding inputs in the admin session (scoped to this site and admin).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function save(App $app, array $input): array
    {
        if (!$app->auth()->isAdmin()) {
            throw new \RuntimeException('Administrator access required.');
        }
        $current = self::state($app);
        $merged = self::sanitize($input + $current, $current);
        $bag = $app->session->get(self::SESSION_KEY);
        $bag = is_array($bag) ? $bag : [];
        $bag[self::siteScope($app)] = self::binding($app) + ['updated_at' => time(), 'data' => $merged];
        $app->session->set(self::SESSION_KEY, $bag);

        return $merged;
    }

    /** Removes the unsaved onboarding state and any temporary logo for the current site. */
    public static function clear(App $app): void
    {
        $state = self::read($app);
        if ($state !== null && $state['logo_token'] !== '' && $state['logo_ext'] !== '') {
            @unlink(self::tempLogoPath($app, $state['logo_token'], $state['logo_ext']));
        }
        $bag = $app->session->get(self::SESSION_KEY);
        if (is_array($bag)) {
            unset($bag[self::siteScope($app)]);
            if ($bag === []) {
                $app->session->remove(self::SESSION_KEY);
            } else {
                $app->session->set(self::SESSION_KEY, $bag);
            }
        }
    }

    /**
     * Sanitizes onboarding state fields against known topics, features, looks, palettes and token values.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    public static function sanitize(array $input, array $fallback): array
    {
        $name = array_key_exists('name', $input)
            ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_scalar($input['name']) ? (string) $input['name'] : ''))), 0, 100)
            : (string) ($fallback['name'] ?? '');

        $rawTopic = array_key_exists('topic', $input) && is_scalar($input['topic'])
            ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $input['topic']))), 0, 100)
            : (string) ($fallback['topic'] ?? 'photography');
        $topic = Looks::topic($rawTopic) ?: ($rawTopic !== '' ? $rawTopic : 'other');

        $features = array_key_exists('features', $input)
            ? Onboarding::features($input['features'])
            : Onboarding::features($fallback['features'] ?? []);

        $looks = Looks::all();
        $rawLook = is_string($input['look'] ?? null) ? $input['look'] : (string) ($fallback['look'] ?? '');
        $lookKey = isset($looks[$rawLook]) ? $rawLook : (string) (array_key_first($looks) ?? 'atelier');
        $look = $looks[$lookKey] ?? null;

        $palette = is_numeric($input['palette'] ?? null) ? (int) $input['palette'] : (int) ($fallback['palette'] ?? 0);
        if ($look === null || !isset($look['palettes'][$palette])) {
            $palette = 0;
        }

        $rawRadius = is_string($input['button_radius'] ?? null) ? $input['button_radius'] : (string) ($fallback['button_radius'] ?? 's');
        $buttonRadius = $rawRadius === '' || isset(DesignSystem::RADII[$rawRadius]) ? $rawRadius : 's';

        $rawStyle = is_string($input['button_style'] ?? null) ? $input['button_style'] : (string) ($fallback['button_style'] ?? 'filled');
        $buttonStyle = isset(DesignSystem::BUTTON_STYLES[$rawStyle]) ? $rawStyle : 'filled';

        $rawFont = is_string($input['font_choice'] ?? null) ? $input['font_choice'] : (string) ($fallback['font_choice'] ?? 'look');
        $fontChoice = isset(self::FONT_CHOICES[$rawFont]) ? $rawFont : 'look';

        $logoToken = is_string($input['logo_token'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $input['logo_token']) === 1 ? $input['logo_token'] : '';
        $logoExt = is_string($input['logo_ext'] ?? null) && in_array($input['logo_ext'], self::LOGO_EXTENSIONS, true) ? $input['logo_ext'] : '';
        $logoName = is_string($input['logo_name'] ?? null) ? mb_substr(trim((string) preg_replace('/[^\p{L}\p{N}._-]/u', '', basename($input['logo_name']))), 0, 80) : '';
        if ($logoToken === '' || $logoExt === '') {
            [$logoToken, $logoExt, $logoName] = ['', '', ''];
        }

        return [
            'name' => $name,
            'topic' => $topic,
            'features' => $features,
            'look' => $lookKey,
            'palette' => $palette,
            'button_radius' => $buttonRadius,
            'button_style' => $buttonStyle,
            'font_choice' => $fontChoice,
            'logo_token' => $logoToken,
            'logo_name' => $logoName,
            'logo_ext' => $logoExt,
            'logo_removed' => !empty($input['logo_removed']) && $logoToken === '',
        ];
    }

    /**
     * Validates and stores an uploaded logo (PNG, JPG, SVG, WebP) in private temporary storage bound to the admin session.
     * Nothing goes to media/ or settings until onboarding finishes.
     *
     * @param array<string, mixed> $file item from $_FILES
     * @return array{token: string, name: string, ext: string, url: string}
     * @throws \RuntimeException with a translatable English error message
     */
    public static function uploadLogo(App $app, array $file): array
    {
        if (!$app->auth()->isAdmin()) {
            throw new \RuntimeException('Administrator access required.');
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            throw new \RuntimeException(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => Files::limitMessage(),
                default => 'The logo could not be uploaded.',
            });
        }

        return self::storeLogoFile($app, $tmp, (string) ($file['name'] ?? 'logo'));
    }

    /**
     * Processes a logo file on disk (re-encodes PNG/JPG/WebP through GD, sanitizes SVG) into temporary private storage.
     *
     * @return array{token: string, name: string, ext: string, url: string}
     * @throws \RuntimeException
     */
    public static function storeLogoFile(App $app, string $tmpPath, string $originalName): array
    {
        if (!$app->auth()->isAdmin()) {
            throw new \RuntimeException('Administrator access required.');
        }
        if (!is_file($tmpPath)) {
            throw new \RuntimeException('The logo could not be uploaded.');
        }
        $size = (int) filesize($tmpPath);
        $extHint = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $dir = self::siteTempDir($app);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('The logo could not be stored temporarily.');
        }
        $token = bin2hex(random_bytes(16));
        $cleanBase = slugify(pathinfo($originalName, PATHINFO_FILENAME), 50) ?: 'logo';

        if ($extHint === 'svg') {
            if ($size > Svg::MAX_BYTES) {
                throw new \RuntimeException('Only PNG, JPG, SVG and WebP files up to 5 MB are allowed.');
            }
            $clean = Svg::sanitize((string) file_get_contents($tmpPath));
            if ($clean === null) {
                throw new \RuntimeException('The SVG file could not be read (max. 2 MB, valid SVG).');
            }
            $ext = 'svg';
            $target = self::tempLogoPath($app, $token, $ext);
            if (@file_put_contents($target, $clean, LOCK_EX) === false) {
                throw new \RuntimeException('The logo could not be stored temporarily.');
            }
        } else {
            if ($size > self::LOGO_MAX_BYTES) {
                throw new \RuntimeException('Only PNG, JPG, SVG and WebP files up to 5 MB are allowed.');
            }
            $info = @getimagesize($tmpPath);
            $allowed = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
            if ($info === false || !isset($allowed[$info[2]])) {
                throw new \RuntimeException('Only PNG, JPG, SVG and WebP files are allowed.');
            }
            if ($info[0] * $info[1] > 50_000_000 || !extension_loaded('gd')) {
                throw new \RuntimeException('The image could not be processed.');
            }
            $ext = $allowed[$info[2]];
            $gd = @imagecreatefromstring((string) file_get_contents($tmpPath));
            if ($gd === false) {
                throw new \RuntimeException('The image is damaged and cannot be processed.');
            }
            [$w, $h] = [imagesx($gd), imagesy($gd)];
            $ratio = Images::ratio($w, $h, self::LOGO_MAX_SIDE);
            if ($ratio < 1.0) {
                $resized = imagecreatetruecolor(max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled($resized, $gd, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $w, $h);
                $gd = $resized;
            }
            if ($ext === 'png' || $ext === 'webp') {
                imagepalettetotruecolor($gd);
                imagesavealpha($gd, true);
            }
            $target = self::tempLogoPath($app, $token, $ext);
            $ok = match ($ext) {
                'jpg' => @imagejpeg($gd, $target, 88),
                'webp' => function_exists('imagewebp') && @imagewebp($gd, $target, 88),
                default => @imagepng($gd, $target, 7),
            };
            if (!$ok) {
                @unlink($target);
                throw new \RuntimeException('The logo could not be stored temporarily.');
            }
        }

        // Remove previous temporary logo of this site if any
        $previous = self::read($app);
        if ($previous !== null && $previous['logo_token'] !== '' && $previous['logo_ext'] !== '') {
            @unlink(self::tempLogoPath($app, $previous['logo_token'], $previous['logo_ext']));
        }
        self::pruneExpired();

        $displayName = $cleanBase . '.' . $ext;
        self::save($app, ['logo_token' => $token, 'logo_name' => $displayName, 'logo_ext' => $ext, 'logo_removed' => false]);

        return ['token' => $token, 'name' => $displayName, 'ext' => $ext, 'url' => self::logoUrl($app, $token)];
    }

    /** Removes the temporary logo (or marks an existing site logo for removal on finish). @return array<string, mixed> */
    public static function removeLogo(App $app): array
    {
        $state = self::read($app);
        if ($state !== null && $state['logo_token'] !== '' && $state['logo_ext'] !== '') {
            @unlink(self::tempLogoPath($app, $state['logo_token'], $state['logo_ext']));
        }

        return self::save($app, ['logo_token' => '', 'logo_name' => '', 'logo_ext' => '', 'logo_removed' => true]);
    }

    /**
     * Resolves a temporary logo file ONLY when it matches the current admin's onboarding session for this site.
     *
     * @return array{path: string, ext: string, content_type: string}|null
     */
    public static function logoFile(App $app, string $token): ?array
    {
        if (!$app->auth()->isAdmin() || preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $state = self::read($app);
        if ($state === null || $state['logo_token'] === '' || !hash_equals($state['logo_token'], $token)) {
            return null;
        }
        $ext = (string) $state['logo_ext'];
        $path = self::tempLogoPath($app, $token, $ext);
        if (!is_file($path)) {
            return null;
        }
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'][$ext] ?? 'application/octet-stream';

        return ['path' => $path, 'ext' => $ext, 'content_type' => $mime];
    }

    public static function logoUrl(App $app, string $token): string
    {
        return $app->url('admin.php?module=wizard&action=logo&token=' . $token);
    }

    /**
     * Commits the temporary onboarding logo into Media and settings.logo on final save (or clears settings.logo when removed).
     * Returns the saved media path, '' when removed, or null when logo was unchanged.
     */
    public static function commitLogo(App $app, array $state): ?string
    {
        $token = (string) ($state['logo_token'] ?? '');
        $ext = (string) ($state['logo_ext'] ?? '');
        $name = (string) ($state['logo_name'] ?? 'logo.' . $ext);
        if ($token !== '' && $ext !== '') {
            $tmpPath = self::tempLogoPath($app, $token, $ext);
            if (is_file($tmpPath)) {
                $hash = sha1_file($tmpPath) ?: null;
                $data = $ext === 'svg'
                    ? Media::saveSvgContent((string) file_get_contents($tmpPath), $name)
                    : Images::saveFile($tmpPath, $name);
                $data['name'] = '';
                $app->db()->insert('media', $data + ['owner_id' => $app->auth()->id(), 'folder_id' => null, 'created_at' => date('Y-m-d H:i:s'), 'source_sha1' => $hash]);
                $app->settings()->set('logo', $data['image_path']);
                @unlink($tmpPath);

                return (string) $data['image_path'];
            }
        }
        if (!empty($state['logo_removed'])) {
            $app->settings()->set('logo', '');

            return '';
        }

        return null;
    }

    /**
     * Computes the complete sanitized design system for an onboarding state (look + palette + button tokens + font choice).
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function designSystem(array $state): array
    {
        $lookKey = (string) ($state['look'] ?? '');
        $palette = (int) ($state['palette'] ?? 0);
        $ds = Looks::variant($lookKey, $palette, 0) ?? DesignSystem::DEFAULTS;
        $overrides = self::designOverrides($state);

        return DesignSystem::sanitize($overrides + $ds);
    }

    /**
     * Only the explicit onboarding overrides applied on top of a look variant (button_radius, button_style, font_choice).
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function designOverrides(array $state): array
    {
        $overrides = [
            'button_radius' => (string) ($state['button_radius'] ?? ''),
            'button_style' => (string) ($state['button_style'] ?? 'filled'),
        ];
        $fontChoice = (string) ($state['font_choice'] ?? 'look');
        if ($fontChoice === 'serif') {
            $overrides['font_heading'] = 'lib:cormorant-garamond';
            $overrides['font_body'] = 'lib:work-sans';
        } elseif ($fontChoice === 'sans') {
            $overrides['font_heading'] = 'lib:dm-sans';
            $overrides['font_body'] = 'lib:dm-sans';
        }

        return $overrides;
    }

    /**
     * Applies unsaved onboarding values in memory for this single preview request (administrators only).
     * Nothing is persisted to the database.
     *
     * @return array<string, mixed>|null the applied state, or null if caller is not an administrator
     */
    public static function applyToRequest(App $app): ?array
    {
        if (!$app->auth()->isAdmin()) {
            return null;
        }
        $state = self::state($app);
        $settings = $app->settings();

        if ($state['name'] !== '') {
            $settings->override('site_name', $state['name']);
            $settings->override('company_name', $state['name']);
        }
        if ($state['logo_token'] !== '' && is_file(self::tempLogoPath($app, $state['logo_token'], $state['logo_ext']))) {
            $settings->override('logo', self::logoUrl($app, $state['logo_token']));
        } elseif (!empty($state['logo_removed'])) {
            $settings->override('logo', '');
        }

        $baseExtensions = array_values(array_diff(Extensions::enabled($settings), self::FEATURE_EXTENSIONS));
        $chosenExtensions = array_values(array_filter(array_map(fn (string $f): string => Onboarding::FEATURES[$f][1] ?? '', $state['features'])));
        $previewExtensions = array_values(array_unique([...$baseExtensions, ...$chosenExtensions]));
        $settings->override('extensions', $previewExtensions === [] ? '-' : implode(',', $previewExtensions));

        if (LookFamily::parent($app->db()) === null) {
            $look = Looks::get((string) $state['look']);
            if ($look !== null) {
                Look::tryOn(self::designSystem($state), ['header' => $look['header'], 'footer' => $look['footer']]);
            }
        }

        return $state;
    }

    /**
     * In-memory main navigation items matching the selected onboarding features (in the site language).
     *
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    public static function previewMenu(App $app, array $state): array
    {
        $items = [
            ['text' => t('Home'), 'url' => $app->url(''), 'new_window' => false, 'children' => []],
            ['text' => t('About us'), 'url' => '#preview-about', 'new_window' => false, 'children' => []],
        ];
        foreach ($state['features'] ?? [] as $feature) {
            $label = self::FEATURE_NAV[$feature] ?? '';
            if ($label !== '') {
                $items[] = ['text' => t($label), 'url' => '#preview-' . $feature, 'new_window' => false, 'children' => []];
            }
        }

        return $items;
    }

    /**
     * In-memory Builder home page reflecting topic, features, name and design tokens. Never written to the database.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function previewHomeBuild(array $state, string $siteLanguage): array
    {
        return Language::runWith($siteLanguage, function () use ($state): array {
            $n = Build::fresh(...);
            $s = fn (array $p, array $style): array => ['style' => $style] + $p;
            $z = fn (array $p, string $htmlTag): array => ['tag' => $htmlTag] + $p;
            $topic = (string) ($state['topic'] ?? 'other');
            $headline = isset(self::TOPIC_HEADLINES[$topic]) ? t(self::TOPIC_HEADLINES[$topic]) : ($topic !== '' ? $topic : t('Welcome to our website.'));
            $features = (array) ($state['features'] ?? []);
            $ctaText = in_array('bookings', $features, true) ? t('Book an appointment') : t('Send enquiry');

            $children = [];
            $children[] = $s($n('section', [], [
                $s($z($n('heading', ['text' => $headline]), 'h1'), ['base' => ['font_size' => '5', 'line_length' => '18ch']]),
                $s($n('container', [], [
                    $n('button', ['text' => $ctaText, 'link' => '#preview-cta', 'variant' => 'primary']),
                ]), ['base' => ['display' => 'flex', 'direction' => 'row', 'wrap' => 'wrap', 'gap' => 's', 'margin_top' => 'm']]),
            ]), ['base' => ['padding_y' => '2xl']]);

            $card = fn (string $title): array => $s($n('container', [], [
                $z($n('heading', ['text' => $title]), 'h3'),
                $n('text', ['html' => '<p>' . e(t('Short description of this area.')) . '</p>']),
            ]), ['base' => ['padding_y' => 'l', 'padding_x' => 'l', 'background' => 'background', 'radius' => 'm', 'border' => '1px solid var(--tl-color-line)']]);

            $sectionFor = function (string $feature) use ($n, $s, $z, $card): ?array {
                return match ($feature) {
                    'services' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Services')]), 'h2'),
                        $s($n('grid', [], [$card(t('Service 1')), $card(t('Service 2')), $card(t('Service 3'))]),
                            ['base' => ['display' => 'grid', 'columns' => '3', 'gap' => 'm'], 'mobile' => ['columns' => '1']]),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    'work' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Our work')]), 'h2'),
                        $s($n('grid', [], [$card(t('Project 1')), $card(t('Project 2')), $card(t('Project 3'))]),
                            ['base' => ['display' => 'grid', 'columns' => '3', 'gap' => 'm'], 'mobile' => ['columns' => '1']]),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    'bookings' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Bookings')]), 'h2'),
                        $n('text', ['html' => '<p>' . e(t('Choose a free date and time online.')) . '</p>']),
                        $n('button', ['text' => t('Book an appointment'), 'link' => '#preview-bookings', 'variant' => 'primary']),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    'blog' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('News')]), 'h2'),
                        $s($n('grid', [], [$card(t('Latest update')), $card(t('Behind the scenes'))]),
                            ['base' => ['display' => 'grid', 'columns' => '2', 'gap' => 'm'], 'mobile' => ['columns' => '1']]),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    'contact' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Contact')]), 'h2'),
                        $n('text', ['html' => '<p>' . e(t('Write to us directly using the contact form.')) . '</p>']),
                        $n('button', ['text' => t('Send enquiry'), 'link' => '#preview-contact', 'variant' => 'primary']),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    'newsletter' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Newsletter')]), 'h2'),
                        $n('newsletter_signup', ['button_text' => t('Subscribe')]),
                    ]), ['base' => ['padding_y' => 'xl']]),
                    'members' => $s($n('section', [], [
                        $z($n('heading', ['text' => t('Members')]), 'h2'),
                        $n('text', ['html' => '<p>' . e(t('Protected area for invited members.')) . '</p>']),
                    ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]),
                    default => null,
                };
            };

            $added = 0;
            foreach ($features as $feature) {
                if (($section = $sectionFor((string) $feature)) !== null) {
                    $children[] = $section;
                    $added++;
                }
            }
            if ($added === 0) {
                $children[] = $s($n('section', [], [
                    $z($n('heading', ['text' => t('About us')]), 'h2'),
                    $n('text', ['html' => '<p>' . e(t('Introduce yourself and what you offer.')) . '</p>']),
                ]), ['base' => ['padding_y' => 'xl', 'background' => 'surface']]);
            }

            return Build::sanitize(['v' => Build::VERSION, 'children' => $children])[0];
        });
    }

    private static function siteTempDir(App $app): string
    {
        return TALEA_ROOT . '/' . self::STORAGE_DIR . '/' . sha1(self::siteScope($app));
    }

    private static function tempLogoPath(App $app, string $token, string $ext): string
    {
        return self::siteTempDir($app) . '/' . $token . '.' . $ext;
    }

    private static function pruneExpired(): void
    {
        $root = TALEA_ROOT . '/' . self::STORAGE_DIR;
        if (!is_dir($root)) {
            return;
        }
        $cutoff = time() - self::LOGO_TTL_SECONDS;
        foreach (glob($root . '/*/*') ?: [] as $file) {
            if (is_file($file) && (int) @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
