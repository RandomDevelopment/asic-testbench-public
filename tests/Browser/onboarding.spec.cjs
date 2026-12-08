const { test, expect } = require('@playwright/test');

test.use({ timezoneId: 'Asia/Kolkata' });

test('the site timezone picker searches offline and saves a selection across browser sessions', async ({ page, browser }) => {
  const continueSetup = () => page.getByRole('button', { name: 'Continue', exact: true }).click();
  await page.goto('/bench');
  await expect(page).toHaveURL(/\/onboarding$/);
  const restarted = await browser.newContext({ baseURL: new URL(page.url()).origin });
  const freshPage = await restarted.newPage();
  try {
    await expect(page.getByRole('heading', { name: 'First-run setup' })).toBeVisible();
    await expect(page.getByRole('definition').filter({ hasText: 'http://192.0.2.143/' })).toBeVisible();
    const setupQr = page.getByRole('img', { name: 'QR code for appliance web address http://192.0.2.143/' });
    await expect(setupQr).toBeVisible();
    await expect(setupQr).toHaveAttribute('src', /^data:image\/svg\+xml;base64,/);
    expect(await setupQr.evaluate((img) => img.complete && img.naturalWidth > 0 && img.getBoundingClientRect().width >= 150)).toBe(true);
    await expect(page.getByText(/Open access gives anyone/)).toBeVisible();
    await page.getByRole('radio', { name: 'Keep access open' }).check();
    await continueSetup();
    await expect(page.getByRole('heading', { name: 'Site and timezone' })).toBeVisible();
    const timezone = page.getByRole('combobox', { name: 'Site timezone' });
    if (await page.getByLabel('Existing site').count()) {
      await page.getByLabel('Existing site').selectOption('');
    }
    await expect(timezone).toHaveValue('Asia/Kolkata');
    const siteName = page.getByLabel('Site name');
    await siteName.fill('Onboarding bench');
    await siteName.press('Tab');
    await expect(timezone).toBeFocused();
    await timezone.pressSequentially('bad-timezone');
    await expect(page.getByText('No matching timezones.')).toBeVisible();
    await timezone.press('Tab');
    await continueSetup();
    await expect(timezone).toHaveAttribute('aria-invalid', 'true');

    await freshPage.addInitScript(() => {
      Intl.DateTimeFormat.prototype.resolvedOptions = () => ({ timeZone: 'Invalid/Timezone' });
    });
    let loadLivewire;
    const livewireReady = new Promise(resolve => { loadLivewire = resolve; });
    await freshPage.route('**/livewire*/livewire*.js*', async route => {
      await livewireReady;
      await route.continue();
    }, { times: 1 });
    const freshTimezone = freshPage.getByRole('combobox', { name: 'Site timezone' });
    try {
      await freshPage.goto('/bench', { waitUntil: 'commit' });
      await expect(freshTimezone).toHaveJSProperty('tagName', 'SELECT');
      await freshTimezone.selectOption('America/Chicago');
      await freshTimezone.focus();
    } finally {
      loadLivewire();
    }
    await expect(freshTimezone).toHaveJSProperty('tagName', 'INPUT');
    await expect(freshTimezone).toHaveValue('America/Chicago');
    await expect(freshTimezone).toBeFocused();
    const existingSite = freshPage.getByLabel('Existing site');
    if (await existingSite.count()) {
      await existingSite.selectOption('');
      await expect(freshTimezone).toHaveValue('UTC');
    }

    const options = page.getByRole('listbox', { name: 'Matching timezones' });
    const chicago = options.getByRole('option', { name: /America\/Chicago/ });
    await page.context().setOffline(true);
    for (const query of ['chicago', 'central', 'America/Ch']) {
      await timezone.fill(query);
      await expect(chicago).toBeVisible();
      await expect(options.getByRole('option', { name: /Asia\/Tokyo/ })).toHaveCount(0);
    }
    await timezone.press('Escape');
    await expect(timezone).toHaveValue('Asia/Kolkata');
    await expect(timezone).toHaveAttribute('aria-expanded', 'false');
    await timezone.fill('utc');
    await options.getByRole('option', { name: /^UTC\b/ }).click();
    await expect(timezone).toHaveValue('UTC');
    await timezone.fill('America/Ch');
    await timezone.press('ArrowDown');
    await timezone.press('ArrowDown');
    await timezone.press('ArrowUp');
    await expect(chicago).toHaveAttribute('aria-selected', 'true');
    await timezone.press('Enter');
    await expect(timezone).toHaveValue('America/Chicago');
    await expect(timezone).toBeFocused();
    await page.context().setOffline(false);
    const savedSite = page.waitForRequest(request => request.method() === 'POST' && new URL(request.url()).pathname === '/onboarding/site');
    await continueSetup();
    expect(new URLSearchParams((await savedSite).postData()).get('timezone')).toBe('America/Chicago');
    await freshPage.reload();
    await expect(freshPage.getByRole('heading', { name: 'Miner network' })).toBeVisible();
  } finally {
    try {
      await freshPage.goto('/onboarding');
      const restart = freshPage.getByText('Restart setup', { exact: true });
      if (await restart.count()) {
        await restart.click();
        await freshPage.getByRole('button', { name: 'Discard setup and restart' }).click();
      }
      await expect(freshPage.getByRole('heading', { name: 'Access and administrator' })).toBeVisible();
    } finally {
      await restarted.close();
    }
  }
});

