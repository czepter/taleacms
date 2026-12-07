<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The documents an old page links to (a price list, a brochure) come over into Media with the website import: only files of the old site's
 * own domain – a CDN may serve images, not documents – through Core\ImageDownloader with its rules (public addresses, pinned connection,
 * redirects, size and time limits) and saved by Core\Files (allowed extension, real content). The link on the page then points at Media;
 * a document that cannot be brought over keeps its old address.
 *
 * Video and sound come over the same way (<video>, <audio> and their <source>s, and links to such files): the element then plays the file
 * from Media (the converter makes it a Video element, which plays sound too). One that cannot be brought over is left out – a link loses
 * its address and keeps its text, an element becomes a bracketed placeholder – with a line under "attention"; it is never left pointing at
 * the old host. The limits are those of the image downloader: 15 MB a file.
 */
final class WebImportFiles
{
    public const int PER_PAGE = 10;
    public const int PER_IMPORT = 200;

    /** What counts as a document (a subset of Core\Files::FILE_EXTENSIONS: no archives, fonts, audio or video – those are media). */
    private const array DOCUMENTS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv'];

    /** @var int documents this page may still bring over (one budget for its content and all its widgets: one instance is one page) */
    private int $left = self::PER_PAGE;

    /** @var array<string, string> address => the Media address, for the documents of this page already dealt with */
    private array $moved = [];

    /**
     * @param (\Closure(): bool)|null $mayDownload false = this step has no time left: the page pauses (WebImportPaused) and continues in the next one
     * @param string $oldPath the old address of the page, for the line under "attention" about a document that could not be brought over
     * @param string $language the language of the page's placeholders for media that could not be brought over
     */
    public function __construct(private readonly Db $db, private readonly ImageDownloader $downloader, private readonly int $author, private readonly string $base, private readonly ?\Closure $mayDownload = null, private readonly string $oldPath = '', private readonly string $language = '')
    {
    }

    /**
     * The downloader for documents: the old site's own host only – also for every redirect step (the import's own downloader lets images
     * come from any public host, a CDN may serve images but not documents).
     */
    public static function downloader(string $web): ImageDownloader
    {
        return new ImageDownloader($web);
    }

    /**
     * The addresses of the documents a page links to on the old site's own domain.
     *
     * @return list<string> absolute addresses, in the order of the page
     */
    public static function documentLinks(string $html, string $origin): array
    {
        $domain = ImageDownloader::domainFromUrl($origin);
        $found = [];
        foreach (self::links($html) as $href) {
            $absolute = WebImport::absolute($href, $origin . '/');
            if ($absolute !== '' && ImageDownloader::domainFromUrl($absolute) === $domain && self::isDocument($absolute)) {
                $found[$absolute] = true;
            }
        }

        return array_keys($found);
    }

    /** Does this absolute address name a document (by the extension of its path)? */
    public static function isDocument(string $absolute): bool
    {
        return in_array(self::extension($absolute), self::DOCUMENTS, true);
    }

    /** Does this absolute address name a video or sound file Media accepts (Core\Files::VIDEO_EXTENSIONS, AUDIO_EXTENSIONS)? */
    public static function isMedia(string $absolute): bool
    {
        return in_array(self::extension($absolute), [...Files::VIDEO_EXTENSIONS, ...Files::AUDIO_EXTENSIONS], true);
    }

    /** Is what was downloaded video or sound by its content (the blocklist of Files::saveFile says only what it is not)? Without fileinfo it cannot tell and lets it pass. */
    private static function isPlayable(string $path): bool
    {
        $mime = Files::mime($path);

        return $mime === '' ? !Files::finfoAvailable() : preg_match('#^(video|audio)/|^application/ogg$#', $mime) === 1;
    }

    private static function extension(string $absolute): string
    {
        return strtolower(pathinfo((string) parse_url($absolute, PHP_URL_PATH), PATHINFO_EXTENSION));
    }

