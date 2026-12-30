/** Takes phone numbers and email addresses out of the pages and leads visitors to the contact form instead. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { Element as Node, Text } from 'domhandler';
import type { Finding } from '../../contracts/types.ts';
import { attr, byTag, descendants, find, isTag, isText, parentEl, plain, squash, type ChildNode, type Document, type Element } from './dom.ts';

const EMAIL = String.raw`[A-Za-z0-9._%+-]{1,64}@(?!\d+x\.)[A-Za-z0-9-]{1,63}(?:\.[A-Za-z0-9-]{1,63}){1,4}`;
/** Written to confuse robots, such as "name [at] example [dot] com", or replaced by a proxy. */
const MASKED = String.raw`[\w.+-]{1,64}\s?[[(]\s?at\s?[\])]\s?[\w-]{1,63}(?:\s?[[(]\s?dot\s?[\])]\s?|\.)[a-z]{2,24}|\[email(?:\s|\u00a0)protected\]`;
const PHONE = String.raw`(?<![\w.,/#$€£-])(?:\+\d{1,3}[ .\u00a0-]?(?:\(?\d{1,5}\)?[ .\u00a0-]?){2,5}\d{2,4}|(?:1[ .-])?\(\d{2,5}\)[ .\u00a0-]?\d{3,4}[ .\u00a0-]?\d{3,5}|(?:1[ .-])?\d{3}[ .\u00a0-]\d{3}[ .\u00a0-]\d{4}|0\d{2,4}[ \u00a0-]\d{3,4}[ \u00a0-]?\d{3,4})(?![\w/-]|[.,]\d)`;
/** Words that only introduce a number or an address. */
const INTRO = /^(?:[\s\u00a0|·•,:;()/\u2013\u2014-]|\b(?:phone|telephone|tel|mobile|cell|call|ring|fax|e-?mail|mail|whatsapp|sms|text|us|on|at|or|and|by|via|number|address|t|m|e|p|f)\b\.?)*$/iu;
const VERB = String.raw`(?:(?:please|just)\s+)?\b(?:call|phone|telephone|ring|text|e-?mail|mail|write to|whatsapp|message|contact)\b(?:\s+us)?(?:\s+(?:on|at|to|via))?:?\s*`;
const ASKS = /\b(?:call|phone|telephone|ring|dial|text|e-?mail|mail|whatsapp)\b/i;
const SKIP = new Set(['script', 'style', 'template', 'noscript', 'svg', 'code', 'pre']);
const BLOCKS = new Set(['li', 'p', 'dd', 'dt', 'td', 'th', 'div', 'address', 'section', 'footer', 'header', 'nav', 'ul', 'ol', 'dl', 'tr', 'main', 'article', 'aside', 'figcaption', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'body']);

export interface Contact { /** File that has the contact form, or null. */ page: string | null; found: number; /** Tells whether a text still holds one of the details that were removed. */ holds(text: string): boolean }

const isContactLink = (href: string): boolean => /^\s*(?:tel|sms|callto|whatsapp|facetime|facetime-audio|skype|viber):/i.test(href) || /^\s*mailto:\s*[^?\s]/i.test(href) || /^(?:https?:)?\/\/(?:wa\.me|(?:api|web)\.whatsapp\.com)\//i.test(href) && /\d{7}/.test(href.replace(/\D/g, '')) || /\/cdn-cgi\/l\/email-protection/i.test(href) || /\.vcf(?:[?#]|$)/i.test(href);

/** Matches a known number however it is written. The last seven digits decide. */
const numberPattern = (digits: string): string => String.raw`(?<![\w.])[+(]{0,2}(?:\d[ ().\u00a0-]{0,3}){0,8}${digits.slice(-7).split('').join(String.raw`[ ().\u00a0-]{0,3}`)}(?!\w)`;

