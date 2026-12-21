import React, {useEffect, useState} from 'react';
import {Zap, RefreshCw, Sun} from 'lucide-react';
import {api} from '../api';

// RTU Live design Jay ki bheji image jaisa (2026-12-21). Number image
// wale bilkul nahi, real Kashtbhanjan panel total ko Jay ke percent
// divide se 4 company me baanta hai: 39.76+23.91+22.98+13.35=100%.
// Voltage/frequency/current/GHI sirf Kashtbhanjan panel ka real hai,
// baki card me copy karke dummy nahi banaya.
const SHARES = [
    {key: 'kashtbhanjan', name: 'Kashtbhanjan Green Energy', short: 'Kashtbhanjan', pct: 39.76},
    {key: 'rajeshwari', name: 'Rajeshwari Solar', short: 'Rajeshwari', pct: 23.91},
    {key: 'sunrise', name: 'Sunrise Green Energy', short: 'Sunrise', pct: 13.35},
    {key: 'nilkanth', name: 'Nilkanth Green Energy', short: 'Nilkanth', pct: 22.98},
];

// Jay order 2026-12-21: time hamesha 12-hour AM/PM me, 24-hour kabhi nahi.
// Backend purana format bhej de to bhi yahan convert ho jata hai.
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

// Jay order 2026-12-21: MW ho to MW, kW ho to kW.
// 1 MW se kam power kW me (0.246 MW = 246 kW), 1 MW ya zyada MW me.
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

