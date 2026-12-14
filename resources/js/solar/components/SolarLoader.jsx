import React from 'react';

// Simple loader, shown only while the app is really loading.
// A small sun over a solar panel: the rays turn slowly and the
// panel cells light up one by one. No fake percent, no delay.
const RAYS = [0, 45, 90, 135, 180, 225, 270, 315];
const CELLS = [
    [18, 58], [39, 58], [60, 58],
    [18, 72], [39, 72], [60, 72],
];

export default function SolarLoader({inline = false}) {
    return (
        <div className={`solar-loader${inline ? ' inline' : ''}`} role="status" aria-label="Loading SolarFlow">
            <svg width="96" height="92" viewBox="0 0 96 92" aria-hidden="true">
                <g className="solar-loader-rays" stroke="#e9b949" strokeWidth="3" strokeLinecap="round">
                    {RAYS.map(deg => (
                        <line key={deg} x1="48" y1="10" x2="48" y2="16" transform={`rotate(${deg} 48 30)`}/>
                    ))}
                </g>
                <circle className="solar-loader-sun" cx="48" cy="30" r="10" fill="#e9b949"/>
                <rect x="13" y="53" width="70" height="33" rx="5" fill="#0d3a30"/>
                {CELLS.map(([x, y], i) => (
                    <rect
                        key={i}
                        className="solar-loader-cell"
                        x={x}
                        y={y}
                        width="18"
                        height="11"
                        rx="2"
                        fill="#d7e9df"
                        style={{animationDelay: `${i * 0.16}s`}}
                    />
                ))}
            </svg>
            <div className="solar-loader-word">Solar<span>Flow</span></div>
            <div className="solar-loader-note">Loading…</div>
        </div>
    );
}
