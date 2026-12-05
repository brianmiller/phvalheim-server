#!/usr/bin/env node
// requires: container
// Read-only issue #161 oracle for a retained install/retry fixture.
// ORACLE_ADMIN, ORACLE_SCREENSHOT_DIR (existing), ORACLE_EXPECT_INSTALLED=1|0 required.
// NODE_PATH supplies Playwright. Only model-list suggestions are suppressed to avoid
// contacting an AI provider; install state, projects, settings and resources are real.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

function check(name, condition) {
  assert.ok(condition, name);
  console.log('PASS ' + name);
}

(async () => {
  assert.match(process.env.ORACLE_EXPECT_INSTALLED || '', /^[01]$/, 'Set ORACLE_EXPECT_INSTALLED=1|0');
  const installed = process.env.ORACLE_EXPECT_INSTALLED === '1';
  const base = new URL(process.env.ORACLE_ADMIN);
  assert.ok(base.protocol === 'http:' && base.hostname === '127.0.0.1' && base.port,
    'ORACLE_ADMIN must identify the local fixture port');
  assert.equal(base.pathname, '/', 'ORACLE_ADMIN must be the admin origin');
  const directory = process.env.ORACLE_SCREENSHOT_DIR;
  assert.ok(directory && fs.statSync(directory).isDirectory(), 'ORACLE_SCREENSHOT_DIR must already exist');
  const browser = await chromium.launch({ headless: true, timeout: 15000 });
  const deadline = setTimeout(() => { console.error('FAIL browser oracle exceeded 80 seconds'); process.exit(1); }, 80000);
  let context;
  try {
    context = await browser.newContext({ viewport: { width: 1600, height: 1000 }, reducedMotion: 'reduce', serviceWorkers: 'block' });
    context.setDefaultTimeout(10000);
    context.setDefaultNavigationTimeout(15000);
    const page = await context.newPage();
    const errors = [], pending = new Set();
    const reads = new Set(['state', 'projects', 'project', 'settings', 'assets', 'asset',
      'notes', 'file', 'gitLog', 'gitDiff', 'gitStatus', 'sessions', 'transcript',
      'job', 'jobs', 'jobLog', 'pakInfo']);
    const label = request => {
      const url = new URL(request.url());
      return request.method() + ' ' + url.pathname + (url.searchParams.has('action') ? '?action=' + url.searchParams.get('action') : '');
    };
    await context.route('**/*', async route => {
      const request = route.request(), url = new URL(request.url());
      const action = url.searchParams.get('action');
      if (url.origin !== base.origin || request.method() !== 'GET' ||
          (url.pathname === '/vibesAPI.php' && !reads.has(action) && action !== 'aiModels') ||
          (url.pathname.endsWith('.php') && !['/hugins_vibes.php', '/vibesAPI.php', '/vibesStream.php'].includes(url.pathname))) {
        errors.push('Blocked non-read-only request: ' + label(request));
        return route.abort('blockedbyclient');
      }
      if (url.pathname === '/vibesAPI.php' && action === 'aiModels') {
        return route.fulfill({ json: { success: true, models: [], cached: true } });
      }
      return route.continue();
    });
    page.on('pageerror', error => errors.push('Page exception: ' + error.message));
    page.on('requestfailed', request => errors.push('Request failed: ' + label(request) + ' ' + (request.failure()?.errorText || '')));
    page.on('response', response => {
      if (new URL(response.url()).origin !== base.origin) return;
      if (response.status() >= 400) errors.push('HTTP ' + response.status() + ': ' + label(response.request()));
      if (new URL(response.url()).pathname !== '/vibesAPI.php') return;
      const task = (async () => {
        try {
          const data = await response.json();
          if (data.success === false || data.error) errors.push('API error: ' + label(response.request()));
        } catch { errors.push('Invalid API JSON: ' + label(response.request())); }
      })();
      pending.add(task);
      task.finally(() => pending.delete(task));
    });
    const api = (action, params = {}) => page.evaluate(async ({ action, params }) => {
      const url = new URL('vibesAPI.php', location.href);
      url.search = new URLSearchParams({ action, ...params }).toString();
      const response = await fetch(url, { signal: AbortSignal.timeout(10000) });
      if (!response.ok) throw new Error(action + ' HTTP ' + response.status);
      const result = await response.json();
      if (result.success === false || result.error) throw new Error(action + ' API failed');
      return result;
    }, { action, params });
    const visible = async selector => {
      await page.locator(selector).waitFor({ state: 'visible' });
      check(selector + ' is rendered', await page.locator(selector).isVisible());
    };
    const hidden = async selector => check(selector + ' is hidden', !(await page.locator(selector).isVisible()));
    const screenshot = async name => {
      const file = path.join(directory, 'vibes-' + (installed ? 'installed-' : 'failed-') + name + '.png');
      await page.screenshot({ path: file, fullPage: true, timeout: 10000 });
      check('screenshot ' + path.basename(file), fs.statSync(file).size > 0);
    };
    const kv = selector => page.locator(selector).evaluate(element => Object.fromEntries(
      Array.from(element.querySelectorAll('.k')).map(key => [key.textContent.trim(), key.nextElementSibling.textContent.trim()])));

    const response = await page.goto(new URL('/hugins_vibes.php', base).href, { waitUntil: 'load' });
    check('Vibes page HTTP 200', response && response.status() === 200);
    await page.waitForFunction(() => document.body.dataset.vbReady === '1');
    const state = await api('state');
    check('API installed matches expected fixture', state.installed === installed);
    check('fixture has no active jobs', Array.isArray(state.jobs) && state.jobs.length === 0);
    check('API projectCount is valid', Number.isInteger(state.projectCount) && state.projectCount >= 0);
    const initial = await page.locator('#vbInitial').textContent().then(JSON.parse);
    for (const key of ['installed', 'projectCount']) assert.equal(initial[key], state[key], 'server-rendered state agrees: ' + key);

    let selected;
    if (installed) {
      check('Build Pak 1.0.0 is installed and compatible', state.pak?.version === '1.0.0' && state.pak.present && state.pak.compatible);
      check('game libraries are harvested with a build', state.libs?.present && !!state.libs.gameBuild);
      const expectedStage = state.projectCount ? 'working' : 'empty';
      check('rendered stage matches API project count', await page.locator('body').getAttribute('data-vb-state') === expectedStage);
      for (const selector of ['#vbIntro', '#vbInstallSheet', '#vbCheckLast', '#vbSheetError', '#vbSheetRetry']) await hidden(selector);
      await visible('#vbWorkspace');
      await visible('#vbLibrary');
      check('new Vibe control is available', await page.locator('#vbBtnNewVibe').isEnabled());
      const projects = (await api('projects')).projects;
      check('API project list agrees with count', Array.isArray(projects) && projects.length === state.projectCount);
      check('rendered library agrees with API count', await page.locator('#vbLibList .vb-lib-card').count() === projects.length);
      if (projects.length) {
        selected = projects.find(p => p.name === 'CurrentGameProbe' && p.namespace === 'Issue161') ||
          projects.find(p => p.template === 'basic-plugin') || projects[0];
        const card = page.locator('#vbLibList .vb-lib-card[data-id="' + selected.id + '"]');
        check('library project name agrees with API', await card.locator('.vb-lib-card-name').innerText() === selected.name);
        await card.click();
        await page.waitForFunction(id => Vibes.S.project?.id === id && !Vibes.S.project.loading, selected.id);
        await visible('#vbWsProject');
        await hidden('#vbWsEmpty');
        check('selected project title agrees with API', await page.locator('#vbPName').innerText() === selected.name);
        check('selected project is highlighted', (await card.getAttribute('class')).split(' ').includes('active'));
        await visible('#vbTabs');
        await visible('#vbComposerText');
      } else {
        await visible('#vbWsEmpty');
        await hidden('#vbWsProject');
        check('empty workspace offers starter ideas', await page.locator('#vbWsEmpty h2').innerText() === 'What shall we build?');
      }
      await screenshot('desktop');
      await page.locator('#vbBtnSettings').click();
      await page.waitForFunction(() => !!Vibes.S.settings);
      await page.locator('#vbSettingsNav [data-stab="dev"]').click();
      await visible('#vbSetPak');
      check('Settings shows installed Build Pak 1.0.0', (await kv('#vbSetPak')).Installed === state.pak.version);
      await screenshot('desktop-settings-pak');
      await page.locator('#vbSettingsNav [data-stab="libs"]').click();
      await visible('#vbSetLibs');
      const settings = await api('settings');
      check('settings and state report the same game build', String(settings.libs?.gameBuild) === String(state.libs.gameBuild));
      const libs = await kv('#vbSetLibs');
      check('Settings displays the harvested game version/build', libs['Game version'] === (settings.libs.gameVersion || 'Steam build ' + settings.libs.gameBuild));
      check('Settings library files agree with API', await page.locator('#vbSetLibFiles .vb-file-row').count() === settings.libFiles.length && settings.libFiles.length > 0);
      await visible('#vbSetReharvest');
      check('reharvest is enabled without being invoked', await page.locator('#vbSetReharvest').isEnabled());
      await screenshot('desktop-settings-libraries');
      await page.locator('#vbSettings [data-close]').click();
    } else {
      check('last install failed', state.lastJob?.kind === 'install' && state.lastJob.status === 'failed' && !!state.lastJob.error);
      check('failure uses the introduction stage', ['intro', 'intro-no-ai', 'deleted'].includes(await page.locator('body').getAttribute('data-vb-state')));
      await visible('#vbIntro');
      await visible('#vbCheckLast');
      check('actual last-install failure is displayed', (await page.locator('#vbCheckLast').innerText()).includes(state.lastJob.error));
      await page.waitForFunction(() => !document.getElementById('vbIntroInstall').disabled);
      check('install retry is enabled without being invoked', await page.locator('#vbIntroInstall').isEnabled());
      await hidden('#vbWsProject');
      check('new project creation is unavailable', await page.locator('#vbBtnNewVibe').isDisabled());
      check('workspace explains not installed', (await page.locator('#vbWsEmpty').textContent()).includes('Hugin’s Vibes is not installed'));
      await screenshot('desktop');
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await screenshot('mobile');
    check('mobile page has no horizontal overflow', await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    if (installed) {
      await visible(selected ? '#vbWsProject' : '#vbWsEmpty');
      await page.locator('#vbToggleLibrary').click();
      await visible('#vbLibrary.open');
      await page.waitForFunction(() => document.getElementById('vbLibrary').getBoundingClientRect().left >= -1);
      check('mobile library is inside the viewport', await page.locator('#vbLibrary').evaluate(el => {
        const r = el.getBoundingClientRect(); return r.left >= -1 && r.right <= innerWidth + 1;
      }));
      await screenshot('mobile-library');
    } else {
      await visible('#vbCheckLast');
      check('mobile install retry remains enabled', await page.locator('#vbIntroInstall').isEnabled());
    }
    const final = await api('state');
    check('installed state and project count stayed unchanged', final.installed === state.installed && final.projectCount === state.projectCount);
    check('navigation started no jobs', final.jobs.length === 0 && final.lastJob?.id === state.lastJob?.id);
    await Promise.all([...pending]);
    check('no page errors, failed local resources/API calls, or mutation attempts', errors.length === 0 || assert.fail(errors.join('\n')));
  } finally {
    clearTimeout(deadline);
    if (context) await context.close();
    await browser.close();
  }
})().catch(error => { console.error('FAIL ' + error.message); process.exitCode = 1; });
