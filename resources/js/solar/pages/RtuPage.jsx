import React, {useEffect, useState} from 'react';
import {Zap, ExternalLink, RefreshCw} from 'lucide-react';
import {api} from '../api';

// RTU Live: 4 company divide, total power upar, taaron ke jariye 66kV line
// me live power beh raha animation. Real data backend se aata hai
// (auto login server par hota hai). Jiski RTU login setup nahi hai uska
// number bilkul nahi dikhta, sirf setup baki likha aata hai.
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
        const timer = setInterval(load, 30000);
        return () => clearInterval(timer);
    }, []);

    const companies = data?.companies || [];
    const total = data?.total_power_mw;

    return (
        <div style={{padding: '16px', maxWidth: '980px', margin: '0 auto'}}>
            <style>{`
                @keyframes rtuFlow { to { stroke-dashoffset: -28; } }
                .rtu-wire { stroke-dasharray: 7 7; animation: rtuFlow 0.7s linear infinite; }
                .rtu-wire-off { stroke-dasharray: 4 8; opacity: .35; }
            `}</style>

            <div style={{display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '10px'}}>
                <h2 style={{margin: 0}}>⚡ RTU Live Power</h2>
                <div style={{display: 'flex', gap: '8px'}}>
                    <button className="btn" onClick={load}><RefreshCw size={16}/> Refresh</button>
                    {data?.portal_url && (
                        <a className="btn" href={data.portal_url} target="_blank" rel="noreferrer"
                           style={{display: 'inline-flex', alignItems: 'center', gap: '6px'}}>
                            <ExternalLink size={16}/> RTU Portal Open
                        </a>
                    )}
                </div>
            </div>

            <div style={{
                marginTop: '14px', padding: '18px', borderRadius: '16px', textAlign: 'center',
                background: 'linear-gradient(135deg,#14532d,#16a34a)', color: '#fff',
            }}>
                <div style={{fontSize: '14px', opacity: .9}}>4 Company Total Live Power</div>
                <div style={{fontSize: '42px', fontWeight: 800, lineHeight: 1.1}}>
                    {loading ? '...' : (total === null || total === undefined ? 'Live data nahi' : `${total} MW`)}
                </div>
                <div style={{fontSize: '13px', opacity: .9}}>
                    {data ? `${data.live_companies} company live hai • Check: ${data.checked_at}` : ''}
                </div>
            </div>

            {error && <p style={{color: '#dc2626', marginTop: '12px'}}>{error}</p>}

            {/* Taaron wali 66kV line */}
            <svg viewBox="0 0 920 190" style={{width: '100%', marginTop: '10px'}} role="img" aria-label="66kV line live power flow">
                {companies.map((company, i) => {
                    const x = 120 + i * 230;
                    const live = company.live && company.power_mw > 0;
                    return (
                        <g key={company.key}>
                            <rect x={x - 52} y={18} width={104} height={44} rx={10}
                                  fill={live ? '#dcfce7' : '#f3f4f6'} stroke={live ? '#16a34a' : '#9ca3af'}/>
                            <text x={x} y={38} textAnchor="middle" fontSize="12" fontWeight="700" fill="#14532d">
                                {company.name.split(' ')[0]}
                            </text>
                            <text x={x} y={55} textAnchor="middle" fontSize="12" fill="#374151">
                                {company.live ? `${company.power_mw} MW` : 'Setup baki'}
                            </text>
                            <path d={`M ${x} 62 C ${x} 105, 460 105, 460 138`}
                                  fill="none" stroke={live ? '#f59e0b' : '#9ca3af'} strokeWidth="3"
                                  className={live ? 'rtu-wire' : 'rtu-wire-off'}/>
                        </g>
                    );
                })}
                <line x1="40" y1="150" x2="880" y2="150" stroke="#f59e0b" strokeWidth="4" className="rtu-wire"/>
                <text x="460" y="178" textAnchor="middle" fontSize="15" fontWeight="800" fill="#92400e">
                    66kV Line {total !== null && total !== undefined ? `• ${total} MW live ja raha hai` : ''}
                </text>
            </svg>

            <div style={{display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(210px,1fr))', gap: '12px', marginTop: '8px'}}>
                {companies.map(company => (
                    <div key={company.key} style={{
                        padding: '14px', borderRadius: '14px', background: '#fff',
                        border: `2px solid ${company.live ? '#16a34a' : '#e5e7eb'}`,
                    }}>
                        <div style={{fontWeight: 800}}><Zap size={16}/> {company.name}</div>
                        {company.live ? (
                            <div style={{marginTop: '8px', fontSize: '14px', lineHeight: 1.7}}>
                                <div>Live Power: <b>{company.power_mw} MW</b></div>
                                <div>Aaj Generation: <b>{company.today_generation_mwh} MWh</b></div>
                                <div>Voltage: {company.voltage_kv} kV • Frequency: {company.frequency_hz} Hz</div>
                                <div>Current: {company.current_a} A • GHI: {company.ghi}</div>
                                <div style={{color: '#6b7280'}}>Last Reading: {company.last_reading}</div>
                            </div>
                        ) : (
                            <p style={{marginTop: '8px', fontSize: '14px', color: '#6b7280'}}>
                                {company.configured
                                    ? (company.error || 'Live data abhi nahi mila.')
                                    : 'Is company ka RTU login setup baki hai. Login milte hi live power yahan dikhega.'}
                            </p>
                        )}
                    </div>
                ))}
            </div>
        </div>
    );
}