    /**
     * The addresses of the video and sound files on the old site's own domain that a piece of HTML plays or links to: the sources of
     * <video> and <audio> elements and the links to such files.
     *
     * @return list<string> absolute addresses, in the order of the page
     */
    public static function mediaAddresses(string $html, string $origin): array
    {
        if (!preg_match('/<(a|video|audio)\b/i', $html)) {
            return [];
        }
        $domain = ImageDownloader::domainFromUrl($origin);
        $found = [];
        Html::transform($html, function (\Dom\HTMLElement $body) use ($origin, $domain, &$found): void {
            foreach ($body->querySelectorAll('a[href], video, audio, video source[src], audio source[src]') as $el) {
                $raw = strtolower($el->localName) === 'a' ? $el->getAttribute('href') : $el->getAttribute('src');
                $absolute = WebImport::absolute(trim((string) $raw), $origin . '/');
                if ($absolute !== '' && ImageDownloader::domainFromUrl($absolute) === $domain && self::isMedia($absolute)) {
                    $found[$absolute] = true;
                }
            }
        });

        return array_keys($found);
    }

    /** @return list<string> */
    private static function links(string $html): array
    {
        if (stripos($html, '<a') === false) {
            return [];
        }
        $hrefs = [];
        Html::transform($html, function (\Dom\HTMLElement $body) use (&$hrefs): void {
            foreach ($body->querySelectorAll('a[href]') as $a) {
                $href = trim((string) $a->getAttribute('href'));
                if (!preg_match('#^(mailto|tel|javascript|data):#i', $href)) {
                    $hrefs[] = $href;
                }
            }
        });

        return $hrefs;
    }

    /**
     * Brings the documents, videos and sound files of one piece of HTML into Media and points the links and players at them (at most
     * PER_PAGE for the whole page – call this for the content and every widget on the same instance – and PER_IMPORT in all).
     *
     * @param array<string, mixed> $state the import state: web (the old site's address), domain, result.files
     * @throws WebImportPaused when this step has no time left for another download
     */
    public function bring(string $html, array &$state): string
    {
        if (!preg_match('/<(a|video|audio)\b/i', $html)) {
            return $html;
        }
        $origin = (string) $state['web'];
        foreach ([...self::documentLinks($html, $origin), ...self::mediaAddresses($html, $origin)] as $address) {
            if (array_key_exists($address, $this->moved)) {
                continue;
            }
            if ($this->left <= 0 || ($state['result']['files'] ?? 0) >= self::PER_IMPORT) {
                continue;
            }
            $this->left--;
            $path = $this->file($address, $state);
            $this->moved[$address] = $path === null ? '' : $this->base . '/' . $path;
            if ($path === null && !self::isMedia($address) && count($state['attention'] ?? []) < 100) {
                // the link keeps its old address; the owner is told, so a price list does not quietly stay on the old site
                $state['attention'][] = ['kind' => 'document', 'path' => $this->oldPath, 'host' => mb_substr(rawurldecode(basename((string) parse_url($address, PHP_URL_PATH))), 0, 80)];
            }
        }

        return $this->rewrite($html, $state);
    }

    /**
     * Without the import of files (the "images" option off) nothing is downloaded, but a video or sound of the old site is still never left
     * pointing at the old host: its link loses the address and keeps its words, its player becomes a placeholder, each with a line under
     * "attention". A document keeps its old address, as when it cannot be brought over.
     *
     * @param array<string, mixed> $state
     */
    public function leaveOut(string $html, array &$state): string
    {
        return preg_match('/<(a|video|audio)\b/i', $html) ? $this->rewrite($html, $state) : $html;
    }

