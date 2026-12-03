import { expect, test, type Locator, type Page } from '@playwright/test';

test.use({ locale: 'en-US' });
const origin = 'http://localhost:4173';
const state = 's'.repeat(43);
const token = 'a'.repeat(43);
const tokens = { access_token: token, expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer' };
const callback = origin + '/google-login/callback?code=fixture-code&state=' + state;
const key = 'symsvel.google-login.attempt';
const authUrl = new URL('https://accounts.google.com/o/oauth2/v2/auth');
authUrl.search = new URLSearchParams({
  state, redirect_uri: origin + '/google-login/callback', response_type: 'code', code_challenge_method: 'S256'
}).toString();

async function fixture(page: Page, initial: { enabled: boolean; linked: boolean }) {
  let enabled = initial.enabled;
  let linked = initial.linked;
  let authenticated = false;
  let proof = '';
  let externalCalls = 0;
  let completeCalls = 0;
  let unlinkCalls = 0;
  let logoutCalls = 0;
  await page.route('**/apiopen/project*', route => route.fulfill({ json: { data: { name: 'Google QA' } } }));
  await page.route('**/apiopen/google-login/status?*', async route => {
    expect((await route.request().allHeaders()).authorization).toBeUndefined();
    return route.fulfill({ json: { enabled } });
  });
  await page.route('**/apiopen/auth/browser/login?*', route => {
    authenticated = true;
    return route.fulfill({ json: tokens });
  });
  await page.route('**/apiopen/auth/browser/refresh?*', route =>
    authenticated ? route.fulfill({ json: tokens }) : route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }));
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
  await page.route('**/api/users/profile/avatar', route => route.fulfill({ json: { data: null } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({
    json: { data: { id: 7, email: 'profile@example.test', language: 'en', email_verified: true } }
  }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/api/google-login/profile/status?*', async route => {
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    return route.fulfill({ json: { enabled, linked } });
  });
  await page.route(/\/api(?:open\/google-login|\/google-login\/profile)\/start\?/, async route => {
    const body = route.request().postDataJSON();
    expect(Object.keys(body)).toEqual(['browser_proof']);
    proof = body.browser_proof;
    expect(proof).toMatch(/^[A-Za-z0-9_-]{43}$/);
    const headers = await route.request().allHeaders();
    if (new URL(route.request().url()).pathname.startsWith('/apiopen/')) {
      expect(headers.authorization).toBeUndefined();
      expect(headers.cookie).toBeUndefined();
    } else expect(headers.authorization).toBe('Bearer ' + token);
    return route.fulfill({ json: { authorization_url: authUrl.href } });
  });
  await page.route('https://accounts.google.com/**', route => {
    expect(route.request().url()).toBe(authUrl.href);
    return route.fulfill({ status: 302, headers: { location: callback } });
  });
  await page.route('**/apiopen/auth/browser/external/google?*', async route => {
    externalCalls++;
    expect(route.request().postDataJSON()).toEqual({ code: 'fixture-code', state, browser_proof: proof });
    expect(new URL(page.url()).search).toBe('');
    expect((await route.request().allHeaders()).referer).toBeUndefined();
    authenticated = true;
    return route.fulfill({ json: tokens });
  });
  await page.route('**/api/google-login/profile/complete?*', async route => {
    completeCalls++;
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    expect(route.request().postDataJSON()).toEqual({
      code: 'fixture-code', state, browser_proof: proof, password: 'local-password', factor_code: '123456'
    });
    expect(new URL(page.url()).search).toBe('');
    linked = true;
    return route.fulfill({ json: { status: 'linked' } });
  });
  await page.route('**/api/google-login/profile/unlink?*', async route => {
    unlinkCalls++;
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + token);
    expect(route.request().postDataJSON()).toEqual({ password: 'local-password', factor_code: null });
    linked = false;
    authenticated = false;
    return route.fulfill({ json: { status: 'unlinked', session_revoked: true } });
  });
  await page.route('**/apiopen/auth/browser/logout?*', route => {
    logoutCalls++;
    authenticated = false;
    return route.fulfill({ status: 204 });
  });
  return { disable: () => { enabled = false; }, counts: () => ({ externalCalls, completeCalls, unlinkCalls, logoutCalls }) };
}

