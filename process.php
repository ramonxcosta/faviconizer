<?php

declare(strict_types=1);

require __DIR__ . '/src/Faviconizer.php';

use Faviconizer\Faviconizer;

header('Content-Type: application/json; charset=utf-8');

/** Path prefix used in the generated <link> tags and in the manifest. */
const ICON_BASE_PATH = '/imgs/icons';
const ZIP_NAME       = 'favicon_package.zip';
const MAX_UPLOAD     = 5 * 1024 * 1024; // 5 MB

/**
 * Ends the request with a JSON error response.
 */
function fail(string $message, int $status = 400): never
{
    http_response_code($status);
    echo json_encode(
        ['success' => false, 'error' => $message],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

/**
 * Clears the previous contents of temp/, keeping dotfiles such as .gitkeep and .htaccess. Creates the folder if it does not exist yet.
 */
function clear_temp(string $dir): void
{
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            fail('Could not create the temp folder.', 500);
        }
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '' || $entry[0] === '.') {
            continue; // keep .gitkeep and .htaccess
        }
        $path = $dir . '/' . $entry;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Basic SVG sanitization: strips scripts, event handlers and javascript: URIs before writing the file into the package.
 */
function sanitize_svg(string $svg): string
{
    $svg = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $svg) ?? $svg;
    $svg = preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $svg) ?? $svg;
    $svg = preg_replace('#(href|xlink:href)\s*=\s*("|\')\s*javascript:[^"\']*\2#i', '$1=$2#$2', $svg) ?? $svg;

    return $svg;
}

/**
 * Decodes a data URL (or plain base64) into bytes.
 */
function decode_data_url(string $dataUrl): string
{
    if (str_contains($dataUrl, ',')) {
        $dataUrl = substr($dataUrl, strpos($dataUrl, ',') + 1);
    }

    $bin = base64_decode($dataUrl, true);
    if ($bin === false) {
        fail('Invalid master PNG.');
    }

    return $bin;
}

/**
 * site.webmanifest contents with placeholder values for the user to edit.
 */
function build_manifest(): string
{
    $manifest = [
        'name'       => 'App Name',
        'short_name' => 'App',
        'icons'      => [
            [
                'src'   => ICON_BASE_PATH . '/android-chrome-192x192.png',
                'sizes' => '192x192',
                'type'  => 'image/png',
            ],
            [
                'src'     => ICON_BASE_PATH . '/android-chrome-512x512.png',
                'sizes'   => '512x512',
                'type'    => 'image/png',
                'purpose' => 'any maskable',
            ],
        ],
        'theme_color'      => '#ffffff',
        'background_color' => '#ffffff',
        'display'          => 'standalone',
    ];

    return json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
}

/**
 * Lists the package files in display order.
 */
function generated_file_list(bool $isSvg): array
{
    $list = [
        'favicon.ico',
        'favicon-48x48.png',
        'apple-touch-icon.png',
        'android-chrome-192x192.png',
        'android-chrome-512x512.png',
        'site.webmanifest',
    ];

    if ($isSvg) {
        array_unshift($list, 'favicon.svg');
    }

    return $list;
}

/**
 * Packs the generated files into a single .zip inside temp/.
 */
function build_zip(string $zipPath, string $dir, bool $isSvg): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail('Could not create the .zip file.', 500);
    }

    foreach (generated_file_list($isSvg) as $name) {
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            $zip->addFile($path, $name);
        }
    }

    $zip->close();
}

/**
 * Builds the HTML snippet ready to paste into <head>. The SVG line is only included when the uploaded image was an SVG.
 */
function build_html_snippet(bool $isSvg): string
{
    $base  = ICON_BASE_PATH;
    $lines = [];

    if ($isSvg) {
        $lines[] = '<!-- Modern browsers (lighter and sharper than a raster icon) -->';
        $lines[] = '<link rel="icon" type="image/svg+xml" href="' . $base . '/favicon.svg">';
        $lines[] = '';
    }

    $lines[] = '<!-- Google Search results (requires a 48px multiple) -->';
    $lines[] = '<link rel="icon" type="image/png" sizes="48x48" href="' . $base . '/favicon-48x48.png">';
    $lines[] = '';
    $lines[] = '<!-- Apple touch icon (iOS home screen and Safari) -->';
    $lines[] = '<link rel="apple-touch-icon" sizes="180x180" href="' . $base . '/apple-touch-icon.png">';
    $lines[] = '';
    $lines[] = '<!-- Fallback for legacy browsers and old systems -->';
    $lines[] = '<link rel="alternate icon" href="' . $base . '/favicon.ico">';
    $lines[] = '';
    $lines[] = '<!-- Android and PWA manifest -->';
    $lines[] = '<link rel="manifest" href="' . $base . '/site.webmanifest">';

    return implode("\n", $lines);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('Method not allowed.', 405);
    }
    if (!extension_loaded('zip')) {
        fail('The PHP Zip extension is required and is not enabled.', 500);
    }

    $type      = $_POST['type'] ?? '';
    $tempDir   = __DIR__ . '/temp';
    $generator = new Faviconizer();

    $isSvg     = false;
    $svgMarkup = null;

    if ($type === 'png') {
        if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            fail('PNG upload failed.');
        }

        $file = $_FILES['image'];
        if ($file['size'] > MAX_UPLOAD) {
            fail('File is larger than the 5 MB limit.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime !== 'image/png') {
            fail("The file must be a PNG (detected: {$mime}).");
        }

        $source = $generator->loadPngFromFile($file['tmp_name']);
    } elseif ($type === 'svg') {
        $isSvg     = true;
        $svgRaw    = $_POST['svg_source'] ?? '';
        $masterPng = $_POST['master_png'] ?? '';

        if ($svgRaw === '' || $masterPng === '') {
            fail('Incomplete SVG data.');
        }
        if (strlen($svgRaw) > MAX_UPLOAD) {
            fail('SVG is larger than the 5 MB limit.');
        }

        $svgMarkup = sanitize_svg($svgRaw);
        $source    = $generator->loadPngFromString(decode_data_url($masterPng));
    } else {
        fail('Invalid upload type.');
    }

    clear_temp($tempDir);

    $generator->writeIco($source, "{$tempDir}/favicon.ico");
    $generator->writePng($source, 48, "{$tempDir}/favicon-48x48.png");
    $generator->writePng($source, 180, "{$tempDir}/apple-touch-icon.png");
    $generator->writePng($source, 192, "{$tempDir}/android-chrome-192x192.png");
    $generator->writePng($source, 512, "{$tempDir}/android-chrome-512x512.png");
    file_put_contents("{$tempDir}/site.webmanifest", build_manifest());

    if ($isSvg) {
        file_put_contents("{$tempDir}/favicon.svg", $svgMarkup);
    }

    build_zip("{$tempDir}/" . ZIP_NAME, $tempDir, $isSvg);

    echo json_encode([
        'success' => true,
        'isSvg'   => $isSvg,
        'zipUrl'  => 'temp/' . ZIP_NAME,
        'html'    => build_html_snippet($isSvg),
        'files'   => generated_file_list($isSvg),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    fail($e->getMessage(), 500);
}
