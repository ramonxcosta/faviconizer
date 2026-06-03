<?php

declare(strict_types=1);

namespace Faviconizer;

use GdImage;
use RuntimeException;

/**
 * Generates the rasters for a set of favicons from a master image.
 *
 * The class always works on a source GdImage (the "master"), which can come from a PNG uploaded by the user or from a PNG generated in the browser from an SVG, since the GD extension does not read SVG directly.
 */
final class Faviconizer
{
    /** Sizes embedded inside the favicon.ico. */
    private array $icoSizes = [16, 32, 48];

    public function __construct()
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('The PHP GD extension is required and is not enabled.');
        }
    }

    /**
     * Loads a PNG file from disk, preserving the alpha channel.
     */
    public function loadPngFromFile(string $path): GdImage
    {
        if (!is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }

        $img = @imagecreatefrompng($path);
        if ($img === false) {
            throw new RuntimeException('Failed to load the PNG image.');
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);

        return $img;
    }

    /**
     * Loads a PNG from a binary string (for example, a decoded data URL).
     */
    public function loadPngFromString(string $data): GdImage
    {
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            throw new RuntimeException('Failed to decode the uploaded master PNG.');
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);

        return $img;
    }

    /**
     * Writes a single resized, square PNG to the given path.
     */
    public function writePng(GdImage $source, int $size, string $outputPath): void
    {
        $canvas = $this->square($source, $size);

        if (!imagepng($canvas, $outputPath)) {
            throw new RuntimeException("Could not write the file: {$outputPath}");
        }
    }

    /**
     * Builds a multi-resolution .ico and writes it to the given path.
     */
    public function writeIco(GdImage $source, string $outputPath): void
    {
        $bitmaps = [];
        foreach ($this->icoSizes as $size) {
            $canvas        = $this->square($source, $size);
            $bitmaps[$size] = $this->encodeDib($canvas, $size);
        }

        $ico = $this->buildIcoFile($bitmaps);

        if (file_put_contents($outputPath, $ico) === false) {
            throw new RuntimeException("Could not write the file: {$outputPath}");
        }
    }

    /**
     * Resizes the source onto a transparent square canvas of the given size.
     */
    private function square(GdImage $source, int $size): GdImage
    {
        $canvas = imagecreatetruecolor($size, $size);

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $size, $size, $transparent);
        imagealphablending($canvas, true);

        imagecopyresampled(
            $canvas,
            $source,
            0, 0, 0, 0,
            $size, $size,
            imagesx($source), imagesy($source)
        );

        return $canvas;
    }

    /**
     * Encodes a GdImage into a 32-bit (BGRA) DIB in the format the ICO expects.
     *
     * The ICO uses a BITMAPINFOHEADER plus an XOR mask (BGRA pixels, bottom to top) plus an AND mask (per-bit transparency, left zeroed when 32-bit alpha is used).
     */
    private function encodeDib(GdImage $img, int $size): string
    {
        $width  = $size;
        $height = $size;

        $header = pack(
            'VVVvvVVVVVV',
            40,          // biSize
            $width,      // biWidth
            $height * 2, // biHeight (XOR + AND)
            1,           // biPlanes
            32,          // biBitCount
            0,           // biCompression (BI_RGB)
            0,           // biSizeImage
            0,           // biXPelsPerMeter
            0,           // biYPelsPerMeter
            0,           // biClrUsed
            0            // biClrImportant
        );

        $xorMask = '';
        for ($y = $height - 1; $y >= 0; $y--) {
            for ($x = 0; $x < $width; $x++) {
                $rgba  = imagecolorat($img, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F; // 0 opaque ... 127 transparent
                $r     = ($rgba >> 16) & 0xFF;
                $g     = ($rgba >> 8) & 0xFF;
                $b     = ($rgba) & 0xFF;

                // Convert 7-bit alpha (GD) to 8-bit (ICO: 0 transparent, 255 opaque)
                $a = (int) round((127 - $alpha) * 255 / 127);

                $xorMask .= pack('CCCC', $b, $g, $r, $a);
            }
        }

        // AND mask aligned to 4 bytes per row. Ignored at 32 bpp, so it stays zeroed.
        $andRowSize = (int) ceil($width / 8);
        $andRowSize = (int) ceil($andRowSize / 4) * 4;
        $andMask    = str_repeat("\x00", $andRowSize * $height);

        return $header . $xorMask . $andMask;
    }

    /**
     * Builds the complete .ico file from the DIB bitmaps indexed by size.
     */
    private function buildIcoFile(array $bitmaps): string
    {
        $count = count($bitmaps);

        $iconDir = pack('vvv', 0, 1, $count);

        $dataOffset = 6 + ($count * 16);
        $dirEntries = '';
        $imageData  = '';

        foreach ($bitmaps as $size => $bitmap) {
            $length   = strlen($bitmap);
            $byteSize = ($size >= 256) ? 0 : $size;

            $dirEntries .= pack(
                'CCCCvvVV',
                $byteSize,   // bWidth
                $byteSize,   // bHeight
                0,           // bColorCount
                0,           // bReserved
                1,           // wPlanes
                32,          // wBitCount
                $length,     // dwBytesInRes
                $dataOffset  // dwImageOffset
            );

            $imageData  .= $bitmap;
            $dataOffset += $length;
        }

        return $iconDir . $dirEntries . $imageData;
    }
}
