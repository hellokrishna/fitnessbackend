<?php

namespace App\Domain\Account;

class Photo
{
    /** Re-encoding drops location and camera metadata along with anything hidden in the file. */
    public static function jpeg(string $path, int $maxSide = 1200): string
    {
        [$width, $height] = @getimagesize($path) ?: [0, 0];
        abort_unless($width > 0 && $height > 0 && $width * $height <= 40_000_000, 422, 'That photo could not be read or is too large.');
        $image = @imagecreatefromstring(file_get_contents($path));
        abort_unless($image, 422, 'That photo could not be read.');
        // Phone cameras store rotation as a tag, which is lost on re-encoding.
        $turn = function_exists('exif_read_data') ? [3 => 180, 6 => -90, 8 => 90][@exif_read_data($path)['Orientation'] ?? 0] ?? 0 : 0;
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxSide / max($width, $height));
        $canvas = imagecreatetruecolor((int) round($width * $scale), (int) round($height * $scale));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);
        ob_start();
        imagejpeg($canvas, null, 85);

        return ob_get_clean();
    }
}
