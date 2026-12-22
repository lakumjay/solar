import React, {useEffect, useState} from 'react';
import {Zap, RefreshCw, ChevronRight, ArrowUp, CalendarDays, Clock3, Activity, Gauge} from 'lucide-react';
import {api} from '../api';

// RTU Live design Jay ki bheji image jaisi (2026-12-21 17:56): dark
// green, white card, light background, company color border green
// blue orange purple, font bold saaf. Number image wale bilkul nahi,
// real Kashtbhanjan panel total ko Jay ke percent divide se baanta
// hai: 39.76+23.91+22.98+13.35=100%. Frequency/voltage sirf
// Kashtbhanjan panel ka real hai, baki card me copy dummy nahi.
const SHARES = [
    {key: 'kashtbhanjan', name: 'Kashtbhanjan Green Energy', pct: 39.76, color: '#16a34a'},
    {key: 'rajeshwari', name: 'Rajeshwari Solar', pct: 23.91, color: '#2563eb'},
    {key: 'sunrise', name: 'Sunrise Green Energy', pct: 13.35, color: '#f97316'},
    {key: 'nilkanth', name: 'Nilkanth Green Energy', pct: 22.98, color: '#7c3aed'},
];
const DARK = '#07331f';
const DARK2 = '#0b4d2c';

function fmt12(value) {
    if (!value) return value;
    const str = String(value).trim();
    if (/\b(AM|PM)\b/i.test(str)) return str;
    const m = str.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?/)
        || str.match(/^(\d{2})-(\d{2})-(\d{4})[ T](\d{1,2}):(\d{2})(?::(\d{2}))?/);
    const t = str.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/);
    const conv = (h, mi, sec) => {
        const hh = Number(h);
        const ampm = hh >= 12 ? 'PM' : 'AM';
        const h12 = hh % 12 === 0 ? 12 : hh % 12;
        return `${h12}:${mi}${sec ? ':' + sec : ''} ${ampm}`;
    };
    if (m) {
        const isYmd = m[1].length === 4;
        const date = isYmd ? `${m[3]}-${m[2]}-${m[1]}` : `${m[1]}-${m[2]}-${m[3]}`;
        return `${date} ${conv(m[4], m[5], m[6])}`;
    }
    if (t) return conv(t[1], t[2], t[3]);
    return str;
}

// MW ho to MW, kW ho to kW: 1 MW se kam kW me, 1 MW ya zyada MW me.
function fmtPower(mw) {
    if (mw === null || mw === undefined || Number.isNaN(Number(mw))) return '--';
    const v = Number(mw);
    if (Math.abs(v) < 1) return `${Math.round(v * 1000)} kW`;
    return `${v.toFixed(3)} MW`;
}
function fmtEnergy(mwh) {
    if (mwh === null || mwh === undefined || Number.isNaN(Number(mwh))) return '--';
    const v = Number(mwh);
    if (Math.abs(v) < 1) return `${Math.round(v * 1000)} kWh`;
    return `${v.toFixed(2)} MWh`;
}

// Share generation exact: kWh integer hisaab, MWh me 3 decimal taaki
// 4 company ka jod portal ke Today Generation se point tak mile.
function fmtEnergyShare(mwh) {
    if (mwh === null || mwh === undefined || Number.isNaN(Number(mwh))) return '--';
    const v = Number(mwh);
    if (Math.abs(v) < 1) return `${Math.round(v * 1000)} kWh`;
    return `${v.toFixed(3)} MWh`;
}
function fmtMwh2(mwh) {
    if (mwh === null || mwh === undefined || Number.isNaN(Number(mwh))) return '--';
    return `${Number(mwh).toFixed(2)} MWh`;
}
// Largest-remainder: integer units me baanto, jod total se exact.
function exactShares(totalUnits) {
    if (totalUnits === null || Number.isNaN(totalUnits)) return {};
    const raw = SHARES.map(s => ({key: s.key, exact: totalUnits * s.pct / 100}));
    const base = raw.map(r => Math.floor(r.exact));
    let left = Math.round(totalUnits) - base.reduce((a, b) => a + b, 0);
    const order = raw.map((r, i) => ({i, frac: r.exact - base[i]})).sort((a, b) => b.frac - a.frac);
    for (let n = 0; left > 0 && order.length; n = (n + 1) % order.length) {
        base[order[n].i] += 1;
        left -= 1;
    }
    const out = {};
    SHARES.forEach((s, i) => { out[s.key] = base[i]; });
    return out;
}

