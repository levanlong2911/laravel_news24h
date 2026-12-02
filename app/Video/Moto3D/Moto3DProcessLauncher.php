<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Starts `php artisan <command>` as a hidden background process that outlives the HTTP request which starts it, and returns at
 * once. Windows: `start "" /B` through popen (a web SAPI runs it without a console window); Linux: nohup (setsid when present),
 * its output appended to a log file and stdin from /dev/null. It never waits for the process and never kills anything.
 */
class Moto3DProcessLauncher
{
    /**
     * @param  list<string>  $arguments  the artisan command and its arguments
     * @param  string  $logFile  where the output of the process goes
     * @return bool whether the start command ran; the process itself reports through its render row
     */
    public function launch(array $arguments, string $logFile): bool
    {
        File::ensureDirectoryExists(dirname($logFile));
        $command = self::command(self::phpBinary(), base_path('artisan'), $arguments, $logFile, PHP_OS_FAMILY === 'Windows');

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $handle = popen($command, 'r');

                if ($handle === false) {
                    return false;
                }

                pclose($handle);

                return true;
            }

            exec($command, $output, $status);

            return $status === 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $arguments
     * @return string the shell command that starts php artisan with these arguments detached from the caller, output to $logFile
     */
    public static function command(string $php, string $artisan, array $arguments, string $logFile, bool $windows): string
    {
        if ($windows) {
            $quote = static fn (string $value): string => '"'.str_replace('"', '', $value).'"';

            return 'start "" /B '.$quote($php).' '.$quote($artisan).' '.implode(' ', array_map($quote, $arguments)).' >> '.$quote($logFile).' 2>&1 < NUL';
        }

        return (is_file('/usr/bin/setsid') ? 'setsid ' : '').'nohup '.escapeshellarg($php).' '.escapeshellarg($artisan).' '.implode(' ', array_map('escapeshellarg', $arguments)).' >> '.escapeshellarg($logFile).' 2>&1 < /dev/null &';
    }

    /**
     * @return string the PHP command line binary: VIDEO_3D_PHP_BIN, else this binary when it is the CLI, else php beside the loaded php.ini (XAMPP), else php on PATH
     */
    public static function phpBinary(): string
    {
        $configured = trim((string) config('video.moto3d.php_bin'));

        if ($configured !== '') {
            return $configured;
        }

        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            return PHP_BINARY;
        }

        $name = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
        $ini = php_ini_loaded_file();

        foreach ([$ini === false ? null : dirname($ini), PHP_BINDIR] as $directory) {
            if ($directory !== null && is_file($directory.DIRECTORY_SEPARATOR.$name)) {
                return $directory.DIRECTORY_SEPARATOR.$name;
            }
        }

        return 'php';
    }
}
