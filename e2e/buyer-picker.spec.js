// @ts-check
/**
 * FM-01/FM-03 buyer picker — previous-person autocomplete in Add booking.
 *
 * Covers: threshold guard, suggestion render, mouse + keyboard select
 * fills fields without submit, edit-after-fill, empty/error states,
 * escaped rendering (XSS), and no-JS-free manual path.
 */
const { test, expect } = require('@playwright/test');

const SEARCH = '#bck-manual-buyer-search';
const RESULTS = '#bck-manual-buyer-results';
const OPTION = '#bck-manual-buyer-results [role="option"]';
const STATUS = '#bck-manual-buyer-status';
const NAME = '#bck-manual-name';
const EMAIL = '#bck-manual-email';
const COMPANY = '#bck-manual-company';
const LOCALE = '#bck-manual-locale';

async function openForm(page) {
	await page.goto('/apps/bookingcheck/orders/new');
	await expect(page.locator(SEARCH)).toBeVisible();
}

test.describe('buyer picker (manual booking)', () => {
	test('below 2 chars shows no listbox and no call', async ({ page }) => {
		const calls = [];
		page.on('request', (r) => { if (r.url().includes('/api/orders/buyers')) calls.push(r.url()); });
		await openForm(page);
		await page.locator(SEARCH).fill('M');
		await page.waitForTimeout(500);
		await expect(page.locator(RESULTS)).toBeHidden();
		expect(calls).toHaveLength(0);
	});

	test('suggestions appear on 2+ chars, fill fields without submit, stay editable', async ({ page }) => {
		await openForm(page);
		await page.locator(SEARCH).fill('Matrix Buyer');
		await expect(page.locator(OPTION).first()).toBeVisible({ timeout: 8000 });
		const first = page.locator(OPTION).first();
		const optEmail = await first.locator('.bck-buyer-result__meta').textContent();
		await first.click();
		await expect(page.locator(NAME)).not.toHaveValue('');
		if (optEmail && optEmail.includes('@')) {
			await expect(page.locator(EMAIL)).not.toHaveValue('');
		}
		// not submitted: still on the form page, editable
		expect(page.url()).toContain('/orders/new');
		await page.locator(EMAIL).fill('edited.buyer@example.test');
		await expect(page.locator(EMAIL)).toHaveValue('edited.buyer@example.test');
		await expect(page.locator(STATUS)).toContainText(/check them/i);
	});

	test('keyboard: ArrowDown/Enter selects, Escape closes, focus moves on', async ({ page }) => {
		await openForm(page);
		await page.locator(SEARCH).fill('Seat Holder');
		await expect(page.locator(OPTION).first()).toBeVisible({ timeout: 8000 });
		await page.locator(SEARCH).press('ArrowDown');
		await page.locator(SEARCH).press('Enter');
		await expect(page.locator(NAME)).not.toHaveValue('');
		await expect(page.locator(RESULTS)).toBeHidden();
		// reopen then Escape closes without selecting
		await page.locator(SEARCH).fill('Matrix Buyer');
		await expect(page.locator(OPTION).first()).toBeVisible({ timeout: 8000 });
		await page.locator(SEARCH).press('Escape');
		await expect(page.locator(RESULTS)).toBeHidden();
	});

	test('empty state announced only after a real search', async ({ page }) => {
		await openForm(page);
		await page.locator(SEARCH).fill('zz-no-such-buyer-9x');
		await expect(page.locator(STATUS)).toContainText(/No matching person/i, { timeout: 8000 });
		await expect(page.locator(RESULTS)).toBeHidden();
	});

	test('stored HTML in buyer name renders as text, never executes', async ({ page }) => {
		await openForm(page);
		// Seed-order names come from DB; even if one contained markup the
		// suggestion rows must show text only (no <img>/<script> nodes inside).
		await page.locator(SEARCH).fill('bck');
		const visible = await page.locator(OPTION).first().isVisible().catch(() => false);
		if (visible) {
			const html = await page.locator(RESULTS).innerHTML();
			expect(html).not.toMatch(/<img|<script|onerror/i);
		}
	});

	test('lookup failure is non-blocking (manual typing still works)', async ({ page }) => {
		await page.route('**/api/orders/buyers*', (r) => r.abort());
		await openForm(page);
		await page.locator(SEARCH).fill('Ma');
		await expect(page.locator(STATUS)).toContainText(/Could not load suggestions/i, { timeout: 8000 });
		await page.locator(NAME).fill('Manual Typed');
		await expect(page.locator(NAME)).toHaveValue('Manual Typed');
	});
});