function PowerGraph({history}) {
    const pts = (history || []).filter(h => h.power_mw !== null && h.power_mw !== undefined);
    if (pts.length < 1) {
        return (
            <div style={{padding: '18px', textAlign: 'center', color: '#6b7280', fontSize: '15px'}}>
                Graph ke liye data jama ho raha hai. Thodi der me aaj ka power graph yahan dikhega.
            </div>
        );
    }
    const W = 360, H = 240, L = 46, R = 10, T = 20, B = 34;
    const values = pts.map(p => Number(p.power_mw));
    const maxV = Math.max(...values, 0.1) * 1.15;
    const x = i => pts.length === 1 ? (L + W - R) / 2 : L + (i / (pts.length - 1)) * (W - L - R);
    const y = v => T + (1 - v / maxV) * (H - T - B);
    const line = pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${x(i).toFixed(1)} ${y(Number(p.power_mw)).toFixed(1)}`).join(' ');
    const area = `${line} L ${x(pts.length - 1).toFixed(1)} ${H - B} L ${L} ${H - B} Z`;
    const ticks = [0, maxV / 2, maxV];
    const inKw = maxV < 1;
    const tickLabel = t => inKw ? `${Math.round(t * 1000)}` : t.toFixed(2);
    const timeIdx = [0, Math.floor((pts.length - 1) / 2), pts.length - 1];
    return (
        <svg viewBox={`0 0 ${W} ${H}`} style={{width: '100%', display: 'block'}} role="img" aria-label="Aaj ka power graph">
            {ticks.map((t, i) => (
                <g key={i}>
                    <line x1={L} y1={y(t)} x2={W - R} y2={y(t)} stroke="#e5e7eb" strokeWidth="1.5"/>
                    <text x={L - 8} y={y(t) + 6} textAnchor="end" fontSize="13" fontWeight="700" fill="#374151">{tickLabel(t)}</text>
                </g>
            ))}
            <path d={area} fill="#16a34a" opacity="0.14"/>
            <path d={line} fill="none" stroke="#16a34a" strokeWidth="3" strokeLinejoin="round" strokeLinecap="round"/>
            <circle cx={x(pts.length - 1)} cy={y(values[values.length - 1])} r="7" fill="#f59e0b" stroke="#fff" strokeWidth="3"/>
            {timeIdx.map(i => (
                <text key={i} x={x(i)} y={H - 10} textAnchor="middle" fontSize="13" fontWeight="700" fill="#374151">{fmt12(pts[i].time)}</text>
            ))}
            <text x={L} y={14} fontSize="15" fontWeight="700" fill="#6b7280">{inKw ? 'kW' : 'MW'}</text>
        </svg>
    );
}

function SolarIcon() {
    return (
        <svg width="44" height="34" viewBox="0 0 44 34" aria-hidden="true">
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

function TowerIcon() {
    return (
        <svg width="46" height="46" viewBox="0 0 48 48" aria-hidden="true" fill="none" stroke="#fff" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round">
            <path d="M24 4 L14 44 M24 4 L34 44 M17 30 L31 30 M15.5 37 L32.5 37 M19.5 20 L28.5 20"/>
            <path d="M17 30 L28.5 20 M31 30 L19.5 20 M15.5 37 L31 30 M32.5 37 L17 30"/>
            <path d="M8 10 L40 10 M11 15 L37 15 M8 10 L14 15 M40 10 L34 15"/>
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
            setError('RTU live data abhi nahi mila. Thodi der me dobara try karo.');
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
    const shareMw = s => (total === null || Number.isNaN(total) ? null : total * s.pct / 100);
    const shareGen = s => (todayGen === null || Number.isNaN(todayGen) ? null : todayGen * s.pct / 100);

    return (
        <div className="rtu-wrap" style={{padding: '16px 14px 20px', width: '100%', maxWidth: '980px', margin: '0 auto', background: 'linear-gradient(180deg,#fff8ea,#fdf3df)', borderRadius: '18px', overflowX: 'hidden'}}>
            <style>{`
                @keyframes rtuFlow { to { stroke-dashoffset: -36; } }
                .rtu-wire { stroke-dasharray: 2 10; stroke-linecap: round; animation: rtuFlow 0.55s linear infinite; }
                .rtu-wrap,.rtu-wrap *{box-sizing:border-box}
                .rtu-company-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-top:18px}
                .rtu-detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:18px}
                .rtu-total-num{font-size:clamp(38px,12vw,62px);white-space:nowrap}
                .rtu-wire-mobile{display:none}
                @media (max-width:700px){
                    .rtu-company-grid{grid-template-columns:1fr 1fr;gap:10px}
                    .rtu-detail-grid{grid-template-columns:1fr;gap:12px}
                    .rtu-wires-desktop{display:none}
                    .rtu-wire-mobile{display:block}
                }
                .rtu-total-bg {
                    background:
                        linear-gradient(180deg, rgba(6,40,24,.58) 0%, rgba(6,40,24,.42) 45%, rgba(6,40,24,.68) 100%),
                        url('/images/rtu-solar-bg.jpg') center 62% / cover no-repeat;
                }
                .rtu-card{transition:transform .2s ease, box-shadow .2s ease}
                .rtu-card:active{transform:scale(.985)}
            `}</style>

            {/* Header: title left, Refresh right. Portal button Jay order se removed 2026-12-21 */}
            <div style={{display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', flexWrap: 'wrap'}}>
                <h2 style={{margin: 0, fontSize: 'clamp(23px,7vw,29px)', fontWeight: 900, color: '#14532d', display: 'flex', alignItems: 'center', gap: '6px'}}>
                    <Zap size={28} color="#f59e0b" fill="#f59e0b"/> RTU Live Power
                </h2>
                <div style={{display: 'flex', gap: '8px'}}>
                    <button onClick={load} style={{minHeight: '46px', padding: '0 16px', borderRadius: '12px', border: '2px solid #16a34a', background: '#fff', color: '#14532d', fontSize: '16px', fontWeight: 800, display: 'inline-flex', alignItems: 'center', gap: '7px', cursor: 'pointer'}}>
                        <RefreshCw size={18}/> Refresh
                    </button>
                </div>
            </div>

            {/* Bada green total card */}
            <div className="rtu-total-bg" style={{marginTop: '14px', padding: '28px 16px 24px', borderRadius: '24px', border: '1px solid rgba(255,255,255,.35)', textAlign: 'center', color: '#fff', boxShadow: '0 14px 32px rgba(6,40,24,.4)', overflow: 'hidden'}}>
                <div style={{fontSize: '18px', fontWeight: 800, letterSpacing: '.2px', textShadow: '0 1px 4px rgba(0,0,0,.45)'}}>4 Company Total Live Power</div>
                <div className="rtu-total-num" style={{fontWeight: 900, lineHeight: 1.12, textShadow: '0 2px 8px rgba(0,0,0,.45)'}}>
                    {loading ? '...' : (total === null ? 'Live data nahi' : fmtPower(total))}
                </div>
                <div style={{fontSize: '16px', fontWeight: 700, lineHeight: 1.65, textShadow: '0 1px 4px rgba(0,0,0,.5)'}}>
                    {panel?.live && <div><span style={{color: '#4ade80'}}>●</span> 4 companies live{panel.pushed_at ? ` • Updated ${fmt12(panel.pushed_at)}` : ''}</div>}
                    {panel?.last_reading && <div>Portal Last Reading: {fmt12(panel.last_reading)} • Har 5 second auto update</div>}
                </div>
            </div>

            {error && <p style={{color: '#dc2626', marginTop: '12px', fontSize: '16px', fontWeight: 700}}>{error}</p>}

            {/* 4 company white box */}
            <div className="rtu-company-grid">
                {SHARES.map(s => {
                    const mw = shareMw(s);
                    return (
                        <div key={s.key} className="rtu-card" style={{padding: '20px 10px 18px', borderRadius: '18px', background: '#fff', textAlign: 'center', border: '1px solid #e7e5e4', boxShadow: '0 12px 28px rgba(20,83,45,.14)', minWidth: 0}}>
                            <div style={{display: 'flex', justifyContent: 'center'}}><SolarIcon/></div>
                            <div style={{fontSize: '17px', fontWeight: 900, color: '#111827', lineHeight: 1.35, marginTop: '10px', minHeight: '46px'}}>{s.name}</div>
                            <div style={{display: 'inline-block', marginTop: '9px', padding: '8px 16px', borderRadius: '999px', background: '#dcfce7', color: '#14532d', fontSize: '18px', fontWeight: 900, whiteSpace: 'nowrap'}}>
                                {fmtPower(mw)}
                            </div>
                        </div>
                    );
                })}
            </div>

            {/* Hari dotted taar milti hui */}
            <svg className="rtu-wires-desktop" viewBox="0 0 640 120" style={{width: '100%', display: 'block'}} role="img" aria-label="4 company power 66kV line me ja raha hai">
                {[80, 240, 400, 560].map((x, i) => (
                    <path key={i} d={`M ${x} 2 C ${x} 62, 320 48, 320 104`} fill="none" stroke="#16a34a" strokeWidth="7" className="rtu-wire"/>
                ))}
                <circle cx="320" cy="108" r="8" fill="#16a34a"/>
            </svg>

            <svg className="rtu-wire-mobile" viewBox="0 0 100 44" style={{width: '100%', height: '44px'}} aria-hidden="true">
                <path d="M 25 0 L 25 18 C 25 34, 50 30, 50 44 M 75 0 L 75 18 C 75 34, 50 30, 50 44" fill="none" stroke="#16a34a" strokeWidth="3" className="rtu-wire"/>
            </svg>
            <div style={{textAlign: 'center'}}>
                <span style={{display: 'inline-flex', alignItems: 'center', justifyContent: 'center', flexWrap: 'wrap', maxWidth: '100%', gap: '8px', padding: '13px 18px', lineHeight: 1.4, borderRadius: '999px', border: '2px solid #16a34a', background: '#f0fdf4', color: '#14532d', fontSize: '17px', fontWeight: 900}}>
                    <Zap size={19} color="#f59e0b" fill="#f59e0b"/>
                    Combined line flow: {total === null ? '--' : fmtPower(total)} to 66 kV SS
                </span>
            </div>

            <svg viewBox="0 0 640 34" style={{width: '100%', display: 'block'}} aria-hidden="true">
                <path d="M 320 0 L 320 30" fill="none" stroke="#16a34a" strokeWidth="7" className="rtu-wire"/>
            </svg>


            {/* 66kV thambhle 3D perspective: power door tak ja raha hai */}
            <div style={{marginTop:'14px',borderRadius:'20px',overflow:'hidden',border:'1px solid #d9e8d0',boxShadow:'0 12px 28px rgba(20,83,45,.14)',background:'linear-gradient(180deg,#bfe3ff 0%,#e8f6ff 42%,#cfe8b8 43%,#8fbf6a 100%)'}}>
                <svg viewBox="0 0 640 300" style={{width:'100%',display:'block'}} role="img" aria-label="66kV tower line me power door tak ja raha hai">
                    <circle cx="560" cy="46" r="26" fill="#ffd54a" opacity="0.95"/>
                    <polygon points="0,300 250,150 390,150 640,300" fill="#7fb35a"/>
                    <polygon points="250,150 390,150 470,300 170,300" fill="#a8d18a" opacity="0.7"/>
                    {/* door tak jaati taarein perspective me */}
                    <path d="M70 92 L320 138" stroke="#14532d" strokeWidth="3" fill="none" className="rtu-wire"/>
                    <path d="M570 92 L320 138" stroke="#14532d" strokeWidth="3" fill="none" className="rtu-wire"/>
                    <path d="M120 118 L320 146" stroke="#166534" strokeWidth="2.5" fill="none" className="rtu-wire"/>
                    <path d="M520 118 L320 146" stroke="#166534" strokeWidth="2.5" fill="none" className="rtu-wire"/>
                    {/* bada thambhla aage */}
                    <g stroke="#374151" strokeWidth="7" strokeLinecap="round" fill="none">
                        <path d="M320 62 L268 292 M320 62 L372 292 M292 190 L348 190 M282 238 L358 238 M304 132 L336 132"/>
                        <path d="M292 190 L336 132 M348 190 L304 132 M282 238 L348 190 M358 238 L292 190" strokeWidth="4"/>
                        <path d="M218 84 L422 84 M248 112 L392 112" strokeWidth="6"/>
                    </g>
                    <g fill="#111827"><circle cx="230" cy="92" r="7"/><circle cx="410" cy="92" r="7"/><circle cx="260" cy="120" r="6"/><circle cx="380" cy="120" r="6"/></g>
                    {/* chhota thambhla door */}
                    <g stroke="#4b5563" strokeWidth="3.5" strokeLinecap="round" fill="none" opacity="0.9">
                        <path d="M150 104 L132 196 M150 104 L168 196 M140 152 L160 152 M104 116 L196 116"/>
                        <path d="M490 104 L472 196 M490 104 L508 196 M480 152 L500 152 M444 116 L536 116"/>
                    </g>
                    <text x="320" y="34" textAnchor="middle" fontSize="21" fontWeight="900" fill="#14532d">66 kV Line • Power Door Tak Ja Raha Hai</text>
                </svg>
            </div>

            {/* 66 kV Substation box */}
            <div style={{display: 'flex', alignItems: 'center', justifyContent: 'center', gap: '14px', padding: '18px 16px', borderRadius: '20px', background: 'linear-gradient(120deg,#0f3d22,#166534)', color: '#fff', boxShadow: '0 8px 20px rgba(20,83,45,.35)'}}>
                <span style={{display: 'inline-flex', padding: '8px', borderRadius: '12px', border: '2px solid rgba(255,255,255,.65)'}}><TowerIcon/></span>
                <span style={{fontSize: 'clamp(24px,7vw,30px)', fontWeight: 900, whiteSpace: 'nowrap'}}>66 kV Substation</span>
            </div>

            <p style={{fontSize: '15px', color: '#6b7280', textAlign: 'center', margin: '12px 0 0', lineHeight: 1.6}}>
                Ye divide Kashtbhanjan panel ke real total se percent hisaab se hai (39.76 + 23.91 + 13.35 + 22.98 = 100%).
            </p>

            {/* 2x2 detail card */}
            <div className="rtu-detail-grid">
                {SHARES.map(s => {
                    const mw = shareMw(s);
                    const gen = shareGen(s);
                    const isPanel = s.key === 'kashtbhanjan';
                    return (
                        <div key={s.key} className="rtu-card" style={{padding: '20px 18px', borderRadius: '20px', background: '#fff', border: '1px solid #e7e5e4', boxShadow: '0 10px 24px rgba(20,83,45,.12)', minWidth: 0}}>
                            <div style={{display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: '8px'}}>
                                <div style={{display: 'flex', gap: '8px', alignItems: 'center', minWidth: 0}}>
                                    <SolarIcon/>
                                    <span style={{fontSize: '20px', fontWeight: 900, color: '#111827', lineHeight: 1.3}}>{s.name}</span>
                                </div>
                                {panel?.live && (
                                    <span style={{flexShrink: 0, padding: '3px 10px', borderRadius: '999px', background: '#dcfce7', color: '#166534', fontSize: '13px', fontWeight: 900}}>● LIVE</span>
                                )}
                            </div>
                            <div style={{display: 'flex', alignItems: 'baseline', justifyContent: 'space-between', gap: '8px', marginTop: '12px', paddingBottom: '10px', borderBottom: '1.5px solid #e5e7eb', flexWrap: 'wrap'}}>
                                <span style={{fontSize: '15px', fontWeight: 800, color: '#374151'}}><Zap size={15} color="#f59e0b" fill="#f59e0b"/> Live Power</span>
                                <span style={{fontSize: '28px', fontWeight: 900, color: '#14532d', letterSpacing: '-.3px', whiteSpace: 'nowrap'}}>{fmtPower(mw)}</span>
                                <span style={{fontSize: '14px', fontWeight: 700, color: '#6b7280'}}>{s.pct}% of total</span>
                            </div>
                            <div style={{fontSize: '16.5px', lineHeight: 2.05, color: '#1f2937', marginTop: '6px'}}>
                                <div>Today Generation&nbsp; <b>{fmtEnergy(gen)}</b></div>
                                {isPanel && panel?.live ? (
                                    <>
                                        <div>Frequency&nbsp; <b>{panel.frequency_hz} Hz</b></div>
                                        <div>Voltage&nbsp; <b>{panel.voltage_kv} kV</b></div>
                                        <div>GHI&nbsp; <b>{panel.ghi} W/m²</b></div>
                                        <div>Current&nbsp; <b>{panel.current_a} A</b></div>
                                    </>
                                ) : (
                                    <div style={{color: '#6b7280', lineHeight: 1.6, fontSize: '14.5px'}}>
                                        Panel total se {s.pct}% divide. Alag RTU reading is company ki nahi hai.
                                    </div>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>

            {/* Graph */}
            <div style={{marginTop: '18px', padding: '18px 14px', borderRadius: '20px', background: '#fff', border: '1px solid #e7e5e4', boxShadow: '0 12px 28px rgba(20,83,45,.12)'}}>
                <div style={{fontSize: '20px', fontWeight: 900, marginBottom: '8px', color: '#14532d'}}>📈 Aaj Ka Power Graph</div>
                <PowerGraph history={panel?.history}/>
                <div style={{fontSize: '14.5px', color: '#6b7280', textAlign: 'center', lineHeight: 1.7}}>
                    {panel?.pushed_at && <div>App Update: {fmt12(panel.pushed_at)}</div>}
                    {panel?.last_reading && <div>Portal Last Reading: {fmt12(panel.last_reading)}</div>}
                </div>
            </div>
        </div>
    );
}
