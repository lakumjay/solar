import React, {useEffect, useState} from 'react';
import {Zap, ExternalLink, RefreshCw} from 'lucide-react';
import {api} from '../api';

// RTU Live: Kashtbhanjan panel ka total power Jay ke diye percent divide
// se 4 company me baant kar dikhta hai (total 100%). Real data backend
// relay se har 5 second update hota hai. Dummy number bilkul nahi.
const SHARES = [
    {key: 'kashtbhanjan', name: 'Kashtbhanjan', pct: 39.76},
    {key: 'rajeshwari', name: 'Rajeshwari', pct: 23.91},
    {key: 'nilkanth', name: 'Nilkanth', pct: 22.98},
    {key: 'sunrise', name: 'Sunrise', pct: 13.35},
];

function PowerGraph({history}) {
    const pts = (history || []).filter(h => h.power_mw !== null && h.power_mw !== undefined);
    if (pts.length < 2) {
        return (
            <div style={{padding: '18px', textAlign: 'center', color: '#6b7280', fontSize: '15px'}}>
                Graph ke liye data jama ho raha hai. Thodi der me aaj ka power graph yahan dikhega.
            </div>
        );
    }
    const W = 640, H = 260, L = 58, R = 14, T = 18, B = 38;
    const values = pts.map(p => Number(p.power_mw));
    const maxV = Math.max(...values, 0.1) * 1.15;
    const x = i => L + (i / (pts.length - 1)) * (W - L - R);
    const y = v => T + (1 - v / maxV) * (H - T - B);
    const line = pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${x(i).toFixed(1)} ${y(Number(p.power_mw)).toFixed(1)}`).join(' ');
    const area = `${line} L ${x(pts.length - 1).toFixed(1)} ${H - B} L ${L} ${H - B} Z`;
    const ticks = [0, maxV / 2, maxV];
    const timeIdx = [0, Math.floor((pts.length - 1) / 2), pts.length - 1];
    return (
        <svg viewBox={`0 0 ${W} ${H}`} style={{width: '100%', display: 'block'}} role="img" aria-label="Aaj ka power graph MW">
            {ticks.map((t, i) => (
                <g key={i}>
                    <line x1={L} y1={y(t)} x2={W - R} y2={y(t)} stroke="#e5e7eb" strokeWidth="1.5"/>
                    <text x={L - 8} y={y(t) + 6} textAnchor="end" fontSize="17" fontWeight="700" fill="#374151">{t.toFixed(2)}</text>
                </g>
            ))}
            <path d={area} fill="#16a34a" opacity="0.14"/>
            <path d={line} fill="none" stroke="#16a34a" strokeWidth="4" strokeLinejoin="round" strokeLinecap="round"/>
            <circle cx={x(pts.length - 1)} cy={y(values[values.length - 1])} r="7" fill="#f59e0b" stroke="#fff" strokeWidth="3"/>
            {timeIdx.map(i => (
                <text key={i} x={x(i)} y={H - 10} textAnchor="middle" fontSize="17" fontWeight="700" fill="#374151">{pts[i].time}</text>
            ))}
            <text x={L} y={14} fontSize="15" fontWeight="700" fill="#6b7280">MW</text>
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
    const total = panel?.live ? panel.power_mw : null;
    const todayGen = panel?.live ? panel.today_generation_mwh : null;
    return (
        <div style={{padding: '14px', maxWidth: '980px', margin: '0 auto'}}>
            <style>{`@keyframes rtuFlow { to { stroke-dashoffset: -36; } } .rtu-wire { stroke-dasharray: 10 8; animation: rtuFlow 0.6s linear infinite; }`}</style>
            <h2 style={{margin: '2px 0 12px', fontSize: '26px', fontWeight: 800}}>⚡ RTU Live Power</h2>
            <div style={{display: 'flex', gap: '10px'}}>
                <button className="btn" onClick={load} style={{flex: 1, minHeight: '52px', fontSize: '17px', fontWeight: 700, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: '8px'}}>
                    <RefreshCw size={20}/> Refresh
                </button>
                {data?.portal_url && (
                    <a className="btn" href={data.portal_url} target="_blank" rel="noreferrer" style={{flex: 1, minHeight: '52px', fontSize: '17px', fontWeight: 700, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: '8px'}}>
                        <ExternalLink size={20}/> RTU Portal Open
                    </a>
                )}
            </div>
            <div style={{marginTop: '14px', padding: '22px 16px', borderRadius: '18px', textAlign: 'center', background: 'linear-gradient(135deg,#14532d,#16a34a)', color: '#fff'}}>
                <div style={{fontSize: '17px', fontWeight: 700}}>4 Company Total Live Power</div>
                <div style={{fontSize: '56px', fontWeight: 900, lineHeight: 1.1}}>
                    {loading ? '...' : (total === null || total === undefined ? 'Live data nahi' : `${total} MW`)}
                </div>
                <div style={{fontSize: '15px', lineHeight: 1.6}}>
                    {panel?.pushed_at && <div>App Update: {panel.pushed_at} • Har 5 second auto update</div>}
                    {panel?.last_reading && <div>Portal Last Reading: {panel.last_reading}</div>}
                </div>
            </div>
            {error && <p style={{color: '#dc2626', marginTop: '12px', fontSize: '16px', fontWeight: 700}}>{error}</p>}
            <div style={{display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginTop: '16px'}}>
                {SHARES.map(s => {
                    const mw = total !== null && total !== undefined ? (total * s.pct / 100) : null;
                    const gen = todayGen !== null && todayGen !== undefined ? (todayGen * s.pct / 100) : null;
                    return (
                        <div key={s.key} style={{padding: '16px 12px', borderRadius: '16px', background: '#fff', textAlign: 'center', border: '2.5px solid #16a34a'}}>
                            <div style={{fontSize: '19px', fontWeight: 900, color: '#14532d'}}>{s.name}</div>
                            <div style={{fontSize: '15px', fontWeight: 700, color: '#b45309', marginTop: '2px'}}>{s.pct}% Share</div>
                            <div style={{fontSize: '32px', fontWeight: 900, marginTop: '6px', lineHeight: 1.1}}>
                                {mw === null ? '--' : mw.toFixed(3)}<span style={{fontSize: '17px', fontWeight: 800}}> MW</span>
                            </div>
                            <div style={{fontSize: '15px', color: '#374151', marginTop: '4px'}}>Aaj: {gen === null ? '--' : `${gen.toFixed(2)} MWh`}</div>
                        </div>
                    );
                })}
            </div>
            <svg viewBox="0 0 640 130" style={{width: '100%', marginTop: '6px', display: 'block'}} role="img" aria-label="66kV line live power flow">
                {[90, 250, 410, 570].map((x, i) => (
                    <path key={i} d={`M ${x} 4 C ${x} 55, 320 55, 320 82`} fill="none" stroke="#f59e0b" strokeWidth="6" strokeLinecap="round" className="rtu-wire"/>
                ))}
                <line x1="16" y1="92" x2="624" y2="92" stroke="#f59e0b" strokeWidth="8" strokeLinecap="round" className="rtu-wire"/>
                <text x="320" y="124" textAnchor="middle" fontSize="24" fontWeight="900" fill="#92400e">
                    66kV Line{total !== null && total !== undefined ? ` • ${total} MW live ja raha hai` : ''}
                </text>
            </svg>
            <p style={{fontSize: '15px', color: '#6b7280', textAlign: 'center', margin: '4px 0 0', lineHeight: 1.6}}>
                Ye 4 company ka divide Kashtbhanjan panel ke total se percent hisaab se hai (39.76 + 23.91 + 22.98 + 13.35 = 100%).
            </p>
            <div style={{marginTop: '16px', padding: '16px 12px', borderRadius: '16px', background: '#fff', border: '2px solid #e5e7eb'}}>
                <div style={{fontSize: '20px', fontWeight: 900, marginBottom: '8px'}}>📈 Aaj Ka Power Graph</div>
                <PowerGraph history={panel?.history}/>
            </div>
            {panel?.live && (
                <div style={{marginTop: '16px', padding: '18px', borderRadius: '16px', background: '#fff', border: '2.5px solid #16a34a'}}>
                    <div style={{fontSize: '22px', fontWeight: 900}}><Zap size={22}/> Kashtbhanjan Green Energy</div>
                    <div style={{marginTop: '12px', fontSize: '17px', lineHeight: 2}}>
                        <div>Live Power: <b>{panel.power_mw} MW</b></div>
                        <div>Aaj Generation: <b>{panel.today_generation_mwh} MWh</b></div>
                        <div>Voltage: <b>{panel.voltage_kv} kV</b> • Frequency: <b>{panel.frequency_hz} Hz</b></div>
                        <div>Current: <b>{panel.current_a} A</b> • GHI: <b>{panel.ghi}</b></div>
                        <div style={{color: '#6b7280'}}>Last Reading: {panel.last_reading}</div>
                        {panel.pushed_at && <div style={{color: '#6b7280'}}>App Update: {panel.pushed_at}</div>}
                    </div>
                </div>
            )}
        </div>
    );
}
