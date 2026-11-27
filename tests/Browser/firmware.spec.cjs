const { test, expect } = require('@playwright/test');
const { createHash } = require('node:crypto');

test('administrator admits, selects and revokes a private synthetic artifact', async ({ page }) => {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.goto('/login');
  await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
  await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
  await page.getByRole('button', { name: 'Log in', exact: true }).click();
  await page.getByRole('link', { name: 'Settings', exact: true }).click();
  await page.getByRole('link', { name: 'Profiles', exact: true }).click();
  await page.getByRole('button', { name: 'Install defaults', exact: true }).click();
  await expect(page.locator('#profile-version')).toContainText('Generic/custom version 1');
  await page.getByRole('link', { name: 'Settings', exact: true }).click();
  await page.getByRole('link', { name: 'Firmware catalog', exact: true }).click();
  await page.setViewportSize({ width: 375, height: 800 });
  const bytes = Buffer.from('Harmless synthetic browser fixture.\n'.repeat(90000));
  const metadata = {
    schema_version: 'firmware-catalog-1.0', kind: 'firmware', family: 'vnish',
    distributor: 'synthetic', version: 'synthetic-2.0', models: ['S21'],
    control_boards: ['synthetic-board'], source_class: 'synthetic',
    origin_ref: 'synthetic/browser-origin', notices_ref: 'synthetic/browser-notices',
    notices: 'Synthetic test text. No vendor firmware is included.',
    license: 'Unlicense', redistribution: 'private',
    acquired_at: '2026-10-22T00:00:00Z', released_at: '2026-10-21T00:00:00Z',
    sha256: createHash('sha256').update(bytes).digest('hex'), size_bytes: bytes.length,
    verification_policy: 'synthetic-only-1.0', support_status: 'synthetic-only',
    transition_requirements: { source_families: ['stock', 'braiins', 'vnish'], requires_stock: true, credentials: [], physical_preparation: [] },
  };
  await page.getByLabel('Private artifact file, at most 12 MiB', { exact: true }).setInputFiles({ name: 'synthetic.txt', mimeType: 'text/plain', buffer: bytes });
  await expect(page.getByRole('status').filter({ hasText: 'Private file ready for review.' })).toBeVisible();
  await page.getByLabel('Non-secret manifest JSON', { exact: true }).fill(JSON.stringify(metadata));
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: 'Review and admit private artifact', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Artifact admitted' })).toBeVisible();
  const manifest = await page.locator('#catalog-manifest').inputValue();
  expect(manifest).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
  await page.getByRole('button', { name: 'Verify stored artifact and view revision', exact: true }).click();
  await expect(page.locator('pre')).toContainText(metadata.sha256);
  await page.getByLabel('Profile version to copy', { exact: true }).selectOption({ label: 'Generic/custom version 1' });
  await page.getByRole('button', { name: 'Publish profile version with this manifest', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'New profile version published' })).toBeVisible();
  await expect(page.locator('#catalog-profile option:checked')).toHaveText('Generic/custom version 2');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: '/artifacts/browser/firmware-catalog-mobile.png', fullPage: true });
  await page.getByLabel('Non-secret withdrawal reason', { exact: true }).fill('Synthetic browser review withdrawn.');
  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('button', { name: 'Revoke artifact', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'Revoked.' })).toBeVisible();
  await page.reload();
  await page.getByLabel('Exact manifest ID', { exact: true }).selectOption(manifest);
  await page.getByRole('button', { name: 'Verify stored artifact and view revision', exact: true }).click();
  await expect(page.getByRole('alert')).toContainText('Verification failed');
  expect(errors).toEqual([]);
});
