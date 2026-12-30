/** Types of palette.js for the Liteforge app. */
export interface Swatch { slug: string; color: string }
export type Role = 'primary' | 'secondary' | 'accent' | 'background' | 'surface' | 'text' | 'muted' | 'border';
export type Roles = Partial<Record<Role, string>>;
/** Slug or colour of the main parts of a page. A part that the design does not set is missing. */
export type ColorUse = Partial<Record<'text' | 'background' | 'heading' | 'link' | 'buttonText' | 'buttonBackground', string>>;
export interface Pair { id: 'text' | 'surface' | 'muted' | 'button'; text: string; background: string }

export const ROLES: Role[];
export const AA: number;
export function parse(value: string | undefined): [number, number, number, number] | null;
export function format(color: number[]): string;
export function luminance(color: number[]): number;
export function contrast(text: string, background: string): number | null;
export function readableOn(color: string): string;
export function toLch(color: number[]): [number, number, number];
export function fit(lch: number[], alpha?: number): string;
export function distance(first: string, second: string): number;
export function nearest(color: string, list: Swatch[]): string;
export function findRoles(colors: Swatch[], use?: ColorUse): Roles;
export function sort<T extends Swatch>(colors: T[], roles: Roles): T[];
export function group<T extends { slug: string }>(colors: T[], roles: Roles): Record<'brand' | 'page' | 'text' | 'extra', T[]>;
export function mainPairs(design: Swatch[], roles: Roles, use?: ColorUse): Pair[];
export function shuffle(options: { design: Swatch[]; colors: Swatch[]; roles: Roles; use?: ColorUse; locked?: string[]; random?: () => number }): { harmony: string; colors: Record<string, string>; failed: Pair['id'][] };
