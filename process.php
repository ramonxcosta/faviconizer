<?php

declare(strict_types=1);

require __DIR__ . '/src/Faviconizer.php';

use Faviconizer\Faviconizer;

header('Content-Type: application/json; charset=utf-8');

/** Prefixo de caminho usado nos <link> gerados e no manifest. */
const ICON_BASE_PATH = '/imgs/icons';
const ZIP_NAME       = 'favicon_package.zip';
const MAX_UPLOAD     = 5 * 1024 * 1024; // 5 MB

/**
 * Encerra a requisicao com uma resposta JSON de erro.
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
 * Limpa o conteudo anterior de temp/, preservando dotfiles como .gitkeep e .htaccess. Cria a pasta se ela ainda nao existir.
 */
function clear_temp(string $dir): void
{
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            fail('Nao foi possivel criar a pasta temp.', 500);
        }
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '' || $entry[0] === '.') {
            continue; // preserva .gitkeep e .htaccess
        }
        $path = $dir . '/' . $entry;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Sanitizacao basica de SVG: remove scripts, handlers de evento e URIs javascript: antes de gravar o arquivo no pacote.
 */
function sanitize_svg(string $svg): string
{
    $svg = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $svg) ?? $svg;
    $svg = preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $svg) ?? $svg;
    $svg = preg_replace('#(href|xlink:href)\s*=\s*("|\')\s*javascript:[^"\']*\2#i', '$1=$2#$2', $svg) ?? $svg;

    return $svg;
}

/**
 * Decodifica um data URL (ou base64 puro) em bytes.
 */
function decode_data_url(string $dataUrl): string
{
    if (str_contains($dataUrl, ',')) {
        $dataUrl = substr($dataUrl, strpos($dataUrl, ',') + 1);
    }

    $bin = base64_decode($dataUrl, true);
    if ($bin === false) {
        fail('PNG mestre invalido.');
    }

    return $bin;
}

/**
 * Conteudo do site.webmanifest com valores placeholder para o usuario editar.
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
 * Lista, na ordem de exibicao, os arquivos que compoem o pacote.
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
 * Compacta os arquivos gerados em um unico .zip dentro de temp/.
 */
function build_zip(string $zipPath, string $dir, bool $isSvg): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail('Nao foi possivel criar o arquivo .zip.', 500);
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
 * Monta o trecho HTML pronto para colar no <head>. A linha do SVG so entra quando a imagem enviada foi um SVG.
 */
function build_html_snippet(bool $isSvg): string
{
    $base  = ICON_BASE_PATH;
    $lines = [];

    if ($isSvg) {
        $lines[] = '<!-- O Padrao Moderno (mais leve e nitido para navegadores modernos) -->';
        $lines[] = '<link rel="icon" type="image/svg+xml" href="' . $base . '/favicon.svg">';
        $lines[] = '';
    }

    $lines[] = '<!-- A Exigencia do Google para SERP (multiplo de 48px) -->';
    $lines[] = '<link rel="icon" type="image/png" sizes="48x48" href="' . $base . '/favicon-48x48.png">';
    $lines[] = '';
    $lines[] = '<!-- Apple Touch Icon (para iOS e favoritos do Safari) -->';
    $lines[] = '<link rel="apple-touch-icon" sizes="180x180" href="' . $base . '/apple-touch-icon.png">';
    $lines[] = '';
    $lines[] = '<!-- Fallback (para navegadores legados e sistemas antigos) -->';
    $lines[] = '<link rel="alternate icon" href="' . $base . '/favicon.ico">';
    $lines[] = '';
    $lines[] = '<!-- Android / Progressive Web App (Manifesto) -->';
    $lines[] = '<link rel="manifest" href="' . $base . '/site.webmanifest">';

    return implode("\n", $lines);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail('Metodo nao permitido.', 405);
    }
    if (!extension_loaded('zip')) {
        fail('A extensao Zip do PHP e obrigatoria e nao esta habilitada.', 500);
    }

    $type      = $_POST['type'] ?? '';
    $tempDir   = __DIR__ . '/temp';
    $generator = new Faviconizer();

    $isSvg     = false;
    $svgMarkup = null;

    if ($type === 'png') {
        if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            fail('Falha no upload do PNG.');
        }

        $file = $_FILES['image'];
        if ($file['size'] > MAX_UPLOAD) {
            fail('Arquivo maior que o limite de 5 MB.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime !== 'image/png') {
            fail("O arquivo deve ser PNG (detectado: {$mime}).");
        }

        $source = $generator->loadPngFromFile($file['tmp_name']);
    } elseif ($type === 'svg') {
        $isSvg     = true;
        $svgRaw    = $_POST['svg_source'] ?? '';
        $masterPng = $_POST['master_png'] ?? '';

        if ($svgRaw === '' || $masterPng === '') {
            fail('Dados do SVG incompletos.');
        }
        if (strlen($svgRaw) > MAX_UPLOAD) {
            fail('SVG maior que o limite de 5 MB.');
        }

        $svgMarkup = sanitize_svg($svgRaw);
        $source    = $generator->loadPngFromString(decode_data_url($masterPng));
    } else {
        fail('Tipo de envio invalido.');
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