async function expectLocalGoogleMark(button: Locator) {
  await expect(button).toBeVisible();
  const mark = button.locator('img');
  await expect(mark).toHaveAttribute('alt', '');
  await expect(mark).toHaveCSS('width', '20px');
  await expect(mark).toHaveCSS('height', '20px');
  await expect.poll(() => mark.evaluate((image: HTMLImageElement) =>
    image.complete && image.naturalWidth === 40 && image.naturalHeight === 40
  )).toBe(true);
  const source = await mark.evaluate((image: HTMLImageElement) => image.currentSrc);
  expect(source.startsWith('data:image/png;base64,') || new URL(source).origin === origin).toBe(true);
  await expect(button).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(button).toHaveCSS('color', 'rgb(31, 31, 31)');
  await expect(button).toHaveCSS('font-family', '"SymSvel Google Sans", Arial, sans-serif');
  await expect(button).toHaveCSS('font-weight', '500');
  await expect(button).toHaveCSS('font-size', '14px');
  await expect(button).toHaveCSS('line-height', '20px');
  const fontLoaded = await button.evaluate(async element => {
    const faces = await document.fonts.load('500 14px "SymSvel Google Sans"', element.textContent ?? 'Google');
    return faces.some(face => face.status === 'loaded' && face.family.replaceAll('"', '').replaceAll("'", '') === 'SymSvel Google Sans');
  });
  expect(fontLoaded).toBe(true);
  const license = await button.getAttribute('data-font-license');
  expect(license).not.toBeNull();
  const licenseUrl = new URL(license!, origin);
  expect(licenseUrl.origin).toBe(origin);
  const response = await button.page().request.get(licenseUrl.href);
  expect(response.ok()).toBe(true);
  expect(await response.text()).toContain('SIL OPEN FONT LICENSE Version 1.1');
}

async function openSecurity(page: Page) {
  await page.getByRole('link', { name: 'My profile' }).click();
  await page.getByRole('link', { name: 'Security' }).click();
  await expect(page.locator('[data-profile-security-provider]')).toBeVisible();
}

test('Google login consumes the callback once and uses the native App session', async ({ page }) => {
  const mock = await fixture(page, { enabled: true, linked: false });
  const googleRequests: string[] = [];
  page.on('request', request => {
    const host = new URL(request.url()).hostname;
    if (/(^|\.)(google\.com|googleapis\.com|gstatic\.com)$/.test(host)) googleRequests.push(request.url());
  });
  await page.goto(origin + '/login');
  const button = page.getByRole('button', { name: 'Continue with Google' });
  await expectLocalGoogleMark(button);
  expect(googleRequests).toEqual([]);
  await button.click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await expect(page.locator('[data-app-shell]')).toBeVisible();
  expect(mock.counts().externalCalls).toBe(1);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key)).toBeNull();
  await page.goto(callback);
  await expect(page.getByRole('alert')).toContainText('Google sign-in could not be completed');
  await expect(page).toHaveURL(origin + '/google-login/callback');
  expect(mock.counts().externalCalls).toBe(1);
});

test('profile links after local confirmation and unlinks even with Google disabled', async ({ page }) => {
  const mock = await fixture(page, { enabled: true, linked: false });
  await page.goto(origin + '/login');
  await page.getByLabel('Email address').fill('profile@example.test');
  await page.getByLabel('Password', { exact: true }).fill('local-password');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await openSecurity(page);
  const panel = page.locator('[data-profile-security-provider]');
  const linkButton = panel.getByRole('button', { name: 'Link Google account' });
  await expectLocalGoogleMark(linkButton);
  await linkButton.click();
  await expect(page.getByRole('heading', { name: 'Confirm your account' })).toBeVisible();
  await expect(page).toHaveURL(origin + '/google-login/callback');
  expect(mock.counts().completeCalls).toBe(0);
  expect(await page.evaluate(storageKey => sessionStorage.getItem(storageKey), key)).toBeNull();
  await page.getByLabel('Your application account password (not your Google password)').fill('local-password');
  await page.getByLabel('Authenticator or recovery code (if enabled)').fill('123456');
  await page.getByRole('button', { name: 'Link Google account' }).click();
  await expect(page.getByRole('status')).toContainText('Google account linked.');
  expect(mock.counts().completeCalls).toBe(1);
  expect(mock.counts().externalCalls).toBe(0);
  mock.disable();
  await page.getByRole('link', { name: 'Back to profile' }).click();
  await expect(panel).toContainText('Google sign-in is currently disabled.');
  await panel.getByRole('button', { name: 'Unlink Google account' }).click();
  await panel.getByLabel('Your application account password (not your Google password)').fill('local-password');
  await panel.getByRole('button', { name: 'Cancel' }).click();
  expect(mock.counts().unlinkCalls).toBe(0);
  await panel.getByRole('button', { name: 'Unlink Google account' }).click();
  await expect(panel.getByLabel('Your application account password (not your Google password)')).toHaveValue('');
  await panel.getByLabel('Your application account password (not your Google password)').fill('local-password');
  await panel.getByRole('button', { name: 'Unlink Google account' }).click();
  await expect(page).toHaveURL(/\/login$/);
  expect(mock.counts()).toEqual({ externalCalls: 0, completeCalls: 1, unlinkCalls: 1, logoutCalls: 1 });
  await page.goto(origin + '/profile?tab=security');
  await expect(page).toHaveURL(/\/login$/);
});

test('disabled provider does not expose the login action', async ({ page }) => {
  await fixture(page, { enabled: false, linked: false });
  const response = page.waitForResponse(r => new URL(r.url()).pathname === '/apiopen/google-login/status');
  await page.goto(origin + '/login');
  await response;
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Continue with Google' })).toHaveCount(0);
});
