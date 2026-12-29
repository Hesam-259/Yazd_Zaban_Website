import { test, expect } from '@playwright/test';

const BASE = process.env.APP_URL || 'http://127.0.0.1:8000';

async function login(page, phone) {
  await page.goto(`${BASE}/login`);
  await page.fill('#phone', phone);
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(/\/auth\/verify/);
  await page.fill('#code', '123456');
  await page.click('button[type="submit"]');
  await expect(page).not.toHaveURL(/\/auth\/verify/);
}

test.describe('guest and locale', () => {
  test('public pages, RTL/LTR, placement result and mobile navigation', async ({ page }) => {
    await page.goto(`${BASE}/`);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('body')).toContainText('یزد زبان');

    for (const path of ['/courses', '/courses/b1-foundation', '/resources', '/blog', '/contact', '/faq', '/community', '/certificates/verify']) {
      const response = await page.goto(`${BASE}${path}`);
      expect(response.status(), path).toBeLessThan(400);
    }

    await page.goto(`${BASE}/locale/en`);
    await expect(page.locator('html')).toHaveAttribute('dir', 'ltr');
    await page.goto(`${BASE}/locale/fa`);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');

    // Placement test renders private, session-specific result headers.
    await page.goto(`${BASE}/placement`);
    const cards = page.locator('.question-card');
    const count = await cards.count();
    expect(count).toBeGreaterThan(0);
    for (let i = 0; i < count; i++) {
      await cards.nth(i).locator('input[type="radio"]').first().check();
    }
    const [response] = await Promise.all([
      page.waitForNavigation(),
      page.click('button[type="submit"]'),
    ]);
    expect(page.url()).toContain('/placement/result');
    expect(response.status()).toBe(200);
    expect(response.headers()['cache-control'] || '').toContain('private');

    // Mobile layout: menu toggle opens navigation without horizontal overflow.
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(`${BASE}/`);
    await page.click('[data-nav-toggle]');
    await expect(page.locator('#main-nav')).toHaveClass(/open/);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);
  });

  test('service worker and offline document do not contain account data', async ({ page, context }) => {
    await page.goto(`${BASE}/`);
    await page.evaluate(async () => {
      if ('serviceWorker' in navigator) await navigator.serviceWorker.ready;
    });
    const sw = await (await context.request.get(`${BASE}/sw.js`)).text();
    expect(sw).toContain('/media/protected');
    expect(sw).toContain('CLEAR_CACHES');
    const offline = await (await context.request.get(`${BASE}/offline`)).text();
    expect(offline).not.toContain('csrf-token');
    expect(offline).not.toContain('name="csrf');
  });
});

test.describe('student, teacher and administrator workflows', () => {
  test('student learns, starts an exercise, studies vocabulary, and logs out', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page, '09120000002');

    await expect(page.locator('body')).toContainText('داشبورد');

    // Enroll in the free demo course and open a lesson.
    await page.goto(`${BASE}/courses/b1-foundation`);
    const enroll = page.locator('form[action$="/courses/b1-foundation/enroll"] button[type="submit"]');
    await enroll.click();
    await page.waitForURL(/\/learn\/b1-foundation/);
    const lessonLink = page.locator('a[href*="/learn/b1-foundation/lessons/"]').first();
    await lessonLink.click();
    await expect(page.locator('main')).toContainText('درس');

    // Exercise start -> submit -> result.
    await page.goto(`${BASE}/exercises/b1-present-simple-demo`);
    await page.click('form[action$="/start"] button[type="submit"]');
    await expect(page.locator('input[name="attempt_id"]')).toHaveCount(1);
    const cards = page.locator('.question-card');
    const count = await cards.count();
    expect(count).toBeGreaterThan(0);
    for (let i = 0; i < count; i++) {
      const text = cards.nth(i).locator('input[type="text"]');
      if (await text.count()) await text.fill('test');
      else await cards.nth(i).locator('input[type="radio"]').first().check();
    }
    await page.click('form[action$="/submit"] button[type="submit"]');
    await page.waitForURL(/\/exercises\/attempts\//);

    // Vocabulary deck and study page.
    await page.goto(`${BASE}/vocabulary/decks/b2-academic-words-demo`);
    const add = page.locator('form[action$="/add"] button[type="submit"]').first();
    if (await add.count()) await add.click();
    await page.goto(`${BASE}/vocabulary/study`);
    expect((await page.goto(`${BASE}/vocabulary/my-words`)).status()).toBeLessThan(400);

    for (const path of ['/notifications', '/messages', '/profile', '/bookings', '/orders', '/exercises', '/submissions']) {
      expect((await page.goto(`${BASE}${path}`)).status(), path).toBeLessThan(400);
    }

    // Logout clears the authenticated session.
    await page.goto(`${BASE}/dashboard`);
    await page.click('form[action$="/logout"] button[type="submit"]');
    await expect(page).toHaveURL(`${BASE}/`);
    await page.goto(`${BASE}/dashboard`);
    await expect(page).toHaveURL(/\/login/);
    await context.close();
  });

  test('teacher dashboard and resources load', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page, '09120000001');
    await expect(page.locator('body')).toContainText('پنل');
    for (const path of ['/teacher', '/teacher/courses', '/teacher/schedule', '/teacher/submissions', '/teacher/exercise-attempts']) {
      expect((await page.goto(`${BASE}${path}`)).status(), path).toBeLessThan(400);
    }
    await context.close();
  });

  test('administrator dashboard and management pages load', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page, '09120000000');
    for (const path of ['/admin', '/admin/courses', '/admin/users', '/admin/orders', '/admin/refunds', '/admin/media', '/admin/settings', '/admin/exercises', '/admin/logs', '/admin/certificates']) {
      expect((await page.goto(`${BASE}${path}`)).status(), path).toBeLessThan(400);
    }
    await context.close();
  });
});
