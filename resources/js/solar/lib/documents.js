// Company Documents: browser side processing and raw API helpers.
//
// Everything heavy (pdf.js, tesseract.js, pdf-lib) is loaded with a dynamic
// import inside the function that needs it, so none of it lands in the main
// bundle and OCR code is fetched only when a scanned page or photo is read.
//
// OCR note: tesseract.js loads its worker, WebAssembly core and the
// eng+guj+hin language data from the jsDelivr CDN the first time OCR runs
// (the browser caches them after that). The document image itself never
// leaves the browser for OCR; only the extracted text is uploaded with the
// file. If the CDN is unreachable OCR fails with a visible error and the
// file can still be uploaded.
import {getApiBaseUrl, refreshCsrfToken} from '../api';

export const OCR_MAX_PDF_PAGES = 20;
export const OCR_MAX_WIDTH = 1700;
export const IMAGE_MAX_SIDE = 2200;
export const IMAGE_JPEG_QUALITY = 0.82;
export const THUMBNAIL_WIDTH = 480;
const TEXT_PAGE_CHAR_CAP = 500000;
const LITTLE_TEXT_CHARS = 25;

export function formatBytes(bytes) {
    const value = Number(bytes);
    if (!Number.isFinite(value) || value < 0) return '-';
    if (value < 1024) return `${value} B`;
    const units = ['KB', 'MB', 'GB', 'TB'];
    let size = value / 1024;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit += 1;
    }
    return `${size >= 100 ? size.toFixed(0) : size.toFixed(1)} ${units[unit]}`;
}

export function extensionOf(name = '') {
    const match = String(name).toLowerCase().match(/\.([a-z0-9]+)$/);
    return match ? match[1] : '';
}

export function isImageExtension(ext) {
    return ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic', 'heif', 'tif', 'tiff'].includes(ext);
}

export function financialYearOptions() {
    const now = new Date();
    const currentStart = now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1;
    const years = [];
    for (let start = currentStart + 1; start >= 2018; start -= 1) {
        years.push(`${start}-${String(start + 1).slice(2)}`);
    }
    return years;
}

export function currentFinancialYear() {
    const now = new Date();
    const start = now.getMonth() >= 3 ? now.getFullYear() : now.getFullYear() - 1;
    return `${start}-${String(start + 1).slice(2)}`;
}

// ---------------------------------------------------------------- raw API

export function documentApiUrl(path) {
    const {base} = getApiBaseUrl();
    return `${base}${String(path).replace(/^\//, '')}`;
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

async function rawFetch(path, options = {}, isRetry = false) {
    const {apiHost} = getApiBaseUrl();
    const response = await fetch(documentApiUrl(path), {
        credentials: apiHost ? 'include' : 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            ...(options.headers || {}),
        },
    });
    if (response.status === 401 && typeof window !== 'undefined') {
        window.dispatchEvent(new CustomEvent('solarflow:session_expired'));
    }
    if (response.status === 419 && !isRetry) {
        const token = await refreshCsrfToken();
        if (token) return rawFetch(path, options, true);
    }
    return response;
}

// api() throws away the body on errors, but a 409 duplicate response carries
// the existing document, so multipart uploads go through here instead.
export async function postMultipart(path, formData) {
    const response = await rawFetch(path, {method: 'POST', body: formData});
    const payload = await response.json().catch(() => ({}));
    if (response.status === 409) {
        const error = new Error(payload?.message || 'This file is already uploaded.');
        error.status = 409;
        error.duplicate = payload?.duplicate || null;
        throw error;
    }
    if (!response.ok) {
        const validation = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
        const error = new Error(validation || payload?.error || payload?.message || `Upload failed (${response.status}).`);
        error.status = response.status;
        throw error;
    }
    return payload;
}

export async function fetchDocumentBlob(path) {
    const response = await rawFetch(path, {headers: {Accept: '*/*'}});
    if (!response.ok) {
        const payload = await response.json().catch(() => ({}));
        throw new Error(payload?.message || `Could not load the file (${response.status}).`);
    }
    return response.blob();
}

export function saveBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename || 'document';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 4000);
}

// ------------------------------------------------------------- pdf.js load

let pdfjsPromise = null;

