<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The media step of a Talea import (Core\SiteImport uses it): the files of the archive into media/, in batches.
 *
 * @phpstan-ignore trait.unused
 */
trait SiteImportMedia
{
    /**
     * Files from the archive into media/, in batches. Only images and the attachment types Media accepts, only inside
     * media/, never PHP or hidden files; an SVG is cleaned like an uploaded one.
     *
     * @param array<string, mixed> $state
     */
    public function importMedia(array &$state): void
    {
        $this->bind($state);
        $path = self::path((string) $state['file'], $this->folder);
        $zip = $path === null ? null : ArchiveLimits::open($path);
        if ($zip === null) {
            throw new \RuntimeException('The file does not exist.');
        }
        $start = microtime(true);
        $done = 0;
        $total = $zip->numFiles;
        try {
            // the position moves only once a file is dealt with and counted: an error leaves it to be done again
            while ($state['media_position'] < $total && $done < self::MEDIA_BATCH && microtime(true) - $start < self::SECONDS) {
                $name = (string) $zip->getNameIndex((int) $state['media_position']);
                $target = ArchiveMedia::target($zip, $name);
                if ($target === null) {
                    $state['media_position']++;
                    continue;
                }
                $this->mediaMap ??= $this->siteMode() ? (array) json_decode((string) @file_get_contents(self::workFolder($this->stateFileName, $this->folder) . '/media-map.json'), true) : [];
                $target = $this->mediaMap[$target] ?? $target; // a site import: into the owner's folder, under a name that is free
                $done++;
                if ($this->copyMedia($zip, $name, $target, (string) $state['file'])) {
                    $state['media']['saved']++;
                } else {
                    $state['media']['skipped']++;
                    if (count($state['errors']) < 20) {
                        $state['errors'][] = $target;
                    }
                }
                $state['media_position']++;
            }
        } finally {
            $zip->close();
        }
        if ($state['media_position'] >= $total) {
            $this->finish();
            $state['phase'] = 'done';
        }
    }

    /**
     * A site import: the files go into the owner's media folder, next to what the owner's other sites keep there. Writes media-map.json
     * (archive path => path in the folder) and returns what the content has to follow: archive name => the name it is saved under.
     *
     * @param array<string, mixed> $state
     * @param array<string, string> $entries archive name => ArchiveMedia::target()
     * @return array<string, string>
     */
    private static function placeInOwnerFolder(Db $owner, array $state, array $entries, string $work): array
    {
        $known = null; // every media path of the owner, read once: asking the table per file scans the unindexed thumb_path each time
        $mediaMap = ArchiveMedia::intoFolder(array_values(array_unique($entries)), (string) $state['media_dir'], static function (string $p) use ($owner, &$known): bool {
            $known ??= array_flip(array_merge(...array_map(static fn (array $r): array => [(string) $r['image_path'], (string) $r['thumb_path']], $owner->all('SELECT image_path, thumb_path FROM {media}')))); // ponytail: all paths in memory (~100 bytes a row), chunk by folder if an owner has millions
            return is_file(TALEA_ROOT . '/' . $p) || isset($known[$p]);
        }, substr(sha1((string) ($state['site_prefix'] ?? '') . '|' . $state['file']), 0, 6));
        $renamed = []; // the content follows by name, also the archive's own spelling of an upper-case extension
        foreach ($entries as $name => $target) {
            if ($mediaMap[$target] !== $name) {
                $renamed[$name] = $mediaMap[$target];
            }
        }
        file_put_contents($work . '/media-map.json', (string) json_encode($mediaMap === [] ? new \stdClass() : $mediaMap, JSON_UNESCAPED_SLASHES));

        return $renamed;
    }

    /** One file of the archive into media/; false = it could not be saved, is over the limits or is not what its name says. */
    private function copyMedia(\ZipArchive $zip, string $name, string $target, string $file): bool
    {
        $full = TALEA_ROOT . '/' . $target;
        if (!is_dir(dirname($full)) && !@mkdir(dirname($full), 0775, true)) {
            return false;
        }
        // streamed into the working folder, never more than the archive says it holds (ArchiveLimits): a video or a large PDF does not
        // have to fit in memory, and the file reaches media/ only once its content is what the extension says
        $temporary = self::workFolder($file, $this->folder) . '/media-' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if (str_ends_with(strtolower($target), '.svg')) {
                $content = Svg::sanitize(ArchiveLimits::readEntry($zip, $name, ArchiveLimits::get('svg'))); // an SVG is cleaned like an uploaded one

                return $content !== null && file_put_contents($full, $content) !== false;
            }
            ArchiveLimits::copyEntry($zip, $name, $temporary, ArchiveLimits::get('file'));

            return ArchiveMedia::contentMatches($temporary, $target) && @rename($temporary, $full);
        } catch (\RuntimeException) {
            return false; // too large, not the size it says, no room: this file is skipped and reported, the others go on
        } finally {
            @unlink($temporary);
        }
    }
}
