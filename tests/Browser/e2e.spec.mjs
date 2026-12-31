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


function wavDataUrl(seconds) {
  const sampleRate = 8000;
  const samples = Math.floor(sampleRate * seconds);
  const size = 44 + samples;
  const b = Buffer.alloc(size);
  b.write('RIFF', 0); b.writeUInt32LE(size - 8, 4); b.write('WAVE', 8);
  b.write('fmt ', 12); b.writeUInt32LE(16, 16); b.writeUInt16LE(1, 20); b.writeUInt16LE(1, 22);
  b.writeUInt32LE(sampleRate, 24); b.writeUInt32LE(sampleRate, 28); b.writeUInt16LE(1, 32); b.writeUInt16LE(8, 34);
  b.write('data', 36); b.writeUInt32LE(samples, 40);
  for (let i = 0; i < samples; i++) b[44 + i] = 128;
  return 'data:audio/wav;base64,' + b.toString('base64');
}

test.describe('media progress and PWA isolation', () => {
  test('nested audio playback reports real progress, not seek or buffer time, and survives refresh', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await login(page, '09120000002');

    await page.goto(`${BASE}/courses/b1-foundation`);
    const enroll = page.locator('form[action$="/courses/b1-foundation/enroll"] button[type="submit"]');
    if (await enroll.count()) {
      await enroll.click();
      await page.waitForURL(/\/learn\/b1-foundation/);
    }
    await page.goto(`${BASE}/learn/b1-foundation`);
    const href = await page.locator('.lesson-row a').nth(1).getAttribute('href');
    expect(href).toContain('/learn/b1-foundation/lessons/');

    const wav = wavDataUrl(5);
    await page.route('**/learn/b1-foundation/lessons/*', async (route) => {
      if (route.request().resourceType() !== 'document') return route.continue();
      const response = await route.fetch();
      let body = await response.text();
      const lastPosition = (body.match(/data-last-position="(\d+)"/) || [])[1] || '0';
      body = body.replace(/(<div data-progress-url="[^"]*"[^>]*>)/, (m) => m + `<audio id="fixture-audio" controls preload="auto" data-start-position="${lastPosition}" src="${wav}"></audio>`);
      await route.fulfill({ response, body });
    });

    const lessonUrl = new URL(href, BASE);
    await page.goto(lessonUrl.toString());
    const audio = page.locator('#fixture-audio');
    await expect(audio).toHaveCount(1);

    // Play inside the nested player. Muted autoplay is allowed by Chromium.
    const firstRequest = page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/progress'));
    await page.evaluate(async () => {
      const a = document.querySelector('#fixture-audio');
      a.muted = true;
      await a.play();
    });
    await page.waitForTimeout(1400);
    await page.evaluate(() => document.querySelector('#fixture-audio').pause());
    const firstPayload = JSON.parse((await firstRequest).postData());
    expect(firstPayload.watched_seconds).toBeGreaterThanOrEqual(1);
    expect(firstPayload.watched_seconds).toBeLessThanOrEqual(4);
    expect(firstPayload.last_position).toBeGreaterThanOrEqual(1);

    // Refresh preserves server-recorded watched time and starting position.
    await page.reload();
    await expect(page.locator('#fixture-audio')).toHaveCount(1);
    const savedWatched = Number(await page.locator('[data-progress-url]').getAttribute('data-watched-seconds'));
    expect(savedWatched).toBeGreaterThanOrEqual(1);
    const startPosition = Number(await page.locator('#fixture-audio').getAttribute('data-start-position'));
    expect(startPosition).toBeGreaterThanOrEqual(1);
    await expect.poll(async () => Number(await page.evaluate(() => document.querySelector('#fixture-audio').currentTime))).toBeGreaterThanOrEqual(1);

    // Seeking forward must not add the seeked distance to watched time.
    const seekRequest = page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/progress'));
    await page.evaluate(async () => {
      const a = document.querySelector('#fixture-audio');
      a.currentTime = 0;
      a.muted = true;
      await a.play();
    });
    await page.waitForTimeout(500);
    await page.evaluate(() => {
      const a = document.querySelector('#fixture-audio');
      a.currentTime = 4;
      a.dispatchEvent(new Event('seeking'));
    });
    await page.waitForTimeout(150);
    await page.evaluate(() => document.querySelector('#fixture-audio').pause());
    const seekPayload = JSON.parse((await seekRequest).postData());
    expect(seekPayload.watched_seconds - savedWatched).toBeLessThanOrEqual(2);

    // Stalled/buffering time is not counted.
    const beforeBuffer = Number(await page.locator('[data-progress-url]').getAttribute('data-watched-seconds'));
    const bufferRequest = page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/progress'));
    await page.evaluate(async () => {
      const a = document.querySelector('#fixture-audio');
      a.currentTime = 0;
      a.muted = true;
      await a.play();
      a.dispatchEvent(new Event('waiting'));
    });
    await page.waitForTimeout(1200);
    await page.evaluate(() => document.querySelector('#fixture-audio').pause());
    const bufferPayload = JSON.parse((await bufferRequest).postData());
    expect(bufferPayload.watched_seconds - beforeBuffer).toBeLessThanOrEqual(2);

    // A forged client request cannot complete the 10-minute lesson immediately.
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    const forged = await context.request.post(`${lessonUrl.origin}${lessonUrl.pathname}/progress`, {
      headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
      form: { watched_seconds: '9999', last_position: '9999' },
    });
    const forgedJson = await forged.json();
    expect(forgedJson.completed).toBe(false);
    expect(forgedJson.watched_seconds).toBeLessThan(20);
    await context.close();
  });


  test('audio recorder uses the recorded MIME extension, stops tracks, and shows unsupported fallback', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.addInitScript(() => {
      window.__trackStopped = false;
      const track = { kind: 'audio', stop() { window.__trackStopped = true; } };
      Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: async () => ({ getTracks: () => [track] }) },
      });
      class FakeMediaRecorder {
        static isTypeSupported(type) { return String(type).startsWith('audio/ogg'); }
        constructor(stream, options) {
          this.mimeType = (options && options.mimeType) || 'audio/ogg';
          this.state = 'inactive';
        }
        start() {
          this.state = 'recording';
          setTimeout(() => {
            if (this.ondataavailable) {
              this.ondataavailable({ data: new Blob([new Uint8Array([79, 103, 103, 83, 1, 2, 3])], { type: 'audio/ogg' }) });
            }
          }, 10);
        }
        stop() {
          this.state = 'inactive';
          if (this.onstop) this.onstop();
        }
      }
      Object.defineProperty(window, 'MediaRecorder', { configurable: true, writable: true, value: FakeMediaRecorder });
    });
    await login(page, '09120000002');
    await page.goto(`${BASE}/submissions/create?type=speaking`);
    await page.click('[data-recorder-start]');
    await expect(page.locator('[data-recorder-stop]')).toBeEnabled();
    await page.click('[data-recorder-stop]');
    await expect.poll(async () => page.evaluate(() => {
      const input = document.querySelector('#audio-input');
      return input && input.files[0] ? input.files[0].name + '|' + input.files[0].type : '';
    })).toBe('recording.ogg|audio/ogg');
    expect(await page.evaluate(() => window.__trackStopped)).toBe(true);
    await context.close();

    const unsupported = await browser.newContext();
    const weakPage = await unsupported.newPage();
    await weakPage.addInitScript(() => {
      Object.defineProperty(window, 'MediaRecorder', { configurable: true, writable: true, value: undefined });
    });
    await login(weakPage, '09120000002');
    await weakPage.goto(`${BASE}/submissions/create?type=speaking`);
    await expect(weakPage.locator('[data-recorder-start]')).toBeDisabled();
    await expect(weakPage.locator('[data-recorder-status]')).toContainText('not supported');
    await unsupported.close();
  });

  test('logout clears account/public page caches but keeps the offline shell, then another account logs in', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${BASE}/`);
    await page.evaluate(async () => { if ('serviceWorker' in navigator) await navigator.serviceWorker.ready; });
    await page.goto(`${BASE}/courses`);
    await page.waitForTimeout(500);

    await login(page, '09120000002');
    await expect(page.locator('body')).toContainText('داشبورد');
    const privateCached = await page.evaluate(async () => (await caches.match('/dashboard')) !== undefined);
    expect(privateCached).toBe(false);

    await page.goto(`${BASE}/dashboard`);
    await page.click('form[action$="/logout"] button[type="submit"]');
    await expect(page).toHaveURL(`${BASE}/`);
    await page.waitForTimeout(800);

    const keys = await page.evaluate(() => caches.keys());
    expect(keys).toContain('yz-shell-v6');
    expect(keys).not.toContain('yz-public-v6');
    const offlineCached = await page.evaluate(async () => (await caches.match('/offline')) !== undefined);
    expect(offlineCached).toBe(true);
    const accountACached = await page.evaluate(async () => (await caches.match('/dashboard')) !== undefined);
    expect(accountACached).toBe(false);

    await login(page, '09120000000');
    const adminCached = await page.evaluate(async () => (await caches.match('/admin')) !== undefined);
    expect(adminCached).toBe(false);
    await context.close();
  });
});
