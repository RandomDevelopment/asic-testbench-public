const { test, expect } = require('@playwright/test');

for (const width of [1280, 375]) {
  test(`operator configures a replay printer and submits a frozen PDF at ${width}px`, async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('dialog', dialog => dialog.accept());
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/login');
    await page.getByLabel('Email', { exact: true }).fill('browser@example.invalid');
    await page.getByLabel('Password', { exact: true }).fill('synthetic-browser-password-42');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.goto('/printers');
    const name = `Synthetic browser printer ${width}`;
    await page.getByLabel('Name', { exact: true }).fill(name);
    await page.getByRole('button', { name: 'Save printer', exact: true }).click();
    const printer = page.getByRole('article').filter({ has: page.getByRole('heading', { name, exact: true }) });
    await printer.getByRole('button', { name: 'Check capabilities', exact: true }).click();
    await expect(printer).toContainText('printer_ready');
    await printer.getByRole('button', { name: 'Submit test page', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Test-page request');
    await page.reload();
    await expect(page.getByRole('article').filter({ has: page.getByRole('heading', { name: /^Request / }) }).first()).toContainText('test_page. State requested');
    await page.goto('/reports');
    await page.getByRole('button', { name: 'View versions', exact: true }).first().click();
    await page.getByLabel('Printer for PDF submission', { exact: true }).selectOption({ label: `${name} (synthetic replay)` });
    const submit = page.getByRole('button', { name: 'Submit customer PDF version 1', exact: true });
    await submit.click();
    await expect(page.getByRole('status')).toContainText('Print request');
    const first = await page.getByRole('status').textContent();
    await submit.click();
    await expect(page.getByRole('status')).toHaveText(first);
    await page.getByRole('link', { name: 'View printer setup and submission history', exact: true }).click();
    const requests = page.getByRole('article').filter({ has: page.getByRole('heading', { name: /^Request / }) });
    await expect(requests.first()).toContainText('manual_report. State requested');
    await expect(requests.first()).toContainText('synthetic replay');
    const originalId = (await requests.first().getByRole('heading').textContent()).replace('Request ', '').trim();
    const original = page.getByRole('article').filter({ has: page.getByRole('heading', { name: `Request ${originalId}`, exact: true }) });
    await page.getByLabel('Recovery reason or physical confirmation evidence', { exact: true }).fill('Inspected the original queue. Requesting an additional synthetic copy.');
    await original.getByRole('button', { name: 'Request explicit reprint', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('Explicit linked reprint');
    const receipt = await page.getByRole('status').textContent();
    await original.getByRole('button', { name: 'Request explicit reprint', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(receipt);
    await expect(requests.first()).toContainText(`Linked prior attempt ${originalId}`);

    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    if (width === 375) await page.screenshot({ path: '/artifacts/browser/printing-mobile.png', fullPage: true });
    expect(errors).toEqual([]);
  });
}
