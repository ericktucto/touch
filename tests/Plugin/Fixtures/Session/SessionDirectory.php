<?php

namespace Touch\Tests\Plugin\Fixtures\Session;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** For the tests with a temporary directory where the SessionServer fixture keeps its sessions, in either store. */
trait SessionDirectory
{
    /** The options of SessionProvider for sessions in the cache of the fixture. */
    private const array CACHE = ['persistence' => ['cache' => ['pool' => 'sessions']]];

    /** @return list<string> the files of the sessions, of PHP or of the cache */
    private static function storedSessions(string $directory): array
    {
        $files = glob("{$directory}/sess_*") ?: [];
        if (is_dir("{$directory}/cache")) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator("{$directory}/cache", FilesystemIterator::SKIP_DOTS),
            );
            foreach ($entries as $entry) {
                $files[] = $entry->getPathname();
            }
        }
        return $files;
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = "{$directory}/{$entry}";
            is_dir($path) ? self::removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