    /**
     * Points the links and players of a piece of HTML at the files brought over (and only at those): the rest of the old site's video and
     * sound is left out.
     *
     * @param array<string, mixed> $state
     */
    private function rewrite(string $html, array &$state): string
    {
        $origin = (string) $state['web'];
        $changed = false;
        $output = Html::transform($html, function (\Dom\HTMLElement $body, \Dom\HTMLDocument $doc) use ($origin, &$state, &$changed): void {
            $inMedia = fn (string $raw): string => $this->moved[WebImport::absolute(trim($raw), $origin . '/')] ?? '';
            foreach (iterator_to_array($body->querySelectorAll('a[href]')) as $a) {
                $absolute = WebImport::absolute(trim((string) $a->getAttribute('href')), $origin . '/');
                if (($this->moved[$absolute] ?? '') !== '') {
                    $a->setAttribute('href', $this->moved[$absolute]);
                    $changed = true;
                } elseif (self::isMedia($absolute) && ImageDownloader::domainFromUrl($absolute) === ImageDownloader::domainFromUrl($origin)) {
                    // a link to a video or sound file that could not be brought over keeps its words but not the old address
                    $this->note($state, in_array(self::extension($absolute), Files::AUDIO_EXTENSIONS, true) ? 'audio_file' : 'video_file');
                    $a->replaceWith(...iterator_to_array($a->childNodes));
                    $changed = true;
                }
            }
            foreach (iterator_to_array($body->querySelectorAll('video, audio')) as $player) {
                $sources = array_filter([(string) $player->getAttribute('src'), ...array_map(fn (\Dom\Element $source): string => (string) $source->getAttribute('src'), iterator_to_array($player->querySelectorAll('source[src]')))]);
                $local = '';
                foreach ($sources as $source) {
                    if (($local = $inMedia($source)) !== '') {
                        break;
                    }
                }
                if ($local === '') {
                    $kind = strtolower($player->localName) === 'audio' ? 'audio_file' : 'video_file';
                    $this->note($state, $kind);
                    $placeholder = $doc->createElement('p');
                    $placeholder->textContent = WebImportWidgets::placeholder($kind, '', $this->language);
                    $player->replaceWith($placeholder);
                    $changed = true;
                    continue;
                }
                foreach (iterator_to_array($player->childNodes) as $child) {
                    $player->removeChild($child);
                }
                foreach (iterator_to_array($player->attributes) as $attribute) {
                    if (!in_array($attribute->name, ['title'], true)) {
                        $player->removeAttribute($attribute->name);
                    }
                }
                $player->setAttribute('src', $local);
                $changed = true;
            }
        });

        return $changed ? $output : $html;
    }

    /** @param array<string, mixed> $state */
    private function note(array &$state, string $kind): void
    {
        if (count($state['attention'] ?? []) < 100) {
            $state['attention'][] = ['kind' => $kind, 'path' => $this->oldPath, 'host' => ''];
        }
    }

    /**
     * One document into Media (a document brought over before is reused); null when it cannot be.
     *
     * @param array<string, mixed> $state
     */
    private function file(string $address, array &$state): ?string
    {
        $source = 'web:' . mb_substr((string) $state['domain'], 0, 36);
        $key = sha1($address);
        $known = $this->db->value("SELECT local_id FROM {import_map} WHERE source = ? AND type = 'file' AND source_id = ?", [$source, $key]);
        if ($known !== null) {
            if ((int) $known === 0) {
                return null;
            }
            $path = $this->db->value('SELECT image_path FROM {media} WHERE media_id = ?', [(int) $known]);
            if (is_string($path) && $path !== '') {
                return $path;
            }
            // the Media entry was deleted since: the document is brought over again (never a link to the site root)
        }
        if ($this->mayDownload !== null && !($this->mayDownload)()) {
            throw new WebImportPaused();
        }
        $temporary = WpFile::folder() . '/web-file-' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            file_put_contents($temporary, $this->downloader->download($address, false));
            if (self::isMedia($address) && !self::isPlayable($temporary)) {
                throw new \RuntimeException('The file is no video or sound.'); // a ZIP or a text file named .mp4 gets no player
            }
            $saved = Files::saveFile($temporary, rawurldecode(basename((string) parse_url($address, PHP_URL_PATH))));
            $id = $this->db->insert('media', $saved + ['owner_id' => $this->author, 'created_at' => date('Y-m-d H:i:s')]);
            $this->map($source, $key, $id);
            $state['result']['files'] = (int) ($state['result']['files'] ?? 0) + 1;

            return $saved['image_path'];
        } catch (\RuntimeException) {
            $this->map($source, $key, 0);

            return null;
        } finally {
            @unlink($temporary);
        }
    }

    private function map(string $source, string $key, int $id): void
    {
        $this->db->upsert('import_map', ['source' => $source, 'type' => 'file', 'source_id' => $key, 'local_id' => $id], ['source', 'type', 'source_id']);
    }
}