function HourlyBars({hourly}) {
    const byHour = {};
    (hourly || []).forEach(h => { byHour[h.hour] = Number(h.mwh); });
    const hours = Array.from({length: 24}, (_, i) => i);
    const maxV = Math.max(0.5, ...hours.map(h => byHour[h] || 0)) * 1.18;
    const W = 360, H = 215, L = 34, R = 6, T = 34, B = 44;
    const bw = (W - L - R) / 24;
    const y = v => T + (1 - v / maxV) * (H - T - B);
    const ticks = [0, 0.25, 0.5, 0.75, 1].map(f => maxV * f);
    return (
        <svg viewBox={`0 0 ${W} ${H}`} style={{width: '100%', display: 'block'}} role="img" aria-label="Hourly Generation">
            {ticks.map((t, i) => (
                <g key={i}>
                    <line x1={L} y1={y(t)} x2={W - R} y2={y(t)} stroke="rgba(255,255,255,.14)" strokeWidth="1" strokeDasharray="4 4"/>
                    <text x={L - 5} y={y(t) + 4} textAnchor="end" fontSize="10.5" fontWeight="700" fill="#9fb3c8">{t.toFixed(2)}</text>
                </g>
            ))}
            {hours.map(h => {
                const v = byHour[h] || 0;
                const x = L + h * bw + bw * 0.18;
                const w = bw * 0.64;
                return (
                    <g key={h}>
                        <rect x={x} y={y(v)} width={w} height={Math.max(0, y(0) - y(v))} rx="2" fill="#1e9bf0"/>
                        <text x={x + w / 2} y={y(v) - 4} textAnchor="start" fontSize="10" fontWeight="800" fill="#7cc4f5"
                              transform={`rotate(-90 ${x + w / 2} ${y(v) - 4})`}>{v.toFixed(2)}</text>
                        <text x={x + w / 2} y={H - 26} textAnchor="middle" fontSize="9.5" fontWeight="700" fill="#9fb3c8">{String(h).padStart(2, '0')}</text>
                    </g>
                );
            })}
            <text x={(L + W - R) / 2} y={H - 6} textAnchor="middle" fontSize="11.5" fontWeight="700" fill="#c7d5e4">Hourly Generation (MWh)</text>
            <text x={11} y={(T + H - B) / 2} textAnchor="middle" fontSize="10.5" fontWeight="700" fill="#9fb3c8"
                  transform={`rotate(-90 11 ${(T + H - B) / 2})`}>Generation (MWh)</text>
        </svg>
    );
}

function ExportImportCards({panel}) {
    const card = {borderRadius: '18px', overflow: 'hidden', background: 'linear-gradient(160deg,#0d2138,#081627)', border: '1px solid #1d3a57', boxShadow: '0 10px 24px rgba(4,20,36,.35)', color: '#fff', padding: '16px 14px 10px'};
    const pill = {display: 'inline-flex', alignItems: 'center', gap: '6px', padding: '5px 12px', borderRadius: '8px', fontSize: '13.5px', fontWeight: 800};
    return (
        <div style={{display: 'grid', gridTemplateColumns: '1fr', gap: '14px', marginTop: '14px'}}>
            <div style={card}>
                <div style={{fontSize: '20px', fontWeight: 900}}>▭ Energy Export</div>
                <div style={{display: 'flex', flexWrap: 'wrap', gap: '8px', alignItems: 'center', marginTop: '10px'}}>
                    <span style={{...pill, background: 'rgba(30,155,240,.18)', color: '#7cc4f5'}}>◷ Realtime:</span>
                    <b style={{fontSize: '19px'}}>{fmtMwh2(panel?.export_total_mwh)}</b>
                </div>
                <div style={{display: 'flex', flexWrap: 'wrap', gap: '8px', alignItems: 'center', marginTop: '8px'}}>
                    <span style={{...pill, background: 'rgba(34,197,94,.16)', color: '#4ade80'}}>☀ Today Generation:</span>
                    <b style={{fontSize: '19px'}}>{fmtMwh2(panel?.today_generation_mwh)}</b>
                </div>
                <div style={{marginTop: '6px'}}>
                    <HourlyBars hourly={panel?.hourly_generation}/>
                </div>
            </div>
            <div style={card}>
                <div style={{fontSize: '20px', fontWeight: 900}}>▭ Energy Import</div>
                <div style={{display: 'flex', flexWrap: 'wrap', gap: '8px', alignItems: 'center', marginTop: '10px'}}>
                    <span style={{...pill, background: 'rgba(245,158,11,.16)', color: '#fbbf24'}}>◷ Realtime:</span>
                    <b style={{fontSize: '19px'}}>{fmtMwh2(panel?.import_total_mwh)}</b>
                </div>
                <div style={{display: 'flex', flexWrap: 'wrap', gap: '8px', alignItems: 'center', marginTop: '8px', paddingBottom: '8px'}}>
                    <span style={{...pill, background: 'rgba(34,197,94,.16)', color: '#4ade80'}}>☀ Today Consumption:</span>
                    <b style={{fontSize: '19px'}}>{fmtMwh2(panel?.today_consumption_mwh)}</b>
                </div>
            </div>
        </div>
    );
}

