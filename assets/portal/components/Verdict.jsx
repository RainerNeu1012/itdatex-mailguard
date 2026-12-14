import React from 'react';
import { normalizeReason, scoreText } from '../reasonLabels.js';

const META = {
  clean:      { label: 'CLEAN',      cls: 'mg-verdict--clean' },
  suspicious: { label: 'SUSPICIOUS', cls: 'mg-verdict--susp'  },
  dangerous:  { label: 'DANGEROUS',  cls: 'mg-verdict--danger'},
};

export function VerdictBadge({ verdict, score, status }) {
  if (status === 'pending' || status === 'scanning') {
    return <span className="mg-verdict mg-verdict--pending">PENDING</span>;
  }
  if (status === 'error') {
    return <span className="mg-verdict mg-verdict--err" title="Scan-Fehler">SCAN ERR</span>;
  }
  const meta = META[verdict];
  if (!meta) return null;
  return (
    <span className={'mg-verdict ' + meta.cls} title={typeof score === 'number' ? 'Score ' + score : ''}>
      {meta.label}{typeof score === 'number' ? ' · ' + score : ''}
    </span>
  );
}

export function ReasonsList({ reasons }) {
  if (!Array.isArray(reasons) || reasons.length === 0) return null;
  return (
    <ul className="mg-reasons">
      {reasons.map(normalizeReason).map((r, i) => (
        <li key={i}>
          <strong title={r.rule}>{r.label}</strong>
          <span className="mg-reasons__score" style={r.score < 0 ? { color: 'var(--mg-ok, inherit)' } : r.score === 0 ? { color: 'inherit' } : undefined}>{scoreText(r.score)}</span>
          <span>{r.description}</span>
        </li>
      ))}
    </ul>
  );
}
