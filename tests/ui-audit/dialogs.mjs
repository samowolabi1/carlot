// Opens menus, sheets and dialogs on phones and runs the same checks as crawl.mjs.
import { createRequire } from 'module';
import fs from 'fs';
import { login } from './crawl.mjs';
const require = createRequire((process.env.PLAYWRIGHT_DIR || process.cwd()) + '/package.json');
const { chromium } = require('playwright');
const S = process.env.AUDIT_DIR || 'storage/ui-audit';
const B = 'http://127.0.0.1:8000';
const x = JSON.parse(fs.readFileSync(`${S}/ids.json`, 'utf8'));
const inspect = eval(fs.readFileSync(new URL('./inspect.js', import.meta.url), 'utf8'));
const D = `/dealer/${x.lot}`, C = x.car;
const name = (role, n) => async (p) => p.getByRole(role, { name: n }).filter({ visible: true }).first().click({ timeout: 5000 });
const sel = (s) => async (p) => p.locator(s).filter({ visible: true }).first().click({ timeout: 5000 });
const scen = {
    guest: [['/cars', 'filters sheet', [name('button', /^Filters/)]], [`/car/${C}`, 'photo viewer', [sel('button[aria-label^="Open photo 1"]')]],
        [`/car/${C}`, 'share menu', [name('button', /^Share/)]], [`/car/${C}`, 'report dialog', [name('button', /^Report/)]],
        ['/', 'search suggestions', [async (p) => { await p.locator('input[role=combobox]').filter({ visible: true }).first().fill('toy'); await p.waitForTimeout(900); }]],
        [`/l/${x.lot}`, 'share menu', [name('button', /^Share/)]]],
    owner: [[`${D}/dashboard`, 'mobile menu', [name('button', 'Open menu')]], [`${D}/manager/today`, 'walk-in sheet', [name('button', /Walk-in/)]],
        [`${D}/vehicles`, 'spotlight sheet', [name('button', /^Spotlight$/)]], [`${D}/leads/${x.lead}`, 'report dialog', [name('button', /^Report/)]],
        ['/', 'dashboards link', []]],
    lender: [[`/lender/${x.lender}`, 'mobile menu', [name('button', 'Open menu')]]],
};
const browser = await chromium.launch(); const out = [];
for (const [role, list] of Object.entries(scen)) {
    const ctx = await browser.newContext({ viewport: { width: 375, height: 780 } }); const page = await ctx.newPage(); const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror ' + String(e).slice(0, 200)));
    if (role !== 'guest') await login(page, role);
    for (const [path, label, steps] of list) for (const w of [320, 375, 414]) {
        errors.length = 0; await page.setViewportSize({ width: w, height: 780 }); await page.goto(B + path, { waitUntil: 'networkidle' });
        let err; for (const s of steps) { try { await s(page); await page.waitForTimeout(400); } catch (e) { err = String(e).split('\n')[0].slice(0, 160); break; } }
        out.push({ role, path: `${path} [${label}]`, w, error: err, ...(await page.evaluate(inspect)), errors: [...new Set(errors)] });
    }
    await ctx.close();
}
await browser.close(); fs.writeFileSync(`${S}/report3-dialogs.json`, JSON.stringify(out, null, 1)); console.log('dialogs checked', out.length);
