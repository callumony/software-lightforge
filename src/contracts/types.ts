/** Versioned contracts shared by every stage. Bump the version when a stored shape changes. */
export const CONTRACT_VERSION = 1;

export type Severity = 'error' | 'warning' | 'info';
export interface Finding {
  id: string; severity: Severity; code: string; message: string; fix?: string;
  file?: string; line?: number; node?: string; url?: string; evidence?: string;
}

export interface SourceLoc { file: string; line: number; col: number; endLine: number; endCol: number }

export type AssetKind = 'html' | 'css' | 'js' | 'image' | 'svg' | 'font' | 'video' | 'audio' | 'document' | 'data' | 'other';
export interface SourceFile { path: string; kind: AssetKind; bytes: number; sha256: string; mime: string }
export interface QuarantinedFile { path: string; reason: string; sha256?: string }

export interface ScanReport {
  scanner: string; engineVersion: string | null; signatureVersion: string | null; signatureDate: string | null;
  scannedAt: string; coverage: { files: number; bytes: number }; status: 'clean' | 'infected' | 'unverified'; threats: string[]; error?: string;
}

export interface IntakeResult {
  version: number; id: string; inputHash: string; files: SourceFile[]; quarantined: QuarantinedFile[]; findings: Finding[]; scan: ScanReport;
}

export type Role =
  | 'root' | 'header' | 'footer' | 'nav' | 'main' | 'section' | 'container' | 'columns' | 'column' | 'grid' | 'card' | 'row'
  | 'heading' | 'paragraph' | 'list' | 'list-item' | 'quote' | 'table' | 'code' | 'preformatted' | 'separator'
  | 'image' | 'gallery' | 'video' | 'audio' | 'buttons' | 'button' | 'brand' | 'accordion' | 'accordion-item' | 'tabs' | 'tab' | 'details'
  | 'form' | 'field' | 'submit' | 'status' | 'embed' | 'inline' | 'unsupported';

/** A meaningful source element and the decision made about it. */
export interface SemNode {
  id: string; loc: SourceLoc | null; tag: string; role: Role; label: string; classes: string[]; domId?: string;
  text?: string; alt?: string; href?: string; asset?: string;
  a11y: Record<string, string>;
  children: SemNode[];
  candidate: string | null; confidence: number; reason: string;
  consolidatedInto?: string; interactions: string[];
}

export interface PageMeta {
  title: string; description?: string; canonical?: string; robots?: string; lang?: string; charset?: string;
  social: { title?: string; description?: string; image?: string };
}

export type InteractionKind = 'nav-toggle' | 'accordion' | 'tabs' | 'form-submit' | 'copy' | 'scroll' | 'details' | 'unknown';
export interface Interaction {
  id: string; kind: InteractionKind; file: string; line: number; selector: string | null; event: string;
  expected: string; replacement: string | null; /** Class names the handler switches. */ states?: string[]; status: 'replaced' | 'unresolved' | 'waived'; note?: string; evidence?: string;
}
export interface ScriptReport {
  file: string; bytes: number; interactions: string[]; network: string[]; storage: string[]; timers: number; dynamicCode: string[]; tracking: string[]; opaque: boolean; parseError?: string;
}

/** Block described by name, attributes and children. Markup is only ever produced by the WordPress editor. */
export interface BlockSpec { name: string; attributes: Record<string, unknown>; innerBlocks: BlockSpec[]; node?: string }

export interface AssetRef {
  key: string; path: string; kind: AssetKind; sha256: string; bytes: number; width?: number; height?: number;
  consumers: { file: string; line?: number; via: string }[]; output?: string; missing?: boolean;
}

export interface Override {
  /** Block name chosen by the user, or `skip` to consolidate the node away. */
  block?: string; attributes?: Record<string, unknown>; content?: string; label?: string; locked?: boolean; approved?: boolean; waiver?: string;
  /** Section: one copy for every page that has it, edited in one place. */
  shared?: boolean;
  /** Section: kept in one group with the section above it. */
  merge?: boolean;
  /** Item inside a section: a new section starts here. */
  split?: boolean;
}

export interface PluginChoice { source: 'wordpress.org' | 'bundled'; slug: string; name: string; version?: string; zip?: string; sha256?: string; required: boolean; activate: boolean }

/** What the owner changed in the design's colours. Colours are named by slug. */
export interface PaletteChange {
  changed: Record<string, { name?: string; color?: string }>;
  added: { slug: string; name: string; color: string }[];
  /** Each colour that was taken out, with the colour that takes its place wherever the design uses it. */
  removed: Record<string, string>;
}

export interface ProjectSettings {
  name: string; slug: string; version: string; author: string; authorUri: string; description: string; textDomain: string; language: string;
  basePath: string | null; homepage: string | null; imageQuality: number; lossless: boolean; /** Copy pictures from other sites without asking each time. The owner turns this on. */ remoteImages: boolean; plugins: PluginChoice[];
  /** Site features to include in the theme. Null means all of them. */
  modules: string[] | null;
  menus: { name: string }[]; /** Takes phone numbers and email addresses out of the pages and links to the contact form instead. */ hideContact: boolean; encryptPackage: boolean;
  /** Where installed copies look for new versions: a JSON file or a GitHub repository. Empty means nowhere. */
  updateAddress: string; releaseNotes: string;
  /** Null keeps the design's colours. */
  palette: PaletteChange | null;
  pages: Record<string, { slug?: string; title?: string; parent?: string | null; type?: 'page' | 'post' | 'skip' }>;
}

export type CheckStatus = 'pass' | 'fail' | 'blocked' | 'reviewed';
export interface CheckResult {
  id: string; gate: number; title: string; status: CheckStatus; summary: string; evidence: string[]; findings: Finding[]; durationMs: number; mandatory: boolean;
}
export interface ReleaseReport {
  version: number; project: string; inputHash: string; startedAt: string; finishedAt: string; tools: Record<string, string>;
  checks: CheckResult[]; ready: boolean; artifacts: { file: string; sha256: string; bytes: number }[];
}