export async function loadPdfjs() {
    if (!pdfjsPromise) {
        pdfjsPromise = (async () => {
            const [pdfjs, worker] = await Promise.all([
                import('pdfjs-dist'),
                import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
            ]);
            pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
            return pdfjs;
        })().catch(error => {
            pdfjsPromise = null;
            throw error;
        });
    }
    return pdfjsPromise;
}

export async function openPdf(bytes) {
    const pdfjs = await loadPdfjs();
    // pdf.js transfers the buffer to its worker, so hand it a copy.
    return pdfjs.getDocument({data: bytes.slice()}).promise;
}

// -------------------------------------------------------------------- OCR

let ocrWorkerPromise = null;
let ocrProgressHandler = null;

async function getOcrWorker(onStatus) {
    ocrProgressHandler = onStatus || null;
    if (!ocrWorkerPromise) {
        ocrWorkerPromise = (async () => {
            const tesseract = await import('tesseract.js');
            const createWorker = tesseract.createWorker || tesseract.default?.createWorker;
            if (!createWorker) throw new Error('OCR engine could not be loaded.');
            return createWorker('eng+guj+hin', undefined, {
                logger: message => {
                    if (!ocrProgressHandler) return;
                    if (message.status === 'recognizing text') {
                        ocrProgressHandler(`Reading text (OCR) ${Math.round((message.progress || 0) * 100)}%`);
                    } else if (message.status) {
                        ocrProgressHandler(`OCR: ${message.status}`);
                    }
                },
            });
        })().catch(error => {
            ocrWorkerPromise = null;
            throw error;
        });
    }
    return ocrWorkerPromise;
}

export async function ocrBlob(blob, onStatus) {
    const worker = await getOcrWorker(onStatus);
    const result = await worker.recognize(blob);
    return (result?.data?.text || '').trim();
}

export async function stopOcrWorker() {
    if (!ocrWorkerPromise) return;
    const pending = ocrWorkerPromise;
    ocrWorkerPromise = null;
    try {
        const worker = await pending;
        await worker.terminate();
    } catch (_) {}
}

// -------------------------------------------------------------- primitives

export async function sha256Hex(bytes) {
    if (!window.crypto?.subtle) return '';
    const digest = await window.crypto.subtle.digest('SHA-256', bytes);
    return Array.from(new Uint8Array(digest)).map(b => b.toString(16).padStart(2, '0')).join('');
}

function canvasToBlob(canvas, type = 'image/jpeg', quality = 0.82) {
    return new Promise((resolve, reject) => {
        canvas.toBlob(blob => (blob ? resolve(blob) : reject(new Error('Image could not be converted.'))), type, quality);
    });
}

async function renderPdfPage(page, targetWidth, quality = 0.85) {
    const base = page.getViewport({scale: 1});
    const scale = Math.min(targetWidth / base.width, 3);
    const viewport = page.getViewport({scale});
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(viewport.width));
    canvas.height = Math.max(1, Math.round(viewport.height));
    const context = canvas.getContext('2d');
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    await page.render({canvasContext: context, viewport}).promise;
    return canvasToBlob(canvas, 'image/jpeg', quality);
}

function pageTextFromItems(items) {
    let text = '';
    for (const item of items) {
        if (typeof item.str !== 'string') continue;
        text += item.str;
        text += item.hasEOL ? '\n' : ' ';
    }
    return text.replace(/[ \t]+/g, ' ').trim();
}

function usefulLength(text) {
    return (text || '').replace(/[^\p{L}\p{N}]/gu, '').length;
}

function looksDigitallySigned(bytes) {
    // Rewriting a signed PDF breaks its digital signature, so signed files
    // are always uploaded exactly as they are.
    const sample = new TextDecoder('latin1').decode(bytes);
    return sample.includes('/ByteRange') || sample.includes('/DocMDP') || /\/Type\s*\/Sig\b/.test(sample);
}

// ------------------------------------------------------------- processing
//
// Result shape:
// {
//   uploadFile, thumbnail (Blob|null), pages [{page_number, text}],
//   pageCount, originalSize, originalSha256,
//   compressionStatus: 'compressed' | 'original_kept' | 'failed',
//   compressionNote,
//   processingStatus: 'ready' | 'failed' | 'pending',
//   processingError, text (joined, for title and category suggestion)
// }
// 'pending' means the browser cannot read this type and the server extracts
// the text. Failures are always reported, never silent, and never block the
// upload itself.

