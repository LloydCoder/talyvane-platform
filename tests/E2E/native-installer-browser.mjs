import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const baseUrl = process.env.TALYVANE_NATIVE_E2E_BASE_URL;
const mailpitApi = process.env.TALYVANE_NATIVE_E2E_MAILPIT_API;
const home = process.env.TALYVANE_NATIVE_E2E_HOME;
const documentRoot = process.env.TALYVANE_NATIVE_E2E_DOCROOT;
assert.ok(baseUrl && mailpitApi && home && documentRoot, 'Native installer E2E environment is incomplete.');

const adminEmail = 'founder@talyvane-native-e2e.example';
const recoveryEmail = 'recovery@talyvane-native-e2e.example';
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function messagesFor(address) {
  const response = await fetch(`${mailpitApi}/api/v1/messages`);
  assert.equal(response.status, 200, 'Mailpit API must be available.');
  const payload = await response.json();
  const messages = payload.messages ?? payload.Messages ?? [];
  const matching = messages.filter((message) =>
    (message.To ?? message.to ?? []).some((recipient) =>
      String(recipient.Address ?? recipient.address ?? recipient).toLowerCase() === address.toLowerCase(),
    ),
  );
  const details = [];
  for (const message of matching) {
    const id = message.ID ?? message.Id ?? message.id;
    if (!id) continue;
    const detail = await fetch(`${mailpitApi}/api/v1/message/${encodeURIComponent(id)}`);
    if (detail.ok) details.push(await detail.json());
  }
  return details;
}

async function waitForCode(address, digits = 6, subject = null, reference = null, excludeCodes = []) {
  for (let attempt = 0; attempt < 50; attempt += 1) {
    for (const message of await messagesFor(address)) {
      if (subject && (message.Subject ?? message.subject) !== subject) continue;
      const body = [message.Text, message.HTML, message.text, message.html, message.Snippet].filter(Boolean).join('\n');
      if (reference && !body.includes(reference)) continue;
      const labeled = body.match(new RegExp('(?:one-time\\s+)?verification code\\s*:\\s*([0-9]{' + digits + '})', 'i'));
      const match = labeled ?? body.match(new RegExp('\\b([0-9]{' + digits + '})\\b'));
      if (match && !excludeCodes.includes(match[1])) return match[1];
    }
    await sleep(400);
  }
  throw new Error(`No ${digits}-digit verification code arrived for ${address}.`);
}

function base32Decode(value) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const character of value.toUpperCase().replace(/=+$/, '')) {
    const index = alphabet.indexOf(character);
    assert.notEqual(index, -1, 'MFA secret must be valid Base32.');
    bits += index.toString(2).padStart(5, '0');
  }
  let output = '';
  for (let index = 0; index + 8 <= bits.length; index += 8) {
    output += String.fromCharCode(Number.parseInt(bits.slice(index, index + 8), 2));
  }
  return Buffer.from(output, 'binary');
}

function totp(secret, timestamp = Date.now()) {
  const counter = BigInt(Math.floor(timestamp / 30000));
  const message = Buffer.alloc(8);
  message.writeBigUInt64BE(counter);
  const digest = crypto.createHmac('sha1', base32Decode(secret)).update(message).digest();
  const offset = digest[digest.length - 1] & 0x0f;
  const binary = digest.readUInt32BE(offset) & 0x7fffffff;
  return String(binary % 1_000_000).padStart(6, '0');
}

const realDocumentRoot = fs.realpathSync(documentRoot);
const fingerprint = crypto.createHash('sha256').update(realDocumentRoot).digest('hex').slice(0, 24);
const privateConfig = path.join(home, '.talyvane', 'talyvane', fingerprint, 'config');
const setupKeyPath = path.join(privateConfig, 'INSTALLER-ACCESS-KEY.txt');
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ ignoreHTTPSErrors: true });
const page = await context.newPage();

