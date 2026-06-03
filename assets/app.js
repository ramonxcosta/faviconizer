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

// File selection and drag and drop

input.addEventListener('change', () => {
    fileName.textContent = input.files[0]?.name ?? '';
});

// Stop the browser from opening the file when it is dropped outside the area.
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

    // Assign the dropped file to the input so the submit validation is reused.
    const transfer = new DataTransfer();
    transfer.items.add(files[0]);
    input.files = transfer.files;

    input.dispatchEvent(new Event('change'));
});

// SVG rasterization in the browser

// Make sure the SVG has width/height so the canvas renders it correctly.
function normalizeSvg(svgText, size) {
    const doc = new DOMParser().parseFromString(svgText, 'image/svg+xml');
    const svg = doc.documentElement;

    if (svg.nodeName.toLowerCase() !== 'svg') {
        throw new Error('Invalid SVG file.');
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

// Draw the SVG on a square canvas and return the master PNG as a data URL.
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
            reject(new Error('Could not render the SVG.'));
        };

        img.src = url;
    });
}

// Submit

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    hideError();

    const file = input.files[0];
    if (!file) {
        showError('Select a PNG or SVG file.');
        return;
    }

    const isSvg = file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);
    const isPng = file.type === 'image/png' || /\.png$/i.test(file.name);

    if (!isSvg && !isPng) {
        showError('Unsupported format. Upload a PNG or SVG.');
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
            throw new Error(json.error || 'Could not generate the icons.');
        }

        renderResult(json);
    } catch (err) {
        showError(err.message);
    } finally {
        setLoading(false);
    }
});

// Result

function renderResult(data) {
    // Cache buster: the zip always has the same name on the server.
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
        copyBtn.textContent = 'Copied!';
        setTimeout(() => (copyBtn.textContent = 'Copy'), 1500);
    } catch {
        copyBtn.textContent = 'Failed';
        setTimeout(() => (copyBtn.textContent = 'Copy'), 1500);
    }
});

// UI helpers

function setLoading(on) {
    submitBtn.disabled = on;
    submitBtn.textContent = on ? 'Generating...' : 'Generate icons';
}

function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = false;
}

function hideError() {
    errorBox.hidden = true;
}
