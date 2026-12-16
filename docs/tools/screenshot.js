/*
 * Ambil 3 screenshot perbandingan Kimai (timer, modal + Buat, timer setelah submit)
 * dari satu instance demo. Dipakai untuk docs/BEFORE-VS-AFTER.md.
 *
 * Prasyarat:
 *   - Playwright + Chromium terpasang (npx playwright install chromium)
 *   - Instance Kimai demo jalan di port yang diberikan
 *   - Akun demo sudah ada (atau set env di bawah)
 *
 * Pakai:
 *   KIMAI_EMAIL=admin@demo.test KIMAI_PASS=... \
 *   node docs/tools/screenshot.js 8091 before
 *   KIMAI_EMAIL=admin@demo.test KIMAI_PASS=... \
 *   node docs/tools/screenshot.js 8092 after
 *
 * Variabel env:
 *   KIMAI_EMAIL   email akun demo        (default: admin@demo.test)
 *   KIMAI_PASS    password akun demo     (wajib diisi lewat env)
 *   CHROME_PATH   path executable Chromium (opsional)
 *   OUT_DIR       folder output          (default: docs/img)
 */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const port = process.argv[2];
const variant = process.argv[3]; // before | after
if (!port || !['before', 'after'].includes(variant)) {
  console.error('usage: node screenshot.js <port> <before|after>');
  process.exit(2);
}

const base = `http://localhost:${port}`;
const isAfter = variant === 'after';
const EMAIL = process.env.KIMAI_EMAIL || 'admin@demo.test';
const PASS = process.env.KIMAI_PASS;
if (!PASS) {
  console.error('KIMAI_PASS belum diset');
  process.exit(2);
}
const IMG = process.env.OUT_DIR || path.resolve(__dirname, '..', 'img');
const EXE = process.env.CHROME_PATH || undefined;

const log = (...a) => console.log(`[${variant}]`, ...a);

async function login(page) {
  await page.goto(base + '/en/login', { waitUntil: 'networkidle' });
  await page.fill('input[name="_username"]', EMAIL);
  await page.fill('input[name="_password"]', PASS);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.click('button[type=submit], input[type=submit]'),
  ]);
  for (let i = 0; i < 8; i++) {
    if (!page.url().includes('/wizard')) break;
    const next = await page.$('button:has-text("Next"), a:has-text("Next")');
    if (!next) break;
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), next.click()]);
  }
  log('after login ->', page.url());
}

async function submitForm(page, selector) {
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.click(selector),
  ]);
}

async function createCustomer(page) {
  await page.goto(base + '/en/admin/customer/create', { waitUntil: 'networkidle' });
  await page.fill('[name="customer_edit_form[name]"]', 'PT Demo Nusantara');
  await submitForm(page, 'form button[type=submit], form input[type=submit]');
}