function SolarIcon({size = 40}) {
    return (
        <svg width={size} height={size * 0.78} viewBox="0 0 44 34" aria-hidden="true" style={{flexShrink: 0}}>
            <circle cx="36" cy="7" r="5" fill="#f59e0b"/>
            <g stroke="#f59e0b" strokeWidth="2" strokeLinecap="round">
                <line x1="36" y1="0" x2="36" y2="1"/><line x1="43" y1="7" x2="42" y2="7"/><line x1="41" y1="2" x2="40" y2="3"/>
            </g>
            <polygon points="4,14 30,14 34,28 0,28" fill="#14532d"/>
            <g stroke="#4ade80" strokeWidth="1.6">
                <line x1="10" y1="14" x2="8" y2="28"/><line x1="17" y1="14" x2="17" y2="28"/><line x1="24" y1="14" x2="26" y2="28"/>
                <line x1="2" y1="21" x2="32" y2="21"/>
            </g>
            <line x1="17" y1="28" x2="17" y2="33" stroke="#14532d" strokeWidth="3"/>
        </svg>
    );
}

function Donut({pct, color}) {
    const r = 26, c = 2 * Math.PI * r;
    return (
        <svg width="64" height="64" viewBox="0 0 64 64" aria-hidden="true" style={{flexShrink: 0}}>
            <circle cx="32" cy="32" r={r} fill="none" stroke="#e5e7eb" strokeWidth="8"/>
            <circle cx="32" cy="32" r={r} fill="none" stroke={color} strokeWidth="8" strokeLinecap="round"
                    strokeDasharray={`${(pct / 100) * c} ${c}`} transform="rotate(-90 32 32)"/>
        </svg>
    );
}

function TowerScene() {
    const tower = (cx, top, bottom, w, sw, opacity = 1) => (
        <g stroke="#1f2937" strokeWidth={sw} strokeLinecap="round" fill="none" opacity={opacity}>
            <path d={`M${cx} ${top} L${cx - w} ${bottom} M${cx} ${top} L${cx + w} ${bottom}`}/>
            <path d={`M${cx - w * 0.62} ${top + (bottom - top) * 0.55} L${cx + w * 0.62} ${top + (bottom - top) * 0.55}`}/>
            <path d={`M${cx - w * 0.8} ${top + (bottom - top) * 0.78} L${cx + w * 0.8} ${top + (bottom - top) * 0.78}`}/>
            <path d={`M${cx - w * 1.7} ${top + 14} L${cx + w * 1.7} ${top + 14}`}/>
            <path d={`M${cx - w * 1.35} ${top + 30} L${cx + w * 1.35} ${top + 30}`}/>
            <path d={`M${cx - w * 0.62} ${top + (bottom - top) * 0.55} L${cx + w * 0.35} ${top + (bottom - top) * 0.3} M${cx + w * 0.62} ${top + (bottom - top) * 0.55} L${cx - w * 0.35} ${top + (bottom - top) * 0.3}`} strokeWidth={sw * 0.6}/>
        </g>
    );
    return (
        <svg viewBox="0 0 640 230" style={{width: '100%', display: 'block'}} role="img" aria-label="66 kV Line">
            <defs>
                <linearGradient id="rtuSky" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stopColor="#a8d8f0"/><stop offset="1" stopColor="#eaf7ff"/>
                </linearGradient>
            </defs>
            <rect x="0" y="0" width="640" height="150" fill="url(#rtuSky)"/>
            <ellipse cx="110" cy="42" rx="52" ry="15" fill="#ffffff" opacity="0.9"/>
            <ellipse cx="520" cy="34" rx="62" ry="16" fill="#ffffff" opacity="0.9"/>
            <polygon points="0,230 0,168 180,140 360,158 640,138 640,230" fill="#8fbf6a"/>
            <polygon points="0,230 0,196 240,172 470,190 640,176 640,230" fill="#5da244"/>
            <path d="M60 66 Q320 118 580 66" fill="none" stroke="#14532d" strokeWidth="3" className="rtu-wire"/>
            <path d="M60 82 Q320 132 580 82" fill="none" stroke="#166534" strokeWidth="2.5" className="rtu-wire"/>
            <path d="M320 52 Q170 96 60 66 M320 52 Q470 96 580 66" fill="none" stroke="#14532d" strokeWidth="2.5" className="rtu-wire"/>
            {tower(320, 34, 214, 44, 6)}
            {tower(88, 52, 198, 30, 4.5, 0.92)}
            {tower(552, 52, 198, 30, 4.5, 0.92)}
            <g fill="#2e7d32">
                <circle cx="176" cy="196" r="15"/><circle cx="468" cy="200" r="17"/>
                <circle cx="36" cy="210" r="13"/><circle cx="610" cy="208" r="14"/>
            </g>
        </svg>
    );
}

