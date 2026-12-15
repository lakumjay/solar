import React from 'react';
import {Activity, ArrowRight, BarChart3, Building2, Calendar, ClipboardPlus, Cloud, Factory, MoreHorizontal, Share2, ShieldCheck, Sun, Thermometer, UserCheck, Zap} from 'lucide-react';

// Reference Live Solar phone UI (Jay, 2026-12-15). Real app data only.
// Anything the API does not verify (yesterday percent, full power,
// capacity, fault none, week/month series) is hidden, never invented.

export function heatLossText(pct) {
    const n = Math.round(Math.abs(Number(pct) || 0) * 10) / 10;
    return n <= 0 ? '0%' : `-${n}%`;
}

export function hourlyValue(hf) {
    if (hf?.status === 'current' && hf.remaining_kwh !== undefined && hf.remaining_kwh !== null) return Number(hf.remaining_kwh);
    return Number(hf?.kwh || 0);
}

const num = v => (v === undefined || v === null || v === '' ? null : Number(String(v).replace(/,/g, '')));
const fmt = (v, d = 2) => (v === null || Number.isNaN(v) ? null : v.toLocaleString('en-IN', {minimumFractionDigits: d, maximumFractionDigits: d}));

function SolarPanelsArt() {
    // Owned inline artwork, not a crop of the reference photo.
    const rows = [0, 1, 2];
    return (
        <svg className="lsref-hero-art" viewBox="0 0 260 150" aria-hidden="true" preserveAspectRatio="xMaxYMid slice">
            <defs>
                <linearGradient id="lsrefSky" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0%" stopColor="#0b5d3b"/><stop offset="55%" stopColor="#127a4d"/><stop offset="100%" stopColor="#7cc7e8"/>
                </linearGradient>
                <linearGradient id="lsrefPanel" x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0%" stopColor="#2f6fb4"/><stop offset="100%" stopColor="#102c52"/>
                </linearGradient>
                <radialGradient id="lsrefSun"><stop offset="0%" stopColor="#fff7cc"/><stop offset="100%" stopColor="#fbbf24" stopOpacity="0"/></radialGradient>
            </defs>
            <rect width="260" height="150" fill="url(#lsrefSky)"/>
            <circle cx="222" cy="26" r="34" fill="url(#lsrefSun)"/>
            <circle cx="222" cy="26" r="11" fill="#fde68a"/>
            <path d="M0 118 Q80 100 150 112 T260 104 V150 H0 Z" fill="#166534"/>
            {rows.map(r => (
                <g key={r} transform={`translate(${96 + r * 10} ${58 + r * 24}) skewX(-24)`}>
                    {[0, 1, 2, 3].map(c => (
                        <g key={c} transform={`translate(${c * 38} 0)`}>
                            <rect width="34" height="19" rx="2" fill="url(#lsrefPanel)" stroke="#bcd7f2" strokeWidth="1"/>
                            <path d="M8.5 0V19M17 0V19M25.5 0V19M0 6.3H34M0 12.6H34" stroke="#7fa8cf" strokeWidth="0.7"/>
                        </g>
                    ))}
                </g>
            ))}
        </svg>
    );
}

function FlowIcon({kind}) {
    if (kind === 'solar') return (
        <svg viewBox="0 0 64 44" aria-hidden="true"><circle cx="14" cy="9" r="6" fill="#fbbf24"/><g transform="translate(10 18) skewX(-18)"><rect width="46" height="20" rx="2" fill="#173f6e" stroke="#9fc0e4"/><path d="M11.5 0V20M23 0V20M34.5 0V20M0 6.6H46M0 13.3H46" stroke="#6f97c2"/></g><path d="M24 38v5M46 38v5" stroke="#64748b" strokeWidth="2"/></svg>
    );
    if (kind === 'inverter') return (
        <svg viewBox="0 0 64 44" aria-hidden="true"><rect x="18" y="4" width="28" height="36" rx="5" fill="#eef2f7" stroke="#b6c2d2"/><rect x="24" y="9" width="16" height="5" rx="2" fill="#cbd5e1"/><path d="M34 17l-7 10h6l-3 9 9-12h-6l3-7z" fill="#0f766e"/></svg>
    );
    return (
        <svg viewBox="0 0 64 44" aria-hidden="true" fill="none" stroke="#475569" strokeWidth="1.8"><path d="M32 3v38M14 9h36M18 17h28M32 3L20 41M32 3l12 38M20 41h24M23 28h18M26 18l12 10M38 18L26 28"/></svg>
    );
}

