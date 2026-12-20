#!/usr/bin/env node
// Regenerates docs/screenshots/*.png with Playwright (Chromium, 1280x800 @2x).
// Requires `playwright` to be resolvable (e.g. `npm i -g playwright && npx playwright install chromium`).
//   node scripts/screenshots.mjs
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const ROOT = fileURLToPath(new URL('../', import.meta.url));
const BASE = 'http://127.0.0.1:8080';
const OUT = `${ROOT}docs/screenshots`;

async function placeOrder(page, customer, lines) {
  await page.fill('#customer-name', customer.name);
  await page.fill('#customer-email', customer.email);
  for (const [productName, qty] of lines) {
    const card = page.locator('.product', { hasText: productName });
    for (let i = 0; i < qty; i++) await card.locator('button.add').click();
  }
  await page.click('#place-order');
  await page.waitForFunction(() => !document.querySelector('.status.PENDING'), null, { timeout: 10_000 });
  await page.waitForTimeout(1500); // let notifications + saga trace catch up
}

execFileSync(`${ROOT}scripts/dev.sh`, ['--fresh'], { stdio: 'inherit' });
const browser = await chromium.launch();
try {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 });
  await page.goto(BASE);
  await page.waitForSelector('.product');

  await placeOrder(page, { name: 'Hafiz Ismail', email: 'hafiz@example.com' }, [['Dodol Durian', 3]]);
  await placeOrder(page, { name: 'Mei Ling Tan', email: 'meiling@example.com' }, [['Teh Tarik', 2], ['Sambal Bilis', 1]]);
  await placeOrder(page, { name: 'Aisyah Rahman', email: 'aisyah@example.com' }, [['Kopi Kampung', 2], ['Kuih Bangkit', 1]]);
  await page.waitForTimeout(2500); // stock badges settle
  await page.screenshot({ path: `${OUT}/01-dashboard-order-confirmed.png` });

  // Select the cancelled order to show the failed saga branch.
  await page.click('tr[data-order]:has(.status.CANCELLED)');
  await page.evaluate(() => window.scrollTo(0, document.querySelector('.orders').getBoundingClientRect().top + window.scrollY - 520));
  await page.waitForTimeout(400);
  await page.screenshot({ path: `${OUT}/02-saga-out-of-stock-cancelled.png` });

  await page.click('tr[data-order]:has-text("Aisyah")');
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForTimeout(400);
  await page.screenshot({ path: `${OUT}/03-full-page.png`, fullPage: true });
  console.log(`Screenshots written to ${OUT}`);
} finally {
  await browser.close();
  execFileSync(`${ROOT}scripts/stop.sh`, { stdio: 'inherit' });
}
