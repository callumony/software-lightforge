/** Draws the original Fernhollow fixture artwork and PDF. Output is deterministic. Usage: node scripts/make-fixture-media.ts */
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import { REPO_ROOT } from '../src/paths.ts';

const out = path.join(REPO_ROOT, 'fixtures/fernhollow');
const wheel = (cx: number, cy: number, r: number, spokes = 24, tyre = '#26332e'): string => {
  let s = `<circle cx="${cx}" cy="${cy}" r="${r}" fill="none" stroke="${tyre}" stroke-width="${r * 0.09}"/><circle cx="${cx}" cy="${cy}" r="${r * 0.9}" fill="none" stroke="#b9c4be" stroke-width="${r * 0.05}"/>`;
  for (let i = 0; i < spokes; i++) {
    const a = (i / spokes) * Math.PI * 2;
    const b = a + (i % 2 ? 0.5 : -0.5);
    s += `<line x1="${cx + Math.cos(b) * r * 0.1}" y1="${cy + Math.sin(b) * r * 0.1}" x2="${cx + Math.cos(a) * r * 0.88}" y2="${cy + Math.sin(a) * r * 0.88}" stroke="#8d9b94" stroke-width="${Math.max(1.2, r * 0.008)}"/>`;
  }
  return `${s}<circle cx="${cx}" cy="${cy}" r="${r * 0.11}" fill="#51625b"/><circle cx="${cx}" cy="${cy}" r="${r * 0.05}" fill="#dfe9e4"/>`;
};
const tools = Array.from({ length: 9 }, (_, i) => `<rect x="${110 + i * 112}" y="${110 + (i % 3) * 14}" width="${14 + (i % 4) * 5}" height="${120 + (i % 5) * 22}" rx="7" fill="${['#a8432b', '#51625b', '#c9a24b'][i % 3]}"/><circle cx="${117 + i * 112 + (i % 4) * 2.5}" cy="98" r="6" fill="#26332e"/>`).join('');
const svg = {
  workshop: `<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="900"><defs><linearGradient id="w" x2="0" y2="1"><stop stop-color="#d9d2c0"/><stop offset="1" stop-color="#c3bba6"/></linearGradient></defs><rect width="1200" height="900" fill="url(#w)"/><rect x="70" y="70" width="1060" height="260" rx="8" fill="#e9e3d3"/>${tools}<rect y="760" width="1200" height="140" fill="#7d6a52"/><rect y="752" width="1200" height="12" fill="#5f503d"/><rect x="592" y="430" width="16" height="340" fill="#26332e"/>${wheel(390, 590, 168)}${wheel(830, 590, 168)}<g fill="none" stroke="#1f5a45" stroke-width="17" stroke-linecap="round" stroke-linejoin="round"><path d="M390 590 L530 400 L750 400 L600 590 Z M530 400 L600 590 M750 400 L830 590 M738 350 L750 400"/></g><path d="M500 372 h70" stroke="#26332e" stroke-width="18" stroke-linecap="round"/><path d="M530 400 v-26" stroke="#26332e" stroke-width="9"/><path d="M738 350 q46 -14 60 22" fill="none" stroke="#26332e" stroke-width="12" stroke-linecap="round"/><circle cx="600" cy="590" r="36" fill="none" stroke="#a8432b" stroke-width="11"/></svg>`,
  wheel: `<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"><rect width="640" height="480" fill="#dfe6df"/><rect y="410" width="640" height="70" fill="#8a765c"/><path d="M240 410 L300 236 M400 410 L340 236" stroke="#a8432b" stroke-width="16" stroke-linecap="round"/>${wheel(320, 226, 176, 32)}</svg>`,
  drivetrain: `<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"><rect width="640" height="480" fill="#26332e"/>${[150, 122, 96, 72, 50].map((r, i) => `<circle cx="410" cy="240" r="${r}" fill="none" stroke="${['#dfe9e4', '#b9c4be', '#dfe9e4', '#b9c4be', '#dfe9e4'][i]}" stroke-width="13" stroke-dasharray="11 7"/>`).join('')}<path d="M0 120 L410 82 M0 372 L410 398" stroke="#c9a24b" stroke-width="15" stroke-dasharray="25 6"/><circle cx="410" cy="240" r="25" fill="#a8432b"/></svg>`,
  brakes: `<svg xmlns="http://www.w3.org/2000/svg" width="640" height="480"><rect width="640" height="480" fill="#e8dfd0"/><circle cx="290" cy="250" r="168" fill="#aebab4"/><circle cx="290" cy="250" r="104" fill="#e8dfd0"/>${Array.from({ length: 20 }, (_, i) => { const a = (i / 20) * Math.PI * 2; return `<circle cx="${290 + Math.cos(a) * 137}" cy="${250 + Math.sin(a) * 137}" r="${i % 2 ? 9 : 6}" fill="#e8dfd0"/>`; }).join('')}${[0, 1, 2, 3, 4].map((i) => { const a = (i / 5) * Math.PI * 2; return `<line x1="290" y1="250" x2="${290 + Math.cos(a) * 110}" y2="${250 + Math.sin(a) * 110}" stroke="#51625b" stroke-width="15"/>`; }).join('')}<circle cx="290" cy="250" r="33" fill="#51625b"/><rect x="392" y="138" width="124" height="150" rx="26" fill="#1f5a45"/><rect x="412" y="172" width="84" height="15" rx="7" fill="#c9a24b"/><path d="M508 160 q84 -34 90 -160" fill="none" stroke="#26332e" stroke-width="11"/></svg>`,
};
await sharp(Buffer.from(svg.workshop)).jpeg({ quality: 88 }).toFile(path.join(out, 'images/workshop.jpg'));
for (const n of ['wheel', 'drivetrain', 'brakes'] as const) await sharp(Buffer.from(svg[n])).png().toFile(path.join(out, `images/${n}.png`));
await fs.writeFile(path.join(out, 'images/mark.svg'), `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36" width="36" height="36" role="img" aria-label="Fernhollow mark"><circle cx="18" cy="18" r="16" fill="#1f5a45"/><circle cx="18" cy="18" r="9.5" fill="none" stroke="#ffffff" stroke-width="2.2"/><path d="M18 8.5v19M8.5 18h19M11.3 11.3l13.4 13.4M24.7 11.3L11.3 24.7" stroke="#ffffff" stroke-width="1.2"/><circle cx="18" cy="18" r="2.6" fill="#ffffff"/></svg>\n`);

