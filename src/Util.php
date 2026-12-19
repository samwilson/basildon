<?php

declare(strict_types=1);

namespace Samwilson\Basildon;

use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;

use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_replace;
use function rmdir;
use function substr;
use function unlink;

final class Util
{
    public static function mkdir(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    /**
     * Delete a directory and all of its contents.
     *
     * @link https://stackoverflow.com/a/7288067/99667
     *
     * @param string $dir The directory to remove.
     */
    public static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $rdi = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        $rii = new RecursiveIteratorIterator($rdi, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($rii as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
    }

    /**
     * Convert XML into an array structure suitable for use in Twig.
     *
     * @param string $xml The XML input.
     *
     * @return mixed[]
     */
    public static function xmlToArray(string $xml): array
    {
        $json = json_encode((array) new SimpleXMLElement($xml));
        if ($json === false) {
            throw new Exception('Unable to encode JSON based on XML: ' . substr($xml, 0, 300));
        }
        // Change the '@attributes' key to have an underscore, for easier use in Twig.
        $newJson = preg_replace('/"@attributes":/', '"_attributes":', $json);

        return json_decode($newJson, true);
    }
}
