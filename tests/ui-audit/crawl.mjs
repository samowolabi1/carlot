// Full UI audit: every page, every role, phone to desktop. Usage: node audit3.mjs <role>  (WIDTHS env)
import { createRequire } from 'module';
import fs from 'fs';
const require = createRequire((process.env.PLAYWRIGHT_DIR || process.cwd()) + '/package.json');
const { chromium } = require('playwright');
const S = process.env.AUDIT_DIR || 'storage/ui-audit';
const B = 'http://127.0.0.1:8000';
const x = JSON.parse(fs.readFileSync(`${S}/ids.json`, 'utf8'));
const inspect = eval(fs.readFileSync(new URL('./inspect.js', import.meta.url), 'utf8'));
const L = x.lot, V = x.veh, C = x.car, D = `/dealer/${L}`, K = `/lender/${x.lender}`;
const role = process.argv[2];
const widths = (process.env.WIDTHS || '320,360,375,414,768,1024,1366').split(',').map(Number);
const pages = {
    guest: ['/', '/cars', '/cars/toyota', '/cars/toyota/camry', '/cars/ikeja', '/cars?sort=price_asc', '/cars?q=toyota+camry', '/cars?q=zzzzzz', `/car/${C}`, `/car/${C}/photos`, `/l/${L}`, `/l/${x.lot2}`,
        '/budget', '/compare', '/login', '/login?method=password', '/forgot-password', '/terms', '/privacy', '/lender-terms', '/security', '/lenders', `/book/${L}`, '/dealer/start', '/welcome', x.track, `/inspect/${x.inspected}`, '/this-page-does-not-exist'],
    buyer: ['/account', '/account/security', '/saved', '/bookings', `/bookings/${x.booking}`, '/messages', `/conversations/${x.conversation}`, '/notifications', '/notifications/settings', '/following', '/finance', `/finance/${x.finance}`,
        `/car/${C}/finance`, `/car/${x.offerCar}/offer`, `/car/${x.reserveCar}/reserve`, `/lots/${L}/trade-in`, '/', `/car/${C}`, '/compare', '/cars', `/book/${L}`],
    owner: [`${D}/dashboard`, `${D}/vehicles`, `${D}/vehicles/create`, `${D}/vehicles/import`, ...['identity', 'details', 'photos', 'price'].map((s) => `${D}/vehicles/${V}/edit/${s}`),
        `${D}/vehicles/${V}/media`, `${D}/vehicles/${V}/costs`, `${D}/vehicles/${V}/inspection`, `${D}/calendar`, `${D}/leads`, `${D}/leads/${x.lead}`, `${D}/offers`, `${D}/analytics`, `${D}/advertise`, `${D}/advertise/new`,
        `${D}/reviews`, `${D}/mini-site`, `${D}/staff`, `${D}/billing`, `${D}/settings`, `${D}/support`, `${D}/support/${x.ticket}`, `${D}/referrals`, `${D}/manager/today`, `${D}/manager/walk-ins`, `${D}/manager/customers`,
        `${D}/manager/customers/${x.customer}`, `${D}/manager/orders`, `${D}/manager/orders/create`, `${D}/manager/orders/${x.order}`,
        ...['sales', 'balances', 'walk-ins', 'staff', 'profit-loss', 'expenses'].map((t) => `${D}/manager/reports?type=${t}`),
        `${D}/books/suppliers`, `${D}/books/suppliers/${x.supplier}`, `${D}/books/expenses`, `${D}/books/commissions`, `${D}/books/consignments`, `${D}/books/consignments/${x.consignment}`,
        ...['business', 'branding', 'location', 'hours', 'staff', 'submit'].map((s) => `${D}/onboarding/${s}`)],
    lender: [K, `${K}/applications`, `${K}/applications/${x.finance}`, `${K}/settings`, `${K}/team`],
    admin: ['/admin', '/admin/ad-campaigns', '/admin/admin-team', '/admin/audit-logs', '/admin/broadcasts', '/admin/broadcasts/create', '/admin/coupons', '/admin/coupons/create', '/admin/engagement/automated-emails', '/admin/finance-applications',
        '/admin/fraud-signals', '/admin/lenders', '/admin/lot-verifications', '/admin/lots', '/admin/makes', '/admin/message-templates', '/admin/payments', '/admin/plans', '/admin/reports', '/admin/reviews', '/admin/settings/advert-prices',
        '/admin/settings/finance', '/admin/settings/payments', '/admin/settings/sign-in', '/admin/support-tickets', '/admin/system-health', '/admin/users', '/admin/vehicle-models', '/admin/vehicles', '/admin/demo-data'],
};
const creds = { buyer: 'buyer@demo.test', owner: 'ade@demo.test', lender: 'lender@lotlink.test', admin: x.adminEmail };
export async function login(page, who) {
    if (who === 'admin') {
        await page.goto(`${B}/admin/login`); await page.fill('input[type=email]', creds.admin); await page.fill('input[type=password]', x.adminPassword);
        await page.click('button[type=submit]'); await page.waitForURL((u) => !u.pathname.endsWith('/login'), { timeout: 20000 }); return;
    }
    await page.goto(`${B}/login?method=password`); await page.fill('input[autocomplete=username]', creds[who]); await page.fill('input[autocomplete=current-password]', x.password);
    await Promise.all([page.waitForLoadState('networkidle'), page.click('form button[type=submit]')]);
}
if (role) {
    const browser = await chromium.launch(); const report = [];
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } }); const page = await ctx.newPage(); const errors = [];
    page.on('console', (m) => m.type() === 'error' && !m.text().includes('ERR_TUNNEL') && errors.push(m.text().slice(0, 200)));
    page.on('pageerror', (e) => errors.push('pageerror ' + String(e).slice(0, 200)));
    page.on('response', (r) => r.status() >= 400 && !r.url().includes('favicon') && errors.push(`${r.status()} ${r.url().replace(B, '')}`));
    if (role !== 'guest') await login(page, role);
    for (const path of pages[role]) for (const w of widths) {
        errors.length = 0; await page.setViewportSize({ width: w, height: w < 500 ? 780 : 900 }); let status = 0;
        try { const res = await page.goto(B + path, { waitUntil: 'networkidle', timeout: 30000 }); status = res?.status() ?? 0; } catch (e) { report.push({ role, path, w, error: String(e).slice(0, 150) }); continue; }
        await page.waitForTimeout(250);
        const m = await page.evaluate(inspect); const fin = page.url().replace(B, '');
        report.push({ role, path, w, status, final: fin !== path ? fin : undefined, ...m, errors: [...new Set(errors)].slice(0, 5) });
    }
    await browser.close(); fs.writeFileSync(`${S}/report3-${role}.json`, JSON.stringify(report, null, 1)); console.log(role, 'checked', report.length);
}
