import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
    Archive, Building2, CalendarClock, Camera, Check, ChevronLeft, ChevronRight, Clock, Copy,
    Download, FileArchive, FileText, FileUp, FolderOpen, HardDrive, History, LayoutGrid, Link2,
    List, Maximize, Pencil, Pin, Printer, RefreshCw, RotateCw, Search, Share2, Star, Trash2,
    TriangleAlert, Undo2, Upload, X, ZoomIn, ZoomOut,
} from 'lucide-react';
import {api} from '../api';
import {useTranslation} from '../context/LanguageContext';
import {
    appendFileFields, currentFinancialYear, documentApiUrl, extensionOf, fetchDocumentBlob,
    financialYearOptions, formatBytes, isImageExtension, openPdf, postMultipart,
    processDocumentFile, saveBlob, stopOcrWorker, suggestMetadata,
} from '../lib/documents';

const SCOPES = [
    ['active', 'All', 'બધા'],
    ['recent', 'Recent', 'તાજેતરના'],
    ['pinned', 'Pinned', 'પિન કરેલા'],
    ['favourites', 'Favourites', 'મનપસંદ'],
    ['trash', 'Trash', 'કચરાપેટી'],
];

// Type values the API understands: groups (image, document, excel) or one
// exact extension.
const TYPE_FILTERS = [
    ['', 'All types'],
    ['pdf', 'PDF'],
    ['image', 'Photos'],
    ['docx', 'Word (docx)'],
    ['doc', 'Word (doc)'],
    ['excel', 'Excel / CSV'],
    ['txt', 'Text'],
    ['zip', 'ZIP'],
];

function normalizeCategories(rows) {
    return (rows || []).map(row => {
        if (typeof row === 'string') return {value: row, label: row};
        const value = row.key ?? row.value ?? row.name ?? row.label ?? '';
        return {value: String(value), label: String(row.label ?? row.name ?? value)};
    }).filter(row => row.value);
}

function normalizePages(rows) {
    return (rows || []).map((row, index) => (
        typeof row === 'string'
            ? {page_number: index + 1, text: row}
            : {page_number: Number(row.page_number ?? row.page ?? index + 1), text: row.text ?? row.content ?? ''}
    ));
}

function shortDateTime(value) {
    if (!value) return '-';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return String(value).slice(0, 16);
    return date.toLocaleDateString('en-GB', {day: '2-digit', month: 'short', year: 'numeric'})
        + ', ' + date.toLocaleTimeString('en-GB', {hour: '2-digit', minute: '2-digit'});
}

function shortDate(value) {
    if (!value) return '-';
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? String(value).slice(0, 10)
        : date.toLocaleDateString('en-GB', {day: '2-digit', month: 'short', year: 'numeric'});
}

function tagsToText(tags) {
    if (Array.isArray(tags)) return tags.join(', ');
    return tags || '';
}

function textToTags(text) {
    return String(text || '').split(',').map(tag => tag.trim()).filter(Boolean);
}

function Highlighted({text, query}) {
    const parts = useMemo(() => {
        const value = String(text || '');
        const terms = String(query || '').trim().split(/\s+/).filter(term => term.length > 1)
            .map(term => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        if (!terms.length) return [value];
        return value.split(new RegExp(`(${terms.join('|')})`, 'gi'));
    }, [text, query]);
    const terms = String(query || '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    return <>{parts.map((part, index) => (
        terms.includes(part.toLowerCase())
            ? <mark key={index} className="docs-mark">{part}</mark>
            : <React.Fragment key={index}>{part}</React.Fragment>
    ))}</>;
}