/** The page whose form lets a visitor write a message, and a place on that page to go to. */
function formPage(docs: Map<string, Document>, skipped: (file: string) => boolean): { file: string; id: string | null } | null {
  let best: { file: string; id: string | null; score: number } | null = null;
  for (const [file, doc] of docs) {
    if (skipped(file)) continue;
    for (const form of byTag(doc, 'form')) {
      const all = [...descendants(form)]; if (all.some((e) => attr(e, 'type') === 'password')) continue;
      const mail = all.some((e) => e.name === 'input' && (attr(e, 'type') === 'email' || /mail/i.test(attr(e, 'name') ?? ''))); const message = all.some((e) => e.name === 'textarea');
      const named = /contact|kontakt|contato|contatt|enquir|inquir|get-in-touch/i.test(file); const score = (message ? 3 : 0) + (mail ? 1 : 0) + (named ? 2 : 0);
      if (score < 3 || (best && best.score >= score)) continue;
      let at: Element | null = form; while (at && !(attr(at, 'id') && at.name !== 'body')) at = parentEl(at);
      best = { file, id: at ? attr(at, 'id')! : null, score };
    }
  }
  return best;
}

const drop = (n: ChildNode): void => { const p = n.parent as { children: ChildNode[] } | null; if (!p) return; p.children.splice(p.children.indexOf(n), 1); if (n.prev) (n.prev as ChildNode).next = n.next; if (n.next) (n.next as ChildNode).prev = n.prev; n.parent = n.prev = n.next = null; };
function replace(n: ChildNode, list: ChildNode[]): void {
  const p = n.parent as unknown as { children: ChildNode[] }; const at = p.children.indexOf(n); p.children.splice(at, 1, ...list);
  p.children.forEach((c, i) => { c.parent = p as unknown as Element; c.prev = p.children[i - 1] ?? null; c.next = p.children[i + 1] ?? null; });
}
const textsIn = (e: Element): Text[] => (e.children as ChildNode[]).flatMap((c) => (isText(c) ? [c as unknown as Text] : isTag(c) && !SKIP.has(c.name) ? textsIn(c) : []));
const media = (e: Element): boolean => ['img', 'svg', 'picture', 'video', 'input', 'form', 'iframe'].includes(e.name) || find(e, (x) => ['img', 'svg', 'picture', 'video', 'input', 'form', 'iframe'].includes(x.name)) !== null;

