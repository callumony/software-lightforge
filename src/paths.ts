/** Resolves every on-disk location Liteforge uses. User data never lives inside the served directory. */
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath } from 'node:url';

export const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

export const HOME = process.env.LITEFORGE_HOME
  ? path.resolve(process.env.LITEFORGE_HOME)
  : path.join(process.env.LOCALAPPDATA ?? path.join(os.homedir(), '.local', 'share'), 'Liteforge');

export const TOOLS_DIR = path.join(HOME, 'tools');
export const DOWNLOADS_DIR = path.join(HOME, 'downloads');
export const PROJECTS_DIR = process.env.LITEFORGE_PROJECTS_DIR ?? path.join(HOME, 'projects');
export const ENVS_DIR = path.join(HOME, 'envs');
export const CACHE_DIR = path.join(HOME, 'cache');

export function toolDir(name: string): string {
  return path.join(TOOLS_DIR, name);
}
