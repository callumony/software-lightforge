/** The address where sites with a theme look for new versions. */
import type { ProjectSettings } from '../contracts/types.ts';

/** Reads an update address: a JSON file on a web server or a GitHub repository. Null when it cannot be used. */
export function parseUpdateAddress(v: string): { kind: 'manifest' | 'github'; address: string } | null {
  if (v.length > 500 || /[\s"'<>\\*]/.test(v)) return null;
  let u: URL; try { u = new URL(v); } catch { return null; }
  if (u.protocol !== 'https:' || u.username || u.password || u.hostname.endsWith('.invalid')) return null;
  if (/^(www\.)?github\.com$/.test(u.hostname)) { const m = /^\/([A-Za-z0-9-]{1,39}\/[A-Za-z0-9._-]{1,100}?)(?:\.git)?(?:\/releases)?\/?$/.exec(u.pathname); if (m) return { kind: 'github', address: `https://github.com/${m[1]}` }; }
  return /[^/]\.json$/i.test(u.pathname) ? { kind: 'manifest', address: u.href } : null;
}
/** The address for style.css. A theme without one gets a name that can never exist, so nobody else can offer an update for it. */
export const updateUri = (s: ProjectSettings): string => parseUpdateAddress(s.updateAddress)?.address ?? `https://updates.invalid/${s.slug}`;
