<?php

namespace App\Support;

use GdImage;
use InvalidArgumentException;

/**
 * Vuelve a codificar fotos subidas desde las apps. Al pasar por GD no queda
 * ningún metadato de la foto original (por ejemplo, la ubicación del EXIF).
 */
class JpegImage
{
    /** Recorta el cuadrado del centro y lo achica a [$size] px como máximo. */
    public static function square(string $bytes, int $size, int $quality = 85): string
    {
        $source = self::open($bytes);
        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $target = min($size, $side);

        $canvas = self::canvas($target, $target);
        imagecopyresampled($canvas, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $target, $target, $side, $side);

        return self::encode($source, $canvas, $quality);
    }

    /** La foto entera, con el lado más largo en [$maxSide] px como máximo. */
    public static function fit(string $bytes, int $maxSide, int $quality = 88): string
    {
        $source = self::open($bytes);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = self::canvas($targetWidth, $targetHeight);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return self::encode($source, $canvas, $quality);
    }

    private static function open(string $bytes): GdImage
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new InvalidArgumentException('La imagen no se pudo leer');
        }

        return $image;
    }

    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));

        return $canvas;
    }

    private static function encode(GdImage $source, GdImage $canvas, int $quality): string
    {
        ob_start();
        imagejpeg($canvas, null, $quality);
        $jpeg = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($canvas);

        return $jpeg;
    }
}
