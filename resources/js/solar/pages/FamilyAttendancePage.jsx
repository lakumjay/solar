import React, {useEffect, useState} from 'react';
import {api} from '../api';

const TYPES = [
    ['full_day', '✅ Full Day'],
    ['half_day', '🌗 Half Day'],
    ['absent', '❌ Absent'],
];

export default function FamilyAttendancePage() {
    const [data, setData] = useState(null);
    const [choices, setChoices] = useState({});
    const [error, setError] = useState('');
    const [saved, setSaved] = useState('');
    const [saving, setSaving] = useState(false);

    const load = async () => {
        try {
            const rows = await api('attendance/family-today');
            setData(rows);
            const next = {};
            (rows.employees || []).forEach(e => {
                next[e.employee_id] = {
                    day_type: e.status === 'present' ? 'full_day' : (e.status || (e.approved_leave && e.approved_leave.day_part !== 'full_day' ? 'half_day' : 'full_day')),
                    half_day_part: e.half_day_part || 'first_half',
                };
            });
            setChoices(next);
        } catch (e) { setError(e?.message || 'Attendance load nahi hui.'); }
    };
    useEffect(() => { load(); }, []);

    const save = async () => {
        setSaving(true); setError(''); setSaved('');
        try {
            const entries = (data.employees || [])
                .filter(e => e.active && e.approved_leave?.day_part !== 'full_day')
                .map(e => ({employee_id: e.employee_id, ...choices[e.employee_id]}));
            await api('attendance/family-today', {method: 'POST', body: JSON.stringify({attendance_date: data.date, entries})});
            setSaved('✅ Aaj ki attendance save ho gayi.');
            await load();
        } catch (e) { setError(e?.message || 'Save nahi hua, dobara try karo.'); }
        finally { setSaving(false); }
    };

    if (!data) return <div style={{padding: 16}}>{error || 'Loading…'}</div>;
    return (
        <div style={{padding: 16, maxWidth: 760, margin: '0 auto'}}>
            <h2 style={{margin: '4px 0'}}>Family Attendance</h2>
            <p style={{color: '#64748b', marginTop: 0}}>Date: {data.date} · Sirf aaj ki attendance. Selfie ya photo nahi chahiye.</p>
            {error && <p style={{color: '#dc2626', fontWeight: 600}}>{error}</p>}
            {saved && <p style={{color: '#16a34a', fontWeight: 600}}>{saved}</p>}
            {(data.employees || []).map(e => {
                const locked = !e.active || e.approved_leave?.day_part === 'full_day';
                const c = choices[e.employee_id] || {day_type: 'full_day', half_day_part: 'first_half'};
                const set = patch => setChoices(prev => ({...prev, [e.employee_id]: {...c, ...patch}}));
                return (
                    <div key={e.employee_id} style={{border: '1px solid #bbf7d0', borderRadius: 14, padding: 14, marginBottom: 12, background: '#f0fdf4'}}>
                        <div style={{fontWeight: 700}}>{e.name} <span style={{color: '#64748b', fontWeight: 500}}>· {e.employee_code}{e.designation ? ` · ${e.designation}` : ''}</span></div>
                        {e.approved_leave && <div style={{color: '#b45309', fontSize: 13, marginTop: 4}}>Approved leave ({e.approved_leave.day_part.replace('_', ' ')}){locked ? ', admin hi badal sakta hai' : ''}</div>}
                        {!locked && <>
                            <div style={{display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 10}}>
                                {TYPES.map(([value, label]) => (
                                    <button key={value} type="button" onClick={() => set({day_type: value})}
                                        style={{padding: '10px 14px', borderRadius: 10, cursor: 'pointer', fontWeight: 600,
                                            border: c.day_type === value ? '2px solid #16a34a' : '1px solid #cbd5e1',
                                            background: c.day_type === value ? '#dcfce7' : '#fff'}}>{label}</button>
                                ))}
                            </div>
                            {c.day_type === 'half_day' && (
                                <div style={{display: 'flex', gap: 8, marginTop: 8}}>
                                    {[['first_half', 'First Half (morning)'], ['second_half', 'Second Half (afternoon)']].map(([value, label]) => (
                                        <button key={value} type="button" onClick={() => set({half_day_part: value})}
                                            style={{padding: '8px 12px', borderRadius: 10, cursor: 'pointer',
                                                border: c.half_day_part === value ? '2px solid #16a34a' : '1px solid #cbd5e1',
                                                background: c.half_day_part === value ? '#dcfce7' : '#fff'}}>{label}</button>
                                    ))}
                                </div>
                            )}
                        </>}
                    </div>
                );
            })}
            <button type="button" disabled={saving} onClick={save}
                style={{width: '100%', padding: 14, borderRadius: 12, border: 0, background: '#16a34a', color: '#fff', fontWeight: 700, fontSize: 16, cursor: 'pointer'}}>
                {saving ? 'Save ho raha hai…' : 'Save Attendance'}
            </button>
        </div>
    );
}
