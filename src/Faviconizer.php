<?php

declare(strict_types=1);

namespace Faviconizer;

use GdImage;
use RuntimeException;

/**
 * Gera os rasters de um conjunto de favicons a partir de uma imagem mestre.
 *
 * A classe opera sempre sobre um GdImage de origem (o "mestre"), que pode vir de um arquivo PNG enviado pelo usuario ou de um PNG gerado no navegador a partir de um SVG, ja que a extensao GD nao le SVG diretamente.
 */
final class Faviconizer
{
    /** Tamanhos embutidos dentro do favicon.ico. */
    private array $icoSizes = [16, 32, 48];

    public function __construct()
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('A extensao GD do PHP e obrigatoria e nao esta habilitada.');
        }
    }

    /**
     * Carrega um arquivo PNG do disco preservando o canal alfa.
     */
    public function loadPngFromFile(string $path): GdImage
    {
        if (!is_file($path)) {
            throw new RuntimeException("Arquivo nao encontrado: {$path}");
        }

        $img = @imagecreatefrompng($path);
        if ($img === false) {
            throw new RuntimeException('Falha ao carregar a imagem PNG.');
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);

        return $img;
    }

    /**
     * Carrega um PNG a partir de uma string binaria (ex.: data URL decodificado).
     */
    public function loadPngFromString(string $data): GdImage
    {
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            throw new RuntimeException('Falha ao decodificar o PNG mestre enviado.');
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);

        return $img;
    }

    /**
     * Escreve um unico PNG quadrado, redimensionado, no caminho informado.
     */
    public function writePng(GdImage $source, int $size, string $outputPath): void
    {
        $canvas = $this->square($source, $size);

        if (!imagepng($canvas, $outputPath)) {
            throw new RuntimeException("Nao foi possivel escrever o arquivo: {$outputPath}");
        }
    }

    /**
     * Monta um .ico multi-resolucao e o escreve no caminho informado.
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
            throw new RuntimeException("Nao foi possivel escrever o arquivo: {$outputPath}");
        }
    }

    /**
     * Redimensiona a origem para um canvas quadrado transparente do tamanho dado.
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
     * Codifica um GdImage em DIB de 32 bits (BGRA) no formato esperado pelo ICO.
     *
     * O ICO usa BITMAPINFOHEADER + XOR mask (pixels BGRA de baixo para cima) + AND mask (transparencia por bit, zerada quando se usa alfa de 32 bits).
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
                $alpha = ($rgba >> 24) & 0x7F; // 0 opaco ... 127 transparente
                $r     = ($rgba >> 16) & 0xFF;
                $g     = ($rgba >> 8) & 0xFF;
                $b     = ($rgba) & 0xFF;

                // Converte alfa de 7 bits (GD) para 8 bits (ICO: 0 transparente, 255 opaco)
                $a = (int) round((127 - $alpha) * 255 / 127);

                $xorMask .= pack('CCCC', $b, $g, $r, $a);
            }
        }

        // AND mask alinhada a 4 bytes por linha. Ignorada com 32 bpp, fica zerada.
        $andRowSize = (int) ceil($width / 8);
        $andRowSize = (int) ceil($andRowSize / 4) * 4;
        $andMask    = str_repeat("\x00", $andRowSize * $height);

        return $header . $xorMask . $andMask;
    }

    /**
     * Monta o arquivo .ico completo a partir dos bitmaps DIB indexados por tamanho.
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