async function createProject(page) {
  await page.goto(base + '/en/admin/project/create', { waitUntil: 'networkidle' });
  await page.fill('[name="project_edit_form[name]"]', 'Sistem Internal');
  await page.evaluate(() => {
    const c = document.querySelector('[name="project_edit_form[customer]"]');
    if (c.options.length > 1) {
      c.value = c.options[c.options.length - 1].value;
      c.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });
  await submitForm(page, 'form button[type=submit], form input[type=submit]');
}

async function createActivity(page) {
  await page.goto(base + '/en/admin/activity/create', { waitUntil: 'networkidle' });
  await page.fill('[name="activity_edit_form[name]"]', 'Pengembangan Fitur');
  await page.evaluate(() => {
    const p = document.querySelector('[name="activity_edit_form[project]"]');
    if (p.options.length > 1) {
      p.value = p.options[p.options.length - 1].value;
      p.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });
  await submitForm(page, 'form button[type=submit], form input[type=submit]');
}

async function openCreateModal(page) {
  await page.goto(base + '/en/timesheet/', { waitUntil: 'networkidle' });
  await page.click('a.action-create.modal-ajax-form');
  await page.waitForSelector('#timesheet_edit_form_begin_time', { state: 'visible' });
}

async function setSelect(page, id, preferLast) {
  await page.evaluate(([id, preferLast]) => {
    const el = document.getElementById(id);
    if (!el) return;
    const opts = [...el.options].filter(o => o.value !== '');
    if (!opts.length) return;
    const val = preferLast ? opts[opts.length - 1].value : opts[0].value;
    const ts = el.tomselect;
    if (ts) ts.setValue(val, true);
    el.value = val;
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }, [id, preferLast]);
}

async function setField(page, sel, value) {
  await page.evaluate(([sel, value]) => {
    const el = document.querySelector(sel);
    el.focus();
    el.value = value;
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
    el.dispatchEvent(new Event('blur', { bubbles: true }));
  }, [sel, value]);
}

(async () => {
  fs.mkdirSync(IMG, { recursive: true });
  const browser = await chromium.launch(EXE ? { executablePath: EXE } : {});
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  page.on('pageerror', e => log('PAGEERROR', e.message));

  await login(page);
  await createCustomer(page);
  await createProject(page);
  await createActivity(page);

  // Record selesai 08:00-09:00 (1 jam) sebagai pembanding di tabel
  await openCreateModal(page);
  await setSelect(page, 'timesheet_edit_form_project', false);
  await page.waitForTimeout(1200);
  await setSelect(page, 'timesheet_edit_form_activity', false);
  await setField(page, '#timesheet_edit_form_begin_time', isAfter ? '8:00:00 AM' : '8:00 AM');
  await setField(page, '#timesheet_edit_form_end_time', '9:00 AM');
  await page.waitForTimeout(300);
  await page.click('.modal-form-save');
  await page.waitForTimeout(2500);

  // Skenario b: modal + Buat terbuka, tunggu detik dinding ~45
  await openCreateModal(page);
  await setSelect(page, 'timesheet_edit_form_project', false);
  await page.waitForTimeout(1200);
  await setSelect(page, 'timesheet_edit_form_activity', false);
  for (let i = 0; i < 120; i++) {
    const sec = await page.evaluate(() => new Date().getSeconds());
    if (sec >= 45 && sec <= 55) break;
    await page.waitForTimeout(250);
  }
  log('modal begin_time =', await page.inputValue('#timesheet_edit_form_begin_time'));
  await page.screenshot({ path: `${IMG}/${variant}-modal.png` });

  // Skenario c: submit modal, lihat header 1-2 detik kemudian
  await page.click('.modal-form-save');
  await page.waitForTimeout(1400);
  log('after submit timer =', await page.$$eval('[data-since]', els => els.map(e => e.textContent.trim())));
  await page.screenshot({ path: `${IMG}/${variant}-start.png` });

  // Skenario a: ubah record berjalan agar mulai ~1j23m45d lalu
  await page.goto(base + '/en/timesheet/', { waitUntil: 'networkidle' });
  const editLinks = await page.$$eval('a[href*="/edit"]',
    as => as.map(a => a.getAttribute('href')).filter(h => /\/timesheet\/\d+\/edit/.test(h)));
  await page.goto(base + editLinks[editLinks.length - 1], { waitUntil: 'networkidle' });
  await page.waitForSelector('#timesheet_edit_form_begin_time', { state: 'visible' });

  const pad2 = n => String(n).padStart(2, '0');
  // pakai jam yang TERTERA di form (zona waktu server), bukan jam sistem Node
  const curDate = await page.inputValue('#timesheet_edit_form_begin_date');
  const curTime = await page.inputValue('#timesheet_edit_form_begin_time');
  const [mm, dd, yyyy] = curDate.split('/').map(Number);
  const tm = curTime.match(/(\d+):(\d+)(?::(\d+))?\s*(AM|PM)?/i);
  let hh = parseInt(tm[1], 10);
  const mi = parseInt(tm[2], 10), se = parseInt(tm[3] || '0', 10);
  const ampm = (tm[4] || '').toUpperCase();
  if (ampm === 'PM' && hh < 12) hh += 12;
  if (ampm === 'AM' && hh === 12) hh = 0;
  const past = new Date(Date.UTC(yyyy, mm - 1, dd, hh, mi, se) - (3600 + 23 * 60 + 45) * 1000);
  const fmtDate = `${pad2(past.getUTCMonth() + 1)}/${pad2(past.getUTCDate())}/${past.getUTCFullYear()}`;
  const ph = past.getUTCHours();
  const am = ph >= 12 ? 'PM' : 'AM';
  const h12 = ph % 12 === 0 ? 12 : ph % 12;
  const fmtTime = isAfter
    ? `${h12}:${pad2(past.getUTCMinutes())}:${pad2(past.getUTCSeconds())} ${am}`
    : `${h12}:${pad2(past.getUTCMinutes())} ${am}`;
  await setField(page, '#timesheet_edit_form_begin_date', fmtDate);
  await setField(page, '#timesheet_edit_form_begin_time', fmtTime);
  await page.waitForTimeout(300);
  await page.click('input[type=submit], button[type=submit]');
  await page.waitForLoadState('networkidle');

  await page.goto(base + '/en/timesheet/', { waitUntil: 'networkidle' });
  await page.waitForTimeout(1500);
  log('timer =', await page.$$eval('[data-since]', els => els.map(e => e.textContent.trim())));
  await page.screenshot({ path: `${IMG}/${variant}-timer.png` });

  await browser.close();
  log('done');
})().catch(e => { console.error(e); process.exit(1); });
