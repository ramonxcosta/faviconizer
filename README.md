# Faviconizer

Para um site com SEO técnico bem feito, algumas tags de ícones são essenciais, e é isso que essa ferramenta gera!

Ferramenta simples, construída em PHP, que gera favicons e `site.webmanifest`. Você envia um PNG ou SVG e recebe um pacote .zip com os ícones, o `site.webmanifest` e o trecho de HTML pronto para colar no `<head>` do site.

**Exemplo de HTML gerado:**

```html
<!-- A Exigencia do Google para SERP (multiplo de 48px) -->
<link rel="icon" type="image/png" sizes="48x48" href="/imgs/icons/favicon-48x48.png">

<!-- Apple Touch Icon (para iOS e favoritos do Safari) -->
<link rel="apple-touch-icon" sizes="180x180" href="/imgs/icons/apple-touch-icon.png">

<!-- Fallback (para navegadores legados e sistemas antigos) -->
<link rel="alternate icon" href="/imgs/icons/favicon.ico">

<!-- Android / Progressive Web App (Manifesto) -->
<link rel="manifest" href="/imgs/icons/site.webmanifest">
```

## Arquivos gerados

Para qualquer envio:

- `favicon.ico` (multi-resolução: 16, 32 e 48)
- `favicon-48x48.png`
- `apple-touch-icon.png` (180x180)
- `android-chrome-192x192.png`
- `android-chrome-512x512.png`
- `site.webmanifest`

Apenas quando o envio for um SVG:

- `favicon.svg` (o arquivo original, sanitizado)

A linha `<link rel="icon" type="image/svg+xml" ...>` do HTML só aparece no resultado quando você envia um SVG.

## Requisitos

- PHP 8.1 ou superior
- Extensão GD habilitada
- Extensão Zip habilitada
- Extensão Fileinfo habilitada
- Um navegador moderno (a rasterização do SVG acontece no navegador)

Não precisa de Imagick. Como a extensão GD não lê SVG, o próprio navegador rasteriza o SVG para um PNG mestre de 512x512 antes do envio. Isso evita dependências extras no servidor.

## Estrutura

```
faviconizer/
  index.html             interface de upload e exibição do resultado
  process.php            recebe o envio, gera os arquivos e o zip
  src/
    Faviconizer.php      classe que gera os PNGs e o .ico
  assets/
    app.css              estilos da interface
    app.js               rasterização do SVG, envio e exibição
  temp/                  saída em tempo de execução (fora do controle de versão)
```

## Como usar

1. Coloque o projeto em um servidor com PHP (Apache, Nginx/Caddy + PHP-FPM, XAMPP, etc.).
2. Abra `index.html` pelo servidor (por exemplo, `http://localhost/faviconizer/`).
3. Envie um PNG ou SVG e clique em "Gerar ícones".
4. Baixe o pacote `.zip` e copie o HTML exibido.

Os arquivos ficam na pasta `temp/`. A cada nova geração, todo o conteúdo anterior de `temp/` é apagado antes de criar os novos arquivos. O zip e o último resultado permanecem ali até a próxima geração.

## Como o caminho dos ícones é definido

Os `href` do HTML e os caminhos do `site.webmanifest` usam o prefixo `/imgs/icons`. Para mudar, edite a constante `ICON_BASE_PATH` no topo do `process.php`.

## Manifest

O `site.webmanifest` sai com valores de exemplo (`name`, `short_name`, `theme_color` e `background_color`). Ajuste esses campos para o seu site depois de baixar o pacote, ou altere a função `build_manifest` no `process.php`.

## Observações

- A pasta `temp/` usa um arquivo único que é limpo a cada geração. Em uso pessoal ou local isso funciona bem. Em um servidor público com vários usuários ao mesmo tempo, uma geração pode apagar o resultado de outra. Nesse caso, vale trocar por subpastas por sessão e uma limpeza periódica.
- O upload tem limite de 5 MB, definido pela constante `MAX_UPLOAD`.
- O SVG passa por uma sanitização básica (remoção de `script`, de handlers `on*` e de URIs `javascript:`) antes de ser gravado.

## Licença

MIT. Veja o arquivo `LICENSE`.