try {
  await page.goto(baseUrl, { waitUntil: 'networkidle' });
  await page.waitForURL('**/install');
  assert.match(await page.title(), /Secure installation/i, 'Native package must extract privately and route to its own browser installer.');
  assert.ok(fs.existsSync(setupKeyPath), 'The one-time setup key must be created outside the public root.');
  assert.ok(path.relative(realDocumentRoot, privateConfig).startsWith('..'), 'Installer secrets must remain outside the public root.');
  assert.equal((fs.statSync(setupKeyPath).mode & 0o777).toString(8), '600', 'Setup key must have owner-only permissions.');
  const setupKey = fs.readFileSync(setupKeyPath, 'utf8').trim();
  assert.match(setupKey, /^[A-Za-z0-9_-]{43}$/, 'Setup key must contain 256 bits of entropy.');
  assert.equal((await page.locator('body').innerText()).includes(setupKey), false, 'Setup key must never be rendered into the browser.');
  const requiredChecks = await page.locator('.check').evaluateAll((items) =>
    items.filter((item) => item.querySelector('strong')?.innerText === 'Required').map((item) => item.innerText),
  );
  assert.deepEqual(requiredChecks, [], `Native installer preflight must be green: ${requiredChecks.join('; ')}`);
  assert.equal(await page.getByRole('button', { name: /Test services and send verification codes/i }).isDisabled(), false,
    'The installer submit button must be enabled after preflight.');

  const fields = {
    setup_key: setupKey,
    app_name: 'Talyvane Native E2E',
    app_url: baseUrl,
    db_host: '127.0.0.1',
    db_port: '3306',
    db_name: process.env.TALYVANE_NATIVE_E2E_DB_NAME,
    db_user: process.env.TALYVANE_NATIVE_E2E_DB_USER,
    db_password: process.env.TALYVANE_NATIVE_E2E_DB_PASSWORD,
    mail_host: '127.0.0.1',
    mail_port: '1025',
    mail_encryption: 'tls',
    mail_username: 'native-e2e',
    mail_password: 'native-e2e-password',
    mail_from_email: 'no-reply@talyvane-native-e2e.example',
    mail_from_name: 'Talyvane Native E2E',
    admin_email: adminEmail,
    recovery_email: recoveryEmail,
  };
  for (const [name, value] of Object.entries(fields)) {
    const field = page.locator(`[name="${name}"]`);
    if (name === 'mail_encryption') await field.selectOption(String(value));
    else await field.fill(String(value));
  }
  await page.locator('[name="installation_confirmed"]').check();
  const setupResponsePromise = page.waitForResponse((response) =>
    response.request().method() === 'POST' && new URL(response.url()).pathname === '/install',
  );
  await page.getByRole('button', { name: /Test services and send verification codes/i }).click();
  const setupResponse = await setupResponsePromise;
  await page.waitForLoadState('networkidle');
  if (!page.url().endsWith('/install/verify')) {
    const alert = await page.locator('[role="alert"]').allInnerTexts();
    const pageText = await page.locator('body').innerText();
    throw new Error([
      'Native installer did not advance to dual-email verification.',
      `HTTP status: ${setupResponse.status()}`,
      `Current URL: ${page.url()}`,
      `Visible errors: ${alert.join(' | ')}`,
      `Page text: ${pageText}`,
    ].join('\n'));
  }

  const [primaryCode, recoveryCode] = await Promise.all([waitForCode(adminEmail), waitForCode(recoveryEmail)]);
  assert.notEqual(primaryCode, recoveryCode, 'The two independent mailboxes must receive distinct codes.');
  const invalidCode = ['000000', '000001', '000002'].find((candidate) => candidate !== primaryCode && candidate !== recoveryCode);
  await page.locator('[name="primary_code"]').fill(invalidCode);
  await page.locator('[name="recovery_code"]').fill(invalidCode);
  await page.getByRole('button', { name: /Verify and activate Super Admin/i }).click();
  await page.waitForSelector('[role="alert"]');
  const invalidCodeMessage = await page.locator('[role="alert"]').innerText();
  assert.match(invalidCodeMessage, /Both verification codes must be correct and current/i,
    'Invalid codes receive the generic dual-verification failure message.');
  assert.equal(new URL(page.url()).pathname, '/install/verify',
    'Invalid codes must leave the installer on the verification step without activating the administrator.');
  assert.ok(!invalidCodeMessage.includes(adminEmail) && !invalidCodeMessage.includes(recoveryEmail),
    'Invalid-code feedback must not disclose either verification address.');

  await page.locator('[name="primary_code"]').fill(primaryCode);
  await page.locator('[name="recovery_code"]').fill(recoveryCode);
  await Promise.all([
    page.waitForURL('**/install/success'),
    page.getByRole('button', { name: /Verify and activate Super Admin/i }).click(),
  ]);
  assert.match(await page.locator('body').innerText(), /Your platform is ready/i);
  const credentialBlocks = await page.locator('.secret').evaluateAll((blocks) =>
    blocks.map((block) => ({
      label: block.querySelector('label')?.textContent?.trim() ?? '',
      value: block.querySelector('code')?.textContent?.trim() ?? '',
    })),
  );
  const initialPassword = credentialBlocks.find((item) => item.label.includes('Initial Super Admin password'))?.value ?? '';
  const offlineRecoveryKey = credentialBlocks.find((item) => item.label.includes('Offline Super Admin recovery key'))?.value ?? '';
  assert.ok(initialPassword.length >= 32 && offlineRecoveryKey.length === 43, `Credential handoff shape mismatch (password length ${initialPassword.length}, recovery-key length ${offlineRecoveryKey.length}, labels ${JSON.stringify(credentialBlocks.map((item) => item.label))}).`);
  assert.equal(await page.locator('body').innerText().then((text) => text.includes('cPanel Terminal')), false, 'Installation must not require terminal access.');
  assert.equal((await page.evaluate(() => document.querySelector('meta[name="robots"]')?.content)), 'noindex,nofollow');
  assert.match(await page.evaluate(() => document.querySelector('meta[charset]')?.outerHTML ?? ''), /charset/i);
  assert.ok((await page.evaluate(() => document.cookie)).length === 0, 'Session cookie must be HttpOnly.');
  assert.equal(fs.existsSync(setupKeyPath), false, 'Setup key must be consumed after activation.');
  assert.ok(fs.existsSync(path.join(privateConfig, 'INSTALLATION-LOCK.json')), 'Permanent installer lock must exist.');
  assert.equal(fs.existsSync(path.join(realDocumentRoot, '.talyvane-native-payload.zip')), false, 'Temporary payload must be removed from the public root.');
  const replay = await context.request.get(`${baseUrl}/install/success`);
  assert.equal(replay.status(), 410, 'One-time credentials must not be retrievable twice.');

  const sitemapResponse = await context.request.get(`${baseUrl}/sitemap.xml`);
  assert.equal(sitemapResponse.status(), 200, 'The public sitemap is available after installation.');
  const sitemapXml = await sitemapResponse.text();
  assert.match(sitemapXml, /https:\/\/localhost:8443\//, 'Sitemap URLs use the configured canonical origin.');
  assert.match(sitemapXml, /https:\/\/localhost:8443\/contact/, 'The public contact page is included in the sitemap.');
  assert.match(sitemapXml, /https:\/\/localhost:8443\/faqs/, 'The public FAQ page is included in the sitemap.');
  assert.doesNotMatch(sitemapXml, /\/model-agency\/apply/, 'Noindex model application intake is excluded from the sitemap.');
  await page.goto(`${baseUrl}/contact`, { waitUntil: 'networkidle' });
  assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), `${baseUrl}/contact`,
    'The public contact page declares the same canonical URL that appears in the sitemap.');
  await page.goto(`${baseUrl}/model-agency/apply`, { waitUntil: 'networkidle' });
  assert.equal(await page.locator('meta[name="robots"]').getAttribute('content'), 'noindex,nofollow',
    'The model application intake remains explicitly non-indexable.');

  await page.goto(`${baseUrl}/admin/first-login/recover`, { waitUntil: 'networkidle' });
  await page.locator('[name="email"]').fill('unknown@talyvane-native-e2e.example');
  await page.locator('[name="recovery_email"]').fill('not-registered@talyvane-native-e2e.example');
  await page.getByRole('button', { name: /Send verification codes/i }).click();
  await page.waitForURL('**/admin/first-login/recover/verify');
  assert.match(await page.locator('body').innerText(), /If both addresses match the designated Super Admin record, verification codes have been sent to both/i,
    'Initial password recovery uses the same generic response for ineligible accounts.');
  await page.getByRole('link', { name: /Start again and request new codes/i }).click();
  await page.waitForURL('**/admin/first-login/recover');
  await page.locator('[name="email"]').fill(adminEmail);
  await page.locator('[name="recovery_email"]').fill(recoveryEmail);
  await page.getByRole('button', { name: /Send verification codes/i }).click();
  await page.waitForURL('**/admin/first-login/recover/verify');
  const [initialPrimaryCode, initialRecoveryCode] = await Promise.all([
    waitForCode(adminEmail, 6, 'Your Talyvane verification code', null, [primaryCode]),
    waitForCode(recoveryEmail, 6, 'Your Talyvane verification code', null, [recoveryCode]),
  ]);
  const recoveredPassword = 'Native-E2E-Recovered-Initial-Password-2026!';
  await page.locator('[name="primary_code"]').fill(initialPrimaryCode);
  await page.locator('[name="recovery_code"]').fill(initialRecoveryCode);
  await page.locator('[name="password"]').fill(recoveredPassword);
  await page.locator('[name="confirm_password"]').fill(recoveredPassword);
  await Promise.all([
    page.waitForURL((url) => url.pathname === '/admin/login' && url.searchParams.get('recovered') === '1'),
    page.getByRole('button', { name: /Recover initial password/i }).click(),
  ]);
  await page.locator('[name="email"]').fill(adminEmail);
  await page.locator('[name="password"]').fill(recoveredPassword);
  await page.getByRole('button', { name: /Continue securely/i }).click();
  await page.waitForURL('**/admin/mfa/setup');
  const secret = (await page.locator('.code').innerText()).trim();
  assert.match(secret, /^[A-Z2-7]{32}$/);
  await page.locator('[name="code"]').fill(totp(secret));
  await page.getByRole('button', { name: /Enable two-factor authentication/i }).click();
  await page.waitForURL('**/admin/recovery-codes');
  assert.equal(await page.locator('.codes code').count(), 10, 'MFA recovery codes must be handed off once.');
  await page.getByRole('link', { name: /Continue to control room/i }).click();
  await page.waitForURL('**/admin');
  assert.match(await page.locator('body').innerText(), /Control room/i);
  await page.getByRole('link', { name: /Manage public FAQs/i }).click();
  await page.waitForURL('**/admin/faqs');
  await page.getByRole('link', { name: /Create FAQ/i }).click();
  await page.waitForURL('**/admin/faqs/new');
  await page.locator('[name="question"]').fill('How are enquiries reviewed?');
  await page.locator('[name="answer"]').fill('A designated authorised team member reviews each enquiry.');
  await page.locator('[name="locale"]').fill('en');
  await page.locator('[name="category_key"]').fill('general');
  await page.locator('[name="sort_order"]').fill('10');
  await page.locator('[name="reason"]').fill('Create the first reviewed public FAQ');
  await page.getByRole('button', { name: /Save draft/i }).click();
  await page.waitForURL(/\/admin\/faqs\/[0-9a-f-]+$/i);
  await page.locator('#publish-reason').fill('Approve initial FAQ publication');
  await page.getByRole('button', { name: /Publish version 1/i }).click();
  await page.waitForLoadState('networkidle');
  await page.goto(baseUrl + '/faqs', { waitUntil: 'networkidle' });
  assert.match(await page.locator('body').innerText(), /How are enquiries reviewed\?[\s\S]*A designated authorised team member reviews each enquiry/i,
    'The published FAQ snapshot is rendered publicly as escaped text.');
  assert.equal(await page.locator('link[rel="canonical"]').getAttribute('href'), baseUrl + '/faqs',
    'The FAQ page declares its canonical URL.');
  await page.goto(baseUrl + '/admin/destinations', { waitUntil: 'networkidle' });
  await page.locator('#new_display_name').fill('E2E Guide City');
  await page.locator('#new_slug').fill('e2e-guide-city');
  await page.locator('#new_city_name').fill('Lagos');
  await page.locator('#new_country_code').selectOption('NG');
  await page.locator('#new_currency_code').selectOption('NGN');
  await page.locator('#new_locale').fill('en');
  await page.locator('#new_time_zone').fill('Africa/Lagos');
  await page.locator('#new_status').selectOption('draft');
  await page.getByRole('button', { name: /Create destination/i }).click();
  await page.waitForURL('**/admin/destinations?saved=1');

  await page.goto(baseUrl + '/admin/destination-guides', { waitUntil: 'networkidle' });
  await page.getByRole('link', { name: /Create guide/i }).click();
  await page.waitForURL('**/admin/destination-guides/new');
  await page.locator('[name="destination_id"]').selectOption({ label: 'E2E Guide City · draft' });
  await page.locator('[name="title"]').fill('A thoughtful guide to Lagos');
  await page.locator('[name="content"]').fill('A reviewed guide to the city, its districts and practical local context.');
  await page.locator('[name="locale"]').fill('en');
  await page.locator('[name="meta_title"]').fill('Lagos destination guide');
  await page.locator('[name="meta_description"]').fill('A practical and carefully reviewed guide to Lagos.');
  await page.locator('[name="reason"]').fill('Create the first destination guide');
  await page.getByRole('button', { name: /Save draft/i }).click();
  await page.waitForURL(/\/admin\/destination-guides\/[0-9a-f-]+$/i);
  await page.locator('#publish-reason').fill('Approve the Lagos destination guide');
  await page.getByRole('button', { name: /Publish version 1/i }).click();
  await page.waitForLoadState('networkidle');

  async function registerAndLogin(email, accountType) {
    const portalPassword = 'Native-Portal-E2E-Password-2026!';
    await page.goto(baseUrl + '/portal/register', { waitUntil: 'networkidle' });
    await page.locator('[name="account_type"]').selectOption(accountType);
    await page.locator('[name="email"]').fill(email);
    await page.locator('[name="password"]').fill(portalPassword);
    const registrationResponsePromise = page.waitForResponse((response) =>
      response.request().method() === 'POST' && new URL(response.url()).pathname === '/portal/register',
    );
    await page.getByRole('button', { name: /Create account/i }).click();
    const registrationResponse = await registrationResponsePromise;
    await page.waitForLoadState('networkidle');
    const verificationField = page.locator('form[action="/portal/verify"] [name="code"]');
    if (!(await verificationField.isVisible().catch(() => false))) {
      throw new Error([
        'Portal registration did not advance to email verification.',
        `HTTP status: ${registrationResponse.status()}`,
        `Current URL: ${page.url()}`,
        `Visible errors: ${(await page.locator('[role="alert"]').allInnerTexts()).join(' | ')}`,
        `Page text: ${await page.locator('body').innerText()}`,
      ].join('\\n'));
    }
    const verificationCode = await waitForCode(email);
    await page.locator('form[action="/portal/verify"] [name="code"]').fill(verificationCode);
    await page.getByRole('button', { name: /Verify email/i }).click();
    await page.waitForSelector('form[action="/portal/login"]');
    await page.goto(baseUrl + '/portal/login', { waitUntil: 'networkidle' });
    await page.locator('[name="email"]').fill(email);
    await page.locator('[name="password"]').fill(portalPassword);
    await page.getByRole('button', { name: /Sign in securely/i }).click();
    await page.waitForURL('**/portal');
    return portalPassword;
  }

  async function signOutPortal() {
    await page.goto(baseUrl + '/portal', { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: /Sign out securely/i }).click();
    await page.waitForURL('**/portal/login');
  }

  const clientEmail = 'client@talyvane-native-e2e.example';
  await registerAndLogin(clientEmail, 'client');
  await page.goto(baseUrl + '/portal/calendar', { waitUntil: 'networkidle' });
  assert.equal(await page.locator('h1').innerText(), 'Your booking calendar.');
  assert.match(await page.locator('body').innerText(), /There are no active or recently changed bookings/);
  const clientCalendarResponse = await context.request.get(baseUrl + '/portal/calendar.ics');
  assert.equal(clientCalendarResponse.status(), 200, 'Authenticated clients can export their private calendar.');
  assert.match(clientCalendarResponse.headers()['content-type'] ?? '', /text\/calendar/i);
  assert.match(clientCalendarResponse.headers()['cache-control'] ?? '', /private.*no-store|no-store.*private/i);
  const clientIcs = await clientCalendarResponse.text();
  assert.match(clientIcs, /BEGIN:VCALENDAR[\s\S]*END:VCALENDAR/);
  assert.ok(!clientIcs.includes(clientEmail), 'Client calendar export must not include the client email address.');

  await page.goto(baseUrl + '/portal/privacy', { waitUntil: 'networkidle' });
  await page.locator('#summary').fill('Please correct the spelling of my account details.');
  await page.getByRole('button', { name: /Request a correction/i }).click();
  await page.waitForSelector('form[action="/portal/privacy/verify"] [name="code"]');
  const correctionRequestId = await page.locator('form[action="/portal/privacy/verify"] [name="request_id"]').inputValue();
  const correctionCode = await waitForCode(clientEmail, 8, 'Your Talyvane privacy request', correctionRequestId);
  await page.locator('form[action="/portal/privacy/verify"] [name="code"]').fill(correctionCode);
  await page.getByRole('button', { name: /Verify privacy request/i }).click();
  await page.getByRole('status').getByText(/entered the restricted review queue/i).waitFor();
  assert.match(await page.locator('body').innerText(), /correction[\s\S]*in_review/i);

  await page.goto(baseUrl + '/portal/privacy', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: /Request account erasure/i }).click();
  await page.waitForSelector('form[action="/portal/privacy/verify"] [name="code"]');
  const erasureRequestId = await page.locator('form[action="/portal/privacy/verify"] [name="request_id"]').inputValue();
  const erasureCode = await waitForCode(clientEmail, 8, 'Your Talyvane privacy request', erasureRequestId);
  await page.locator('form[action="/portal/privacy/verify"] [name="code"]').fill(erasureCode);
  await page.getByRole('button', { name: /Verify privacy request/i }).click();
  const erasureStatus = page.getByRole('status');
  await erasureStatus.waitFor({ state: 'visible' });
  const erasureNotice = await erasureStatus.innerText();
  assert.match(erasureNotice, /Erasure is not automatic/i, 'Verified erasure requests must explicitly remain subject to human review.');
  assert.match(await page.locator('body').innerText(), /erasure[\s\S]*in_review/i);
  await page.goto(baseUrl + '/portal/calendar', { waitUntil: 'networkidle' });
  assert.equal(await page.locator('h1').innerText(), 'Your booking calendar.',
    'Verified erasure requests must not disable or erase the account before human review.');

  await page.goto(baseUrl + '/portal/companion/calendar', { waitUntil: 'networkidle' });
  assert.equal(new URL(page.url()).pathname, '/portal/login', 'Client sessions cannot open the companion calendar.');
  await signOutPortal();

  const companionEmail = 'companion@talyvane-native-e2e.example';
  await registerAndLogin(companionEmail, 'companion');
  await page.goto(baseUrl + '/portal/companion/calendar', { waitUntil: 'networkidle' });
  assert.equal(await page.locator('h1').innerText(), 'Your schedule.');
  assert.match(await page.locator('body').innerText(), /There are no active or recently changed bookings/);
  const companionCalendarResponse = await context.request.get(baseUrl + '/portal/companion/calendar.ics');
  assert.equal(companionCalendarResponse.status(), 200, 'Authenticated companions can export their private calendar.');
  assert.match(companionCalendarResponse.headers()['content-type'] ?? '', /text\/calendar/i);
  assert.match(companionCalendarResponse.headers()['cache-control'] ?? '', /private.*no-store|no-store.*private/i);
  const companionIcs = await companionCalendarResponse.text();
  assert.match(companionIcs, /BEGIN:VCALENDAR[\s\S]*END:VCALENDAR/);
  assert.ok(!companionIcs.includes(clientEmail) && !companionIcs.includes(companionEmail),
    'Companion calendar export must not expose either participant email address.');
  await page.goto(baseUrl + '/portal/calendar', { waitUntil: 'networkidle' });
  assert.equal(new URL(page.url()).pathname, '/portal/login', 'Companion sessions cannot open the client calendar.');

  console.log('PASS: Native PHP one-ZIP extraction, private key, HTTPS installer, live MySQL migrations, authenticated SMTP, dual-email verification, browser-only credential handoff, lock/cleanup, initial Super Admin dual-email password recovery, forced MFA enrollment; client and companion registration, email verification, login, role-isolated private calendar pages and no-store iCalendar exports.');
} finally {
  await context.close();
  await browser.close();
}
