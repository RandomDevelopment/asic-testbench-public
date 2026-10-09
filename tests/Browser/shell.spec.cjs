const { test, expect } = require('@playwright/test');

test('operator shell renders and navigation works on desktop and narrow screens', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();
  await expect(page).toHaveURL(/\/bench$/);
  expect((await page.request.post('/logout')).status()).toBe(419);
  for (const width of [1280, 375]) {
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/bench');
    await expect(page.getByRole('heading', { name: 'Bench', exact: true })).toBeVisible();
    await expect(page.getByText('No slots configured')).toBeVisible();
    const refresh = page.waitForResponse(response => response.request().headers()['x-livewire'] !== undefined && response.request().method() === 'POST');
    await page.evaluate(() => window.Livewire.all()[0].$wire.$refresh());
    expect((await refresh).status()).toBe(200);
    await expect(page).toHaveTitle('Bench | ASIC Testbench');
    if (width === 375) await page.screenshot({ path: '/artifacts/browser/bench-mobile.png', fullPage: true });
    for (const label of ['Inventory', 'Workflows', 'Profiles', 'Reports', 'Printers', 'Appliance status', 'Administration']) {
      await page.getByRole('link', { name: label, exact: true }).click();
      await expect(page.getByText('Not configured', { exact: true })).toBeVisible();
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  }
  await page.getByRole('button', { name: 'Log out', exact: true }).click();
  await expect(page).toHaveURL(/\/login$/);
  await page.goto('/bench');
  await expect(page).toHaveURL(/\/login$/);
  expect(errors).toEqual([]);
});
