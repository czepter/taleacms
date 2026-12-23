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
        $zip = new \ZipArchive();
        $path = self::path((string) $state['file'], $this->folder);
        if ($path === null || $zip->open($path, \ZipArchive::RDONLY) !== true) {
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

    /** One file of the archive into media/; false = it could not be saved or is not what its name says. */
    private function copyMedia(\ZipArchive $zip, string $name, string $target, string $file): bool
    {
        $full = TALEA_ROOT . '/' . $target;
        if (!is_dir(dirname($full)) && !@mkdir(dirname($full), 0775, true)) {
            return false;
        }
        if (str_ends_with(strtolower($target), '.svg')) {
            $content = Svg::sanitize((string) $zip->getFromName($name)); // an SVG is cleaned like an uploaded one

            return $content !== null && file_put_contents($full, $content) !== false;
        }
        // streamed into the working folder: a video or a large PDF does not have to fit in memory, and the file reaches
        // media/ only once its content is what the extension says
        $temporary = self::workFolder($file, $this->folder) . '/media-' . bin2hex(random_bytes(6)) . '.tmp';
        $in = $zip->getStream($name);
        $out = $in === false ? false : @fopen($temporary, 'wb');
        try {
            $ok = $in !== false && $out !== false && stream_copy_to_stream($in, $out) !== false;
            foreach ([$in, $out] as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            return $ok && ArchiveMedia::contentMatches($temporary, $target) && @rename($temporary, $full);
        } finally {
            @unlink($temporary);
        }
    }
}
