/**
 * Kadence Blocks adapters. Attribute names and shapes were read from the installed plugin's block.json files and from
 * markup saved by its editor.
 */
import type { BlockSpec } from '../../contracts/types.ts';
import type { Element } from '../model/dom.ts';
import { toPx, type Cascade } from '../styles/css.ts';

const ORDINAL = ['first', 'second', 'third', 'fourth', 'fifth', 'sixth'];

export interface RowLook { cols: string[]; colGap: string; rowGap: string; padding: string[]; align: string }
export interface RowPlan { attributes: Record<string, unknown>; css: { min: number | null; max: number | null; decls: Record<string, string> }[] }

/** Splits a grid track list, expanding repeat(). */
export function tracks(v: string | undefined): string[] {
  if (!v || v === 'none') return [];
  const x = v.replace(/repeat\(\s*(\d+)\s*,\s*((?:[^()]|\([^()]*\))+)\)/g, (_m, n: string, t: string) => Array(Number(n)).fill(t.trim()).join(' '));
  return x.match(/(?:[^\s(]+\((?:[^()]|\([^()]*\))*\)|\S+)/g) ?? [];
}

export function rowLook(c: Cascade, inner: Element, selfPadding: boolean): RowLook {
  const g = (p: string): string | undefined => c.get(inner, p);
  const flex = /flex/.test(g('display') ?? '');
  const stacked = !/grid|flex/.test(g('display') ?? '') || (flex && /column/.test(g('flex-direction') ?? ''));
  const cols = stacked ? ['1fr'] : flex ? [] : tracks(g('grid-template-columns'));
  return {
    cols: cols.length ? cols : ['1fr'], colGap: g('column-gap') ?? '0', rowGap: g('row-gap') ?? '0',
    padding: selfPadding ? (['top', 'right', 'bottom', 'left'] as const).map((s) => g(`padding-${s}`) ?? '0') : ['0', '0', '0', '0'], align: g('align-items') ?? 'stretch',
  };
}

const num = (v: string): number | string => { const m = /^(-?[\d.]+)/.exec(v); return m ? Number(m[1]) : ''; };
const unit = (vals: string[]): string | null => { const u = new Set(vals.filter((v) => !/^0(\D|$)/.test(v)).map((v) => /^-?[\d.]+(px|rem|em|%|vw|vh)$/.exec(v)?.[1] ?? '?')); return u.size === 0 ? 'px' : u.size === 1 && !u.has('?') ? [...u][0]! : null; };

/** Column widths in percent that reproduce fr tracks at the row's widest content size. */
export function columnPercents(cols: string[], gapPx: number, contentPx: number): number[] | null {
  const fr = cols.map((t) => /^(?:minmax\(\s*0(?:px)?\s*,\s*)?([\d.]+)fr\)?$/.exec(t)?.[1]);
  if (fr.some((f) => f === undefined)) return null;
  const n = cols.length;
  const sum = fr.reduce((a, f) => a + Number(f), 0);
  if (new Set(fr).size === 1) return [];
  const free = contentPx - gapPx * (n - 1);
  // Kadence removes gap * (n - 1) / n from every percentage column.
  return fr.map((f) => Math.round(((free * Number(f)) / sum + (gapPx * (n - 1)) / n) / contentPx * 1e4) / 100);
}

export function planRow(looks: Map<number, RowLook>, bps: number[], maxWidth: string | undefined): RowPlan | null {
  const desk = looks.get(1440)!;
  const tab = looks.get(1024)!;
  const mob = looks.get(767)!;
  const n = desk.cols.length;
  const gu = unit([desk.colGap, tab.colGap, mob.colGap]);
  const ru = unit([desk.rowGap, tab.rowGap, mob.rowGap]);
  const pu = unit([...desk.padding, ...tab.padding, ...mob.padding]);
  const mw = maxWidth && maxWidth !== 'none' ? /^([\d.]+)(px|rem|em|%|vw)$/.exec(maxWidth) : null;
  if (!gu || !ru || !pu) return null;
  const maxPx = mw && mw[2] !== '%' && mw[2] !== 'vw' ? toPx(maxWidth)! : 1440;
  const padPx = (toPx(desk.padding[1]) ?? 0) + (toPx(desk.padding[3]) ?? 0);
  const pct = columnPercents(desk.cols, toPx(desk.colGap) ?? 0, maxPx - padPx);
  if (pct === null) return null;
  const same = (a: string[], b: string[]): boolean => a.join() === b.join();
  const layout = (l: RowLook, up: RowLook): string => (same(l.cols, up.cols) ? 'inherit' : l.cols.length === 1 ? 'row' : 'equal');
  const attributes: Record<string, unknown> = {
    columns: n, colLayout: 'equal', tabletLayout: layout(tab, desk), mobileLayout: mob.cols.length === 1 ? 'row' : layout(mob, desk),
    columnGutter: 'custom', customGutter: [num(desk.colGap), tab.colGap === desk.colGap ? '' : num(tab.colGap), mob.colGap === tab.colGap ? '' : num(mob.colGap)], gutterType: gu,
    collapseGutter: 'custom', customRowGutter: [num(desk.rowGap), tab.rowGap === desk.rowGap ? '' : num(tab.rowGap), mob.rowGap === tab.rowGap ? '' : num(mob.rowGap)], rowGutterType: ru,
    padding: desk.padding.map((v) => String(num(v))), paddingUnit: pu, verticalAlignment: ({ center: 'middle', end: 'bottom', 'flex-end': 'bottom' } as Record<string, string>)[desk.align] ?? 'top',
  };
  if (!same(tab.padding, desk.padding)) attributes.tabletPadding = tab.padding.map((v) => String(num(v)));
  if (!same(mob.padding, tab.padding)) attributes.mobilePadding = mob.padding.map((v) => String(num(v)));
  if (tab.colGap !== desk.colGap) attributes.tabletGutter = 'custom';
  if (mob.colGap !== tab.colGap) attributes.mobileGutter = 'custom';
  if (tab.rowGap !== desk.rowGap) attributes.tabletRowGutter = 'custom';
  if (mob.rowGap !== tab.rowGap) attributes.mobileRowGutter = 'custom';
  if (mw) { attributes.maxWidth = Number(mw[1]); attributes.maxWidthUnit = mw[2]; }
  if (desk.align === 'stretch' || desk.align === 'normal') attributes.columnsInnerHeight = true;
  pct.forEach((p, i) => { attributes[`${ORDINAL[i]}ColumnWidth`] = p; });

  // Source breakpoints rarely match Kadence's 1024 and 767, so emit rules only for the bands that differ.
  const edges = [...new Set([...bps, 767, 1024])].sort((a, b) => a - b);
  const css: RowPlan['css'] = [];
  for (let i = 0; i <= edges.length; i++) {
    const max = edges[i] ?? null;
    const min = i === 0 ? null : edges[i - 1]! + 1;
    const want = looks.get(max ?? 1440)!;
    const have = max === null || max > 1024 ? desk : max > 767 ? tab : mob;
    const decls: Record<string, string> = {};
    // Kadence applies custom column widths above 1024 px only. Its tablet range falls back to equal columns.
    const evened = have === tab && pct.length > 0 && same(tab.cols, desk.cols);
    if (evened || !same(want.cols, have.cols)) decls['grid-template-columns'] = want.cols.map((t) => (/^[\d.]+fr$/.test(t) ? `minmax(0,${t})` : t)).join(' ');
    if (want.colGap !== have.colGap) decls['column-gap'] = want.colGap;
    if (want.rowGap !== have.rowGap) decls['row-gap'] = want.rowGap;
    if (!same(want.padding, have.padding)) decls.padding = want.padding.join(' ');
    if (Object.keys(decls).length) {
      const prev = css.at(-1);
      if (prev && prev.max !== null && min === prev.max + 1 && JSON.stringify(prev.decls) === JSON.stringify(decls)) prev.max = max; else css.push({ min, max, decls });
    }
  }
  return { attributes, css };
}

export const row = (attributes: Record<string, unknown>, columns: BlockSpec[], node?: string): BlockSpec => ({ name: 'kadence/rowlayout', attributes: { kbVersion: 2, ...attributes }, innerBlocks: columns, ...(node ? { node } : {}) });
export const column = (attributes: Record<string, unknown>, innerBlocks: BlockSpec[], node?: string): BlockSpec => ({ name: 'kadence/column', attributes: { kbVersion: 2, ...attributes }, innerBlocks, ...(node ? { node } : {}) });

export interface AccordionLook { padding: string[]; color: string; background: string; activeColor: string; activeBackground: string; contentPadding: string[]; gap: string }
export function accordion(o: { className?: string; anchor?: string; openPane: number | null; multiple: boolean; look: AccordionLook }, panes: BlockSpec[], node?: string): BlockSpec {
  const pu = unit(o.look.padding) ?? 'px';
  const cu = unit(o.look.contentPadding) ?? 'px';
  return {
    name: 'kadence/accordion', ...(node ? { node } : {}), innerBlocks: panes,
    attributes: {
      paneCount: panes.length, startCollapsed: o.openPane === null, openPane: o.openPane ?? 0, linkPaneCollapse: !o.multiple, showIcon: false,
      titleStyles: [{ size: ['', '', ''], sizeType: 'px', lineHeight: ['', '', ''], lineType: '', letterSpacing: '', family: '', google: '', style: '', weight: '', variant: '', subset: '', loadGoogle: true, padding: o.look.padding.map((v) => String(num(v))), marginTop: Number(num(o.look.gap)) || 0, color: o.look.color, background: o.look.background, border: ['', '', '', ''], borderRadius: ['', '', '', ''], borderWidth: ['', '', '', ''], colorHover: o.look.color, backgroundHover: o.look.background, borderHover: ['', '', '', ''], colorActive: o.look.activeColor, backgroundActive: o.look.activeBackground, borderActive: ['', '', '', ''], textTransform: '', paddingTablet: ['', '', '', ''], paddingMobile: ['', '', '', ''], paddingType: pu }],
      contentPadding: o.look.contentPadding.map((v) => String(num(v))), contentPaddingType: cu, contentBorder: ['0', '0', '0', '0'], contentBorderStyle: [{ top: ['', '', 0], right: ['', '', 0], bottom: ['', '', 0], left: ['', '', 0], unit: 'px' }], columnGap: ['0', '', ''], 
      ...(o.className ? { className: o.className } : {}), ...(o.anchor ? { anchor: o.anchor } : {}),
    },
  };
}
export const pane = (id: number, title: string, titleTag: string, className: string, innerBlocks: BlockSpec[], node?: string): BlockSpec => ({ name: 'kadence/pane', attributes: { id, title, titleTag, ...(className ? { className } : {}) }, innerBlocks, ...(node ? { node } : {}) });

export function tabs(titles: { text: string; anchor?: string }[], panels: BlockSpec[][], o: { className?: string; start: number }, node?: string): BlockSpec {
  return {
    name: 'kadence/tabs', ...(node ? { node } : {}),
    attributes: { tabCount: titles.length, titles: titles.map((t) => ({ text: t.text, icon: '', iconSide: 'right', onlyIcon: false, subText: '', anchor: t.anchor ?? '' })), currentTab: o.start, startTab: o.start, ...(o.className ? { className: o.className } : {}) },
    innerBlocks: panels.map((p, i) => ({ name: 'kadence/tab', attributes: { id: i + 1 }, innerBlocks: p })),
  };
}