function PowerGraph({history}) {
    const pts = (history || []).filter(h => h.power_mw !== null && h.power_mw !== undefined);
    if (pts.length < 1) {
        return <div style={{padding: '22px', textAlign: 'center', color: '#6b7280', fontSize: '15px', fontWeight: 700}}>--</div>;
    }
    const W = 360, H = 210, L = 40, R = 12, T = 26, B = 32;
    const values = pts.map(p => Number(p.power_mw));
    const maxV = Math.max(...values, 0.05) * 1.2;
    const x = i => pts.length === 1 ? (L + W - R) / 2 : L + (i / (pts.length - 1)) * (W - L - R);
    const y = v => T + (1 - v / maxV) * (H - T - B);
    const line = pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${x(i).toFixed(1)} ${y(Number(p.power_mw)).toFixed(1)}`).join(' ');
    const area = `${line} L ${x(pts.length - 1).toFixed(1)} ${H - B} L ${L} ${H - B} Z`;
    const inKw = maxV < 1;
    const ticks = [0, 0.25, 0.5, 0.75, 1].map(f => maxV * f);
    const tickLabel = t => inKw ? `${Math.round(t * 1000)}` : t.toFixed(2);
    const maxI = values.indexOf(Math.max(...values));
    const timeIdx = [...new Set([0, Math.floor((pts.length - 1) / 2), pts.length - 1])];
    const tagX = Math.min(Math.max(x(maxI) - 34, L), W - R - 68);
    const tagY = Math.max(y(values[maxI]) - 26, 2);
    return (
        <svg viewBox={`0 0 ${W} ${H}`} style={{width: '100%', display: 'block'}} role="img" aria-label="Aaj ka power graph">
            {ticks.map((t, i) => (
                <g key={i}>
                    <line x1={L} y1={y(t)} x2={W - R} y2={y(t)} stroke="#e5e7eb" strokeWidth="1"/>
                    <text x={L - 6} y={y(t) + 4} textAnchor="end" fontSize="11" fontWeight="700" fill="#4b5563">{tickLabel(t)}</text>
                </g>
            ))}
            <path d={area} fill="#16a34a" opacity="0.18"/>
            <path d={line} fill="none" stroke="#16a34a" strokeWidth="2.6" strokeLinejoin="round" strokeLinecap="round"/>
            <circle cx={x(maxI)} cy={y(values[maxI])} r="4.5" fill="#14532d" stroke="#fff" strokeWidth="2"/>
            <rect x={tagX} y={tagY} width="68" height="20" rx="6" fill={DARK2}/>
            <text x={tagX + 34} y={tagY + 14} textAnchor="middle" fontSize="11.5" fontWeight="800" fill="#fff">{fmtPower(values[maxI])}</text>
            {timeIdx.map(i => (
                <text key={i} x={x(i)} y={H - 10} textAnchor="middle" fontSize="11" fontWeight="700" fill="#4b5563">{fmt12(pts[i].time)}</text>
            ))}
        </svg>
    );
}

export default function RtuPage() {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(true);
    const load = async () => {
        try {
            const res = await api('rtu/live');
            setData(res);
            setError(null);
        } catch (e) {
            setError('Live data nahi mila');
        } finally {
            setLoading(false);
        }
    };
    useEffect(() => {
        load();
        const timer = setInterval(load, 5000);
        return () => clearInterval(timer);
    }, []);
    const panel = (data?.companies || []).find(c => c.key === 'kashtbhanjan') || null;
    const total = panel?.live ? Number(panel.power_mw) : null;
    const todayGen = panel?.live ? Number(panel.today_generation_mwh) : null;
    const powerKw = exactShares(total === null || Number.isNaN(total) ? null : Math.round(total * 1000));
    const genKwh = exactShares(todayGen === null || Number.isNaN(todayGen) ? null : Math.round(todayGen * 1000));
    const shareMw = s => (powerKw[s.key] === undefined ? null : powerKw[s.key] / 1000);
    const shareGen = s => (genKwh[s.key] === undefined ? null : genKwh[s.key] / 1000);

    return (
        <div className="rtu-wrap" style={{padding: '12px 12px 22px', width: '100%', maxWidth: '860px', margin: '0 auto', background: 'linear-gradient(180deg,#eef7ea,#f7faf3)', borderRadius: '18px', overflowX: 'hidden', fontFamily: 'inherit'}}>
            <style>{`
                @keyframes rtuFlow { to { stroke-dashoffset: -36; } }
                .rtu-wire { stroke-dasharray: 2 10; stroke-linecap: round; animation: rtuFlow 0.55s linear infinite; }
                .rtu-wrap,.rtu-wrap *{box-sizing:border-box}
                .rtu-company-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
                .rtu-total-num{font-size:clamp(40px,13vw,64px);white-space:nowrap;line-height:1.05}
                .rtu-total-bg{background:linear-gradient(100deg,rgba(4,36,22,.88) 0%,rgba(4,36,22,.62) 52%,rgba(4,36,22,.28) 100%),url('/images/rtu-solar-bg.jpg') center 58%/cover no-repeat}
                @media (max-width:380px){.rtu-company-grid{gap:8px}}
            `}</style>

            <div className="rtu-total-bg" style={{borderRadius: '20px', color: '#fff', boxShadow: '0 14px 30px rgba(4,36,22,.35)', overflow: 'hidden', padding: '16px 16px 18px'}}>
                <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px'}}>
                    <div style={{display: 'flex', alignItems: 'center', gap: '10px', minWidth: 0}}>
                        <span style={{display: 'inline-flex', padding: '9px', borderRadius: '999px', background: '#16a34a', flexShrink: 0}}>
                            <Zap size={22} color="#fff" fill="#fff"/>
                        </span>
                        <div>
                            <div style={{fontSize: 'clamp(19px,5.6vw,25px)', fontWeight: 900, lineHeight: 1.15}}>RTU Live Power</div>
                            <div style={{fontSize: '13px', fontWeight: 800, color: '#86efac'}}>
                                <span style={{color: panel?.live ? '#4ade80' : '#fbbf24'}}>●</span> {panel?.live ? 'Online' : 'Offline'}
                            </div>
                        </div>
                    </div>
                    <button onClick={load} aria-label="Refresh" style={{minHeight: '42px', padding: '0 13px', borderRadius: '999px', border: '1.5px solid rgba(255,255,255,.65)', background: 'rgba(255,255,255,.12)', color: '#fff', fontSize: '14px', fontWeight: 800, display: 'inline-flex', alignItems: 'center', gap: '6px', cursor: 'pointer', flexShrink: 0}}>
                        <RefreshCw size={16}/> Refresh
                    </button>
                </div>
                <div style={{display: 'flex', alignItems: 'flex-end', justifyContent: 'space-between', gap: '12px', marginTop: '16px', flexWrap: 'wrap'}}>
                    <div style={{minWidth: 0}}>
                        <div style={{fontSize: '15px', fontWeight: 800}}>4 Company Total Live Power</div>
                        <div className="rtu-total-num" style={{fontWeight: 900}}>
                            {loading ? '...' : (total === null ? '--' : fmtPower(total))}
                        </div>
                    </div>
                    <div style={{background: 'rgba(4,36,22,.55)', border: '1px solid rgba(255,255,255,.28)', borderRadius: '14px', padding: '10px 12px', fontSize: '12.5px', fontWeight: 700, lineHeight: 1.55, minWidth: '148px'}}>
                        <div style={{display: 'flex', gap: '7px'}}><CalendarDays size={15} style={{flexShrink: 0, marginTop: '2px'}}/><span>Updated<br/>{fmt12(panel?.pushed_at) || '--'}</span></div>
                        <div style={{display: 'flex', gap: '7px', marginTop: '7px'}}><Clock3 size={15} style={{flexShrink: 0, marginTop: '2px'}}/><span>Last Reading<br/>{fmt12(panel?.last_reading) || '--'}</span></div>
                    </div>
                </div>
            </div>

            {error && <p style={{color: '#dc2626', marginTop: '12px', fontSize: '15px', fontWeight: 800}}>{error}</p>}

            <div className="rtu-company-grid">
                {SHARES.map(s => (
                    <div key={s.key} style={{display: 'flex', alignItems: 'center', gap: '9px', padding: '14px 10px 14px 12px', borderRadius: '16px', background: '#fff', border: '1px solid #e3ead9', borderLeft: `6px solid ${s.color}`, boxShadow: '0 8px 20px rgba(7,51,31,.10)', minWidth: 0}}>
                        <SolarIcon size={36}/>
                        <div style={{flex: 1, minWidth: 0}}>
                            <div style={{fontSize: '15px', fontWeight: 900, color: '#111827', lineHeight: 1.3}}>{s.name}</div>
                            <div style={{display: 'flex', alignItems: 'center', gap: '4px', marginTop: '5px', fontSize: '19px', fontWeight: 900, color: '#15803d', whiteSpace: 'nowrap'}}>
                                {fmtPower(shareMw(s))} <ArrowUp size={17} strokeWidth={3}/>
                            </div>
                        </div>
                        <ChevronRight size={20} color="#9ca3af" style={{flexShrink: 0}}/>
                    </div>
                ))}
            </div>

            <svg viewBox="0 0 100 30" style={{width: '100%', height: '30px', display: 'block'}} aria-hidden="true">
                <path d="M 25 0 L 25 12 C 25 24, 50 20, 50 30 M 75 0 L 75 12 C 75 24, 50 20, 50 30" fill="none" stroke="#16a34a" strokeWidth="2.4" className="rtu-wire"/>
            </svg>
            <div style={{textAlign: 'center'}}>
                <span style={{display: 'inline-flex', alignItems: 'center', gap: '8px', padding: '10px 20px', borderRadius: '999px', border: '2px solid #16a34a', background: '#f0fdf4', color: DARK, fontSize: '17px', fontWeight: 900, whiteSpace: 'nowrap'}}>
                    <span style={{display: 'inline-flex', padding: '5px', borderRadius: '999px', background: '#16a34a'}}><Zap size={15} color="#fff" fill="#fff"/></span>
                    {total === null ? '--' : fmtPower(total)} • 66 kV SS
                </span>
            </div>
            <svg viewBox="0 0 100 24" style={{width: '100%', height: '24px', display: 'block'}} aria-hidden="true">
                <path d="M 50 0 L 50 24" fill="none" stroke="#16a34a" strokeWidth="2.4" className="rtu-wire"/>
            </svg>

            <div style={{borderRadius: '18px', overflow: 'hidden', border: '1px solid #d9e8d0', boxShadow: '0 10px 24px rgba(7,51,31,.14)', background: '#fff'}}>
                <div style={{textAlign: 'center', paddingTop: '8px'}}>
                    <span style={{display: 'inline-block', padding: '6px 22px', borderRadius: '999px', background: DARK2, color: '#fff', fontSize: '16px', fontWeight: 900}}>66 kV Line</span>
                </div>
                <TowerScene/>
                <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', padding: '14px 16px', background: `linear-gradient(120deg,${DARK},${DARK2})`, color: '#fff'}}>
                    <span style={{fontSize: 'clamp(19px,5.8vw,25px)', fontWeight: 900, whiteSpace: 'nowrap'}}>66 kV Substation</span>
                    <span style={{display: 'inline-flex', alignItems: 'center', gap: '6px', padding: '6px 14px', borderRadius: '999px', background: 'rgba(255,255,255,.14)', border: '1px solid rgba(255,255,255,.35)', fontSize: '13.5px', fontWeight: 800, flexShrink: 0}}>
                        <span style={{color: panel?.live ? '#4ade80' : '#fbbf24'}}>●</span> {panel?.live ? 'Online' : 'Offline'}
                    </span>
                </div>
            </div>

            <ExportImportCards panel={panel}/>

            <div style={{display: 'grid', gridTemplateColumns: '1fr', gap: '12px', marginTop: '14px'}}>
                {SHARES.map(s => {
                    const isPanel = s.key === 'kashtbhanjan';
                    return (
                        <div key={s.key} style={{padding: '16px', borderRadius: '18px', background: '#fff', border: '1px solid #e3ead9', borderLeft: `6px solid ${s.color}`, boxShadow: '0 8px 20px rgba(7,51,31,.10)', minWidth: 0}}>
                            <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '8px'}}>
                                <div style={{display: 'flex', gap: '9px', alignItems: 'center', minWidth: 0}}>
                                    <SolarIcon size={38}/>
                                    <span style={{fontSize: '18px', fontWeight: 900, color: '#111827', lineHeight: 1.3}}>{s.name}</span>
                                </div>
                                {panel?.live && (
                                    <span style={{flexShrink: 0, padding: '4px 12px', borderRadius: '999px', background: '#dcfce7', color: '#166534', fontSize: '12.5px', fontWeight: 900}}>● LIVE</span>
                                )}
                            </div>
                            <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', marginTop: '10px'}}>
                                <div style={{minWidth: 0}}>
                                    <div style={{fontSize: '14px', fontWeight: 800, color: '#4b5563'}}>Live Power</div>
                                    <div style={{fontSize: '30px', fontWeight: 900, color: '#111827', lineHeight: 1.15, whiteSpace: 'nowrap'}}>{fmtPower(shareMw(s))}</div>
                                    <div style={{fontSize: '13.5px', fontWeight: 700, color: '#6b7280'}}>{s.pct}% of total</div>
                                </div>
                                <Donut pct={s.pct} color={s.color}/>
                            </div>
                            <div style={{display: 'flex', flexWrap: 'wrap', gap: '8px 22px', marginTop: '12px', paddingTop: '12px', borderTop: '1.5px solid #eef2e6', fontSize: '14.5px', color: '#374151'}}>
                                <span style={{display: 'inline-flex', alignItems: 'center', gap: '6px'}}>
                                    <Zap size={16} color="#f59e0b" fill="#f59e0b"/>
                                    <span>Today Generation<br/><b style={{color: '#111827', fontSize: '16px'}}>{fmtEnergyShare(shareGen(s))}</b></span>
                                </span>
                                {isPanel && panel?.live && (
                                    <>
                                        <span style={{display: 'inline-flex', alignItems: 'center', gap: '6px'}}>
                                            <Activity size={16} color="#2563eb"/>
                                            <span>Frequency<br/><b style={{color: '#111827', fontSize: '16px'}}>{panel.frequency_hz} Hz</b></span>
                                        </span>
                                        <span style={{display: 'inline-flex', alignItems: 'center', gap: '6px'}}>
                                            <Gauge size={16} color="#16a34a"/>
                                            <span>Voltage<br/><b style={{color: '#111827', fontSize: '16px'}}>{panel.voltage_kv} kV</b></span>
                                        </span>
                                    </>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>

            <div style={{marginTop: '14px', borderRadius: '18px', overflow: 'hidden', background: '#fff', border: '1px solid #e3ead9', boxShadow: '0 10px 24px rgba(7,51,31,.12)'}}>
                <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', padding: '13px 16px', background: `linear-gradient(120deg,${DARK},${DARK2})`, color: '#fff'}}>
                    <span style={{fontSize: '17px', fontWeight: 900}}>Aaj Ka Power Graph</span>
                    <span style={{padding: '5px 14px', borderRadius: '999px', background: 'rgba(255,255,255,.14)', border: '1px solid rgba(255,255,255,.35)', fontSize: '13px', fontWeight: 800}}>Today</span>
                </div>
                <div style={{padding: '10px 8px 4px'}}>
                    <PowerGraph history={panel?.history}/>
                </div>
            </div>
        </div>
    );
}