async function compressPdf(file, bytes, pageCount, onStatus) {
    if (looksDigitallySigned(bytes)) {
        return {uploadFile: file, compressionStatus: 'original_kept', compressionNote: 'Digitally signed PDF, uploaded without any change so the signature stays valid.'};
    }
    try {
        onStatus?.('Compressing PDF');
        const {PDFDocument} = await import('pdf-lib');
        const pdf = await PDFDocument.load(bytes.slice(), {ignoreEncryption: false, updateMetadata: false});
        const saved = await pdf.save({useObjectStreams: true, addDefaultPage: false});
        if (saved.length >= bytes.length) {
            return {uploadFile: file, compressionStatus: 'original_kept', compressionNote: 'PDF was already compact, original kept.'};
        }
        const check = await PDFDocument.load(saved.slice(), {ignoreEncryption: false, updateMetadata: false});
        if (pageCount && check.getPageCount() !== pageCount) {
            return {uploadFile: file, compressionStatus: 'original_kept', compressionNote: 'Compressed copy did not pass the page count check, original kept.'};
        }
        return {
            uploadFile: new File([saved], file.name, {type: 'application/pdf'}),
            compressionStatus: 'compressed',
            compressionNote: `PDF recompressed in the browser (${formatBytes(bytes.length)} to ${formatBytes(saved.length)}). Photos inside the PDF are not re-encoded.`,
        };
    } catch (error) {
        return {uploadFile: file, compressionStatus: 'failed', compressionNote: `PDF compression was not possible (${error.message || 'unknown error'}), original kept.`};
    }
}

async function processPdf(file, bytes, onStatus) {
    let pdf;
    try {
        onStatus?.('Opening PDF');
        pdf = await openPdf(bytes);
    } catch (error) {
        const locked = error?.name === 'PasswordException' || /password/i.test(error?.message || '');
        return {
            uploadFile: file,
            thumbnail: null,
            pages: [],
            pageCount: null,
            compressionStatus: 'original_kept',
            compressionNote: 'PDF could not be opened in the browser, original kept.',
            processingStatus: 'failed',
            processingError: locked
                ? 'This PDF is password protected, so its text could not be read for search.'
                : `PDF text could not be read: ${error.message || 'unknown error'}`,
        };
    }

    const pageCount = pdf.numPages;
    const pages = [];
    const scanned = [];
    let thumbnail = null;
    try {
        for (let number = 1; number <= pageCount; number += 1) {
            onStatus?.(`Reading page ${number} of ${pageCount}`);
            const page = await pdf.getPage(number);
            if (number === 1) {
                thumbnail = await renderPdfPage(page, THUMBNAIL_WIDTH, 0.75).catch(() => null);
            }
            const content = await page.getTextContent();
            const text = pageTextFromItems(content.items);
            pages.push({page_number: number, text});
            if (usefulLength(text) < LITTLE_TEXT_CHARS) scanned.push(number);
        }
    } catch (error) {
        return {
            uploadFile: file,
            thumbnail,
            pages,
            pageCount,
            compressionStatus: 'original_kept',
            compressionNote: 'Original kept because reading stopped early.',
            processingStatus: 'failed',
            processingError: `PDF reading stopped: ${error.message || 'unknown error'}`,
        };
    }

    const notes = [];
    if (scanned.length) {
        const toRead = scanned.slice(0, OCR_MAX_PDF_PAGES);
        if (scanned.length > toRead.length) {
            notes.push(`OCR limit: ${toRead.length} of ${scanned.length} scanned pages were read in the browser. The remaining scanned pages are not searchable yet.`);
        }
        for (const number of toRead) {
            try {
                onStatus?.(`OCR page ${number} of ${pageCount}`);
                const page = await pdf.getPage(number);
                const image = await renderPdfPage(page, OCR_MAX_WIDTH, 0.88);
                const text = await ocrBlob(image, status => onStatus?.(`Page ${number}: ${status}`));
                if (text) pages[number - 1] = {page_number: number, text};
            } catch (error) {
                notes.push(`OCR failed on page ${number}: ${error.message || 'unknown error'}`);
                break;
            }
        }
    }

    const compressed = await compressPdf(file, bytes, pageCount, onStatus);
    try { await pdf.destroy(); } catch (_) {}
    return {
        ...compressed,
        thumbnail,
        pages,
        pageCount,
        // Unread scanned pages stay 'pending' with the reason, so the
        // limit is visible later instead of looking fully searchable.
        processingStatus: notes.length ? 'pending' : 'ready',
        processingError: notes.join(' '),
    };
}

