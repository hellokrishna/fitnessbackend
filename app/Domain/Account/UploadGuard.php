<?php

namespace App\Domain\Account;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Content-based upload checks and the optional ClamAV scan. */
class UploadGuard
{
    private const BLOCKED_MIMES = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/x-php', 'text/x-php', 'application/x-httpd-php',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-sharedlib',
        'application/x-sh', 'text/x-shellscript', 'application/javascript', 'text/javascript', 'application/java-archive',
    ];

    private const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'exe', 'dll', 'bat', 'cmd', 'com', 'ps1', 'sh', 'js', 'mjs', 'html', 'htm', 'xhtml', 'svg', 'msi', 'jar', 'vbs', 'scr'];

    public static function reject(string $message, string $field = 'file'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** Applies to every upload in the app. */
    public static function screen(UploadedFile $file, string $field = 'file'): void
    {
        if (! $file->isValid()) {
            return; // the endpoint's own validation reports this
        }
        if (in_array($file->getMimeType(), self::BLOCKED_MIMES, true)
            || in_array(strtolower($file->getClientOriginalExtension()), self::BLOCKED_EXTENSIONS, true)) {
            self::reject('This type of file is not allowed.', $field);
        }
        self::scan($file->getRealPath(), $field);
    }

    public static function scan(string $path, string $field = 'file'): void
    {
        $host = config('uploads.clamav_host');
        if (! $host) {
            return;
        }
        $socket = @fsockopen($host, config('uploads.clamav_port'), $errno, $error, 5);
        abort_unless($socket, 503, 'Uploads are temporarily unavailable because the file scanner cannot be reached.');
        try {
            stream_set_timeout($socket, 30);
            fwrite($socket, "zINSTREAM\0");
            $handle = fopen($path, 'rb');
            while (! feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk !== '' && $chunk !== false) {
                    fwrite($socket, pack('N', strlen($chunk)).$chunk);
                }
            }
            fclose($handle);
            fwrite($socket, pack('N', 0));
            $answer = trim((string) stream_get_contents($socket), "\0\r\n ");
        } finally {
            fclose($socket);
        }
        if (str_ends_with($answer, 'FOUND')) {
            self::reject('This file was rejected by the malware scanner.', $field);
        }
        abort_unless(str_ends_with($answer, 'OK'), 503, 'The file scanner could not check this file. Try again later.');
    }
}
