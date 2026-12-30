/** Owner-level theme installation and setup through the real admin screens. */
import type { BrowserContext, Page } from 'playwright';
import type { SiteState } from './env.ts';

export async function uploadTheme(ctx: BrowserContext, site: SiteState, zip: string, slug: string): Promise<void> {
  const page = await ctx.newPage();
  await page.goto(`${site.url}/wp-admin/theme-install.php`);
  await page.click('.upload-view-toggle');
  await page.setInputFiles('#themezip', zip);
  await Promise.all([page.waitForURL(/update\.php/), page.click('#install-theme-submit')]);
  await page.waitForSelector('.wrap a.activatelink, .wrap .update-from-upload-overwrite', { timeout: 90000 });
  const replace = page.locator('.update-from-upload-overwrite');
  if (await replace.count()) { await replace.click(); await page.waitForSelector('a.activatelink'); }
  await Promise.all([page.waitForURL(new RegExp(`${slug}-setup|themes\\.php`)), page.click('a.activatelink')]);
  await page.close();
}

export interface SetupChoices { publish?: boolean; homepage?: boolean; identity?: boolean; permalinks?: boolean }
export interface SetupOutcome { ok: boolean; error: string; notes: string[]; ms: number }

export async function runSetup(ctx: BrowserContext, site: SiteState, slug: string, choices: SetupChoices = {}): Promise<SetupOutcome> {
  const page = await ctx.newPage();
  const t0 = Date.now();
  try {
    await page.goto(`${site.url}/wp-admin/themes.php?page=${slug}-setup`);
    await page.waitForSelector('#lf-setup:not([aria-busy])');
    const restart = page.getByRole('button', { name: /^(Run setup again|Change options)$/ });
    if (await restart.count()) await restart.click();
    await page.waitForSelector('#lf-setup form');
    for (const [name, value] of Object.entries({ publish: true, homepage: true, identity: true, permalinks: true, ...choices })) await page.setChecked(`#lf-${name}`, value);
    await page.getByRole('button', { name: 'Set up my site' }).click();
    return { ...(await waitForSetup(page)), ms: Date.now() - t0 };
  } finally { await page.close(); }
}

async function waitForSetup(page: Page): Promise<Omit<SetupOutcome, 'ms'>> {
  await page.waitForSelector('#lf-setup .notice-error, #lf-setup button:has-text("Undo setup")', { timeout: 180000 });
  const error = page.locator('#lf-setup .notice-error');
  if (await error.count()) return { ok: false, error: (await error.first().innerText()).trim(), notes: [] };
  return { ok: true, error: '', notes: await page.locator('#lf-setup .ul-disc li').allInnerTexts() };
}