async function decodeImage(file) {
    if (window.createImageBitmap) {
        try {
            return await createImageBitmap(file, {imageOrientation: 'from-image'});
        } catch (_) {}
    }
    const url = URL.createObjectURL(file);
    try {
        return await new Promise((resolve, reject) => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = () => reject(new Error('This photo type cannot be opened by the browser.'));
            image.src = url;
        });
    } finally {
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
}

function drawScaled(image, maxSide) {
    const width = image.width || image.naturalWidth;
    const height = image.height || image.naturalHeight;
    const scale = Math.min(1, maxSide / Math.max(width, height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    const context = canvas.getContext('2d');
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    return canvas;
}

async function processImage(file, ext, onStatus) {
    let image;
    try {
        onStatus?.('Opening photo');
        image = await decodeImage(file);
    } catch (error) {
        return {
            uploadFile: file,
            thumbnail: null,
            pages: [],
            pageCount: 1,
            compressionStatus: 'original_kept',
            compressionNote: 'Photo could not be opened in the browser, original kept.',
            processingStatus: 'failed',
            processingError: error.message || 'This photo could not be read for search.',
        };
    }

    // OCR runs on the original photo first, before any compression, so small
    // print is read at full quality.
    let text = '';
    let processingError = '';
    let processingStatus = 'ready';
    try {
        onStatus?.('Reading photo text (OCR)');
        text = await ocrBlob(file, onStatus);
    } catch (error) {
        processingStatus = 'failed';
        processingError = `OCR failed: ${error.message || 'the OCR engine or language data could not be loaded'}. The photo can still be uploaded.`;
    }

    const thumbnail = await canvasToBlob(drawScaled(image, THUMBNAIL_WIDTH), 'image/jpeg', 0.75).catch(() => null);

    let uploadFile = file;
    let compressionStatus = 'original_kept';
    let compressionNote = 'Original photo kept.';
    if (ext === 'gif') {
        compressionNote = 'GIF kept as it is so animation is not lost.';
    } else {
        try {
            onStatus?.('Compressing photo');
            const blob = await canvasToBlob(drawScaled(image, IMAGE_MAX_SIDE), 'image/jpeg', IMAGE_JPEG_QUALITY);
            if (blob.size < file.size) {
                const name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                uploadFile = new File([blob], name, {type: 'image/jpeg'});
                compressionStatus = 'compressed';
                compressionNote = `Photo resized to max ${IMAGE_MAX_SIDE}px and saved as JPEG (${formatBytes(file.size)} to ${formatBytes(blob.size)}). Text was read from the original first.`;
            } else {
                compressionNote = 'Photo was already small, original kept.';
            }
        } catch (error) {
            compressionStatus = 'failed';
            compressionNote = `Photo compression was not possible (${error.message || 'unknown error'}), original kept.`;
        }
    }
    if (image.close) image.close();

    return {
        uploadFile,
        thumbnail,
        pages: text ? [{page_number: 1, text}] : [],
        pageCount: 1,
        compressionStatus,
        compressionNote,
        processingStatus,
        processingError,
    };
}

export async function processDocumentFile(file, onStatus) {
    const ext = extensionOf(file.name);
    const bytes = new Uint8Array(await file.arrayBuffer());
    const originalSha256 = await sha256Hex(bytes).catch(() => '');
    let result;

    if (ext === 'pdf') {
        result = await processPdf(file, bytes, onStatus);
    } else if (isImageExtension(ext)) {
        result = await processImage(file, ext, onStatus);
    } else if (['txt', 'csv', 'md', 'log'].includes(ext)) {
        const text = new TextDecoder().decode(bytes).slice(0, TEXT_PAGE_CHAR_CAP).trim();
        result = {
            uploadFile: file,
            thumbnail: null,
            pages: text ? [{page_number: 1, text}] : [],
            pageCount: 1,
            compressionStatus: 'original_kept',
            compressionNote: 'Text file uploaded as it is.',
            processingStatus: 'ready',
            processingError: '',
        };
    } else {
        result = {
            uploadFile: file,
            thumbnail: null,
            pages: [],
            pageCount: null,
            compressionStatus: 'original_kept',
            compressionNote: 'This file type is not compressed in the browser.',
            processingStatus: 'pending',
            processingError: '',
        };
    }

    return {
        ...result,
        originalSize: file.size,
        originalSha256,
        text: (result.pages || []).map(page => page.text).join('\n').trim(),
    };
}

// ------------------------------------------------------- title suggestion

const CATEGORY_HINTS = [
    [['gst', 'gstr', 'goods and services tax'], ['gst', 'tax']],
    [['income tax', 'itr', 'pan card', 'permanent account', 'tds', 'form 16'], ['income', 'tax', 'pan']],
    [['pgvcl', 'getco', 'electricity', 'open access', 'wheeling', 'meter'], ['pgvcl', 'electric', 'grid', 'power']],
    [['agreement', 'contract', 'ppa', 'power purchase', 'mou'], ['agreement', 'contract']],
    [['insurance', 'policy number', 'premium'], ['insurance']],
    [['bank', 'loan', 'sanction', 'statement of account', 'ifsc'], ['bank', 'loan']],
    [['land', 'survey number', '7/12', '7-12', 'sale deed', 'lease', 'rent agreement'], ['land', 'lease']],
    [['invoice', 'tax invoice', 'bill of supply'], ['invoice', 'bill']],
    [['audit', 'balance sheet', 'profit and loss'], ['audit', 'account']],
    [['aadhaar', 'aadhar', 'passport', 'driving licence', 'driving license'], ['id', 'kyc', 'personal']],
    [['warranty', 'inverter', 'module', 'solar panel'], ['warranty', 'plant', 'equipment']],
    [['licence', 'license', 'permission', 'approval', 'noc', 'certificate'], ['licence', 'license', 'approval', 'certificate']],
];

export function suggestMetadata(file, text, categories = []) {
    const fromName = file.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
    const haystack = `${file.name}\n${(text || '').slice(0, 6000)}`.toLowerCase();

    let category = '';
    for (const [needles, categoryWords] of CATEGORY_HINTS) {
        if (!needles.some(needle => haystack.includes(needle))) continue;
        const match = categories.find(name => categoryWords.some(word => String(name).toLowerCase().includes(word)));
        if (match) {
            category = match;
            break;
        }
    }
    if (!category) {
        category = categories.find(name => /other|general/i.test(String(name))) || categories[0] || '';
    }

    // A short, readable first line makes a better title than IMG_20261214,
    // but a meaningful file name is kept.
    let title = fromName;
    const nameLooksGenerated = /^(img|image|scan|scanned|document|doc|photo|whatsapp|file|untitled|new document)\b/i.test(fromName)
        || /^[\d\s.]+$/.test(fromName)
        || fromName.length < 4;
    if (nameLooksGenerated && text) {
        const line = text.split('\n').map(part => part.trim())
            .find(part => usefulLength(part) >= 8 && part.length <= 90 && /\p{L}{3,}/u.test(part));
        if (line) title = line.replace(/\s+/g, ' ').slice(0, 90);
    }

    return {title: title || fromName || 'Document', category};
}

export function appendFileFields(formData, processed) {
    formData.append('file', processed.uploadFile);
    formData.append('pages_json', JSON.stringify(processed.pages || []));
    if (processed.thumbnail) formData.append('thumbnail', processed.thumbnail, 'thumbnail.jpg');
    formData.append('original_size', String(processed.originalSize ?? processed.uploadFile.size));
    if (processed.originalSha256) formData.append('original_sha256', processed.originalSha256);
    formData.append('client_compression_status', processed.compressionStatus || 'original_kept');
    formData.append('client_compression_note', processed.compressionNote || '');
    formData.append('processing_status', processed.processingStatus || 'pending');
    formData.append('processing_error', processed.processingError || '');
    if (processed.pageCount) formData.append('page_count', String(processed.pageCount));
    return formData;
}