export function routeContact(docs: Map<string, Document>, skipped: (file: string) => boolean, findings: Finding[]): Contact {
  // Everything the site states about how to reach its owner, so that a number is also found where it has no link.
  const mails = new Set<string>(); const numbers = new Set<string>(); const any = new RegExp(`${EMAIL}|${MASKED}|${PHONE}`, 'giu');
  const learn = (t: string): void => { for (const [m] of t.matchAll(any)) if (/@/.test(m)) mails.add(m.toLowerCase()); else { const d = m.replace(/\D/g, ''); if (d.length >= 7) numbers.add(d); } };
  for (const [file, doc] of docs) {
    if (skipped(file)) continue;
    for (const e of descendants(doc)) {
      const href = e.name === 'a' || e.name === 'area' ? attr(e, 'href') ?? '' : '';
      if (isContactLink(href)) { let raw = href; try { raw = decodeURIComponent(href); } catch { /* used as it is */ } learn(raw.replace(/^\s*mailto:/i, '')); if (!/^\s*mailto:/i.test(raw)) { const d = raw.replace(/[?#].*$/, '').replace(/\D/g, '') || raw.replace(/\D/g, ''); if (d.length >= 7 && d.length <= 15) numbers.add(d); } }
      if (e.name === 'form' && /^\s*mailto:/i.test(attr(e, 'action') ?? '')) learn(attr(e, 'action')!.replace(/^\s*mailto:/i, ''));
      if (!SKIP.has(e.name)) for (const c of e.children) if (isText(c as ChildNode)) learn((c as unknown as Text).data);
    }
  }
  const known = [...mails].map((m) => m.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).concat([...numbers].map(numberPattern));
  const detail = `(?:${[...known, EMAIL, MASKED, PHONE].join('|')})`; const own = known.length ? new RegExp(known.join('|'), 'iu') : null;
  const holds = (t: string): boolean => own?.test(t) ?? false;

  const to = formPage(docs, skipped); const lang = attr(find([...docs.values()][0]!, (e) => e.name === 'html')!, 'lang') ?? 'en'; const english = /^en\b/i.test(lang);
  // Other languages use the words the site already has for its contact page.
  const spoken = ((): string => { if (to && !english) for (const [file, doc] of docs) for (const a of byTag(doc, 'a')) { const href = (attr(a, 'href') ?? '').replace(/[?#].*$/, ''); const t = plain(a); if (t && t.length <= 30 && href && !/^[a-z]+:/i.test(href) && path.posix.normalize(path.posix.join(path.posix.dirname(file), href)) === to.file) return t; } return ''; })();
  const label = spoken || 'Contact us'; const within = spoken || 'our contact form';
  const phrase = new RegExp(`(?:${VERB})?${detail}(?:\\s*(?:,|\\||/|\\bor\\b|\\band\\b)\\s*(?:${VERB})?${detail})*`, 'giu'); const one = new RegExp(detail, 'giu');
  const reword = (t: string): string => t.replace(phrase, (m) => (/^[a-z]/.test(m) ? label.charAt(0).toLowerCase() + label.slice(1) : label));
  const changed = new Set<string>(); const sentences = new Set<string>(); let found = 0;

  for (const [file, doc] of docs) {
    if (skipped(file)) continue;
    const link = to ? `${file === to.file && to.id ? '' : path.posix.relative(path.posix.dirname(file), to.file)}${to.id ? `#${to.id}` : ''}` : null; const made = new Set<ChildNode>();
    const touch = (): void => { found++; changed.add(file); };

    // 1. Details in plain text become links of their own, so that the rest only deals with links.
    const listed = Array.from(descendants(doc));
    for (const e of listed) {
      for (const k of Object.keys(e.attribs)) {
        const v = e.attribs[k]!; if (!(k === 'title' || k === 'alt' || k === 'content' || k === 'value' || k === 'placeholder' || k === 'aria-label' || k.startsWith('data-'))) continue;
        if (k === 'title' || k === 'alt' || k === 'content' || k === 'aria-label' ? holds(v) || new RegExp(`${EMAIL}|${MASKED}`, 'iu').test(v) : holds(v)) { e.attribs[k] = k === 'value' || k === 'placeholder' || k.startsWith('data-') ? '' : reword(v); touch(); }
      }
      if (e.name === 'form' && /^\s*mailto:/i.test(attr(e, 'action') ?? '')) { delete e.attribs.action; touch(); }
      if (SKIP.has(e.name)) continue;
      let up: Element | null = e; let linked = false; while (up) { if (['a', 'button', 'option', 'label', 'title', 'textarea', 'summary', 'legend'].includes(up.name)) linked = true; up = parentEl(up); }
      for (const c of [...e.children] as ChildNode[]) {
        if (!isText(c)) continue; const t = (c as unknown as Text).data; const hits = [...t.matchAll(one)].filter(([m]) => /@|\bat\b|email/i.test(m) || m.replace(/\D/g, '').length >= 7); if (!hits.length) continue;
        if (linked) { let a: Element | null = e; while (a && a.name !== 'a') a = parentEl(a); if (a && isContactLink(attr(a, 'href') ?? '')) continue; (c as unknown as Text).data = reword(t); touch(); continue; }
        const out: ChildNode[] = []; let at = 0;
        for (const h of hits) { if (h.index > at) out.push(new Text(t.slice(at, h.index)) as unknown as ChildNode); const a = new Node('a', { href: 'tel:0' }, []); const x = new Text(h[0]); x.parent = a; a.children.push(x); out.push(a as unknown as ChildNode); at = h.index + h[0].length; }
        if (at < t.length) out.push(new Text(t.slice(at)) as unknown as ChildNode); replace(c, out);
      }
    }

    // 2. Each contact link leads to the form. A second one next to it would only repeat the first.
    for (const a of [...descendants(doc)].filter((e) => (e.name === 'a' || e.name === 'area') && isContactLink(attr(e, 'href') ?? ''))) {
      if (!a.parent) continue; touch();
      for (const k of ['target', 'download', 'rel', 'title', 'type']) delete a.attribs[k];
      const near = (n: ChildNode | null, dir: 'prev' | 'next'): Text | null => { let x = n; while (x && isText(x) && !squash((x as unknown as Text).data)) x = x[dir] as ChildNode | null; return x && isText(x) ? (x as unknown as Text) : null; };
      let same: ChildNode | null = null; for (let p = a.prev as ChildNode | null; p; p = p.prev as ChildNode | null) { if (made.has(p)) { same = p; break; } if (isText(p) ? !INTRO.test((p as unknown as Text).data) : !isTag(p) || p.name !== 'br') break; }
      if (same) while (a.prev && a.prev !== same) drop(a.prev as ChildNode);
      const before = near(a.prev as ChildNode | null, 'prev'); const after = near(a.next as ChildNode | null, 'next');
      const block = ((): Element => { let b = parentEl(a); while (b && !BLOCKS.has(b.name)) b = parentEl(b); return b ?? parentEl(a)!; })();
      // "Questions?" or "Shop |" before a detail is not the start of a sentence about it.
      const sentence = Boolean((before && !INTRO.test(before.data) && !/[?!.|\u00b7\u2022\u2013\u2014]\s*$/.test(before.data)) || (after && !INTRO.test(after.data) && !/^\s*[|\u00b7\u2022]/.test(after.data)));
      if (same || (!link && !sentence)) {
        if (!same) for (const x of [before, after]) if (x && INTRO.test(x.data)) x.data = '';
        const old = parentEl(a); drop(a); if (old) tidy(old); continue;
      }
      const bare = squash(plain(a).replace(one, '')); const verb = before && new RegExp(`(?:${VERB})$`, 'iu').exec(before.data);
      if (!link) {
        // Without a form there is nothing to link to, but the sentence should still read well.
        sentences.add(file); const start = before && verb ? before.data.slice(0, verb.index) : before?.data ?? ''; if (before) before.data = start; const x = new Text(/^\s*$|[.?!]\s*$/.test(start) ? label : label.charAt(0).toLowerCase() + label.slice(1)) as unknown as ChildNode; replace(a as unknown as ChildNode, [x]); made.add(x); continue;
      }
      const words = textsIn(a).filter((t) => squash(t.data));
      const say = (t: string): void => { if (words.length) { words[0]!.data = t; for (const w of words.slice(1)) w.data = ''; if (attr(a, 'aria-label')) delete a.attribs['aria-label']; } else if (!attr(a, 'aria-label') || ASKS.test(attr(a, 'aria-label')!)) a.attribs['aria-label'] = label; };
      a.attribs.href = link; made.add(a as unknown as ChildNode);
      if (sentence && INTRO.test(bare)) {
        sentences.add(file);
        if (verb && verb[0] && !spoken) { const start = before.data.slice(0, verb.index); before.data = `${start}${/^[A-Z]/.test(verb[0]) ? 'Use' : 'use'} our `; say('contact form'); } else say(within);
        continue;
      }
      if (INTRO.test(bare) || ASKS.test(bare) || !words.length) say(label);
      if (before && INTRO.test(before.data)) before.data = /^\s/.test(before.data) ? ' ' : '';
      if (after && INTRO.test(after.data) && squash(after.data) && !(after.next && isTag(after.next as ChildNode) && isContactLink(attr(after.next as unknown as Element, 'href') ?? ''))) after.data = ' ';
      // "Phone:" in its own element introduces nothing any more.
      if (!['ul', 'ol', 'dl', 'nav', 'body', 'main', 'section', 'footer', 'header'].includes(block.name)) for (const t of textsIn(block)) { let o: Element | null = t.parent as Element | null; let inLink = false; while (o && o !== block) { if (o.name === 'a') inLink = true; o = parentEl(o); } if (!inLink && squash(t.data) && /\p{L}/u.test(t.data) && INTRO.test(t.data) && plain(block).length < 80 && !(t.next && isTag(t.next as ChildNode) && isContactLink(attr(t.next as unknown as Element, 'href') ?? ''))) t.data = ''; }
      only(block, a);
    }

    // eslint-disable-next-line no-inner-declarations -- Needs the links of this page.
    function only(block: Element, a: Element): void {
      if (!['li', 'p', 'dd', 'div', 'td'].includes(block.name) || squash(plain(block)) !== squash(plain(a))) return;
      let term: Element | null = null; if (block.name === 'dd') { let p = block.prev as ChildNode | null; while (p && !isTag(p)) p = p.prev as ChildNode | null; if (p && isTag(p) && p.name === 'dt' && INTRO.test(plain(p))) term = p as Element; }
      const again = ((block.parent?.children ?? []) as ChildNode[]).some((s) => s !== (block as unknown as ChildNode) && made.has(s)); if (again) { made.delete(a as unknown as ChildNode); if (term) drop(term as unknown as ChildNode); const p = parentEl(block); drop(block as unknown as ChildNode); if (p) tidy(p); return; }
      made.add(block as unknown as ChildNode); if (term) { const t = textsIn(term); if (t[0]) { t[0].data = spoken || 'Contact'; for (const x of t.slice(1)) x.data = ''; } }
    }
  }
  /** Removes elements that held nothing but a detail. */
  function tidy(e: Element): void { let x: Element | null = e; while (x && ['li', 'p', 'dd', 'span', 'strong', 'em', 'b', 'i', 'address', 'ul', 'ol', 'dl'].includes(x.name) && !media(x) && INTRO.test(plain(x))) { const p: Element | null = parentEl(x); let term = x.name === 'dd' ? (x.prev as ChildNode | null) : null; while (term && !isTag(term)) term = term.prev as ChildNode | null; if (term && (term as Element).name === 'dt' && INTRO.test(plain(term))) drop(term); drop(x as unknown as ChildNode); x = p; } }

  if (found) {
    const files = [...changed];
    findings.push(to ? { id: 'contact:form', severity: 'info', code: 'contact_details', message: `Phone numbers and email addresses were taken out of ${files.length === 1 ? '1 page' : `${files.length} pages`}. Visitors are sent to the form in ${to.file}.` }
      : { id: 'contact:none', severity: 'warning', code: 'contact_no_form', message: `Phone numbers and email addresses were taken out of ${files.length === 1 ? '1 page' : `${files.length} pages`}, but no page has a contact form`, fix: 'Add a page with a contact form, or show contact details again in Customize.' });
    for (const file of sentences) findings.push({ id: `contact:words:${file}`, severity: 'warning', code: 'contact_wording', file, message: 'A sentence that named a phone number or an email address was changed to point to the contact form', fix: 'Read the sentence in Compare and change the words if needed.' });
  }
  return { page: to?.file ?? null, found, holds };
}

/** Looks through the finished theme for details that are still there. Messages name the file only. */
export async function contactLeft(dir: string, contact: Contact): Promise<Finding[]> {
  const out: Finding[] = [];
  for (const e of await fs.readdir(dir, { withFileTypes: true, recursive: true })) {
    const full = path.join(e.parentPath, e.name); const rel = path.relative(dir, full).split(path.sep).join('/');
    if (!e.isFile() || rel.startsWith('site-tools/') || !/\.(?:php|html?|json|css|js|svg|txt|md|xml|vcf|csv)$/i.test(rel)) continue;
    const text = await fs.readFile(full, 'utf8');
    if (contact.holds(text) || /(?:href|url)\\?["']?\s*[=:]\s*\\?["'](?:tel:|sms:|mailto:[^?"'])/i.test(text)) out.push({ id: `contact:left:${rel}`, severity: 'error', code: 'contact_left', file: rel, message: 'This file still has a phone number or an email address from the design', fix: 'Remove it from the page or file in the source, or show contact details in Customize.' });
  }
  return out;
}