test('protected first-run setup validates and locks after launch', async ({ page }) => {
  const continueSetup = () => page.getByRole('button', { name: 'Continue', exact: true }).click();
  await page.goto('/bench');
  await page.getByRole('radio', { name: 'Require a password' }).check();
  await page.getByLabel('Administrator email').fill('browser@example.invalid');
  await page.getByLabel('Password, at least 16 characters', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByLabel('Confirm password', { exact: true }).fill('wrong-password-for-confirmation');
  await continueSetup();
  await expect(page.getByText('The password field confirmation does not match.').first()).toBeVisible();
  await page.getByLabel('Password, at least 16 characters', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByLabel('Confirm password', { exact: true }).fill('synthetic-browser-password-42');
  await continueSetup();
  await expect(page).toHaveURL(/\/login$/);
  await page.context().clearCookies();
  await page.goto('/bench');
  await expect(page).toHaveURL(/\/login$/);
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();

  await expect(page.getByRole('heading', { name: 'Site and timezone' })).toBeVisible();
  if (await page.getByLabel('Existing site').count()) {
    await page.getByLabel('Existing site').selectOption('');
  }
  await page.getByLabel('Site name').fill('Onboarding bench');
  const timezone = page.getByRole('combobox', { name: 'Site timezone' });
  await expect(timezone).toHaveValue('Asia/Kolkata');
  await continueSetup();

  await expect(page.getByRole('heading', { name: 'Miner network' })).toBeVisible();
  await page.getByRole('link', { name: 'Back', exact: true }).click();
  await expect(page.getByLabel('Site name')).toHaveValue('Onboarding bench');
  await expect(page.getByRole('combobox', { name: 'Site timezone' })).toHaveValue('Asia/Kolkata');
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Miner network' })).toBeVisible();
  await page.getByLabel('Miner address or range').fill('192.0.2.7-192.0.2.3');
  await page.getByRole('checkbox', { name: /reviewed this miner network/ }).check();
  await continueSetup();
  await expect(page.getByText(/end address must be greater/).first()).toBeVisible();
  await page.getByLabel('Miner address or range').clear();
  await continueSetup();

  await expect(page.getByRole('heading', { name: 'Bench slots' })).toBeVisible();
  await page.getByLabel('Slot names').fill('Position 1\nPosition 2');
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Default profile and firmware' })).toBeVisible();
  const printer = { name: 'LAN printer', model: 'IPP model', uri: 'ipp://192.0.2.10:631/ipp/print' };
  let finishFirstScan;
  const scanning = new Promise(resolve => { finishFirstScan = resolve; });
  const scans = [
    { printers: [], error: null },
    { printers: [], error: 'Could not list local CUPS queues.' },
    { printers: [{ ...printer, proof: 'initial-proof' }], error: null },
    { printers: [{ ...printer, proof: 'refreshed-proof' }], error: null },
    { printers: [], error: null },
    { printers: [printer], error: null },
  ];
  await page.route('**/onboarding/printer/discover', async route => {
    await scanning;
    await route.fulfill({ json: scans.shift() });
  });
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Printer' })).toBeVisible();
  await expect(page.getByText('Scanning for printers…')).toBeVisible();
  finishFirstScan();
  await expect(page.getByText('No printers found.')).toBeVisible();
  await page.getByText('Enter a printer manually', { exact: true }).click();
  await page.getByLabel('New printer name').fill('Manual printer');
  await page.getByLabel('Printer URI').fill('ipp://192.0.2.11:631/ipp/print');
  await page.getByRole('button', { name: 'Rescan' }).click();
  await expect(page.getByText('Scan failed. Could not list local CUPS queues.')).toBeVisible();
  await expect(page.getByLabel('Printer URI')).toHaveValue('ipp://192.0.2.11:631/ipp/print');
  await page.getByRole('button', { name: 'Rescan' }).click();
  const discovered = page.getByLabel('Discovered printers');
  await expect(discovered.locator('option').last()).toHaveText(`${printer.name} · ${printer.model} · ${printer.uri}`);
  await discovered.selectOption('0');
  await expect(page.getByLabel('New printer name')).toHaveValue(printer.name);
  await expect(page.getByLabel('Printer URI')).toHaveValue(printer.uri);
  const authorize = page.getByRole('checkbox', { name: /authorize operator print requests/ });
  await expect(authorize).not.toBeChecked();
  await authorize.check();
  await page.getByLabel('New printer name').fill('Renamed printer');
  await page.getByRole('button', { name: 'Rescan' }).click();
  await expect(page.locator('input[name="discovery_proof"]')).toHaveValue('refreshed-proof');
  await expect(page.getByLabel('New printer name')).toHaveValue('Renamed printer');
  await expect(authorize).toBeChecked();
  await page.getByRole('button', { name: 'Rescan' }).click();
  await expect(discovered.locator('option:checked')).toHaveText(/Renamed printer .* Selected earlier/);
  await expect(authorize).toBeChecked();
  await discovered.selectOption('');
  await expect(page.getByLabel('Printer URI')).toHaveValue('');
  await expect(page.getByLabel('New printer name')).toHaveValue('');
  await expect(authorize).not.toBeChecked();
  await page.getByRole('button', { name: 'Rescan' }).click();
  await expect(discovered.locator('option').last()).toHaveText(`${printer.name} · ${printer.model} · ${printer.uri}`);
  await discovered.selectOption('0');
  await authorize.check();
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Update policy' })).toBeVisible();
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Review and launch' })).toBeVisible();
  await expect(page.getByRole('region', { name: 'Printer', exact: true })).toContainText(printer.name);
  await expect(page.getByRole('progressbar', { name: 'Setup progress' })).toHaveAttribute('value', '8');
  await expect(page.getByRole('list', { name: 'New slots' }).getByRole('listitem')).toHaveText(['Position 1', 'Position 2']);
  await expect(page.getByRole('region', { name: 'Site', exact: true }).locator('dd')).toHaveText(['Onboarding bench', 'Asia/Kolkata']);
  await Promise.all([
    ['Access', 'access'],
    ['Site', 'site'],
    ['Miner network', 'network'],
    ['Slots', 'slots'],
    ['Profile and firmware', 'profile'],
    ['Printer', 'printer'],
    ['Updates', 'updates'],
  ].map(([section, step]) => expect(page.getByRole('link', { name: `Edit ${section}`, exact: true }))
    .toHaveAttribute('href', new URL(`/onboarding?step=${step}&return=review`, page.url()).href)));
  await page.getByRole('link', { name: 'Edit Access', exact: true }).click();
  await expect(page.getByText(/Password protection is active/)).toBeVisible();
  await page.getByRole('link', { name: 'Return to review' }).click();
  await page.getByRole('link', { name: 'Edit Site', exact: true }).click();
  await expect(page.getByRole('combobox', { name: 'Site timezone' })).toHaveValue('Asia/Kolkata');
  await page.getByLabel('Site name').fill('Reviewed bench');
  await continueSetup();
  await expect(page.getByRole('heading', { name: 'Review and launch' })).toBeVisible();
  await expect(page.getByRole('region', { name: 'Site', exact: true }).locator('dd')).toHaveText(['Reviewed bench', 'Asia/Kolkata']);
  await page.getByRole('checkbox', { name: 'I have reviewed these settings.' }).check();
  await page.getByRole('button', { name: 'Launch bench' }).click();
  await expect(page).toHaveURL(/\/bench$/);
  await expect(page.getByRole('heading', { name: 'Bench', exact: true })).toBeVisible();
  await expect(page.getByText('No runs recorded.')).toBeVisible();
  await expect(page.getByLabel('Physical bench slot').locator('option')).toHaveText(['Select a slot', 'Position 1', 'Position 2']);
  await expect(page.getByLabel('Duration in minutes')).toHaveValue('30');
  await expect(page.getByRole('button', { name: 'Start', exact: true })).toBeDisabled();
  await expect(page.getByText(/Open access gives anyone/)).toHaveCount(0);
  expect((await page.request.get('/onboarding')).status()).toBe(404);
});
