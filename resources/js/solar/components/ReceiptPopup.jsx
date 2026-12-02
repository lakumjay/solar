import React, {useEffect, useState} from 'react';
import {ExternalLink, X} from 'lucide-react';

// Same-page receipt viewer: opens as a popup over the ledger instead of a new tab.
// Responsive on mobile and desktop. Closes on the X button, backdrop click, or Escape.
export default function ReceiptPopup({url, title = 'Receipt', onClose}) {
    const [kind, setKind] = useState('loading'); // 'loading' | 'image' | 'frame'

    useEffect(() => {
        let alive = true;
        setKind('loading');
        fetch(url, {method: 'HEAD', credentials: 'same-origin'})
            .then(res => {
                if (!alive) return;
                const type = (res.headers.get('content-type') || '').toLowerCase();
                setKind(type.startsWith('image/') ? 'image' : 'frame');
            })
            .catch(() => {
                if (alive) setKind('image');
            });
        return () => {
            alive = false;
        };
    }, [url]);

    useEffect(() => {
        const onKey = e => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div className="modal-backdrop" onClick={onClose}>
            <div
                className="modal receipt-popup"
                onClick={e => e.stopPropagation()}
                style={{width: 'min(720px, 100%)', padding: '14px'}}
                role="dialog"
                aria-modal="true"
                aria-label={title}
            >
                <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', marginBottom: '10px'}}>
                    <b style={{fontSize: '15px'}}>{title}</b>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Close"
                        style={{
                            display: 'grid',
                            placeItems: 'center',
                            width: '34px',
                            height: '34px',
                            borderRadius: '10px',
                            border: '1px solid #e2e8f0',
                            background: '#f8fafc',
                            color: '#334155',
                            cursor: 'pointer',
                            flexShrink: 0,
                        }}
                    >
                        <X size={18}/>
                    </button>
                </div>

                {kind === 'loading' && (
                    <div style={{padding: '32px 10px', textAlign: 'center', color: '#64748b', fontSize: '13px'}}>
                        Loading receipt...
                    </div>
                )}

                {kind === 'image' && (
                    <img
                        src={url}
                        alt={title}
                        onError={() => setKind('frame')}
                        style={{
                            display: 'block',
                            width: '100%',
                            maxHeight: 'calc(100vh - 190px)',
                            objectFit: 'contain',
                            borderRadius: '10px',
                            background: '#f8fafc',
                        }}
                    />
                )}

                {kind === 'frame' && (
                    <iframe
                        src={url}
                        title={title}
                        style={{
                            display: 'block',
                            width: '100%',
                            height: 'calc(100vh - 190px)',
                            minHeight: '320px',
                            border: '1px solid #e2e8f0',
                            borderRadius: '10px',
                            background: '#fff',
                        }}
                    />
                )}

                <div style={{display: 'flex', justifyContent: 'flex-end', marginTop: '10px'}}>
                    <a
                        href={url}
                        target="_blank"
                        rel="noreferrer"
                        style={{display: 'inline-flex', alignItems: 'center', gap: '5px', color: '#0f766e', fontSize: '12px', fontWeight: 700, textDecoration: 'none'}}
                    >
                        <ExternalLink size={13}/> Open full size
                    </a>
                </div>
            </div>
        </div>
    );
}