export default function LiveSolarReference({data = {}, weather = {}, predictions = {}, cleaningAlerts = [], can, setPage, attendanceTargetPage, onMore, isEmployee}) {
    const state = predictions.state || {};
    const phase = predictions.phase || state.phase;
    const todayKwh = num(data.today_units_kwh);
    const liveKw = num(data.realtime_power_kw);
    const hasData = todayKwh !== null;
    const isFinal = !!(predictions.is_final || state.is_final);
    const telemetryDown = !!predictions.telemetry_unavailable;
    const companies = Array.isArray(data.companies) ? data.companies : [];
    const hourly = Array.isArray(predictions.hourly_forecast) ? predictions.hourly_forecast : [];
    const under = data.smart_insights?.underperforming_inverters || [];
    const gridDown = !!data.smart_insights?.grid_downtime?.is_down;
    const weatherOk = weather.weather_source === 'open_meteo' && weather.temperature_num !== undefined;
    const heatPct = predictions.heat_loss_pct;
    const irradiance = num(predictions.irradiance_w_m2);

    const powerText = liveKw === null ? null : (liveKw >= 1000 ? `${fmt(liveKw / 1000)} MW` : `${fmt(liveKw)} kW`);
    const status = !hasData ? 'Live data unavailable'
        : telemetryDown ? 'Live data unavailable'
        : phase === 'daytime' ? 'Plant Running'
        : phase === 'after_sunset' ? 'Plant Standby (after sunset)'
        : phase === 'before_sunrise' ? 'Plant Standby (before sunrise)'
        : 'Live Solar';
    const eodLabel = predictions.eod_label || (isFinal ? "Today's Generation (Final Total)" : 'EOD Estimate');
    const eodKwh = predictions.eod_available === false ? null : num(predictions.eod_units_kwh);

    const pvRows = companies.flatMap(c => (c.inverters || [])
        .filter(inv => inv.online && Array.isArray(inv.pv_strings) && inv.pv_strings.length)
        .map(inv => ({
            key: `${c.company_id}-${inv.id}`,
            company: c.company_name,
            name: inv.name,
            totalA: inv.pv_strings.reduce((a, s) => a + (Number(s.current_a) || 0), 0),
            active: inv.pv_strings.filter(s => Number(s.current_a) > 0.1).length,
            count: inv.pv_strings.length,
        })));

    const maxHour = Math.max(1, ...hourly.map(hourlyValue));
    const points = hourly.map((hf, i) => {
        const x = hourly.length === 1 ? 150 : 14 + (i * 272) / (hourly.length - 1);
        const y = 92 - (hourlyValue(hf) / maxHour) * 72;
        return {x, y, hf};
    });

    const quick = [
        {label: 'Live Solar', icon: Activity, cls: 'green', go: () => setPage('dashboard')},
        can('enter_readings') && {label: 'Entry', icon: ClipboardPlus, cls: 'blue', go: () => setPage('entry')},
        {label: 'Attendance', icon: UserCheck, cls: 'purple', go: () => setPage(attendanceTargetPage)},
        can('view_reports') && {label: 'Reports', icon: BarChart3, cls: 'amber', go: () => setPage('reports')},
        {label: 'More', icon: MoreHorizontal, cls: 'slate', go: onMore},
    ].filter(Boolean);

    const shareWhatsapp = () => {
        const lines = [
            'SolarFlow Live Generation Summary',
            `Date: ${new Date().toLocaleDateString('en-GB')}`,
            powerText ? `Current Power: ${powerText}` : null,
            hasData ? `Today: ${fmt(todayKwh)} kWh` : null,
            (!isEmployee && data.total_revenue_rs) ? `Revenue: Rs ${fmt(num(data.total_revenue_rs))}` : null,
            (data.online_count !== undefined && data.total_inverters) ? `Inverters Online: ${data.online_count} / ${data.total_inverters}` : null,
        ].filter(Boolean);
        window.open(`https://api.whatsapp.com/send?text=${encodeURIComponent(lines.join('\n'))}`, '_blank');
    };

    return (
        <div className="lsref">
            {/* 2. Plant status hero */}
            <section className="lsref-hero">
                <SolarPanelsArt/>
                <div className="lsref-hero-shade"/>
                <div className="lsref-hero-body">
                    <span className={`lsref-status ${telemetryDown || !hasData ? 'is-down' : ''}`}><i/>{status}</span>
                    <div className="lsref-hero-value">{hasData ? <>{fmt(todayKwh)} <small>kWh</small></> : 'Unavailable'}</div>
                    <div className="lsref-hero-label">{isFinal ? "Today's Total Generation (Final Total)" : "Today's Total Generation"}</div>
                    <div className="lsref-hero-meta">
                        {companies.length > 0 && <span><Zap size={12}/> {companies.length} Plants Active</span>}
                        {data.last_updated && <span>Updated {data.last_updated}</span>}
                        {!isEmployee && data.total_revenue_rs && <span>₹ {fmt(num(data.total_revenue_rs))}</span>}
                        {hasData && <button type="button" className="lsref-share" onClick={shareWhatsapp}><Share2 size={12}/> Share</button>}
                    </div>
                </div>
            </section>

            {/* 3. Key KPIs */}
            <section className="lsref-kpis">
                <div className="lsref-card lsref-kpi">
                    <span className="lsref-ico green"><Zap size={16}/></span>
                    <small>Current Power</small>
                    <b>{telemetryDown ? 'Unavailable' : (powerText || 'Unavailable')}</b>
                    <em>{telemetryDown ? 'Daytime, live feed 0' : phase === 'daytime' ? 'Live' : 'Standby'}</em>
                </div>
                <div className="lsref-card lsref-kpi">
                    <span className="lsref-ico green"><Calendar size={16}/></span>
                    <small>{isFinal ? 'Final Total' : 'EOD Estimate'}</small>
                    <b>{eodKwh === null ? 'Unavailable' : `${fmt(eodKwh)} kWh`}</b>
                    <em>{isFinal ? (state.sunset ? `Sunset ${state.sunset_time || ''}` : 'After sunset') : predictions.forecast_available ? `Actual + ${fmt(num(predictions.remaining_kwh) || 0, 0)} kWh left` : 'No live estimate'}</em>
                </div>
                <div className="lsref-card lsref-kpi">
                    <span className="lsref-ico amber"><Sun size={16}/></span>
                    <small>Weather Irradiance</small>
                    <b>{irradiance === null ? 'Unavailable' : `${fmt(irradiance, 0)} W/m²`}</b>
                    <em>{predictions.irradiance_is_estimate ? 'Formula estimate' : 'Open-Meteo'}</em>
                </div>
            </section>

            {/* Forecast detail, corrected labels */}
            <section className="lsref-card lsref-forecast">
                <div className="lsref-row-between">
                    <div>
                        <small className="lsref-kicker">{phase === 'daytime' ? `1-HOUR FORECAST (${predictions.time_window || 'Next 60m'})` : 'NEXT GENERATION'}</small>
                        <h3>{telemetryDown ? 'Live data unavailable'
                            : phase === 'daytime' ? `Upcoming Generation · ${predictions.date || 'Today'}`
                            : predictions.next_generation_at ? `Sunrise ${predictions.next_generation_at}${state.sun_times_is_estimate ? ' (estimate)' : ''}` : 'Sunrise time unavailable'}</h3>
                    </div>
                    {phase === 'daytime' && !telemetryDown && <b className="lsref-big">{fmt(num(predictions.next_1h_kwh) || 0)} <small>kWh</small></b>}
                </div>
                {phase === 'daytime' && !telemetryDown && predictions.companies?.length > 0 && (
                    <div className="lsref-pills">{predictions.companies.map(cp => (
                        <span key={cp.company_id}>{cp.company_name.replace(' Green Energy', '').replace(' Solar', '')}: <b>{cp.next_1h_kwh} kWh</b></span>
                    ))}</div>
                )}
                <p className="lsref-note">{eodLabel}{state.sunset ? ` · Sunset ${state.sunset}${state.sun_times_is_estimate ? ' (estimate)' : ''}` : ''}. Forecast is an estimate, not a meter guarantee.</p>
            </section>

            {/* 4. Energy flow */}
            <section className="lsref-card">
                <div className="lsref-row-between"><h3 className="lsref-title"><Activity size={15}/> Energy Flow</h3>
                    <span className={`lsref-live ${data.live ? '' : 'is-down'}`}><i/>{data.live ? 'Live' : 'Feed unavailable'}</span></div>
                <div className="lsref-flow">
                    <div><FlowIcon kind="solar"/><b>Solar</b><span>{telemetryDown ? 'Unavailable' : (powerText || 'Unavailable')}</span></div>
                    <ArrowRight className="lsref-arrow"/>
                    <div><FlowIcon kind="inverter"/><b>Inverter</b><span>{data.online_count !== undefined && data.total_inverters ? `${data.online_count} / ${data.total_inverters} Online` : 'Unavailable'}</span></div>
                    <ArrowRight className="lsref-arrow"/>
                    <div><FlowIcon kind="grid"/><b>Grid</b><span>{gridDown ? 'Outage alert' : data.live ? 'No outage alert' : 'Unavailable'}</span></div>
                </div>
            </section>

            {/* 5. Analytics, heat, weather */}
            <section className="lsref-analytics">
                <div className="lsref-card lsref-graph">
                    <h3 className="lsref-title"><BarChart3 size={15}/> Generation Analytics</h3>
                    <small className="lsref-note">Remaining hours forecast today. Week and month series are not in live data.</small>
                    {points.length >= 2 ? (
                        <>
                            <svg viewBox="0 0 300 108" className="lsref-chart" role="img" aria-label="Remaining hours generation forecast">
                                <path d="M14 92H292M14 56H292M14 20H292" stroke="#e2e8f0"/>
                                <polygon points={`${points[0].x},92 ${points.map(p => `${p.x},${p.y}`).join(' ')} ${points[points.length - 1].x},92`} fill="#16a34a" opacity="0.14"/>
                                <polyline points={points.map(p => `${p.x},${p.y}`).join(' ')} fill="none" stroke="#15803d" strokeWidth="2.5" strokeLinejoin="round"/>
                                {points.map((p, i) => <circle key={i} cx={p.x} cy={p.y} r="3.2" fill="#fff" stroke="#15803d" strokeWidth="2"/>)}
                            </svg>
                            <div className="lsref-chart-labels"><span>{hourly[0].hour}</span><span>{hourly[Math.floor(hourly.length / 2)].hour}</span><span>{hourly[hourly.length - 1].hour}</span></div>
                            <div className="lsref-hourly">{hourly.map((hf, i) => (
                                <span key={i} className={hf.status === 'current' ? 'is-current' : ''}><small>{hf.hour}{hf.status === 'current' ? ' left' : ''}</small><b>{fmt(hourlyValue(hf), 0)} kWh</b></span>
                            ))}</div>
                        </>
                    ) : <p className="lsref-empty">{phase === 'daytime' ? 'Hourly forecast unavailable.' : 'No generation hours left today.'}</p>}
                </div>
                <div className="lsref-side">
                    <div className="lsref-card">
                        <small className="lsref-kicker"><Thermometer size={12}/> HEAT LOSS</small>
                        <b className="lsref-mid">{heatPct === undefined ? 'Unavailable' : heatLossText(heatPct)}</b>
                        <em>{weather.heat_loss?.cell_temp_c !== undefined && weatherOk ? `Cell temp ~${weather.heat_loss.cell_temp_c}°C` : 'Cell temp unavailable'}{predictions.heat_loss_kw !== undefined ? ` · ${predictions.heat_loss_kw} kW` : ''}</em>
                    </div>
                    <div className="lsref-card">
                        <small className="lsref-kicker"><Cloud size={12}/> WEATHER</small>
                        <b className="lsref-mid">{weatherOk ? `${weather.temperature_num}°C` : 'Unavailable'}</b>
                        <em>{weatherOk ? (weather.condition || '') : 'Weather service did not answer'}</em>
                    </div>
                </div>
            </section>

            {/* 6. Alerts and diagnostics summary, detail section stays below */}
            <section className="lsref-card lsref-diag">
                <span className="lsref-ico green"><ShieldCheck size={18}/></span>
                <div>
                    <h3>Plant Smart Diagnostics</h3>
                    <p>{!data.live ? 'Live feed unavailable, diagnostics not verified.'
                        : (cleaningAlerts.length + under.length) > 0 ? 'Alerts need attention. Detail is below.'
                        : 'No cleaning or underperformance alert in live data.'}</p>
                    {data.live && <small>Cleaning alerts: {cleaningAlerts.length} · Underperforming: {under.length} · Grid: {gridDown ? 'Outage alert' : 'No outage alert'}</small>}
                </div>
            </section>

            {/* 7. Quick actions, existing real routes only */}
            <section>
                <h3 className="lsref-title lsref-sec"><Zap size={15}/> Quick Actions</h3>
                <div className="lsref-quick">{quick.map(q => {
                    const Icon = q.icon;
                    return <button type="button" key={q.label} className={`lsref-quick-btn ${q.cls}`} onClick={q.go}><span><Icon size={19}/></span>{q.label}</button>;
                })}</div>
            </section>

            {/* 8. Plants overview */}
            <section className="lsref-card">
                <h3 className="lsref-title"><Building2 size={15}/> Plants &amp; Inverter Overview</h3>
                {companies.length ? <div className="lsref-plants">{companies.map(c => (
                    <div key={c.company_id}>
                        <b>{c.company_name}</b>
                        <span>{c.online_count !== undefined && c.total_count ? `${c.online_count} / ${c.total_count} Online` : 'Online count unavailable'}</span>
                        <small>{c.total_today_kwh !== undefined ? `${fmt(num(c.total_today_kwh))} kWh today` : ''}</small>
                        {c.total_count > 0 && <i className="lsref-bar"><u style={{width: `${Math.min(100, (Number(c.online_count || 0) / c.total_count) * 100)}%`}}/></i>}
                    </div>
                ))}</div> : <p className="lsref-empty">Plant data unavailable.</p>}
            </section>

            {/* 9. PV string live current, online inverters only */}
            <section className="lsref-card">
                <h3 className="lsref-title"><Factory size={15}/> PV String Live Current (A)</h3>
                {pvRows.length ? <div className="lsref-pv">{pvRows.map(r => (
                    <div key={r.key}><small>{r.company}</small><b>{r.name}</b><span>{fmt(r.totalA)} A total</span><em>{r.active} / {r.count} strings active</em></div>
                ))}</div> : <p className="lsref-empty">PV string current unavailable right now. Detail opens in the plant list below when an inverter is online.</p>}
            </section>
        </div>
    );
}
