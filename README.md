# Faviconizer

A site with solid technical SEO needs a handful of icon tags, and that is exactly what this tool generates!

A small PHP tool that generates favicons and a `site.webmanifest`. You upload a PNG or SVG and get back a .zip with the icons, the `site.webmanifest` and the HTML ready to paste into your site's `<head>`.

**Example of the generated HTML:**

```html
<!-- Google Search results (requires a 48px multiple) -->
<link rel="icon" type="image/png" sizes="48x48" href="/imgs/icons/favicon-48x48.png">

<!-- Apple touch icon (iOS home screen and Safari) -->
<link rel="apple-touch-icon" sizes="180x180" href="/imgs/icons/apple-touch-icon.png">

<!-- Fallback for legacy browsers and old systems -->
<link rel="alternate icon" href="/imgs/icons/favicon.ico">

<!-- Android and PWA manifest -->
<link rel="manifest" href="/imgs/icons/site.webmanifest">
```

## Generated files

For any upload:

- `favicon.ico` (multi-resolution: 16, 32 and 48)
- `favicon-48x48.png`
- `apple-touch-icon.png` (180x180)
- `android-chrome-192x192.png`
- `android-chrome-512x512.png`
- `site.webmanifest`

Only when the upload is an SVG:

- `favicon.svg` (the original file, sanitized)

The `<link rel="icon" type="image/svg+xml" ...>` line shows up in the result only when you upload an SVG.

## Requirements

- PHP 8.1 or later
- GD extension enabled
- Zip extension enabled
- Fileinfo extension enabled
- A modern browser (SVG rasterization happens in the browser)

Imagick is not required. Since the GD extension does not read SVG, the browser itself rasterizes the SVG into a 512x512 master PNG before the upload. This avoids extra dependencies on the server.

## Structure

```
faviconizer/
  index.html             upload interface and result display
  process.php            receives the upload, generates the files and the zip
  src/
    Faviconizer.php      class that generates the PNGs and the .ico
  assets/
    app.css              interface styles
    app.js               SVG rasterization, upload and display
  temp/                  runtime output (not under version control)
```

## How to use

1. Put the project on a server with PHP (Apache, Nginx/Caddy + PHP-FPM, XAMPP, etc.).
2. Open `index.html` through the server (for example, `http://localhost/faviconizer/`).
3. Upload a PNG or SVG and click "Generate icons".
4. Download the `.zip` package and copy the HTML shown on screen.

The files live in the `temp/` folder. On each new run, everything left in `temp/` is deleted before the new files are created. The zip and the last result stay there until the next run.

## How the icon path is set

The HTML `href` values and the `site.webmanifest` paths use the `/imgs/icons` prefix. To change it, edit the `ICON_BASE_PATH` constant at the top of `process.php`.

## Manifest

The `site.webmanifest` ships with sample values (`name`, `short_name`, `theme_color` and `background_color`). Adjust those fields for your site after downloading the package, or change the `build_manifest` function in `process.php`.

## Notes

- The `temp/` folder uses a single file set that is wiped on each run. For personal or local use this works fine. On a public server with several users at once, one run can erase another's result. In that case it is worth switching to per-session subfolders with periodic cleanup.
- Uploads are capped at 5 MB by the `MAX_UPLOAD` constant.
- The SVG goes through basic sanitization (removing `script`, `on*` handlers and `javascript:` URIs) before being saved.

## License

MIT. See the `LICENSE` file.