function DocumentThumbnail({doc, large = false}) {
    const [url, setUrl] = useState('');
    const version = doc.current_version || {};
    useEffect(() => {
        let objectUrl = '';
        let cancelled = false;
        if (version.has_thumbnail) {
            fetchDocumentBlob(`documents/${doc.id}/thumbnail`)
                .then(blob => {
                    if (cancelled) return;
                    objectUrl = URL.createObjectURL(blob);
                    setUrl(objectUrl);
                })
                .catch(() => {});
        }
        return () => {
            cancelled = true;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [doc.id, version.id, version.has_thumbnail]);

    if (url) return <img className="docs-thumb-img" src={url} alt=""/>;
    const ext = (version.extension || extensionOf(version.original_filename || '') || 'file').toUpperCase();
    return (
        <div className={`docs-thumb-tile ${large ? 'large' : ''}`}>
            {ext === 'ZIP' ? <FileArchive size={large ? 34 : 26}/> : <FileText size={large ? 34 : 26}/>}
            <b>{ext}</b>
        </div>
    );
}

const DOCUMENTS_CSS = `
.docs-page{display:grid;gap:14px;color:#17352b;max-width:1280px;margin:0 auto;width:100%}
.docs-card{background:#fff;border:1px solid #dfe9e2;border-radius:16px;padding:16px;box-shadow:0 2px 10px rgba(23,53,43,.05)}
.docs-card h3{margin:0 0 4px;font-size:16px}.docs-card p{margin:0;color:#64796e;font-size:12.5px}
.docs-row{display:flex;gap:9px;flex-wrap:wrap;align-items:center}
.docs-grow{flex:1 1 220px;min-width:0}
.docs-btn{display:inline-flex;align-items:center;gap:6px;border:1px solid #cfddd3;background:#fff;color:#17352b;border-radius:10px;padding:9px 13px;font:inherit;font-size:13px;font-weight:700;cursor:pointer;min-height:40px}
.docs-btn:disabled{opacity:.55;cursor:not-allowed}
.docs-btn.primary{background:#16a34a;border-color:#16a34a;color:#fff}
.docs-btn.danger{background:#fff1ee;border-color:#f0c4bb;color:#a33b2e}
.docs-btn.active{background:#dff0e6;border-color:#73aa8c;color:#216749}
.docs-btn.small{padding:6px 9px;min-height:34px;font-size:12px;border-radius:8px}
.docs-icon-btn{display:inline-grid;place-items:center;width:38px;height:38px;border:1px solid #cfddd3;background:#fff;border-radius:10px;cursor:pointer;color:#35584a;flex:0 0 auto}
.docs-icon-btn.active{background:#dff0e6;border-color:#73aa8c;color:#216749}
.docs-icon-btn:disabled{opacity:.5;cursor:not-allowed}
.docs-input,.docs-select,.docs-textarea{width:100%;border:1px solid #cfddd3;border-radius:10px;padding:10px 12px;background:#fff;color:#17352b;outline:0;font:inherit;font-size:14px;box-sizing:border-box}
.docs-input:focus,.docs-select:focus,.docs-textarea:focus{border-color:#3f8c6a;box-shadow:0 0 0 3px #3f8c6a18}
.docs-label{display:grid;gap:5px;font-size:12px;font-weight:750;color:#4d675a}
.docs-companies{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.docs-company{text-align:left;border:1.5px solid #dfe9e2;background:#f8fbf9;border-radius:14px;padding:13px;cursor:pointer;font:inherit;color:#17352b;display:grid;gap:4px}
.docs-company.active{border-color:#16a34a;background:#eaf6ee;box-shadow:0 0 0 3px #16a34a14}
.docs-company b{font-size:14.5px;display:flex;gap:7px;align-items:center}
.docs-company small{color:#64796e;font-size:11.5px}
.docs-chips{display:flex;gap:7px;flex-wrap:wrap}
.docs-chip{display:inline-flex;gap:5px;align-items:center;border-radius:999px;padding:5px 10px;font-size:11.5px;font-weight:750;background:#eef3f0;color:#4d675a}
.docs-chip.ok{background:#dff0e6;color:#216749}.docs-chip.missing{background:#fff2d6;color:#8a5c04}
.docs-chip.warn{background:#ffe8e3;color:#a33b2e}
.docs-search-wrap{position:relative;flex:1 1 260px;min-width:0}
.docs-suggestions{position:absolute;z-index:40;left:0;right:0;top:calc(100% + 5px);background:#fff;border:1px solid #cfddd3;border-radius:13px;box-shadow:0 14px 36px rgba(23,53,43,.16);overflow:hidden;max-height:340px;overflow-y:auto}
.docs-suggestion{display:block;width:100%;text-align:left;border:0;border-bottom:1px solid #edf2ee;background:#fff;padding:11px 13px;cursor:pointer;font:inherit;color:#17352b}
.docs-suggestion:hover{background:#f2f8f4}.docs-suggestion b{font-size:13.5px}
.docs-suggestion small{display:block;color:#64796e;font-size:11.5px;margin-top:2px}
.docs-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:9px}
.docs-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(205px,1fr));gap:12px}
.docs-item{background:#fff;border:1px solid #dfe9e2;border-radius:15px;overflow:hidden;display:grid;align-content:start}
.docs-thumb{height:138px;background:#eef3f0;display:grid;place-items:center;overflow:hidden;border:0;padding:0;cursor:pointer;width:100%}
.docs-thumb-img{width:100%;height:100%;object-fit:cover;object-position:top}
.docs-thumb-tile{display:grid;place-items:center;gap:5px;color:#3f8c6a}.docs-thumb-tile b{font-size:12px;letter-spacing:.06em}
.docs-item-body{padding:11px 12px;display:grid;gap:5px}
.docs-item-title{border:0;background:none;padding:0;text-align:left;font:inherit;font-size:13.5px;font-weight:800;color:#17352b;cursor:pointer;overflow-wrap:anywhere}
.docs-meta{font-size:11.5px;color:#64796e;line-height:1.5;overflow-wrap:anywhere}
.docs-snippet{font-size:11.5px;line-height:1.55;background:#f6faf7;border:1px solid #e1ece4;border-radius:9px;padding:7px 9px;color:#35584a;overflow-wrap:anywhere}
.docs-mark{background:#fde68a;color:inherit;border-radius:3px;padding:0 1px}
.docs-list{display:grid;gap:9px}
.docs-list-item{display:grid;grid-template-columns:74px 1fr;gap:12px;background:#fff;border:1px solid #dfe9e2;border-radius:14px;padding:10px;align-items:start}
.docs-list-item .docs-thumb{height:88px;border-radius:10px}
.docs-alert{border-radius:12px;padding:11px 13px;font-size:13px;line-height:1.55}
.docs-alert.error{background:#ffe8e3;color:#8c3023}.docs-alert.ok{background:#dff0e6;color:#216749}
.docs-alert.warn{background:#fff2d6;color:#7c5403}
.docs-drop{border:2px dashed #acd0ba;background:#f6faf7;border-radius:16px;padding:20px;text-align:center;display:grid;gap:8px;place-items:center}
.docs-drop.over{border-color:#16a34a;background:#eaf6ee}
.docs-queue{display:grid;gap:12px}
.docs-queue-item{border:1px solid #dfe9e2;border-radius:14px;padding:13px;display:grid;gap:10px;background:#fff}
.docs-form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.docs-modal-back{position:fixed;inset:0;z-index:1250;background:rgba(10,28,20,.62);display:grid;place-items:center;padding:12px;overflow-y:auto}
.docs-modal{background:#fff;border-radius:17px;padding:18px;width:min(560px,100%);display:grid;gap:12px;max-height:92vh;overflow-y:auto;color:#17352b}
.docs-modal h3{margin:0;font-size:17px}
.docs-reader{position:fixed;inset:0;height:100dvh;z-index:1200;background:#10231b;color:#fff;display:flex;flex-direction:column}
.docs-reader-bar{display:flex;gap:7px;align-items:center;flex-wrap:wrap;padding:9px 11px;background:#17352b}
.docs-reader-bar .docs-icon-btn{background:#21463a;border-color:#2f5c4c;color:#e7f3ec}
.docs-reader-bar .docs-icon-btn.active{background:#16a34a;color:#fff}
.docs-reader-title{flex:1 1 180px;min-width:0}.docs-reader-title b{display:block;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.docs-reader-title small{color:#a9c4b5;font-size:11px}
.docs-reader-main{flex:1;display:flex;min-height:0}
.docs-reader-scroll{flex:1;overflow:auto;padding:12px;min-width:0;min-height:0;-webkit-overflow-scrolling:touch;overscroll-behavior:contain;scrollbar-gutter:stable}
.docs-reader-inner{display:flex;flex-direction:column;gap:12px;width:100%}
.docs-reader-inner>*{margin-left:auto;margin-right:auto;flex:0 0 auto}
.docs-pdf-page{position:relative;background:#fff;box-shadow:0 8px 30px rgba(0,0,0,.35)}
.docs-pdf-page canvas{display:block;background:#fff;max-width:none}
.docs-pdf-page-label{position:absolute;inset:0;display:grid;place-items:center;color:#64796e;font-size:12.5px;font-weight:700;pointer-events:none}
.docs-reader-panel{width:340px;max-width:92vw;background:#fff;color:#17352b;overflow-y:auto;padding:15px;display:grid;gap:15px;align-content:start}
.docs-reader-panel h4{margin:0 0 7px;font-size:13px}
.docs-text-page{background:#fff;color:#17352b;border-radius:12px;padding:16px;width:min(820px,100%);margin-bottom:12px}
.docs-text-page pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;font-size:13.5px;line-height:1.65;margin:0}
.docs-empty{text-align:center;padding:38px 16px;color:#64796e;display:grid;gap:8px;place-items:center}
.docs-spin{animation:docs-spin 1s linear infinite}@keyframes docs-spin{to{transform:rotate(360deg)}}
@media(max-width:640px){
 .docs-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
 .docs-thumb{height:104px}.docs-card{padding:13px}
 .docs-reader-panel{position:absolute;right:0;top:0;bottom:0;z-index:5;box-shadow:-10px 0 30px rgba(0,0,0,.3)}
 .docs-list-item{grid-template-columns:60px 1fr}
}
`;

export default function DocumentsPage({currentUser}) {
    const {lang} = useTranslation();
    const L = useCallback((en, gu) => (lang === 'en' ? en : (gu || en)), [lang]);

    const [boot, setBoot] = useState(null);
    const [bootError, setBootError] = useState('');
    const [companyId, setCompanyId] = useState('');
    const [documents, setDocuments] = useState([]);
    const [storage, setStorage] = useState(null);
    const [checklist, setChecklist] = useState([]);
    const [reminders, setReminders] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    const [query, setQuery] = useState('');
    const [debouncedQuery, setDebouncedQuery] = useState('');
    const [suggestions, setSuggestions] = useState([]);
    const [suggestionsOpen, setSuggestionsOpen] = useState(false);
    const [category, setCategory] = useState('');
    const [year, setYear] = useState('');
    const [type, setType] = useState('');
    const [scope, setScope] = useState('active');
    const [viewMode, setViewMode] = useState('grid');

    const [queue, setQueue] = useState([]);
    const [dragOver, setDragOver] = useState(false);
    const [reader, setReader] = useState(null);
    const [editing, setEditing] = useState(null);
    const [sharing, setSharing] = useState(null);
    const [versionItem, setVersionItem] = useState(null);
    const [busy, setBusy] = useState('');

    const fileInput = useRef(null);
    const cameraInput = useRef(null);
    const versionInput = useRef(null);
    const versionTarget = useRef(null);
    const processingChain = useRef(Promise.resolve());

    const permissions = boot?.permissions || {};
    const companies = boot?.companies || [];
    const categories = useMemo(() => normalizeCategories(boot?.categories), [boot]);
    const limits = boot?.limits || {};
    const selectedCompany = companies.find(company => String(company.id) === String(companyId));

    useEffect(() => () => { stopOcrWorker(); }, []);

    useEffect(() => {
        api('documents/bootstrap')
            .then(data => {
                setBoot(data || {});
                setStorage(data?.storage || null);
                if (data?.companies?.length) setCompanyId(String(data.companies[0].id));
            })
            .catch(err => setBootError(err.message || 'Documents could not be loaded.'))
            .finally(() => setLoading(false));
    }, []);

    useEffect(() => {
        const timer = setTimeout(() => setDebouncedQuery(query.trim()), 350);
        return () => clearTimeout(timer);
    }, [query]);

    const loadDocuments = useCallback(async () => {
        if (!companyId) return;
        setLoading(true);
        setError('');
        const params = new URLSearchParams({company_id: companyId, scope});
        if (debouncedQuery) params.set('q', debouncedQuery);
        if (category) params.set('category', category);
        if (year) params.set('financial_year', year);
        if (type) params.set('type', type);
        try {
            const data = await api(`documents?${params.toString()}`);
            setDocuments(Array.isArray(data?.documents) ? data.documents : (Array.isArray(data) ? data : []));
            if (data?.storage) setStorage(data.storage);
            setChecklist(data?.checklist || []);
            setReminders(data?.reminders || []);
        } catch (err) {
            setError(err.message || 'Documents could not be loaded.');
        } finally {
            setLoading(false);
        }
    }, [companyId, scope, debouncedQuery, category, year, type]);

    useEffect(() => { loadDocuments(); }, [loadDocuments]);

    useEffect(() => {
        const text = query.trim();
        if (text.length < 2 || !companyId) {
            setSuggestions([]);
            return undefined;
        }
        let cancelled = false;
        const timer = setTimeout(() => {
            const params = new URLSearchParams({q: text, company_id: companyId});
            api(`documents/suggestions?${params.toString()}`)
                .then(data => { if (!cancelled) setSuggestions(data?.suggestions || []); })
                .catch(() => { if (!cancelled) setSuggestions([]); });
        }, 250);
        return () => { cancelled = true; clearTimeout(timer); };
    }, [query, companyId]);

    const openDocument = useCallback((doc, page = null) => {
        setSuggestionsOpen(false);
        setReader({
            id: doc.id ?? doc.document_id,
            title: doc.title || '',
            initialPage: Number(page || doc.match?.page_number || doc.page_number || 1),
            query: query.trim(),
        });
    }, [query]);

    const runAction = async (key, work, success = '') => {
        setBusy(key);
        setError('');
        try {
            await work();
            if (success) setMessage(success);
            await loadDocuments();
        } catch (err) {
            setError(err.message || 'Something went wrong.');
            throw err;
        } finally {
            setBusy('');
        }
    };

    const toggleFlag = (doc, field) => runAction(`${field}-${doc.id}`, async () => {
        await api(`documents/${doc.id}/toggle`, {
            method: 'POST',
            body: JSON.stringify({field, value: !doc[field]}),
        });
    }).catch(() => {});

    const downloadDocument = async (doc, version = null) => {
        const params = new URLSearchParams({download: '1'});
        if (version?.id) params.set('version_id', version.id);
        const blob = await fetchDocumentBlob(`documents/${doc.id}/file?${params.toString()}`);
        saveBlob(blob, version?.original_filename || doc.current_version?.original_filename || doc.title || 'document');
    };

    const trashDocument = doc => {
        if (!window.confirm(`Move "${doc.title}" to trash? It can be restored from Trash.`)) return;
        runAction(`delete-${doc.id}`, () => api(`documents/${doc.id}/delete`, {method: 'POST', body: '{}'}), 'Moved to trash.')
            .then(() => setReader(null)).catch(() => {});
    };

    const restoreDocument = doc => runAction(`restore-${doc.id}`,
        () => api(`documents/${doc.id}/restore`, {method: 'POST', body: '{}'}), 'Document restored.').catch(() => {});

    const permanentlyDelete = doc => {
        if (!window.confirm(`Permanently delete "${doc.title}" and all its versions? This cannot be undone.`)) return;
        runAction(`permanent-${doc.id}`, () => api(`documents/${doc.id}/permanent-delete`, {method: 'POST', body: '{}'}), 'Permanently deleted.')
            .then(() => setReader(null)).catch(() => {});
    };

    const downloadZip = async () => {
        setBusy('zip');
        setError('');
        try {
            const params = new URLSearchParams({company_id: companyId});
            if (year) params.set('financial_year', year);
            const blob = await fetchDocumentBlob(`documents/download-zip?${params.toString()}`);
            saveBlob(blob, `${(selectedCompany?.name || 'company').replace(/[^\p{L}\p{N}]+/gu, '-')}-documents${year ? `-${year}` : ''}.zip`);
        } catch (err) {
            setError(err.message || 'ZIP could not be prepared.');
        } finally {
            setBusy('');
        }
    };

    // ------------------------------------------------------------ uploading

    const updateQueueItem = (key, patch) => setQueue(items => items.map(item => (
        item.key === key ? {...item, ...(typeof patch === 'function' ? patch(item) : patch)} : item
    )));

    const addFiles = files => {
        const list = Array.from(files || []);
        if (!list.length || !companyId) return;
        const allowed = (limits.allowed_extensions || []).map(ext => String(ext).toLowerCase().replace(/^\./, ''));
        const items = list.map(file => {
            const ext = extensionOf(file.name);
            const rejected = allowed.length && !allowed.includes(ext)
                ? `File type .${ext || '?'} is not allowed. Allowed: ${allowed.join(', ')}`
                : '';
            return {
                key: `${Date.now()}-${Math.random().toString(36).slice(2)}-${file.name}`,
                file,
                companyId,
                status: rejected ? 'error' : 'waiting',
                statusText: rejected || 'Waiting',
                error: rejected,
                processed: null,
                duplicate: null,
                form: {title: '', category: '', tags: '', financial_year: currentFinancialYear(), notes: '', expiry_date: ''},
            };
        });
        setQueue(current => [...current, ...items]);

        // Files are read one at a time so a phone does not run several OCR
        // jobs together.
        processingChain.current = processingChain.current.then(async () => {
            for (const item of items) {
                if (item.status === 'error') continue;
                updateQueueItem(item.key, {status: 'processing', statusText: 'Reading file in this browser'});
                try {
                    const processed = await processDocumentFile(item.file, statusText => updateQueueItem(item.key, {statusText}));
                    const suggested = suggestMetadata(item.file, processed.text, categories.map(row => row.value));
                    updateQueueItem(item.key, current => ({
                        status: 'ready',
                        statusText: processed.processingStatus === 'pending' && !processed.processingError
                            ? 'Ready. Text will be read on the server.'
                            : 'Ready to upload. Check the details first.',
                        processed,
                        form: {...current.form, title: suggested.title, category: suggested.category},
                    }));
                } catch (err) {
                    updateQueueItem(item.key, {
                        status: 'error',
                        statusText: 'Could not be read',
                        error: err.message || 'This file could not be read in the browser.',
                    });
                }
            }
        });
    };

    const uploadItem = async (item, allowDuplicate = false) => {
        if (!item.processed) return;
        if (!item.form.title.trim()) {
            updateQueueItem(item.key, {error: 'Please write a title.'});
            return;
        }
        if (limits.max_file_bytes && item.processed.uploadFile.size > limits.max_file_bytes) {
            updateQueueItem(item.key, {
                error: `This file is ${formatBytes(item.processed.uploadFile.size)} after compression. The limit is ${limits.max_file_mb || formatBytes(limits.max_file_bytes)}${limits.max_file_mb ? ' MB' : ''}.`,
            });
            return;
        }
        updateQueueItem(item.key, {status: 'uploading', statusText: 'Uploading', error: '', duplicate: null});
        const formData = new FormData();
        formData.append('company_id', item.companyId);
        appendFileFields(formData, item.processed);
        formData.append('title', item.form.title.trim());
        formData.append('category', item.form.category || '');
        formData.append('tags', JSON.stringify(textToTags(item.form.tags)));
        formData.append('financial_year', item.form.financial_year || '');
        formData.append('notes', item.form.notes || '');
        formData.append('expiry_date', item.form.expiry_date || '');
        formData.append('allow_duplicate', allowDuplicate ? '1' : '0');
        try {
            await postMultipart('documents', formData);
            updateQueueItem(item.key, {status: 'done', statusText: 'Uploaded'});
            setMessage(`"${item.form.title.trim()}" uploaded.`);
            await loadDocuments();
        } catch (err) {
            if (err.status === 409) {
                updateQueueItem(item.key, {status: 'ready', statusText: 'Already uploaded', duplicate: err.duplicate, error: err.message});
            } else {
                updateQueueItem(item.key, {status: 'ready', statusText: 'Upload failed', error: err.message});
            }
        }
    };

    const uploadAllReady = async () => {
        for (const item of queue.filter(row => row.status === 'ready' && !row.duplicate)) {
            await uploadItem(item);
        }
    };

    const startNewVersion = doc => {
        versionTarget.current = doc;
        versionInput.current?.click();
    };

    const chooseVersionFile = async event => {
        const file = event.target.files?.[0];
        event.target.value = '';
        const doc = versionTarget.current;
        if (!file || !doc) return;
        setVersionItem({doc, file, status: 'processing', statusText: 'Reading file in this browser', processed: null, error: '', duplicate: null});
        try {
            const processed = await processDocumentFile(file, statusText => setVersionItem(current => (current ? {...current, statusText} : current)));
            setVersionItem(current => (current ? {...current, status: 'ready', statusText: 'Ready. The old version stays saved.', processed} : current));
        } catch (err) {
            setVersionItem(current => (current ? {...current, status: 'error', error: err.message || 'This file could not be read.'} : current));
        }
    };

    const uploadVersion = async (allowDuplicate = false) => {
        if (!versionItem?.processed) return;
        setVersionItem(current => ({...current, status: 'uploading', error: '', duplicate: null}));
        const formData = new FormData();
        appendFileFields(formData, versionItem.processed);
        formData.append('allow_duplicate', allowDuplicate ? '1' : '0');
        try {
            await postMultipart(`documents/${versionItem.doc.id}/versions`, formData);
            setMessage(`New version uploaded for "${versionItem.doc.title}".`);
            setVersionItem(null);
            setReader(current => (current ? {...current, reloadKey: Date.now()} : current));
            await loadDocuments();
        } catch (err) {
            setVersionItem(current => (current ? {
                ...current,
                status: 'ready',
                error: err.message,
                duplicate: err.status === 409 ? err.duplicate : null,
            } : current));
        }
    };

    const saveMetadata = async () => {
        if (!editing) return;
        setBusy('edit');
        try {
            await api(`documents/${editing.id}`, {
                method: 'POST',
                body: JSON.stringify({
                    title: editing.title.trim(),
                    category: editing.category || '',
                    tags: textToTags(editing.tags),
                    financial_year: editing.financial_year || '',
                    notes: editing.notes || '',
                    expiry_date: editing.expiry_date || null,
                }),
            });
            setEditing(null);
            setMessage('Document details saved.');
            setReader(current => (current ? {...current, reloadKey: Date.now()} : current));
            await loadDocuments();
        } catch (err) {
            setError(err.message || 'Details could not be saved.');
        } finally {
            setBusy('');
        }
    };

    if (bootError) {
        return <div className="docs-page"><style>{DOCUMENTS_CSS}</style><div className="docs-alert error">{bootError}</div></div>;
    }
    if (!boot) {
        return <div className="docs-page"><style>{DOCUMENTS_CSS}</style><div className="docs-empty"><RefreshCw className="docs-spin"/> {L('Loading documents', 'દસ્તાવેજો લોડ થાય છે')}</div></div>;
    }
    if (permissions.view === false) {
        return <div className="docs-page"><style>{DOCUMENTS_CSS}</style><div className="docs-alert warn">{L('You do not have permission to view company documents.', 'તમને કંપનીના દસ્તાવેજો જોવાની પરવાનગી નથી.')}</div></div>;
    }

    const freeBytes = storage?.free_bytes;
    const totalSpace = storage?.total_space_bytes;
    const storageLow = freeBytes != null && (freeBytes < 500 * 1024 * 1024 || (totalSpace && freeBytes / totalSpace < 0.1));
    const storageByCompany = storage?.by_company || [];
    const readyCount = queue.filter(item => item.status === 'ready').length;

    return (
        <div className="docs-page">
            <style>{DOCUMENTS_CSS}</style>

            <section className="docs-card">
                <div className="docs-row" style={{justifyContent: 'space-between'}}>
                    <div>
                        <h3><FolderOpen size={18} style={{verticalAlign: '-3px'}}/> {L('Company Documents', 'કંપનીના દસ્તાવેજો')}</h3>
                        <p>{L('Every company has its own documents. Search reads inside PDFs and photos, in English, Gujarati and Hindi.', 'દરેક કંપનીના દસ્તાવેજો અલગ છે. સર્ચ PDF અને ફોટાની અંદરનું લખાણ પણ શોધે છે.')}</p>
                    </div>
                    <button type="button" className="docs-btn" onClick={downloadZip} disabled={!companyId || busy === 'zip'}>
                        <Archive size={16}/> {busy === 'zip' ? L('Preparing ZIP', 'ZIP બને છે') : `${L('Download ZIP', 'ZIP ડાઉનલોડ')}${year ? ` ${year}` : ''}`}
                    </button>
                </div>

                <div className="docs-companies" style={{marginTop: 13}}>
                    {companies.map(company => {
                        const row = storageByCompany.find(item => String(item.company_id) === String(company.id));
                        return (
                            <button
                                key={company.id}
                                type="button"
                                className={`docs-company ${String(company.id) === String(companyId) ? 'active' : ''}`}
                                onClick={() => { setCompanyId(String(company.id)); setSuggestions([]); }}
                            >
                                <b><Building2 size={16}/> {company.name}</b>
                                <small>{row ? `${row.documents ?? 0} ${L('documents', 'દસ્તાવેજો')} · ${formatBytes(row.bytes)}` : L('Open documents', 'દસ્તાવેજો ખોલો')}</small>
                            </button>
                        );
                    })}
                </div>
                {!companies.length && <div className="docs-alert warn" style={{marginTop: 12}}>{L('No company is available for your account.', 'તમારા એકાઉન્ટ માટે કોઈ કંપની નથી.')}</div>}

                {storage && (
                    <div className="docs-chips" style={{marginTop: 12}}>
                        <span className="docs-chip"><HardDrive size={13}/> {L('Documents storage', 'દસ્તાવેજોની જગ્યા')}: {formatBytes(storage.total_bytes)}</span>
                        {storage.trash_bytes != null && <span className="docs-chip"><Trash2 size={13}/> {L('Trash', 'કચરાપેટી')}: {formatBytes(storage.trash_bytes)}</span>}
                        {freeBytes != null && <span className={`docs-chip ${storageLow ? 'warn' : ''}`}>{L('Free on server', 'સર્વર પર ખાલી')}: {formatBytes(freeBytes)}{totalSpace ? ` / ${formatBytes(totalSpace)}` : ''}</span>}
                        {limits.max_file_mb && <span className="docs-chip">{L('Max file', 'મહત્તમ ફાઇલ')}: {limits.max_file_mb} MB</span>}
                    </div>
                )}
                {storageLow && (
                    <div className="docs-alert warn" style={{marginTop: 10}}>
                        <TriangleAlert size={15} style={{verticalAlign: '-2px'}}/> {L('Server space is running low. Empty the trash or increase hosting space before uploading large files.', 'સર્વરની જગ્યા ઓછી થઈ રહી છે.')}
                    </div>
                )}
            </section>

            {(checklist.length > 0 || reminders.length > 0) && (
                <section className="docs-card">
                    {checklist.length > 0 && (
                        <>
                            <h3>{L('Required documents', 'જરૂરી દસ્તાવેજો')}{selectedCompany ? `: ${selectedCompany.name}` : ''}</h3>
                            <div className="docs-chips" style={{marginTop: 9}}>
                                {checklist.map((row, index) => {
                                    const name = typeof row.category === 'string' ? row.category : (row.category?.label || row.category?.name || row.label || '');
                                    return (
                                        <span key={`${name}-${index}`} className={`docs-chip ${row.present ? 'ok' : 'missing'}`}>
                                            {row.present ? <Check size={13}/> : <TriangleAlert size={13}/>}
                                            {categories.find(item => item.value === name)?.label || name}
                                            {row.present ? ` (${row.count ?? 0})` : ` · ${L('missing', 'બાકી')}`}
                                        </span>
                                    );
                                })}
                            </div>
                        </>
                    )}
                    {reminders.length > 0 && (
                        <div style={{marginTop: checklist.length ? 15 : 0}}>
                            <h3><CalendarClock size={16} style={{verticalAlign: '-3px'}}/> {L('Expiry reminders', 'પૂરું થવાની યાદ')}</h3>
                            <div style={{display: 'grid', gap: 7, marginTop: 9}}>
                                {reminders.map((row, index) => (
                                    <button
                                        key={row.id || row.document_id || index}
                                        type="button"
                                        className="docs-suggestion"
                                        style={{border: '1px solid #f0dfae', background: '#fffaf0', borderRadius: 11}}
                                        onClick={() => (row.id || row.document_id) && openDocument(row)}
                                    >
                                        <b>{row.title || row.document_title || 'Document'}</b>
                                        <small>
                                            {[row.company_name, row.category, row.expiry_date ? `${L('Expires', 'પૂરું થાય')}: ${shortDate(row.expiry_date)}` : '',
                                                row.days_left != null ? (row.days_left < 0 ? `${Math.abs(row.days_left)} ${L('days overdue', 'દિવસ મોડું')}` : `${row.days_left} ${L('days left', 'દિવસ બાકી')}`) : '',
                                            ].filter(Boolean).join(' · ')}
                                        </small>
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </section>
            )}

            {message && <div className="docs-alert ok">{message}</div>}
            {error && <div className="docs-alert error">{error}</div>}

            {permissions.upload && (
                <section className="docs-card">
                    <div
                        className={`docs-drop ${dragOver ? 'over' : ''}`}
                        onDragOver={event => { event.preventDefault(); setDragOver(true); }}
                        onDragLeave={() => setDragOver(false)}
                        onDrop={event => { event.preventDefault(); setDragOver(false); addFiles(event.dataTransfer.files); }}
                    >
                        <FileUp size={30} color="#16a34a"/>
                        <b>{L('Upload to', 'અપલોડ કરો')}: {selectedCompany?.name || '-'}</b>
                        <span className="docs-meta">
                            {L('Drag files here, or choose files. Text is read and photos are compressed in this browser first, then you confirm the details.', 'ફાઇલો અહીં મૂકો અથવા પસંદ કરો. લખાણ પહેલા આ બ્રાઉઝરમાં વંચાય છે, પછી તમે વિગતો ચેક કરો છો.')}
                            {limits.allowed_extensions?.length ? ` ${limits.allowed_extensions.join(', ')}` : ''}
                        </span>
                        <div className="docs-row" style={{justifyContent: 'center'}}>
                            <button type="button" className="docs-btn primary" onClick={() => fileInput.current?.click()} disabled={!companyId}>
                                <Upload size={16}/> {L('Choose files', 'ફાઇલો પસંદ કરો')}
                            </button>
                            <button type="button" className="docs-btn" onClick={() => cameraInput.current?.click()} disabled={!companyId}>
                                <Camera size={16}/> {L('Take photo', 'ફોટો લો')}
                            </button>
                            {readyCount > 1 && (
                                <button type="button" className="docs-btn" onClick={uploadAllReady}>
                                    <Check size={16}/> {L('Upload all ready', 'બધા તૈયાર અપલોડ')} ({readyCount})
                                </button>
                            )}
                        </div>
                        <input
                            ref={fileInput}
                            type="file"
                            multiple
                            hidden
                            accept={(limits.allowed_extensions || []).map(ext => `.${String(ext).replace(/^\./, '')}`).join(',') || undefined}
                            onChange={event => { addFiles(event.target.files); event.target.value = ''; }}
                        />
                        <input
                            ref={cameraInput}
                            type="file"
                            accept="image/*"
                            capture="environment"
                            hidden
                            onChange={event => { addFiles(event.target.files); event.target.value = ''; }}
                        />
                    </div>

                    {queue.length > 0 && (
                        <div className="docs-queue" style={{marginTop: 13}}>
                            {queue.map(item => (
                                <UploadQueueItem
                                    key={item.key}
                                    item={item}
                                    categories={categories}
                                    companyName={companies.find(company => String(company.id) === String(item.companyId))?.name}
                                    L={L}
                                    onChange={form => updateQueueItem(item.key, {form})}
                                    onUpload={allowDuplicate => uploadItem(item, allowDuplicate)}
                                    onRemove={() => setQueue(items => items.filter(row => row.key !== item.key))}
                                    onOpenDuplicate={doc => openDocument(doc)}
                                />
                            ))}
                        </div>
                    )}
                </section>
            )}

            <section className="docs-card">
                <div className="docs-row">
                    <div className="docs-search-wrap">
                        <Search size={17} style={{position: 'absolute', left: 12, top: 13, color: '#64796e'}}/>
                        <input
                            className="docs-input"
                            style={{paddingLeft: 38}}
                            value={query}
                            placeholder={L('Search title, tags or words inside the document', 'નામ, ટેગ કે દસ્તાવેજની અંદરના શબ્દો શોધો')}
                            onChange={event => { setQuery(event.target.value); setSuggestionsOpen(true); }}
                            onFocus={() => setSuggestionsOpen(true)}
                            onBlur={() => setTimeout(() => setSuggestionsOpen(false), 180)}
                        />
                        {suggestionsOpen && suggestions.length > 0 && (
                            <div className="docs-suggestions">
                                {suggestions.map(row => (
                                    <button key={`${row.id}-${row.page_number || ''}`} type="button" className="docs-suggestion" onMouseDown={event => { event.preventDefault(); openDocument(row, row.page_number); }}>
                                        <b><Highlighted text={row.title} query={query}/></b>
                                        <small>{[row.company_name, row.category, row.page_number ? `${L('Page', 'પાનું')} ${row.page_number}` : ''].filter(Boolean).join(' · ')}</small>
                                        {row.snippet && <small><Highlighted text={row.snippet} query={query}/></small>}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    <button type="button" className={`docs-icon-btn ${viewMode === 'grid' ? 'active' : ''}`} title="Grid" onClick={() => setViewMode('grid')}><LayoutGrid size={17}/></button>
                    <button type="button" className={`docs-icon-btn ${viewMode === 'list' ? 'active' : ''}`} title="List" onClick={() => setViewMode('list')}><List size={17}/></button>
                    <button type="button" className="docs-icon-btn" title="Refresh" onClick={loadDocuments}><RefreshCw size={17} className={loading ? 'docs-spin' : ''}/></button>
                </div>

                <div className="docs-chips" style={{marginTop: 11}}>
                    {SCOPES.map(([key, en, gu]) => (
                        <button key={key} type="button" className={`docs-btn small ${scope === key ? 'active' : ''}`} onClick={() => setScope(key)}>
                            {key === 'recent' && <Clock size={13}/>}
                            {key === 'pinned' && <Pin size={13}/>}
                            {key === 'favourites' && <Star size={13}/>}
                            {key === 'trash' && <Trash2 size={13}/>}
                            {L(en, gu)}
                        </button>
                    ))}
                </div>

                <div className="docs-filters" style={{marginTop: 11}}>
                    <select className="docs-select" value={category} onChange={event => setCategory(event.target.value)}>
                        <option value="">{L('All categories', 'બધી કેટેગરી')}</option>
                        {categories.map(row => <option key={row.value} value={row.value}>{row.label}</option>)}
                    </select>
                    <select className="docs-select" value={year} onChange={event => setYear(event.target.value)}>
                        <option value="">{L('All financial years', 'બધા નાણાકીય વર્ષ')}</option>
                        {financialYearOptions().map(row => <option key={row} value={row}>{row}</option>)}
                    </select>
                    <select className="docs-select" value={type} onChange={event => setType(event.target.value)}>
                        {TYPE_FILTERS.map(([value, label]) => <option key={value || 'all'} value={value}>{label}</option>)}
                    </select>
                </div>
            </section>

            {loading && !documents.length ? (
                <div className="docs-card docs-empty"><RefreshCw className="docs-spin"/> {L('Loading', 'લોડ થાય છે')}</div>
            ) : !documents.length ? (
                <div className="docs-card docs-empty">
                    <FolderOpen size={32} color="#9db8a9"/>
                    <b>{scope === 'trash' ? L('Trash is empty', 'કચરાપેટી ખાલી છે') : L('No documents found', 'કોઈ દસ્તાવેજ મળ્યો નથી')}</b>
                    <span className="docs-meta">{debouncedQuery || category || year || type ? L('Try clearing the search or filters.', 'સર્ચ કે ફિલ્ટર સાફ કરીને જુઓ.') : L('Upload the first document for this company.', 'આ કંપનીનો પહેલો દસ્તાવેજ અપલોડ કરો.')}</span>
                </div>
            ) : (
                <div className={viewMode === 'grid' ? 'docs-grid' : 'docs-list'}>
                    {documents.map(doc => (
                        <DocumentCard
                            key={doc.id}
                            doc={doc}
                            list={viewMode === 'list'}
                            query={debouncedQuery}
                            categories={categories}
                            permissions={permissions}
                            trash={scope === 'trash' || !!doc.deleted_at}
                            busy={busy}
                            L={L}
                            onOpen={() => openDocument(doc)}
                            onToggle={field => toggleFlag(doc, field)}
                            onDownload={() => downloadDocument(doc).catch(err => setError(err.message))}
                            onShare={() => setSharing(doc)}
                            onEdit={() => setEditing(metadataForm(doc))}
                            onTrash={() => trashDocument(doc)}
                            onRestore={() => restoreDocument(doc)}
                            onPermanent={() => permanentlyDelete(doc)}
                        />
                    ))}
                </div>
            )}

            <input ref={versionInput} type="file" hidden onChange={chooseVersionFile}/>

            {reader && (
                <DocumentReader
                    key={`${reader.id}-${reader.reloadKey || ''}`}
                    reader={reader}
                    permissions={permissions}
                    categories={categories}
                    L={L}
                    onClose={() => setReader(null)}
                    onDownload={downloadDocument}
                    onShare={doc => setSharing(doc)}
                    onEdit={doc => setEditing(metadataForm(doc))}
                    onNewVersion={startNewVersion}
                    onTrash={trashDocument}
                    onRestore={restoreDocument}
                    onPermanent={permanentlyDelete}
                    onToggle={toggleFlag}
                    onChanged={loadDocuments}
                    onMessage={setMessage}
                />
            )}

            {editing && (
                <div className="docs-modal-back">
                    <div className="docs-modal" role="dialog" aria-label="Edit document details">
                        <div className="docs-row" style={{justifyContent: 'space-between'}}>
                            <h3>{L('Edit details', 'વિગતો બદલો')}</h3>
                            <button type="button" className="docs-icon-btn" onClick={() => setEditing(null)} aria-label="Close"><X size={17}/></button>
                        </div>
                        <MetadataFields form={editing} categories={categories} L={L} onChange={setEditing}/>
                        <div className="docs-row" style={{justifyContent: 'flex-end'}}>
                            <button type="button" className="docs-btn" onClick={() => setEditing(null)}>{L('Cancel', 'રદ કરો')}</button>
                            <button type="button" className="docs-btn primary" onClick={saveMetadata} disabled={busy === 'edit' || !editing.title.trim()}>
                                <Check size={16}/> {L('Save', 'સેવ કરો')}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {versionItem && (
                <div className="docs-modal-back">
                    <div className="docs-modal" role="dialog" aria-label="New version">
                        <div className="docs-row" style={{justifyContent: 'space-between'}}>
                            <h3>{L('New version', 'નવું વર્ઝન')}: {versionItem.doc.title}</h3>
                            <button type="button" className="docs-icon-btn" onClick={() => setVersionItem(null)} aria-label="Close"><X size={17}/></button>
                        </div>
                        <ProcessedSummary item={versionItem} L={L}/>
                        {versionItem.duplicate && <DuplicateNotice duplicate={versionItem.duplicate} L={L} onOpen={doc => { setVersionItem(null); openDocument(doc); }}/>}
                        <div className="docs-row" style={{justifyContent: 'flex-end'}}>
                            <button type="button" className="docs-btn" onClick={() => setVersionItem(null)}>{L('Cancel', 'રદ કરો')}</button>
                            {versionItem.duplicate ? (
                                <button type="button" className="docs-btn primary" onClick={() => uploadVersion(true)}>{L('Upload anyway', 'તો પણ અપલોડ કરો')}</button>
                            ) : (
                                <button type="button" className="docs-btn primary" onClick={() => uploadVersion(false)} disabled={versionItem.status !== 'ready'}>
                                    <Upload size={16}/> {L('Upload new version', 'નવું વર્ઝન અપલોડ કરો')}
                                </button>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {sharing && (
                <ShareModal doc={sharing} L={L} onClose={() => setSharing(null)} onMessage={setMessage}/>
            )}
        </div>
    );
}

function metadataForm(doc) {
    return {
        id: doc.id,
        title: doc.title || '',
        category: doc.category || '',
        tags: tagsToText(doc.tags),
        financial_year: doc.financial_year || '',
        notes: doc.notes || '',
        expiry_date: doc.expiry_date ? String(doc.expiry_date).slice(0, 10) : '',
    };
}

function MetadataFields({form, categories, L, onChange}) {
    const set = (key, value) => onChange({...form, [key]: value});
    return (
        <div style={{display: 'grid', gap: 10}}>
            <label className="docs-label">{L('Title', 'નામ')}
                <input className="docs-input" value={form.title} onChange={event => set('title', event.target.value)}/>
            </label>
            <div className="docs-form-grid">
                <label className="docs-label">{L('Category', 'કેટેગરી')}
                    <select className="docs-select" value={form.category} onChange={event => set('category', event.target.value)}>
                        <option value="">{L('Choose category', 'કેટેગરી પસંદ કરો')}</option>
                        {categories.map(row => <option key={row.value} value={row.value}>{row.label}</option>)}
                    </select>
                </label>
                <label className="docs-label">{L('Financial year', 'નાણાકીય વર્ષ')}
                    <select className="docs-select" value={form.financial_year} onChange={event => set('financial_year', event.target.value)}>
                        <option value="">{L('Not for a year', 'કોઈ વર્ષ નહીં')}</option>
                        {financialYearOptions().map(row => <option key={row} value={row}>{row}</option>)}
                    </select>
                </label>
                <label className="docs-label">{L('Expiry date (if any)', 'પૂરું થવાની તારીખ')}
                    <input className="docs-input" type="date" value={form.expiry_date} onChange={event => set('expiry_date', event.target.value)}/>
                </label>
            </div>
            <label className="docs-label">{L('Tags, separated by comma', 'ટેગ, અલ્પવિરામથી')}
                <input className="docs-input" value={form.tags} placeholder="PGVCL, meter, 66KV" onChange={event => set('tags', event.target.value)}/>
            </label>
            <label className="docs-label">{L('Notes', 'નોંધ')}
                <textarea className="docs-textarea" rows={2} value={form.notes} onChange={event => set('notes', event.target.value)}/>
            </label>
        </div>
    );
}

function ProcessedSummary({item, L}) {
    const processed = item.processed;
    return (
        <div style={{display: 'grid', gap: 7}}>
            <div className="docs-row">
                <b style={{fontSize: 13.5, overflowWrap: 'anywhere'}}>{item.file.name}</b>
                {(item.status === 'processing' || item.status === 'uploading') && <RefreshCw size={15} className="docs-spin"/>}
                <span className="docs-chip">{item.statusText}</span>
            </div>
            {processed && (
                <div className="docs-chips">
                    <span className="docs-chip">{L('Original', 'મૂળ')}: {formatBytes(processed.originalSize)}</span>
                    <span className="docs-chip ok">{L('Upload', 'અપલોડ')}: {formatBytes(processed.uploadFile.size)}
                        {processed.originalSize > processed.uploadFile.size
                            ? ` (${Math.round((1 - processed.uploadFile.size / processed.originalSize) * 100)}% ${L('saved', 'બચત')})`
                            : ''}
                    </span>
                    {processed.pageCount && <span className="docs-chip">{processed.pageCount} {L('pages', 'પાના')}</span>}
                    <span className={`docs-chip ${processed.processingStatus === 'failed' ? 'warn' : ''}`}>
                        {L('Search text', 'સર્ચ લખાણ')}: {processed.processingStatus}
                    </span>
                </div>
            )}
            {processed?.compressionNote && <span className="docs-meta">{processed.compressionNote}</span>}
            {processed?.processingError && (
                <div className={`docs-alert ${processed.processingStatus === 'failed' ? 'error' : 'warn'}`}>{processed.processingError}</div>
            )}
            {item.error && <div className="docs-alert error">{item.error}</div>}
        </div>
    );
}

function DuplicateNotice({duplicate, L, onOpen}) {
    return (
        <div className="docs-alert warn">
            <b>{L('This exact file is already uploaded.', 'આ જ ફાઇલ પહેલેથી અપલોડ છે.')}</b>
            <div style={{margin: '5px 0'}}>{duplicate.title}{duplicate.company_name ? ` · ${duplicate.company_name}` : ''}</div>
            {duplicate.id && <button type="button" className="docs-btn small" onClick={() => onOpen(duplicate)}>{L('Open existing', 'હાલનું ખોલો')}</button>}
        </div>
    );
}

function UploadQueueItem({item, categories, companyName, L, onChange, onUpload, onRemove, onOpenDuplicate}) {
    return (
        <div className="docs-queue-item">
            <div className="docs-row" style={{justifyContent: 'space-between'}}>
                <span className="docs-chip"><Building2 size={13}/> {companyName || '-'}</span>
                <button type="button" className="docs-icon-btn" onClick={onRemove} aria-label="Remove from queue"><X size={16}/></button>
            </div>
            <ProcessedSummary item={item} L={L}/>
            {item.processed && item.status !== 'done' && (
                <>
                    <MetadataFields form={item.form} categories={categories} L={L} onChange={onChange}/>
                    {item.duplicate && <DuplicateNotice duplicate={item.duplicate} L={L} onOpen={onOpenDuplicate}/>}
                    <div className="docs-row" style={{justifyContent: 'flex-end'}}>
                        {item.duplicate ? (
                            <button type="button" className="docs-btn primary" onClick={() => onUpload(true)} disabled={item.status === 'uploading'}>
                                {L('Upload anyway', 'તો પણ અપલોડ કરો')}
                            </button>
                        ) : (
                            <button type="button" className="docs-btn primary" onClick={() => onUpload(false)} disabled={item.status !== 'ready'}>
                                <Upload size={16}/> {item.status === 'uploading' ? L('Uploading', 'અપલોડ થાય છે') : L('Confirm and upload', 'ચેક કરીને અપલોડ કરો')}
                            </button>
                        )}
                    </div>
                </>
            )}
            {item.status === 'done' && <div className="docs-alert ok"><Check size={15} style={{verticalAlign: '-2px'}}/> {L('Uploaded. You can remove this row.', 'અપલોડ થઈ ગયું.')}</div>}
        </div>
    );
}

function DocumentCard({doc, list, query, categories, permissions, trash, busy, L, onOpen, onToggle, onDownload, onShare, onEdit, onTrash, onRestore, onPermanent}) {
    const version = doc.current_version || {};
    const categoryLabel = categories.find(row => row.value === doc.category)?.label || doc.category;
    const body = (
        <div className="docs-item-body">
            <button type="button" className="docs-item-title" onClick={onOpen}>
                {doc.pinned ? '📌 ' : ''}<Highlighted text={doc.title} query={query}/>
            </button>
            <span className="docs-meta">
                {[doc.company_name, categoryLabel, doc.financial_year, shortDate(doc.created_at)].filter(Boolean).join(' · ')}
            </span>
            <span className="docs-meta">
                {[(version.extension || '').toUpperCase(), formatBytes(version.stored_size ?? version.original_size),
                    version.page_count ? `${version.page_count} ${L('pages', 'પાના')}` : '',
                    version.version_number > 1 ? `v${version.version_number}` : '',
                ].filter(Boolean).join(' · ')}
            </span>
            {list && (
                <span className="docs-meta">
                    {[
                        version.uploader_name ? `${L('By', 'દ્વારા')} ${version.uploader_name}` : '',
                        version.created_at ? shortDateTime(version.created_at) : '',
                        doc.expiry_date ? `${L('Expires', 'પૂરું થાય')} ${shortDate(doc.expiry_date)}` : '',
                        version.saving_percent > 0 ? `${Math.round(version.saving_percent)}% ${L('space saved', 'જગ્યા બચી')}` : '',
                        tagsToText(doc.tags),
                    ].filter(Boolean).join(' · ')}
                </span>
            )}
            {version.processing_status === 'failed' && (
                <span className="docs-chip warn"><TriangleAlert size={12}/> {L('Text not searchable', 'લખાણ શોધી શકાતું નથી')}</span>
            )}
            {version.processing_status === 'pending' && <span className="docs-chip">{L('Text reading pending', 'લખાણ વંચાય છે')}</span>}
            {doc.match?.snippet && (
                <div className="docs-snippet">
                    {doc.match.page_number ? <b>{L('Page', 'પાનું')} {doc.match.page_number}: </b> : null}
                    <Highlighted text={doc.match.snippet} query={query}/>
                </div>
            )}
            <div className="docs-row" style={{gap: 6, marginTop: 3}}>
                {trash ? (
                    <>
                        {permissions.delete && <button type="button" className="docs-btn small" onClick={onRestore} disabled={busy === `restore-${doc.id}`}><Undo2 size={13}/> {L('Restore', 'પાછું લાવો')}</button>}
                        {permissions.delete && <button type="button" className="docs-btn small danger" onClick={onPermanent} disabled={busy === `permanent-${doc.id}`}><Trash2 size={13}/> {L('Delete forever', 'કાયમી કાઢો')}</button>}
                    </>
                ) : (
                    <>
                        <button type="button" className={`docs-icon-btn ${doc.pinned ? 'active' : ''}`} style={{width: 34, height: 34}} title={L('Pin', 'પિન')} onClick={() => onToggle('pinned')}><Pin size={15}/></button>
                        <button type="button" className={`docs-icon-btn ${doc.favourite ? 'active' : ''}`} style={{width: 34, height: 34}} title={L('Favourite', 'મનપસંદ')} onClick={() => onToggle('favourite')}><Star size={15}/></button>
                        <button type="button" className="docs-icon-btn" style={{width: 34, height: 34}} title={L('Download', 'ડાઉનલોડ')} onClick={onDownload}><Download size={15}/></button>
                        {permissions.share && <button type="button" className="docs-icon-btn" style={{width: 34, height: 34}} title={L('Share', 'શેર')} onClick={onShare}><Share2 size={15}/></button>}
                        {permissions.edit && <button type="button" className="docs-icon-btn" style={{width: 34, height: 34}} title={L('Edit details', 'વિગતો')} onClick={onEdit}><Pencil size={15}/></button>}
                        {permissions.delete && <button type="button" className="docs-icon-btn" style={{width: 34, height: 34}} title={L('Move to trash', 'કચરાપેટીમાં')} onClick={onTrash}><Trash2 size={15}/></button>}
                    </>
                )}
            </div>
        </div>
    );

    if (list) {
        return (
            <article className="docs-list-item">
                <button type="button" className="docs-thumb" onClick={onOpen}><DocumentThumbnail doc={doc}/></button>
                {body}
            </article>
        );
    }
    return (
        <article className="docs-item">
            <button type="button" className="docs-thumb" onClick={onOpen}><DocumentThumbnail doc={doc}/></button>
            {body}
        </article>
    );
}

function ShareModal({doc, L, onClose, onMessage}) {
    const [days, setDays] = useState(7);
    const [link, setLink] = useState(null);
    const [error, setError] = useState('');
    const [working, setWorking] = useState('');

    const createLink = async () => {
        if (link?.url) return link;
        setWorking('link');
        setError('');
        try {
            const data = await api(`documents/${doc.id}/shares`, {method: 'POST', body: JSON.stringify({days: Number(days)})});
            setLink(data);
            return data;
        } catch (err) {
            setError(err.message || 'Share link could not be created.');
            return null;
        } finally {
            setWorking('');
        }
    };

    const shareActualFile = async () => {
        setWorking('file');
        setError('');
        try {
            const blob = await fetchDocumentBlob(`documents/${doc.id}/file?download=1`);
            const name = doc.current_version?.original_filename || doc.title || 'document';
            const file = new File([blob], name, {type: blob.type || doc.current_version?.mime_type || 'application/octet-stream'});
            if (navigator.canShare?.({files: [file]})) {
                await navigator.share({files: [file], title: doc.title});
                onClose();
                return;
            }
            setError(L('This browser cannot share the actual file. Use the expiring link below.', 'આ બ્રાઉઝર ફાઇલ સીધી શેર કરી શકતું નથી. નીચેની લિંક વાપરો.'));
        } catch (err) {
            if (err.name !== 'AbortError') setError(err.message || 'File could not be shared.');
        } finally {
            setWorking('');
        }
    };

    const whatsappLink = async () => {
        const data = await createLink();
        if (!data?.url) return;
        window.open(`https://wa.me/?text=${encodeURIComponent(`${doc.title}\n${data.url}`)}`, '_blank', 'noopener');
    };

    const copyLink = async () => {
        const data = await createLink();
        if (!data?.url) return;
        try {
            await navigator.clipboard.writeText(data.url);
            onMessage(L('Share link copied.', 'લિંક કોપી થઈ ગઈ.'));
        } catch (_) {
            setError(L('Copy was blocked. Long press the link to copy it.', 'કોપી બ્લોક થઈ. લિંક પર લાંબું દબાવો.'));
        }
    };

    return (
        <div className="docs-modal-back">
            <div className="docs-modal" role="dialog" aria-label="Share document">
                <div className="docs-row" style={{justifyContent: 'space-between'}}>
                    <h3>{L('Share', 'શેર કરો')}: {doc.title}</h3>
                    <button type="button" className="docs-icon-btn" onClick={onClose} aria-label="Close"><X size={17}/></button>
                </div>
                <p className="docs-meta">{L('On a phone, Share actual file sends the real file to WhatsApp. A link works for anyone who has it, until it expires or you revoke it.', 'ફોન પર સાચી ફાઇલ WhatsApp માં જાય છે. લિંક જેની પાસે હોય તે ખોલી શકે છે, સમય પૂરો થાય ત્યાં સુધી.')}</p>
                <button type="button" className="docs-btn primary" onClick={shareActualFile} disabled={!!working}>
                    <Share2 size={16}/> {working === 'file' ? L('Preparing file', 'ફાઇલ તૈયાર થાય છે') : L('Share actual file (WhatsApp on phone)', 'સાચી ફાઇલ શેર કરો')}
                </button>
                <label className="docs-label">{L('Link valid for', 'લિંક કેટલા દિવસ')}
                    <select className="docs-select" value={days} onChange={event => { setDays(event.target.value); setLink(null); }}>
                        <option value={1}>1 {L('day', 'દિવસ')}</option>
                        <option value={7}>7 {L('days', 'દિવસ')}</option>
                        <option value={30}>30 {L('days', 'દિવસ')}</option>
                    </select>
                </label>
                {link?.url && (
                    <div className="docs-alert ok" style={{overflowWrap: 'anywhere'}}>
                        {link.url}
                        {link.expires_at && <div className="docs-meta">{L('Expires', 'પૂરું થાય')}: {shortDateTime(link.expires_at)}</div>}
                    </div>
                )}
                {error && <div className="docs-alert error">{error}</div>}
                <div className="docs-row">
                    <button type="button" className="docs-btn" onClick={createLink} disabled={!!working}><Link2 size={15}/> {L('Create expiring link', 'લિંક બનાવો')}</button>
                    <button type="button" className="docs-btn" onClick={whatsappLink} disabled={!!working}><Share2 size={15}/> WhatsApp {L('link', 'લિંક')}</button>
                    <button type="button" className="docs-btn" onClick={copyLink} disabled={!!working}><Copy size={15}/> {L('Copy link', 'લિંક કોપી')}</button>
                </div>
            </div>
        </div>
    );
}

// One page of the continuous PDF scroll. The wrapper always keeps the
// page's true size, so the scroll height never jumps; the canvas itself is
// only drawn when the page is near the viewport, and stays drawn after that
// so scrolling back never shows a blank page.
function PdfPage({pdf, number, width, height, rotation, scrollRef, onError}) {
    const wrapper = useRef(null);
    const canvas = useRef(null);
    const [near, setNear] = useState(false);
    const [drawn, setDrawn] = useState(false);

    useEffect(() => {
        const el = wrapper.current;
        if (!el || near) return undefined;
        if (!window.IntersectionObserver) { setNear(true); return undefined; }
        const observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) setNear(true);
        }, {root: scrollRef.current || null, rootMargin: '1400px 0px 1400px 0px'});
        observer.observe(el);
        return () => observer.disconnect();
    }, [near, scrollRef]);

    useEffect(() => {
        if (!near || !pdf || !canvas.current) return undefined;
        let cancelled = false;
        let task = null;
        setDrawn(false);
        (async () => {
            const page = await pdf.getPage(number);
            if (cancelled || !canvas.current) return;
            const rotate = ((page.rotate || 0) + rotation) % 360;
            const base = page.getViewport({scale: 1, rotation: rotate});
            const viewport = page.getViewport({scale: width / base.width, rotation: rotate});
            const ratio = Math.min(window.devicePixelRatio || 1, 2);
            canvas.current.width = Math.round(viewport.width * ratio);
            canvas.current.height = Math.round(viewport.height * ratio);
            canvas.current.style.width = `${width}px`;
            canvas.current.style.height = `${height}px`;
            const context = canvas.current.getContext('2d');
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, canvas.current.width, canvas.current.height);
            task = page.render({
                canvasContext: context,
                viewport,
                transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null,
            });
            await task.promise;
            if (!cancelled) setDrawn(true);
        })().catch(err => {
            if (!cancelled && err?.name !== 'RenderingCancelledException') {
                onError(err.message || 'This page could not be drawn.');
            }
        });
        return () => {
            cancelled = true;
            task?.cancel?.();
        };
    }, [near, pdf, number, width, height, rotation, onError]);

    return (
        <div
            ref={wrapper}
            className="docs-pdf-page"
            id={`docs-pdf-page-${number}`}
            data-pdf-page={number}
            style={{width, height}}
        >
            <canvas ref={canvas} style={{width, height}}/>
            {!drawn && <span className="docs-pdf-page-label">{number}</span>}
        </div>
    );
}

function DocumentReader({reader, permissions, categories, L, onClose, onDownload, onShare, onEdit, onNewVersion, onTrash, onRestore, onPermanent, onToggle, onChanged, onMessage}) {
    const [doc, setDoc] = useState(null);
    const [versions, setVersions] = useState([]);
    const [audits, setAudits] = useState([]);
    const [shares, setShares] = useState([]);
    const [versionId, setVersionId] = useState('');
    const [textPages, setTextPages] = useState([]);
    const [processing, setProcessing] = useState({});
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(true);
    const [pageNumber, setPageNumber] = useState(reader.initialPage || 1);
    const [pageCount, setPageCount] = useState(0);
    const [zoom, setZoom] = useState(1);
    const [rotation, setRotation] = useState(0);
    const [panelOpen, setPanelOpen] = useState(false);
    const [search, setSearch] = useState(reader.query || '');
    const [imageUrl, setImageUrl] = useState('');
    const [fileBlob, setFileBlob] = useState(null);
    const [retrying, setRetrying] = useState('');
    const [pdfReady, setPdfReady] = useState(0);
    const [pageSizes, setPageSizes] = useState([]);
    const [scrollWidth, setScrollWidth] = useState(0);

    const root = useRef(null);
    const scroll = useRef(null);
    const pdfRef = useRef(null);
    const anchorPage = useRef(0);
    const pageNumberRef = useRef(pageNumber);
    const scrollFrame = useRef(0);
    pageNumberRef.current = pageNumber;

    const version = versions.find(row => String(row.id) === String(versionId)) || doc?.current_version || {};
    const ext = String(version.extension || extensionOf(version.original_filename || '')).toLowerCase();
    const isPdf = ext === 'pdf';
    const isImage = isImageExtension(ext);

    const loadDetail = useCallback(async () => {
        const data = await api(`documents/${reader.id}`);
        const row = data?.document || data;
        setDoc(row);
        const rows = data?.versions || row?.versions || (row?.current_version ? [row.current_version] : []);
        setVersions(rows);
        setAudits(data?.audits || row?.audits || []);
        setShares(data?.shares || row?.shares || []);
        setVersionId(current => current || String(row?.current_version?.id || rows[0]?.id || ''));
        return row;
    }, [reader.id]);

    useEffect(() => {
        setLoading(true);
        loadDetail()
            .catch(err => setError(err.message || 'Document could not be opened.'))
            .finally(() => setLoading(false));
    }, [loadDetail]);

    useEffect(() => {
        if (!doc || !versionId) return undefined;
        let cancelled = false;
        let objectUrl = '';
        setError('');
        setFileBlob(null);
        setImageUrl('');
        pdfRef.current = null;
        setPageSizes([]);

        const params = new URLSearchParams();
        if (String(versionId) !== String(doc.current_version?.id)) params.set('version_id', versionId);
        const suffix = params.toString() ? `?${params.toString()}` : '';

        api(`documents/${doc.id}/text${suffix}`)
            .then(data => {
                if (cancelled) return;
                setTextPages(normalizePages(data?.pages || []));
                setProcessing({status: data?.processing_status, error: data?.processing_error});
            })
            .catch(() => { if (!cancelled) setTextPages([]); });

        if (isPdf || isImage) {
            fetchDocumentBlob(`documents/${doc.id}/file${suffix}`)
                .then(async blob => {
                    if (cancelled) return;
                    setFileBlob(blob);
                    if (isImage) {
                        objectUrl = URL.createObjectURL(blob);
                        setImageUrl(objectUrl);
                        setPageCount(1);
                        setPageNumber(1);
                    } else {
                        const bytes = new Uint8Array(await blob.arrayBuffer());
                        const pdf = await openPdf(bytes);
                        if (cancelled) { pdf.destroy(); return; }
                        pdfRef.current = pdf;
                        setPdfReady(value => value + 1);
                        setPageCount(pdf.numPages);
                        setPageNumber(current => Math.min(Math.max(1, current), pdf.numPages));
                    }
                })
                .catch(err => { if (!cancelled) setError(err.message || 'File could not be opened. Download it instead.'); });
        } else {
            setPageCount(version.page_count || 0);
        }

        return () => {
            cancelled = true;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            if (pdfRef.current) {
                pdfRef.current.destroy().catch(() => {});
                pdfRef.current = null;
            }
        };
        // version fields are read through ext, which changes with the version
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [doc?.id, versionId, ext]);

    // True size of every page up front (metadata only, no drawing), so all
    // pages can sit in one scroll at their final height from the start.
    useEffect(() => {
        if (!isPdf || !pdfRef.current || !pdfReady) return undefined;
        let cancelled = false;
        const pdf = pdfRef.current;
        (async () => {
            const sizes = [];
            for (let first = 1; first <= pdf.numPages; first += 20) {
                const numbers = [];
                for (let n = first; n < Math.min(first + 20, pdf.numPages + 1); n += 1) numbers.push(n);
                const batch = await Promise.all(numbers.map(async n => {
                    const page = await pdf.getPage(n);
                    const viewport = page.getViewport({scale: 1, rotation: page.rotate || 0});
                    return {width: viewport.width, height: viewport.height};
                }));
                if (cancelled) return;
                sizes.push(...batch);
            }
            if (cancelled) return;
            anchorPage.current = pageNumberRef.current;
            setPageSizes(sizes);
        })().catch(err => {
            if (!cancelled) setError(err.message || 'This PDF could not be opened.');
        });
        return () => { cancelled = true; };
    }, [isPdf, pdfReady]);

    useEffect(() => {
        const el = scroll.current;
        if (!el) return undefined;
        const measure = () => setScrollWidth(current => (
            Math.abs(current - el.clientWidth) > 1 ? el.clientWidth : current
        ));
        measure();
        if (!window.ResizeObserver) return undefined;
        const observer = new ResizeObserver(measure);
        observer.observe(el);
        return () => observer.disconnect();
    }, [doc?.id, pageSizes.length]);

    const scrollToPdfPage = useCallback(number => {
        const box = scroll.current;
        const el = document.getElementById(`docs-pdf-page-${number}`);
        if (!box || !el) return false;
        box.scrollTop += el.getBoundingClientRect().top - box.getBoundingClientRect().top - 12;
        return true;
    }, []);

    // Opening page, and the page the reader was on before a zoom or rotate.
    useEffect(() => {
        if (!anchorPage.current || !pageSizes.length) return undefined;
        const number = anchorPage.current;
        const frame = requestAnimationFrame(() => {
            if (number > 1) scrollToPdfPage(number);
            else if (scroll.current) scroll.current.scrollTop = 0;
            anchorPage.current = 0;
        });
        return () => cancelAnimationFrame(frame);
    }, [pageSizes, zoom, rotation, scrollWidth, scrollToPdfPage]);

    const trackPdfPage = () => {
        if (!isPdf || scrollFrame.current) return;
        scrollFrame.current = requestAnimationFrame(() => {
            scrollFrame.current = 0;
            const box = scroll.current;
            if (!box) return;
            const probe = box.getBoundingClientRect().top + Math.min(180, box.clientHeight / 3);
            let current = 1;
            box.querySelectorAll('[data-pdf-page]').forEach(el => {
                if (el.getBoundingClientRect().top <= probe) current = Number(el.dataset.pdfPage);
            });
            setPageNumber(value => (value === current ? value : current));
        });
    };

    const matches = useMemo(() => {
        const needle = search.trim().toLowerCase();
        if (needle.length < 2) return [];
        return textPages.flatMap(page => {
            const text = String(page.text || '');
            const at = text.toLowerCase().indexOf(needle);
            if (at < 0) return [];
            const count = text.toLowerCase().split(needle).length - 1;
            return [{
                page_number: page.page_number,
                count,
                snippet: `${at > 70 ? '...' : ''}${text.slice(Math.max(0, at - 70), at + needle.length + 90).replace(/\s+/g, ' ')}...`,
            }];
        });
    }, [search, textPages]);

    const filePath = (download = false) => {
        const params = new URLSearchParams();
        if (versionId && String(versionId) !== String(doc?.current_version?.id)) params.set('version_id', versionId);
        if (download) params.set('download', '1');
        return `documents/${doc.id}/file${params.toString() ? `?${params.toString()}` : ''}`;
    };

    const retryProcessing = async () => {
        setRetrying(L('Reading again', 'ફરી વંચાય છે'));
        setError('');
        try {
            if (isPdf || isImage) {
                const blob = fileBlob || await fetchDocumentBlob(filePath());
                const file = new File([blob], version.original_filename || `document.${ext}`, {type: blob.type});
                const processed = await processDocumentFile(file, setRetrying);
                await api(`documents/${doc.id}/pages`, {
                    method: 'POST',
                    body: JSON.stringify({
                        version_id: version.id || null,
                        pages: processed.pages,
                        processing_status: processed.processingStatus,
                        processing_error: processed.processingError || '',
                    }),
                });
                setTextPages(processed.pages);
                setProcessing({status: processed.processingStatus, error: processed.processingError});
                if (processed.processingStatus === 'failed') setError(processed.processingError);
            } else {
                await api(`documents/${doc.id}/retry-processing`, {method: 'POST', body: '{}'});
            }
            onMessage(L('Document text reading finished. Search will use the new text.', 'લખાણ ફરી વંચાઈ ગયું.'));
            await loadDetail();
            await onChanged();
        } catch (err) {
            setError(err.message || 'Text reading could not be retried.');
        } finally {
            setRetrying('');
        }
    };

    const revokeShare = async share => {
        if (!window.confirm(L('Revoke this share link? Anyone holding it will lose access.', 'આ લિંક બંધ કરવી છે?'))) return;
        try {
            await api(`documents/shares/${share.id}/revoke`, {method: 'POST', body: '{}'});
            await loadDetail();
            onMessage(L('Share link revoked.', 'લિંક બંધ થઈ ગઈ.'));
        } catch (err) {
            setError(err.message || 'Link could not be revoked.');
        }
    };

    const goPage = value => {
        const next = Math.min(Math.max(1, Number(value) || 1), Math.max(1, pageCount || 1));
        setPageNumber(next);
        if (isPdf && scrollToPdfPage(next)) return;
        const textPage = document.getElementById(`docs-text-page-${next}`);
        if (textPage) textPage.scrollIntoView({block: 'start'});
        else scroll.current?.scrollTo({top: 0});
    };

    if (loading && !doc) {
        return <div className="docs-reader"><div className="docs-empty" style={{color: '#cfe3d7'}}><RefreshCw className="docs-spin"/> {L('Opening document', 'દસ્તાવેજ ખૂલે છે')}</div></div>;
    }
    if (!doc) {
        return (
            <div className="docs-reader">
                <div className="docs-reader-bar">
                    <button type="button" className="docs-icon-btn" onClick={onClose} aria-label="Close"><X size={18}/></button>
                    <b>{reader.title || 'Document'}</b>
                </div>
                <div style={{padding: 16}}><div className="docs-alert error">{error || 'Document could not be opened.'}</div></div>
            </div>
        );
    }

    const categoryLabel = categories.find(row => row.value === doc.category)?.label || doc.category;
    const trash = !!doc.deleted_at;

    return (
        <div className="docs-reader" ref={root} role="dialog" aria-label={doc.title}>
            <div className="docs-reader-bar">
                <button type="button" className="docs-icon-btn" onClick={onClose} aria-label="Close"><X size={18}/></button>
                <div className="docs-reader-title">
                    <b>{doc.title}</b>
                    <small>{[doc.company_name, categoryLabel, doc.financial_year, version.original_filename].filter(Boolean).join(' · ')}</small>
                </div>
                {isPdf && pageCount > 0 && (
                    <>
                        <button type="button" className="docs-icon-btn" onClick={() => goPage(pageNumber - 1)} disabled={pageNumber <= 1} aria-label="Previous page"><ChevronLeft size={18}/></button>
                        <span style={{fontSize: 12.5, whiteSpace: 'nowrap'}}>
                            <input
                                value={pageNumber}
                                onChange={event => goPage(event.target.value)}
                                inputMode="numeric"
                                style={{width: 46, borderRadius: 7, border: '1px solid #2f5c4c', background: '#21463a', color: '#fff', padding: '6px 4px', textAlign: 'center', font: 'inherit'}}
                                aria-label="Page number"
                            /> / {pageCount}
                        </span>
                        <button type="button" className="docs-icon-btn" onClick={() => goPage(pageNumber + 1)} disabled={pageNumber >= pageCount} aria-label="Next page"><ChevronRight size={18}/></button>
                    </>
                )}
                {(isPdf || isImage) && (
                    <>
                        <button type="button" className="docs-icon-btn" onClick={() => { if (zoom > 0.5) anchorPage.current = pageNumber; setZoom(value => Math.max(0.5, +(value - 0.25).toFixed(2))); }} aria-label="Zoom out"><ZoomOut size={17}/></button>
                        <button type="button" className="docs-icon-btn" onClick={() => { if (zoom < 4) anchorPage.current = pageNumber; setZoom(value => Math.min(4, +(value + 0.25).toFixed(2))); }} aria-label="Zoom in"><ZoomIn size={17}/></button>
                        <button type="button" className="docs-icon-btn" onClick={() => { anchorPage.current = pageNumber; setRotation(value => (value + 90) % 360); }} aria-label="Rotate"><RotateCw size={17}/></button>
                    </>
                )}
                <button
                    type="button"
                    className="docs-icon-btn"
                    aria-label="Fullscreen"
                    onClick={() => (document.fullscreenElement ? document.exitFullscreen() : root.current?.requestFullscreen?.())}
                ><Maximize size={17}/></button>
                <button type="button" className="docs-icon-btn" title={L('Print or open original', 'પ્રિન્ટ')} onClick={() => window.open(documentApiUrl(filePath()), '_blank', 'noopener')}><Printer size={17}/></button>
                <button type="button" className="docs-icon-btn" title={L('Download', 'ડાઉનલોડ')} onClick={() => onDownload(doc, version).catch(err => setError(err.message))}><Download size={17}/></button>
                {permissions.share && !trash && <button type="button" className="docs-icon-btn" title={L('Share', 'શેર')} onClick={() => onShare(doc)}><Share2 size={17}/></button>}
                <button type="button" className={`docs-icon-btn ${panelOpen ? 'active' : ''}`} title={L('Details, versions and history', 'વિગતો')} onClick={() => setPanelOpen(value => !value)}><History size={17}/></button>
            </div>

            <div className="docs-reader-bar" style={{paddingTop: 0}}>
                <div style={{position: 'relative', flex: '1 1 220px'}}>
                    <Search size={15} style={{position: 'absolute', left: 10, top: 11, color: '#a9c4b5'}}/>
                    <input
                        className="docs-input"
                        style={{padding: '8px 10px 8px 32px', background: '#21463a', borderColor: '#2f5c4c', color: '#fff'}}
                        value={search}
                        placeholder={L('Find words in this document', 'આ દસ્તાવેજમાં શબ્દો શોધો')}
                        onChange={event => setSearch(event.target.value)}
                    />
                </div>
                {search.trim().length >= 2 && (
                    <span style={{fontSize: 12, color: '#cfe3d7'}}>
                        {matches.length ? `${matches.reduce((sum, row) => sum + row.count, 0)} ${L('matches on', 'મળ્યા,')} ${matches.length} ${L('pages', 'પાના')}` : L('No match in the read text', 'વાંચેલા લખાણમાં મળ્યું નથી')}
                    </span>
                )}
            </div>
            {matches.length > 0 && (
                <div style={{display: 'flex', gap: 7, overflowX: 'auto', padding: '0 11px 10px', background: '#17352b'}}>
                    {matches.map(row => (
                        <button
                            key={row.page_number}
                            type="button"
                            className={`docs-btn small ${row.page_number === pageNumber ? 'active' : ''}`}
                            style={{flex: '0 0 auto', maxWidth: 330, textAlign: 'left'}}
                            onClick={() => goPage(row.page_number)}
                            title={row.snippet}
                        >
                            {L('Page', 'પાનું')} {row.page_number} ({row.count})
                        </button>
                    ))}
                </div>
            )}

            <div className="docs-reader-main" style={{position: 'relative'}}>
                <div className="docs-reader-scroll" ref={scroll} onScroll={trackPdfPage}>
                    <div className="docs-reader-inner">
                        {error && <div className="docs-alert error" style={{width: 'min(820px,100%)'}}>{error}</div>}
                        {(processing.status === 'failed' || processing.error) && (
                            <div className={`docs-alert ${processing.status === 'failed' ? 'error' : 'warn'}`} style={{width: 'min(820px,100%)'}}>
                                {processing.error || L('Text of this document could not be read for search.', 'આ દસ્તાવેજનું લખાણ સર્ચ માટે વંચાયું નથી.')}
                                {permissions.edit && (
                                    <div style={{marginTop: 8}}>
                                        <button type="button" className="docs-btn small" onClick={retryProcessing} disabled={!!retrying}>
                                            <RefreshCw size={13} className={retrying ? 'docs-spin' : ''}/> {retrying || L('Read text again', 'લખાણ ફરી વાંચો')}
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}

                        {isPdf && (pageSizes.length && pdfRef.current
                            ? pageSizes.map((size, index) => {
                                const sideways = rotation % 180 !== 0;
                                const baseWidth = sideways ? size.height : size.width;
                                const baseHeight = sideways ? size.width : size.height;
                                const available = Math.min(Math.max(280, (scrollWidth || 800) - 24), 980);
                                const width = Math.round(available * zoom);
                                return (
                                    <PdfPage
                                        key={`${pdfReady}-${index + 1}`}
                                        pdf={pdfRef.current}
                                        number={index + 1}
                                        width={width}
                                        height={Math.round(width * baseHeight / baseWidth)}
                                        rotation={rotation}
                                        scrollRef={scroll}
                                        onError={setError}
                                    />
                                );
                            })
                            : !error && <div className="docs-empty" style={{color: '#cfe3d7'}}><RefreshCw className="docs-spin"/> {L('Loading PDF', 'PDF લોડ થાય છે')}</div>)}

                        {isImage && (imageUrl
                            ? (
                                <img
                                    src={imageUrl}
                                    alt={doc.title}
                                    style={{
                                        width: `${Math.round(zoom * 100)}%`,
                                        maxWidth: zoom <= 1 ? '980px' : 'none',
                                        transform: `rotate(${rotation}deg)`,
                                        background: '#fff',
                                    }}
                                />
                            )
                            : !error && <div className="docs-empty" style={{color: '#cfe3d7'}}><RefreshCw className="docs-spin"/> {L('Loading photo', 'ફોટો લોડ થાય છે')}</div>)}

                        {!isPdf && !isImage && (
                            textPages.length ? textPages.map(page => (
                                <div key={page.page_number} className="docs-text-page" id={`docs-text-page-${page.page_number}`}>
                                    <div className="docs-meta" style={{marginBottom: 8}}>{L('Page', 'પાનું')} {page.page_number}</div>
                                    <pre><Highlighted text={page.text} query={search}/></pre>
                                </div>
                            )) : (
                                <div className="docs-text-page">
                                    <div className="docs-empty">
                                        <FileText size={34} color="#3f8c6a"/>
                                        <b>{(ext || 'file').toUpperCase()}</b>
                                        <span className="docs-meta">{L('No text preview is available for this file yet. Download the original file.', 'આ ફાઇલનું લખાણ હજી મળતું નથી. મૂળ ફાઇલ ડાઉનલોડ કરો.')}</span>
                                        <button type="button" className="docs-btn primary" onClick={() => onDownload(doc, version).catch(err => setError(err.message))}>
                                            <Download size={15}/> {L('Download original', 'મૂળ ફાઇલ ડાઉનલોડ')}
                                        </button>
                                    </div>
                                </div>
                            )
                        )}

                        {(isPdf || isImage) && textPages.find(page => page.page_number === pageNumber)?.text && search.trim().length >= 2 && (
                            <div className="docs-text-page">
                                <div className="docs-meta" style={{marginBottom: 8}}>
                                    {L('Read text of page', 'પાનાનું વાંચેલું લખાણ')} {pageNumber}
                                </div>
                                <pre><Highlighted text={textPages.find(page => page.page_number === pageNumber).text} query={search}/></pre>
                            </div>
                        )}
                    </div>
                </div>

                {panelOpen && (
                    <aside className="docs-reader-panel">
                        <div className="docs-row" style={{justifyContent: 'space-between'}}>
                            <h4 style={{margin: 0}}>{L('Details', 'વિગતો')}</h4>
                            <button type="button" className="docs-icon-btn" onClick={() => setPanelOpen(false)} aria-label="Close details"><X size={16}/></button>
                        </div>
                        <div className="docs-meta" style={{fontSize: 12.5, display: 'grid', gap: 4}}>
                            <span><b>{L('Company', 'કંપની')}:</b> {doc.company_name || '-'}</span>
                            <span><b>{L('Category', 'કેટેગરી')}:</b> {categoryLabel || '-'}</span>
                            <span><b>{L('Financial year', 'નાણાકીય વર્ષ')}:</b> {doc.financial_year || '-'}</span>
                            <span><b>{L('Tags', 'ટેગ')}:</b> {tagsToText(doc.tags) || '-'}</span>
                            <span><b>{L('Expiry', 'પૂરું થાય')}:</b> {doc.expiry_date ? shortDate(doc.expiry_date) : '-'}</span>
                            <span><b>{L('File', 'ફાઇલ')}:</b> {version.original_filename || '-'}</span>
                            <span><b>{L('Size', 'કદ')}:</b> {formatBytes(version.original_size)} {L('original', 'મૂળ')}, {formatBytes(version.stored_size)} {L('stored', 'સચવાયેલ')}
                                {version.saving_percent > 0 ? ` (${Math.round(version.saving_percent)}% ${L('saved', 'બચત')})` : ''}</span>
                            {version.compression_note && <span>{version.compression_note}</span>}
                            <span><b>{L('Uploaded', 'અપલોડ')}:</b> {version.uploader_name || '-'} · {shortDateTime(version.created_at)}</span>
                            {doc.notes && <span><b>{L('Notes', 'નોંધ')}:</b> {doc.notes}</span>}
                        </div>

                        <div className="docs-row">
                            {!trash && <button type="button" className={`docs-btn small ${doc.pinned ? 'active' : ''}`} onClick={async () => { await onToggle(doc, 'pinned'); loadDetail().catch(() => {}); }}><Pin size={13}/> {L('Pin', 'પિન')}</button>}
                            {!trash && <button type="button" className={`docs-btn small ${doc.favourite ? 'active' : ''}`} onClick={async () => { await onToggle(doc, 'favourite'); loadDetail().catch(() => {}); }}><Star size={13}/> {L('Favourite', 'મનપસંદ')}</button>}
                            {permissions.edit && !trash && <button type="button" className="docs-btn small" onClick={() => onEdit(doc)}><Pencil size={13}/> {L('Edit', 'બદલો')}</button>}
                            {permissions.upload && !trash && <button type="button" className="docs-btn small" onClick={() => onNewVersion(doc)}><FileUp size={13}/> {L('New version', 'નવું વર્ઝન')}</button>}
                            {permissions.edit && !trash && (
                                <button type="button" className="docs-btn small" onClick={retryProcessing} disabled={!!retrying}>
                                    <RefreshCw size={13} className={retrying ? 'docs-spin' : ''}/> {retrying || L('Read text again', 'લખાણ ફરી વાંચો')}
                                </button>
                            )}
                            {trash && permissions.delete && <button type="button" className="docs-btn small" onClick={() => onRestore(doc)}><Undo2 size={13}/> {L('Restore', 'પાછું લાવો')}</button>}
                            {trash && permissions.delete && <button type="button" className="docs-btn small danger" onClick={() => onPermanent(doc)}><Trash2 size={13}/> {L('Delete forever', 'કાયમી કાઢો')}</button>}
                            {!trash && permissions.delete && <button type="button" className="docs-btn small danger" onClick={() => onTrash(doc)}><Trash2 size={13}/> {L('Trash', 'કચરાપેટી')}</button>}
                        </div>

                        <div>
                            <h4>{L('Versions', 'વર્ઝન')}</h4>
                            <div style={{display: 'grid', gap: 7}}>
                                {versions.map(row => (
                                    <button
                                        key={row.id}
                                        type="button"
                                        className="docs-suggestion"
                                        style={{border: `1px solid ${String(row.id) === String(versionId) ? '#73aa8c' : '#dfe9e2'}`, borderRadius: 11, background: String(row.id) === String(versionId) ? '#eaf6ee' : '#fff'}}
                                        onClick={() => { setVersionId(String(row.id)); setPageNumber(1); setZoom(1); setRotation(0); }}
                                    >
                                        <b>v{row.version_number} · {row.original_filename}</b>
                                        <small>{[formatBytes(row.stored_size ?? row.original_size), row.page_count ? `${row.page_count} ${L('pages', 'પાના')}` : '', row.uploader_name, shortDateTime(row.created_at)].filter(Boolean).join(' · ')}</small>
                                    </button>
                                ))}
                                {!versions.length && <span className="docs-meta">-</span>}
                            </div>
                        </div>

                        {permissions.share && (
                            <div>
                                <h4>{L('Share links', 'શેર લિંક')}</h4>
                                <div style={{display: 'grid', gap: 7}}>
                                    {shares.map(share => (
                                        <div key={share.id} style={{border: '1px solid #dfe9e2', borderRadius: 11, padding: 10, display: 'grid', gap: 5}}>
                                            <span className="docs-meta" style={{overflowWrap: 'anywhere'}}>{share.url || `${L('Link', 'લિંક')} #${share.id}`}</span>
                                            <span className="docs-meta">
                                                {[share.expires_at ? `${L('Expires', 'પૂરું થાય')} ${shortDateTime(share.expires_at)}` : '',
                                                    share.revoked_at ? L('Revoked', 'બંધ કરેલ') : '',
                                                    share.created_by_name || share.creator_name || '',
                                                ].filter(Boolean).join(' · ')}
                                            </span>
                                            {!share.revoked_at && (
                                                <button type="button" className="docs-btn small danger" onClick={() => revokeShare(share)}>{L('Revoke link', 'લિંક બંધ કરો')}</button>
                                            )}
                                        </div>
                                    ))}
                                    {!shares.length && <span className="docs-meta">{L('No share link yet.', 'હજી કોઈ લિંક નથી.')}</span>}
                                </div>
                            </div>
                        )}

                        <div>
                            <h4>{L('History', 'ઇતિહાસ')}</h4>
                            <div style={{display: 'grid', gap: 8}}>
                                {audits.map((row, index) => (
                                    <div key={row.id || index} className="docs-meta" style={{borderLeft: '3px solid #cfe3d7', paddingLeft: 9}}>
                                        <b style={{color: '#17352b'}}>{row.description || [row.action, row.details].filter(Boolean).join(': ') || 'Change'}</b>
                                        <div>{[row.user_name || row.actor_name || row.by, shortDateTime(row.created_at)].filter(Boolean).join(' · ')}</div>
                                    </div>
                                ))}
                                {!audits.length && <span className="docs-meta">-</span>}
                            </div>
                        </div>
                    </aside>
                )}
            </div>
        </div>
    );
}
