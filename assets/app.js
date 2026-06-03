'use strict';

const form       = document.getElementById('form');
const input      = document.getElementById('image');
const fileName   = document.getElementById('file-name');
const dropZone   = document.getElementById('drop-zone');
const submitBtn  = document.getElementById('submit-btn');
const errorBox   = document.getElementById('error');
const result     = document.getElementById('result');
const downloadBtn = document.getElementById('download-btn');
const fileList   = document.getElementById('file-list');
const snippet    = document.getElementById('snippet');
const copyBtn    = document.getElementById('copy-btn');

const MASTER_SIZE = 512;

// Selecao de arquivo e drag and drop

input.addEventListener('change', () => {
    fileName.textContent = input.files[0]?.name ?? '';
});

// Impede o navegador de abrir o arquivo quando ele e solto fora da area.
['dragover', 'drop'].forEach((evt) =>
    window.addEventListener(evt, (e) => e.preventDefault())
);

['dragover', 'dragenter'].forEach((evt) =>
    dropZone.addEventListener(evt, (e) => {
        e.preventDefault();
        dropZone.classList.add('drag-over');
    })
);

['dragleave', 'dragend'].forEach((evt) =>
    dropZone.addEventListener(evt, () => dropZone.classList.remove('drag-over'))
);

dropZone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropZone.classList.remove('drag-over');

    const files = e.dataTransfer?.files;
    if (!files || !files.length) {
        return;
    }

    // Atribui o arquivo solto ao input para reaproveitar a validacao do envio.
    const transfer = new DataTransfer();
    transfer.items.add(files[0]);
    input.files = transfer.files;

    input.dispatchEvent(new Event('change'));
});

// Rasterizacao de SVG no navegador

// Garante que o SVG tenha width/height para que o canvas o renderize corretamente.
function normalizeSvg(svgText, size) {
    const doc = new DOMParser().parseFromString(svgText, 'image/svg+xml');
    const svg = doc.documentElement;

    if (svg.nodeName.toLowerCase() !== 'svg') {
        throw new Error('Arquivo SVG invalido.');
    }

    if (!svg.getAttribute('width') || !svg.getAttribute('height')) {
        const viewBox = svg.getAttribute('viewBox');
        if (viewBox) {
            const parts = viewBox.split(/[\s,]+/).map(Number);
            if (parts.length === 4 && parts[2] && parts[3]) {
                svg.setAttribute('width', parts[2]);
                svg.setAttribute('height', parts[3]);
            }
        }
        if (!svg.getAttribute('width')) {
            svg.setAttribute('width', size);
            svg.setAttribute('height', size);
        }
    }

    return new XMLSerializer().serializeToString(svg);
}

// Desenha o SVG em um canvas quadrado e devolve o PNG mestre como data URL.
function rasterizeSvg(svgText, size) {
    return new Promise((resolve, reject) => {
        const blob = new Blob([svgText], { type: 'image/svg+xml;charset=utf-8' });
        const url  = URL.createObjectURL(blob);
        const img  = new Image();

        img.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width  = size;
            canvas.height = size;

            const ctx = canvas.getContext('2d');
            const nw  = img.naturalWidth || size;
            const nh  = img.naturalHeight || size;
            const scale = Math.min(size / nw, size / nh);
            const dw = nw * scale;
            const dh = nh * scale;

            ctx.drawImage(img, (size - dw) / 2, (size - dh) / 2, dw, dh);
            URL.revokeObjectURL(url);
            resolve(canvas.toDataURL('image/png'));
        };

        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Nao foi possivel renderizar o SVG.'));
        };

        img.src = url;
    });
}

// Envio

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    hideError();

    const file = input.files[0];
    if (!file) {
        showError('Selecione um arquivo PNG ou SVG.');
        return;
    }

    const isSvg = file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);
    const isPng = file.type === 'image/png' || /\.png$/i.test(file.name);

    if (!isSvg && !isPng) {
        showError('Formato nao suportado. Envie PNG ou SVG.');
        return;
    }

    setLoading(true);

    try {
        const data = new FormData();

        if (isSvg) {
            const text       = await file.text();
            const normalized = normalizeSvg(text, MASTER_SIZE);
            const master     = await rasterizeSvg(normalized, MASTER_SIZE);

            data.append('type', 'svg');
            data.append('svg_source', text);
            data.append('master_png', master);
        } else {
            data.append('type', 'png');
            data.append('image', file);
        }

        const res  = await fetch('process.php', { method: 'POST', body: data });
        const json = await res.json();

        if (!json.success) {
            throw new Error(json.error || 'Erro ao gerar os icones.');
        }

        renderResult(json);
    } catch (err) {
        showError(err.message);
    } finally {
        setLoading(false);
    }
});

// Resultado

function renderResult(data) {
    // Cache buster: o zip tem sempre o mesmo nome no servidor.
    downloadBtn.href = data.zipUrl + '?t=' + Date.now();

    fileList.innerHTML = '';
    for (const name of data.files) {
        const li = document.createElement('li');
        li.textContent = name;
        fileList.appendChild(li);
    }

    snippet.textContent = data.html;
    result.hidden = false;
    result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

copyBtn.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(snippet.textContent);
        copyBtn.textContent = 'Copiado!';
        setTimeout(() => (copyBtn.textContent = 'Copiar'), 1500);
    } catch {
        copyBtn.textContent = 'Falhou';
        setTimeout(() => (copyBtn.textContent = 'Copiar'), 1500);
    }
});

// Auxiliares de UI

function setLoading(on) {
    submitBtn.disabled = on;
    submitBtn.textContent = on ? '⏳ Gerando...' : '⚙️ Gerar ícones';
}

function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = false;
}

function hideError() {
    errorBox.hidden = true;
}
