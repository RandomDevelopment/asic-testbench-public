const { test, expect } = require('@playwright/test');

for (const width of [1280, 375]) {
  test(`operator shell renders and navigation works at ${width}px`, async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
    await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await expect(page).toHaveURL(/\/bench$/);
    expect((await page.request.post('/logout')).status()).toBe(419);
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/bench');
    await expect(page.getByRole('heading', { name: 'Bench', exact: true })).toBeVisible();
    await expect(page.getByText('No slots configured')).toBeVisible();
    const refresh = page.waitForResponse(response => response.request().headers()['x-livewire'] !== undefined && response.request().method() === 'POST');
    await expect(page.getByRole('region', { name: 'Workflow leases', exact: true })).toContainText('No workflow leases recorded.');
    expect((await refresh).status()).toBe(200);
    await expect(page).toHaveTitle('Bench | ASIC Testbench');
    if (width === 375) await page.screenshot({ path: '/artifacts/browser/bench-mobile.png', fullPage: true });
    for (const label of ['Inventory', 'Workflows', 'Profiles', 'Reports', 'Printers', 'Appliance status', 'Administration']) {
      await page.getByRole('link', { name: label, exact: true }).click();
      if (label === 'Profiles') {
        await expect(page.getByRole('heading', { name: 'Profiles', exact: true })).toBeVisible();
      } else if (label === 'Inventory') {
        await expect(page.getByRole('heading', { name: 'Inventory', exact: true })).toBeVisible();
      } else if (label === 'Workflows') {
        await expect(page.getByRole('heading', { name: 'Workflows', exact: true })).toBeVisible();
      } else {
        await expect(page.getByText('Not configured', { exact: true })).toBeVisible();
      }
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByRole('button', { name: 'Log out', exact: true }).click();
    await expect(page).toHaveURL(/\/login$/);
    await page.goto('/bench');
    await expect(page).toHaveURL(/\/login$/);
    expect(errors).toEqual([]);
  });
}

