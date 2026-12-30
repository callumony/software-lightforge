/** Playwright helpers for the verification environment. Every context blocks non-loopback traffic. */
import type { Browser, BrowserContext, Page } from 'playwright';
import type { SiteState } from './env.ts';

/** The browser library is large, so it is only loaded when a step needs it. */
export async function launchBrowser(): Promise<Browser> {
  const { chromium } = await import('playwright');
  return chromium.launch({ args: ['--font-render-hinting=none', '--disable-lcd-text', '--force-color-profile=srgb'] });
}

/**
 * Runs work in a context and closes the context after it. A cancelled step ends at once: closing a context while a page
 * is being made can leave both without an answer, so nothing waits for them then. The caller closes the browser.
 */
export async function inContext<T>(ctx: BrowserContext, signal: AbortSignal | undefined, work: () => Promise<T>): Promise<T> {
  let stop = (): void => undefined; const stopped = new Promise<never>((_ok, fail) => { stop = () => fail(signal!.reason); }); stopped.catch(() => undefined);
  if (signal?.aborted) stop(); else signal?.addEventListener('abort', stop, { once: true });
  try { return await Promise.race([stopped, work()]); } finally { signal?.removeEventListener('abort', stop); const end = ctx.close(); if (signal?.aborted) end.catch(() => undefined); else await end; }
}

/** Aborts and records any request leaving 127.0.0.1. */
export async function blockExternal(ctx: BrowserContext, seen: string[] = []): Promise<string[]> {
  // A busy computer can take a while to answer. Speed is judged by Lighthouse, not by this limit.
  ctx.setDefaultNavigationTimeout(90000);
  await ctx.route((u) => /^https?:$/.test(u.protocol) && u.hostname !== '127.0.0.1', (r) => { seen.push(r.request().url()); return r.abort(); });
  return seen;
}

/** Opens a context signed in as the site's administrator. */
export async function adminContext(browser: Browser, site: SiteState, opts: Parameters<Browser['newContext']>[0] = {}): Promise<BrowserContext> {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, ...opts });
  await blockExternal(ctx);
  // Posting the form directly avoids the login page's own focus timer.
  await ctx.request.get(`${site.url}/wp-login.php`, { timeout: 90000 });
  const r = await ctx.request.post(`${site.url}/wp-login.php`, { timeout: 90000, form: { log: site.adminUser, pwd: site.adminPass, testcookie: '1', redirect_to: `${site.url}/wp-admin/` } });
  if (!r.ok() || !(await ctx.cookies()).some((c) => c.name.startsWith('wordpress_logged_in'))) throw new Error(`Could not sign in to the ${site.id} test site (${r.status()})`);
  return ctx;
}

/** Opens the block editor and dismisses the welcome guide. */
export async function openEditor(ctx: BrowserContext, site: SiteState, query: string): Promise<Page> {
  const page = await ctx.newPage();
  await page.goto(`${site.url}/wp-admin/${query}`, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => (window as any).wp?.data?.select('core/block-editor') && (window as any).wp.blocks.getBlockTypes().length > 50, undefined, { timeout: 60000 });
  await page.evaluate(() => {
    const { dispatch } = (window as any).wp.data;
    dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
    dispatch('core/preferences').set('core', 'enableChoosePatternModal', false);
    dispatch('core/preferences').set('core/edit-site', 'welcomeGuide', false);
  });
  return page;
}