const lines = ['Ten-minute safety check', '', '1. Squeeze both brakes. The lever must not reach the bar.', '2. Press each tyre. It should feel firm with no cracks.', '3. Lift each wheel and spin it. It should not rub.', '4. Hold the front brake and rock the bike. Nothing should knock.', '5. Check that both quick releases or axles are tight.', '', 'Fernhollow Cycle Works, 4 Lock Lane, Fernhollow'];
const stream = `BT /F1 20 Tf 60 770 Td 26 TL ${lines.map((l, i) => `${i === 1 ? '/F1 12 Tf ' : ''}(${l.replace(/[()\\]/g, '\\$&')}) Tj T*`).join(' ')} ET`;
const objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>', `<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
let pdf = '%PDF-1.4\n';
const offs: number[] = [];
objs.forEach((o, i) => { offs.push(pdf.length); pdf += `${i + 1} 0 obj\n${o}\nendobj\n`; });
const x = pdf.length;
pdf += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n${offs.map((o) => `${String(o).padStart(10, '0')} 00000 n \n`).join('')}trailer\n<< /Size ${objs.length + 1} /Root 1 0 R >>\nstartxref\n${x}\n%%EOF\n`;
await fs.writeFile(path.join(out, 'downloads/safety-check.pdf'), pdf, 'latin1');