test('administrator can publish and clone an independent profile version', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();
  await page.goto('/profiles');
  await page.getByRole('button', { name: 'Install defaults', exact: true }).click();
  await expect(page.locator('#profile-version')).toContainText('MegaMiner version 1');
  await page.getByLabel('Profile version', { exact: true }).selectOption({ label: 'MegaMiner version 1' });
  await page.getByRole('button', { name: 'View version', exact: true }).click();
  await expect(page.getByLabel('Non-secret configuration JSON')).toHaveValue(/duration_seconds/);
  const configuration = JSON.parse(await page.getByLabel('Non-secret configuration JSON').inputValue());
  configuration.worker_template = 'synthetic-{{miner}}';
  await page.getByLabel('Non-secret configuration JSON').fill(JSON.stringify(configuration));
  await page.getByRole('button', { name: 'Save new version', exact: true }).click();
  await expect(page.locator('#profile-version')).toContainText('MegaMiner version 2');
  await expect(page.getByRole('status').filter({ hasText: 'A new immutable version was saved.' })).toBeVisible();
  await expect(page.locator('#profile-version option:checked')).toHaveText('MegaMiner version 2');
  const invalid = { ...configuration, worker_template: 'unsafe\n' };
  await page.getByLabel('Non-secret configuration JSON').fill(JSON.stringify(invalid));
  await page.getByRole('button', { name: 'Save new version', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('Use only letters');
  await page.getByLabel('Non-secret configuration JSON').fill(JSON.stringify(configuration));
  await page.getByLabel('Clone name', { exact: true }).fill('Synthetic browser clone');
  await page.getByRole('button', { name: 'Clone profile', exact: true }).click();
  await expect(page.locator('#profile-version')).toContainText('Synthetic browser clone version 1');
  await expect(page.locator('#profile-version option:checked')).toHaveText('Synthetic browser clone version 1');
  configuration.worker_template = 'clone-only-{{miner}}';
  await page.getByLabel('Non-secret configuration JSON').fill(JSON.stringify(configuration));
  await page.getByRole('button', { name: 'Save new version', exact: true }).click();
  await expect(page.locator('#profile-version option:checked')).toHaveText('Synthetic browser clone version 2');
  await page.screenshot({ path: '/artifacts/browser/profile-clone.png', fullPage: true });
  await page.getByLabel('Profile version', { exact: true }).selectOption({ label: 'MegaMiner version 2' });
  await page.getByRole('button', { name: 'View version', exact: true }).click();
  await expect(page.getByLabel('Non-secret configuration JSON')).toHaveValue(/synthetic-\{\{miner\}\}/);
  await expect(page.getByLabel('Non-secret configuration JSON')).not.toHaveValue(/clone-only/);
});

test('operator can validate, cancel, and reopen a persisted replay discovery', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();
  await page.getByLabel('Discovery address or CIDR range').fill('0.0.0.0/0');
  await page.getByRole('button', { name: 'Start read-only discovery', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('at most');
  await page.getByLabel('Discovery address or CIDR range').fill('192.0.2.0/30');
  await page.getByRole('button', { name: 'Start read-only discovery', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Discovery pending' })).toBeVisible();
  await page.getByRole('button', { name: 'Cancel discovery', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Discovery cancelled' })).toBeVisible();
  await page.reload();
  await page.getByLabel('Recent discovery run').selectOption({ index: 1 });
  await page.getByRole('button', { name: 'View discovery', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Discovery cancelled' })).toBeVisible();
});

test('operator can match replay miners and append attributed chassis corrections', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();
  await page.goto('/inventory');
  const first = await page.locator('#identity-candidate option').filter({ hasText: '192.0.2.1' }).getAttribute('value');
  await page.getByLabel('Discovery candidate').selectOption(first);
  await page.getByRole('button', { name: 'Review identity', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Identity new.' })).toBeVisible();
  const firmware = page.getByRole('region', { name: 'Intake firmware evidence', exact: true });
  await expect(firmware).toContainText('unknown');
  await expect(firmware).toContainText('Detection does not authorize firmware changes.');
  await firmware.getByText('Firmware evidence details', { exact: true }).click();
  await expect(firmware).toContainText('discovery-candidates/');
  const second = await page.locator('#identity-candidate option').filter({ hasText: '192.0.2.2' }).getAttribute('value');
  await page.getByLabel('Discovery candidate').selectOption(second);
  await page.getByRole('button', { name: 'Review identity', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Identity matched.' })).toBeVisible();
  await page.getByLabel('Miner to inspect').selectOption({ index: 1 });
  await page.getByRole('button', { name: 'Load chassis facts', exact: true }).click();
  await page.getByLabel('Sticker rating in TH/s', { exact: true }).fill('188');
  await page.getByLabel('Owner or customer', { exact: true }).fill('Synthetic browser owner');
  await page.getByLabel('Evidence and correction reason', { exact: true }).fill('Synthetic label inspection.');
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: 'Record chassis facts', exact: true }).click();
  await expect(page.getByText('Sticker rating in TH/s: 188', { exact: true })).toBeVisible();
  await page.getByLabel('Sticker rating in TH/s', { exact: true }).fill('200');
  await page.getByLabel('Evidence and correction reason', { exact: true }).fill('Synthetic correction after a clearer label inspection.');
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: 'Record chassis facts', exact: true }).click();
  await expect(page.getByText('Sticker rating in TH/s: 200', { exact: true })).toBeVisible();
  await expect(page.getByText('Sticker rating in TH/s: 188', { exact: true })).toBeVisible();
  await expect(page.getByText('Historical chassis facts', { exact: true })).toBeVisible();
  await page.setViewportSize({ width: 375, height: 800 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: '/artifacts/browser/inventory-mobile.png', fullPage: true });
});
