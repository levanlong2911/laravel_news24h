<?php

declare(strict_types=1);

/**
 * Released 3D library files are immutable: a revision pins them by hash and output recompilation reads them back by that
 * hash. A build script writes a release only when the file is new or already holds exactly these bytes; any change must
 * be released under a new version.
 *
 * @throws RuntimeException when the release exists with other content
 */
function moto3d_write_release(string $path, string $content): void
{
    if (is_file($path)) {
        $existing = str_replace("\r\n", "\n", (string) file_get_contents($path));
        if ($existing === $content) {
            return;
        }
        throw new RuntimeException(basename($path).' is already released with other content (sha256:'.hash('sha256', $existing).'); release the change under a new version instead of rewriting it.');
    }
    file_put_contents($path, $content);
}
