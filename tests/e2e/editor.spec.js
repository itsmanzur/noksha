const { test, expect } = require('@playwright/test');
const fs = require('fs');

const fixture = JSON.parse(fs.readFileSync(process.env.BPR_E2E_FIXTURE, 'utf8'));

// Open the page in the editor and its page settings (the offer tab opens first).
async function openPageSettings(page) {
  await page.goto(`${fixture.adminUrl}#/pages/${fixture.pageId}`);
  const settings = page.getByRole('button', { name: /Page settings/ }).first();
  await expect(settings).toBeVisible({ timeout: 30000 });
  await settings.click();
}

test.describe('editor: WooCommerce product', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto(fixture.loginUrl);
    await page.fill('#user_login', fixture.user);
    await page.fill('#user_pass', fixture.password);
    await page.click('#wp-submit');
    await page.waitForURL(/wp-admin/);
  });

  test('picks a store product and an add-on, shows coupon and email settings', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await openPageSettings(page);

    // Offer tab is open first: the source is the store product we set up.
    const wcRadio = page.getByRole('radio', { name: 'WooCommerce product' }).first();
    await expect(wcRadio).toBeChecked({ timeout: 20000 });
    await expect(page.locator('.bpr-wc-selected').first()).toContainText('E2E Shirt');
    await expect(page.locator('.bpr-wc-selected').first()).toContainText('2 options');

    // Search finds the product.
    await page.getByPlaceholder('Name or SKU').first().fill('E2E Shirt');
    await expect(page.locator('.bpr-wc-result').first()).toContainText('E2E Shirt');

    // The bump is a store product too (a simple one only).
    await expect(page.locator('.bpr-wc-selected').nth(1)).toContainText('E2E Addon');
    await page.getByPlaceholder('Name or SKU').nth(1).fill('E2E');
    await expect(page.locator('.bpr-wc-result', { hasText: 'E2E Addon' })).toBeVisible();
    await expect(page.locator('.bpr-wc-result', { hasText: 'E2E Shirt' })).toHaveCount(1); // only in the main search

    // A second, custom add-on, and room for a third.
    await expect(page.locator('.bpr-bump-edit')).toHaveCount(2);
    await expect(page.getByText('Add-on 2')).toBeVisible();
    await expect(page.locator('.bpr-bump-edit').nth(1).locator('input[value="Gift wrap"]')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add another add-on' })).toBeVisible();

    // Order form tab: the coupon switch is on.
    await page.getByRole('tab', { name: 'Order form & payment' }).click();
    await expect(page.getByRole('switch', { name: 'Coupon field' })).toBeChecked();
    // Order form: the page's own field name, the added field, and adding/removing one.
    await expect(page.getByLabel('Name shown for Name')).toHaveValue('Your name');
    await expect(page.locator('.bpr-row-custom input[value="Delivery time"]')).toBeVisible();
    const customRows = page.locator('.bpr-row-custom');
    const rowsBefore = await customRows.count();
    await page.getByRole('button', { name: 'Add a field' }).click();
    await expect(customRows).toHaveCount(rowsBefore + 1);
    await expect(customRows.last().locator('input[type="text"]')).toHaveValue('New field');
    await customRows.last().getByRole('button', { name: 'Remove this field' }).click();
    await expect(customRows).toHaveCount(rowsBefore);

    // Settings: the WooCommerce emails switch.
    await page.goto(`${fixture.adminUrl}#/settings`);
    await expect(page.getByRole('switch', { name: /WooCommerce emails/ })).toBeVisible({ timeout: 20000 });

    expect(errors, 'no JavaScript errors in the editor').toEqual([]);
  });

  test('go live: late scheduled tasks show a warning and how to fix them', async ({ page }, testInfo) => {
    await page.route('**/bepari/v1/go-live*', async (route) => {
      const response = await route.fetch();
      const data = await response.json();
      data.cron = { state: 'late', worst: 180, silent: 0, jobs: ['reminders'], disabled: false, command: '*/5 * * * * wget -q -O /dev/null "https://example.com/wp-cron.php"', define: "define('DISABLE_WP_CRON', true);" };
      await route.fulfill({ response, json: data });
    });
    await page.goto(`${fixture.adminUrl}#/`);
    await expect(page.getByText(/may be late/)).toBeVisible({ timeout: 20000 });
    await page.goto(`${fixture.adminUrl}#/go-live`);
    await expect(page.getByText('once waited 180 minutes')).toBeVisible({ timeout: 20000 });
    await expect(page.locator('input[value*="wp-cron.php"]')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('cron-late.png'), fullPage: true });
  });

  test('go live: the checklist, its fix buttons, and the top bar button', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/`);
    // Home says what is missing, and the Sandbox button opens the checklist too.
    await expect(page.locator('.bpr-golive-banner', { hasText: 'real orders' })).toBeVisible({ timeout: 20000 });
    await page.locator('.bpr-mode-pill').click();
    await expect(page.getByRole('heading', { name: 'Go live' })).toBeVisible();
    await expect(page.locator('.bpr-golive-summary')).toBeVisible();
    const sandbox = page.locator('.bpr-golive-item', { hasText: 'Test mode is on' });
    await expect(sandbox).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('go-live.png'), fullPage: true });
    // A fix button opens the right place: test mode lives in Payments & couriers.
    await sandbox.getByRole('button', { name: 'Fix' }).click();
    await expect(page).toHaveURL(/#\/payments/);
    // A settings tab opens straight from a link.
    await page.goto(`${fixture.adminUrl}#/settings/sms`);
    await expect(page.locator('.bpr-settings-nav button.is-active')).toHaveText('SMS & OTP', { timeout: 20000 });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('failure log: entries, the SMS balance, opening the order, dismissing', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const now = Math.floor(Date.now() / 1000);
    const rows = [
      { id: 'aaaaaaaaaaaaaaaa', type: 'sms', code: '1007', context: 'placed', order_id: 5, order: 'BP-5', phone: '01711000000', detail: '{"response_code":1007}', count: 3, time: now - 600 },
      { id: 'bbbbbbbbbbbbbbbb', type: 'courier', code: 'courier_failed', context: 'steadfast', order_id: 0, order: '', phone: '', detail: '', count: 1, time: now - 7200 },
    ];
    let left = rows;
    await page.route(/bepari(\/|%2F)v1(\/|%2F)failures/, (route) => {
      if (route.request().method() === 'DELETE') {
        left = left.slice(1);
      }
      route.fulfill({ json: { rows: left, mode: 'blind', balance: { state: 'low', balance: 45, low: 100, checked: now, error: '' } } });
    });
    await page.goto(`${fixture.adminUrl}#/log`);
    await expect(page.getByRole('heading', { name: 'Failure log' })).toBeVisible({ timeout: 20000 });
    await expect(page.locator('.bpr-log-item')).toHaveCount(2);
    await expect(page.getByText('Not enough SMS balance.')).toBeVisible();
    await expect(page.locator('.bpr-log-balance')).toContainText('Low');
    await page.screenshot({ path: testInfo.outputPath('failure-log.png'), fullPage: true });
    await page.getByRole('tab', { name: /Courier booking/ }).click();
    await expect(page.locator('.bpr-log-item')).toHaveCount(1);
    await page.getByRole('tab', { name: /All/ }).click();
    await page.locator('.bpr-log-item').first().getByRole('button', { name: 'Dismiss' }).click();
    await expect(page.locator('.bpr-log-item')).toHaveCount(1);
    left = rows;
    await page.getByRole('button', { name: 'Refresh' }).click();
    await page.getByRole('button', { name: 'Open order' }).click();
    await expect(page).toHaveURL(/#\/orders\/5/);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('privacy: find a buyer by order number, see what is held', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(/bepari(\/|%2F)v1(\/|%2F)privacy(\/|%2F)find/, (route) => route.fulfill({
      json: { orders: [
        { id: 1, number: 'BP-1', status: 'delivered', date: '2026-12-01 10:00:00', total: 1250, erasable: true },
        { id: 2, number: 'BP-2', status: 'pending', date: '2026-12-02 10:00:00', total: 900, erasable: false },
      ], leads: 1, reviews: 0, blocked: false },
    }));
    await page.goto(`${fixture.adminUrl}#/settings/privacy`);
    await expect(page.locator('.bpr-settings-nav button.is-active')).toHaveText('Privacy', { timeout: 20000 });
    await page.getByLabel('Phone number, email or order number').fill('BP-1');
    await page.getByRole('button', { name: 'Find' }).click();
    await expect(page.locator('.bpr-privacy-orders li')).toHaveCount(2);
    await expect(page.getByText('still open')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Erase personal data' })).toBeEnabled();
    await page.screenshot({ path: testInfo.outputPath('privacy.png'), fullPage: true });
    await page.getByRole('button', { name: 'Erase personal data' }).click();
    await expect(page.getByRole('button', { name: 'Cancel' })).toBeVisible();
    await page.getByRole('button', { name: 'Cancel' }).click();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('old data: the limits, what is due, clean now asks first', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(/bepari(\/|%2F)v1(\/|%2F)cleanup/, (route) => route.fulfill({
      json: { days: { events: 180, leads: 180 }, pending: { events: 1200, leads: 30 }, last: { time: Math.floor(Date.now() / 1000) - 3600, events: 5, leads: 1 } },
    }));
    await page.goto(`${fixture.adminUrl}#/settings/advanced`);
    await expect(page.getByRole('heading', { name: 'Old data' })).toBeVisible({ timeout: 20000 });
    await expect(page.getByText(/1,200 page views and 30 unfinished orders/)).toBeVisible();
    await page.getByLabel('Keep page views for').selectOption('365');
    await expect(page.getByText('Unsaved changes')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('old-data.png'), fullPage: true });
    await page.getByRole('button', { name: 'Clean now' }).click();
    await expect(page.getByRole('button', { name: 'Cancel' })).toBeVisible();
    await page.getByRole('button', { name: 'Cancel' }).click();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('the link under the title opens the link field, and can be copied', async ({ page, context }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: new URL(fixture.adminUrl).origin });
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    const link = page.locator('.bpr-editor-slug');
    await expect(link).toBeVisible({ timeout: 20000 });
    await link.click();
    const field = page.locator('.bpr-slug input');
    await expect(field).toBeVisible();
    await expect(field).toBeFocused();
    await field.fill('my-own-link');
    await expect(page.locator('.bpr-editor-slug')).toHaveText('/offer/my-own-link/');
    await page.screenshot({ path: testInfo.outputPath('link-field.png') });
    await page.locator('.bpr-editor-slug-copy').click();
    await expect(page.locator('.bpr-editor-slug-copy')).toHaveText('Copied');
    // The test site is plain http, where the browser gives no clipboard to read back.
    // Clicking it again after the section was closed opens it once more.
    await page.getByText('Link & language').click();
    await expect(field).toBeHidden();
    await link.click();
    await expect(field).toBeVisible();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('laptop screen: icon menu, menus stay in view, full screen', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 1366, height: 768 });
    await page.goto(`${fixture.adminUrl}#/orders`);
    const rail = page.locator('.bpr-rail');
    await expect(rail).toBeVisible({ timeout: 20000 });
    // Under 1440 px the menu shows icons only; their names stay readable to screen readers.
    expect(Math.round((await rail.boundingBox()).width)).toBeLessThanOrEqual(72);
    await expect(rail.getByRole('button', { name: 'Orders' })).toBeVisible();
    // Scrolled down a long list, the menu and the top bar are still there.
    await expect(page.locator('.bpr-main tbody tr').nth(8)).toBeVisible({ timeout: 20000 });
    await page.mouse.move(800, 500);
    await page.mouse.wheel(0, 1500);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(600);
    expect((await rail.boundingBox()).y).toBeGreaterThanOrEqual(0);
    expect((await page.locator('.bpr-top').boundingBox()).y).toBeLessThanOrEqual(40);
    // Full screen hides WordPress's menu, and remembers it.
    await page.getByRole('button', { name: /Full screen/ }).click();
    await expect(page.locator('#adminmenuwrap')).toBeHidden();
    await page.screenshot({ path: testInfo.outputPath('laptop-full.png') });
    await page.reload();
    await expect(page.locator('#adminmenuwrap')).toBeHidden();
    await page.getByRole('button', { name: 'Show the WordPress menu' }).click();
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    // Opening the menu on a laptop is remembered there.
    await page.getByRole('button', { name: 'Expand sidebar' }).click();
    expect(Math.round((await rail.boundingBox()).width)).toBeGreaterThan(200);
    await page.getByRole('button', { name: 'Collapse sidebar' }).click();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('ad results: a campaign, its ad, and what it cost', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/ads`);
    await expect(page.getByRole('heading', { name: 'Ad results' })).toBeVisible({ timeout: 20000 });
    await page.getByRole('button', { name: /Facebook \/ Instagram/ }).click();
    const campaign = page.locator('tr', { has: page.getByRole('button', { name: 'E2E campaign', exact: true }) });
    await expect(campaign).toBeVisible();
    await campaign.getByRole('button', { name: 'E2E campaign', exact: true }).click();
    await expect(page.locator('tr', { hasText: 'E2E ad' })).toBeVisible();

    // What the campaign cost: then cost per delivered order and back per taka.
    await campaign.getByRole('button', { name: 'Ad spend for E2E campaign' }).click();
    await campaign.getByRole('textbox', { name: 'Ad spend for E2E campaign' }).fill('500');
    await campaign.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Spend saved.')).toBeVisible();
    const saved = page.locator('tr', { has: page.getByRole('button', { name: 'E2E campaign', exact: true }) });
    await expect(saved.getByRole('button', { name: 'Ad spend for E2E campaign' })).toContainText('500');
    await expect(saved.locator('.bpr-ads-rate').last()).toContainText('×');
    await expect(page.locator('.bpr-stat-card, .bpr-ui-stat-card').filter({ hasText: 'Ad spend' }).first()).toBeVisible();
    // The wide table scrolls by itself; the screen stays put.
    const sideways = await page.locator('.bpr-main').evaluate((main) => main.scrollWidth - main.clientWidth);
    expect(sideways, 'the screen does not scroll sideways').toBeLessThanOrEqual(1);
    // Your costs: then the campaign shows its profit.
    const costs = page.locator('form.bpr-ads-costs');
    await costs.getByLabel('Courier charge per delivered parcel').fill('60');
    const firstCost = costs.locator('.bpr-ads-cost-input').first();
    const before = await firstCost.inputValue();
    await firstCost.fill('10');
    await costs.getByRole('button', { name: 'Save costs' }).click();
    await expect(page.getByText('Costs saved.')).toBeVisible();
    await expect(page.locator('.bpr-ui-stat-card').filter({ hasText: 'Profit' })).toBeVisible();
    await expect(page.locator('tr', { has: page.getByRole('button', { name: 'E2E campaign', exact: true }) }).locator('.bpr-ads-profit')).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('ad-results.png'), fullPage: true });
    await costs.getByLabel('Courier charge per delivered parcel').fill('');
    await costs.locator('.bpr-ads-cost-input').first().fill(before);
    await costs.getByRole('button', { name: 'Save costs' }).click();
    await expect(page.getByText('Costs saved.').first()).toBeVisible();

    // Back to nothing, so other runs start clean.
    await saved.getByRole('button', { name: 'Ad spend for E2E campaign' }).click();
    await saved.getByRole('textbox', { name: 'Ad spend for E2E campaign' }).fill('0');
    await saved.getByRole('button', { name: 'Save' }).click();
    await expect(page.locator('tr', { has: page.getByRole('button', { name: 'E2E campaign', exact: true }) }).getByRole('button', { name: 'Ad spend for E2E campaign' })).toHaveText('Add');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('settings: when a sale counts for the ads', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/settings`);
    await page.locator('.bpr-settings-nav').getByRole('button', { name: 'Tracking' }).click();
    const choice = page.getByRole('radiogroup').filter({ hasText: 'Count a sale for the ads' });
    await expect(choice).toBeVisible({ timeout: 20000 });
    await expect(choice.getByRole('radio', { name: /When the order is placed/ })).toBeChecked();
    // Not saved: only the screen is looked at.
    await choice.getByText('When the order is confirmed').click();
    await expect(choice.getByRole('radio', { name: /When the order is confirmed/ })).toBeChecked();
    await expect(page.getByText(/the browser sends no Purchase/)).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('purchase-when.png'), fullPage: true });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('suggestions: use one, add a real review, fill the empty fields', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await openPageSettings(page);
    const panel = page.locator('.bpr-suggest');
    await expect(panel).toBeVisible({ timeout: 20000 });
    await expect(panel).toContainText('Suggestions from this product');

    // What the product offers, read from the store.
    await expect(panel).toContainText('A soft everyday shirt');
    await expect(panel).toContainText('Soft combed cotton');
    await expect(panel).toContainText('Material');
    // Only the two reviews that count; the 3-star and the unapproved one stay out.
    await expect(panel).toContainText('Nasrin');
    await expect(panel).toContainText('Verified buyer');
    await expect(panel).toContainText('Imran');
    await expect(panel).not.toContainText('Rupa');
    await expect(panel).not.toContainText('Karim');

    // Nothing changed yet: the preview still shows the template's headline.
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('h1')).not.toContainText('E2E Shirt');

    // "Use" on the headline puts it on the page.
    await panel.locator('.bpr-suggest-row', { hasText: 'Headline' }).getByRole('button', { name: 'Use' }).click();
    await expect(preview.locator('h1')).toContainText('E2E Shirt', { timeout: 15000 });

    // Add the verified review: the preview shows the mark.
    await panel.locator('.bpr-suggest-row', { hasText: 'Nasrin' }).getByRole('button', { name: 'Add' }).click();
    await expect(preview.locator('.bpr-verified')).toBeVisible({ timeout: 15000 });
    await expect(panel.locator('.bpr-suggest-row', { hasText: 'Nasrin' }).getByRole('button')).toHaveText('Used');

    // Fill the empty fields, never the ones that have text.
    await panel.getByRole('button', { name: 'Fill all empty fields' }).click();
    await expect(preview.locator('h1')).toContainText('E2E Shirt');

    expect(errors, 'no JavaScript errors in the editor').toEqual([]);
  });

  test('leads: the reminder SMS line', async ({ page }) => {
    await page.goto(`${fixture.adminUrl}#/leads`);
    // The reminder is off on the test site: the screen says where to turn it on.
    await expect(page.locator('.bpr-recovery')).toContainText(/Settings > SMS & OTP|Last 30 days/, { timeout: 20000 });
    await expect(page.getByRole('columnheader', { name: 'Reminder SMS' })).toBeVisible();
  });

  test('analytics: sales by product', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/analytics`);
    const card = page.locator('.bpr-ui-card, section', { hasText: 'By product' }).first();
    await expect(card).toBeVisible({ timeout: 30000 });
    // Columns, and at least one product row (the site has orders from the smoke checks).
    for (const heading of ['Product', 'Pieces', 'Sales', 'As add-on', 'Conversion']) {
      await expect(card).toContainText(heading);
    }
    await expect(card.locator('tbody tr').first()).toBeVisible();
    expect(errors, 'no JavaScript errors on the analytics screen').toEqual([]);
  });

  test('draft pages from store products', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages`);
    await page.getByRole('button', { name: 'From store products' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Pages from store products');
    await dialog.getByPlaceholder('Name or SKU').fill('E2E Shirt');
    const row = dialog.locator('.bpr-bulk-list li', { hasText: 'E2E Shirt' });
    await expect(async () => {
      const retry = dialog.getByRole('button', { name: 'Try again' });
      if (await retry.isVisible()) {
        await retry.click();
      }
      await expect(row).toBeVisible({ timeout: 5000 });
    }).toPass({ timeout: 45000 });
    // The fixture already sells it on pages; the list says so.
    await expect(row).toContainText(/has \d+ page/);
    // Prices show the taka sign, not an HTML code.
    await expect(row).toContainText('৳');
    await expect(row).not.toContainText('&#');
    await row.locator('input[type="checkbox"]').check();
    await dialog.getByRole('button', { name: 'Make 1 draft pages' }).click();
    await expect(dialog).toContainText('1 draft pages made.', { timeout: 30000 });
    await dialog.getByRole('button', { name: 'Open' }).click();
    // The new page opens in the editor with the product's text, and the sample guarantee hidden.
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('h1')).toContainText('E2E Shirt', { timeout: 30000 });
    await expect(preview.locator('body')).not.toContainText('mustard');
    await expect(preview.locator('body')).toContainText('Verified buyer');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('written products, the confirmation choice and a section id', async ({ page }, testInfo) => {
    test.setTimeout(120000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.cartEditId}`);
    await page.getByRole('button', { name: /Page settings/ }).first().click();
    await expect(page.getByRole('switch', { name: /Several products/ })).toBeChecked({ timeout: 20000 });
    const items = page.locator('.bpr-custom-item');
    await expect(items).toHaveCount(3);
    await expect(items.nth(0).getByLabel('In the cart')).toHaveValue('required');
    await items.nth(2).getByLabel('In the cart').selectOption('selected');
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('[data-pick="333333"] [data-pick-check]')).toBeChecked({ timeout: 20000 });
    await page.screenshot({ path: testInfo.outputPath('editor-products.png') });

    await page.getByRole('tab', { name: 'Order form & payment' }).click();
    await expect(page.getByLabel('After the order')).toHaveValue('separate');
    await page.getByLabel('After the order').selectOption('page');
    await expect(page.getByLabel('Page to open').locator('option', { hasText: 'E2E thank you page' })).toHaveCount(1, { timeout: 20000 });
    await page.getByLabel('After the order').selectOption('separate');
    await page.getByRole('button', { name: 'Done' }).click();

    await page.getByRole('button', { name: /Sections/ }).first().click();
    await page.getByRole('button', { name: /Top banner/ }).first().click();
    await page.getByText('ID & CSS class', { exact: true }).click();
    await page.getByLabel('Section ID').fill('start here!');
    await expect(page.getByLabel('Section ID')).toHaveValue('starthere');
    await page.getByLabel('CSS classes').fill('e2e-box');
    await expect(preview.locator('#starthere.e2e-box')).toBeVisible({ timeout: 20000 });
    await expect(page.getByText('All changes saved')).toBeVisible({ timeout: 30000 });
    await page.screenshot({ path: testInfo.outputPath('editor-section-id.png') });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('my sections and my templates', async ({ page }) => {
    // Many screens in one test; a slow local server needs the room.
    test.setTimeout(150000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    // The delivery page, so the other tests' page keeps one top banner (the editor saves as you go).
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);

    // Keep the top banner in "My sections".
    await page.getByRole('button', { name: /Top banner/ }).first().click();
    await page.getByRole('button', { name: 'Save to my sections' }).click();
    await page.getByLabel('Name', { exact: true }).fill('E2E banner');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('Saved.')).toBeVisible();

    // Add it back from "My sections": the page now has two top banners.
    await page.getByRole('button', { name: /Sections/ }).first().click();
    const banners = page.getByRole('button', { name: /Top banner/ });
    const before = await banners.count();
    await page.getByRole('button', { name: 'Add section' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('My sections');
    await dialog.getByRole('button', { name: /E2E banner/ }).click();
    await page.getByRole('button', { name: /Sections/ }).first().click();
    await expect(banners).toHaveCount(before + 1);

    // Delete it from the library (pages keep their copy).
    await page.getByRole('button', { name: 'Add section' }).click();
    await dialog.getByRole('button', { name: 'Delete from my sections' }).first().click();
    await page.getByRole('button', { name: 'Confirm' }).click();
    await expect(dialog.getByRole('button', { name: /E2E banner/ })).toHaveCount(0);
    await page.keyboard.press('Escape');

    // Keep the page as "My template", then start a new page from it.
    await page.getByRole('button', { name: /Page settings/ }).first().click();
    await page.getByRole('tab', { name: 'More' }).click();
    await page.getByText('Link & language', { exact: true }).click();
    await page.getByRole('button', { name: 'Save as my template' }).click();
    await page.getByLabel('Name', { exact: true }).fill('E2E template');
    // Wait for the answer itself: an earlier "Saved." may still be on screen.
    const kept = page.waitForResponse((response) => response.url().includes('bepari/v1/library') && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    expect((await kept).ok(), 'the template is saved').toBe(true);

    await page.goto(`${fixture.adminUrl}#/pages`);
    await page.getByRole('button', { name: 'From a template' }).click();
    const create = page.getByRole('dialog');
    await create.getByLabel('Start from').selectOption({ label: 'E2E template' });
    await create.getByLabel('Page title').fill('E2E from template');
    await create.getByRole('button', { name: 'New page' }).click();
    // The editor opens on the new page, with the template's product name and sections.
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('.bpr-order')).toBeVisible({ timeout: 30000 });
    await expect(page.getByRole('button', { name: /Top banner/ })).toHaveCount(before + 1);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('bundle cards in the editor', async ({ page }) => {
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    await page.getByRole('button', { name: 'Add section' }).click();
    await page.getByRole('dialog').getByRole('button', { name: /Bundle cards/ }).click();
    await expect(page.getByLabel('Mark as most popular')).toBeVisible();
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('.bpr-bundles')).toContainText('Bundle cards show the quantity discounts', { timeout: 20000 });
    // Leave the page as it was.
    await page.getByRole('button', { name: 'Delete section' }).click();
    await page.getByRole('button', { name: 'Confirm' }).click();
    await expect(preview.locator('.bpr-bundles')).toHaveCount(0, { timeout: 20000 });
  });

  test('several products and delivery areas in the editor', async ({ page }, testInfo) => {
    // Many saves and a reload; a slow local server needs the room.
    test.setTimeout(150000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(`${fixture.adminUrl}#/pages/${fixture.manyEditId}`);
    await page.getByRole('button', { name: /Page settings/ }).first().click();
    await expect(page.getByRole('switch', { name: /Several products/ })).toBeChecked({ timeout: 20000 });
    const rows = page.locator('.bpr-wc-items li');
    await expect(rows).toHaveCount(3);
    await expect(rows.first()).toContainText('E2E Addon');

    // Remove one, then add the product with options back: only the missing option returns.
    await rows.nth(2).getByRole('button', { name: /^Remove/ }).click();
    await expect(rows).toHaveCount(2);
    await page.getByPlaceholder('Name or SKU').first().fill('E2E Shirt');
    await page.locator('.bpr-wc-result', { hasText: 'E2E Shirt' }).first().click();
    await expect(rows).toHaveCount(3);
    await expect(rows.nth(2)).toContainText('E2E Shirt - L');

    // Move it up and tick it from the start.
    await rows.nth(2).getByRole('button', { name: /^Move up/ }).click();
    await expect(rows.nth(1)).toContainText('E2E Shirt - L');
    await rows.nth(1).getByLabel('In the cart').selectOption('selected');

    // Delivery areas.
    await page.getByRole('tab', { name: 'Delivery' }).click();
    await expect(page.getByRole('switch', { name: /delivery area/ })).toBeChecked();
    await expect(page.locator('.bpr-area-edit')).toHaveCount(2);
    await page.getByRole('button', { name: 'Add an area' }).click();
    await expect(page.locator('.bpr-area-edit')).toHaveCount(3);
    await page.locator('.bpr-area-edit').nth(2).getByLabel('Area name').fill('Suburbs');
    await page.screenshot({ path: testInfo.outputPath('many-editor.png'), fullPage: true });

    // The preview follows, and the change survives a save.
    const frame = page.frameLocator('iframe').first();
    await expect(frame.locator('[data-pick]')).toHaveCount(3, { timeout: 20000 });
    await expect(frame.getByText('Suburbs')).toBeVisible();
    const saved = page.waitForResponse((res) => res.url().includes(`pages/${fixture.manyEditId}`) && res.request().method() !== 'GET');
    await page.getByRole('button', { name: /^(Publish|Update page)$/ }).first().click();
    // The page still has the template's sample text, so it is shown before going live.
    await page.getByRole('button', { name: 'Publish anyway' }).click();
    expect((await saved).ok()).toBeTruthy();
    await page.reload();
    await page.getByRole('button', { name: /Page settings/ }).first().click();
    await page.getByRole('tab', { name: 'Delivery' }).click();
    await expect(page.locator('.bpr-area-edit')).toHaveCount(3);
    await page.getByRole('tab', { name: 'Product & price' }).click();
    await expect(rows.nth(1)).toContainText('E2E Shirt - L');
    await expect(rows.nth(1).getByLabel('In the cart')).toHaveValue('selected');

    // Back to one product: the first in the list.
    await page.getByRole('switch', { name: /Several products/ }).click({ force: true });
    await expect(page.locator('.bpr-wc-selected').first()).toContainText('E2E Addon');
    expect(errors, 'no JavaScript errors in the editor').toEqual([]);
  });

  test('easy setup: three questions, a check, then publish', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(`${fixture.adminUrl}#/pages`);
    await page.getByRole('button', { name: 'Create a page' }).first().click();
    await expect(page.getByText('What are you selling?')).toBeVisible({ timeout: 20000 });
    await page.getByText('I will write it').click();
    await page.getByRole('button', { name: 'Continue' }).click();
    // Each empty field says what it needs.
    await expect(page.getByText('Write the product name.')).toBeVisible();
    await page.getByLabel('Product name').fill('E2E Easy Honey');
    // Required fields show " *" after their name.
    await page.getByLabel(/^Price \(৳\)/).fill('650');
    await page.screenshot({ path: testInfo.outputPath('easy-1.png'), fullPage: true });
    await page.getByRole('button', { name: 'Continue' }).click();

    await page.getByLabel('Inside Dhaka (৳)').fill('55');
    await page.screenshot({ path: testInfo.outputPath('easy-2.png'), fullPage: true });
    await page.getByRole('button', { name: 'Continue' }).click();
    await page.getByText('Amber', { exact: true }).click();
    await page.getByText('English', { exact: true }).last().click();
    await page.screenshot({ path: testInfo.outputPath('easy-3.png'), fullPage: true });
    await page.getByRole('button', { name: 'Create the page' }).click();

    // The editor opens on the draft.
    await page.waitForURL(/#\/pages\/\d+/, { timeout: 30000 });
    const frame = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(frame.locator('.bpr-hero h1')).toHaveText('E2E Easy Honey', { timeout: 20000 });

    // Publishing shows what to look at first; the product has no photo.
    await page.getByRole('button', { name: 'Publish', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('The product has no photo');
    await page.screenshot({ path: testInfo.outputPath('easy-check.png') });
    await dialog.getByRole('button', { name: 'Fix' }).first().click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('radio', { name: 'Custom product' }).first()).toBeChecked();
    await page.getByRole('button', { name: 'Publish', exact: true }).click();
    await page.getByRole('button', { name: 'Publish anyway' }).click();
    // Live: the address is shown, ready to copy and share.
    await expect(page.getByRole('dialog')).toContainText('Your page is live', { timeout: 20000 });
    await expect(page.getByLabel('Page address')).toHaveValue(/e2e-easy-honey/);
    await page.getByRole('button', { name: 'Copy the address' }).click();
    await expect(page.getByRole('button', { name: 'Copied' })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('easy-live.png') });
    await page.getByRole('dialog').getByRole('button', { name: 'Close' }).last().click();
    await expect(page.getByRole('button', { name: 'Update page' })).toBeVisible();

    // Payments in plain words, and the home checklist.
    await page.goto(`${fixture.adminUrl}#/payments`);
    await expect(page.getByRole('heading', { name: 'How buyers pay you' })).toBeVisible({ timeout: 20000 });
    await page.screenshot({ path: testInfo.outputPath('payments.png'), fullPage: true });
    await expect(page.getByText('Test mode on')).toBeHidden();
    await page.getByText('Advanced: test mode').click();
    await expect(page.getByText('Test mode on')).toBeVisible();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('an HTML block with its own CSS and JavaScript', async ({ page }, testInfo) => {
    // Edits, publishes and opens the live page: slower than the others.
    test.setTimeout(120000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.manyEditId}`);
    await page.getByRole('button', { name: 'Add section' }).click({ timeout: 30000 });
    await page.getByRole('dialog').getByText('Custom HTML', { exact: true }).click();
    await page.getByLabel('HTML code').fill('<div class="e2e-code-box">Code box</div>');
    await page.getByLabel('CSS', { exact: true }).fill('.e2e-code-box { color: rgb(255, 0, 0); }');
    await page.getByLabel('JavaScript', { exact: true }).fill("document.querySelector('.e2e-code-box').setAttribute('data-ran', String('a1b2'.replace(/\\D/g, '')));");
    await page.screenshot({ path: testInfo.outputPath('code-editor.png'), fullPage: true });

    // The preview shows the CSS, and runs no script.
    const frame = page.frameLocator('iframe.bpr-editor-iframe');
    const previewBox = frame.locator('.e2e-code-box');
    await expect(previewBox).toHaveCSS('color', 'rgb(255, 0, 0)', { timeout: 20000 });
    await expect(previewBox).not.toHaveAttribute('data-ran', /.*/);

    // Save live, then open the page itself.
    // A draft needs Publish. A live page that autosaved has nothing left to update.
    // Let a running autosave finish: the button is disabled while it saves.
    await expect(page.getByText('All changes saved')).toBeVisible({ timeout: 30000 });
    const publish = page.getByRole('button', { name: /^(Publish|Update page)$/ }).first();
    if (await publish.isEnabled()) {
      await publish.click();
    }
    // A draft shows the look-over first (sample text); a live page saves at once.
    const anyway = page.getByRole('button', { name: 'Publish anyway' });
    // Wait until the saved page is live and holds the block.
    const read = async () => {
      if (await anyway.isVisible()) {
        await anyway.click();
      }
      return readLink();
    };
    const readLink = () => page.evaluate(async (id) => {
      const res = await fetch(window.bepariBoot.root + 'pages/' + id, { credentials: 'same-origin', headers: { 'X-WP-Nonce': window.bepariBoot.nonce } });
      const data = await res.json();
      return data.status === 'publish' && data.sections.some((s) => s.type === 'html' && s.props.js) ? data.link : '';
    }, fixture.manyEditId);
    await expect.poll(read, { timeout: 30000 }).not.toBe('');
    await page.goto(await readLink());
    const box = page.locator('.e2e-code-box');
    await expect(box).toHaveCSS('color', 'rgb(255, 0, 0)');
    // The script ran, with its backslash intact (\D keeps only digits).
    await expect(box).toHaveAttribute('data-ran', '12');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('a row of columns with a shortcode', async ({ page }, testInfo) => {
    test.setTimeout(120000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.manyEditId}`);
    await page.getByRole('button', { name: 'Add section' }).click({ timeout: 30000 });
    await page.getByRole('dialog').getByText('Columns', { exact: true }).click();
    await page.getByRole('radio', { name: 'Three equal columns' }).click();
    await expect(page.locator('.bpr-col-edit')).toHaveCount(3);
    // Column 3: a shortcode (the tracking form).
    await page.locator('.bpr-col-edit').nth(2).getByLabel('Add to this column').selectOption('shortcode');
    await page.locator('.bpr-col-edit').nth(2).getByRole('textbox', { name: 'Shortcode' }).fill('[bepari_track_order lang="en"]');
    await page.locator('.bpr-col-edit').nth(1).getByLabel('Add to this column').selectOption('button');
    await page.locator('.bpr-col-edit').nth(1).getByLabel('Button text').fill('E2E Col Button');
    const frame = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(frame.locator('.bpr-cols-1_1_1 .bpr-shortcode')).toContainText('Track your order', { timeout: 20000 });
    await page.screenshot({ path: testInfo.outputPath('columns-editor.png'), fullPage: true });

    // Save live and look at the page itself, wide and on a phone.
    // Let a running autosave finish: the button is disabled while it saves.
    await expect(page.getByText('All changes saved')).toBeVisible({ timeout: 30000 });
    const publish = page.getByRole('button', { name: /^(Publish|Update page)$/ }).first();
    if (await publish.isEnabled()) {
      await publish.click();
    }
    const anyway = page.getByRole('button', { name: 'Publish anyway' });
    const readLink = () => page.evaluate(async (id) => {
      const res = await fetch(window.bepariBoot.root + 'pages/' + id, { credentials: 'same-origin', headers: { 'X-WP-Nonce': window.bepariBoot.nonce } });
      const data = await res.json();
      return data.status === 'publish' && data.sections.some((s) => s.type === 'columns' && s.props.layout === '1-1-1') ? data.link : '';
    }, fixture.manyEditId);
    await expect.poll(async () => {
      if (await anyway.isVisible()) {
        await anyway.click();
      }
      return readLink();
    }, { timeout: 30000 }).not.toBe('');
    await page.goto(await readLink());
    const cols = page.locator('.bpr-cols-1_1_1 > .bpr-col');
    await expect(cols).toHaveCount(3);
    const a = await cols.nth(0).boundingBox();
    const b = await cols.nth(1).boundingBox();
    expect(Math.abs(a.y - b.y)).toBeLessThan(2);
    expect(b.x).toBeGreaterThan(a.x + a.width - 1);
    await expect(page.getByRole('link', { name: 'E2E Col Button' })).toHaveAttribute('href', '#bpr-order');
    await page.setViewportSize({ width: 375, height: 800 });
    const c = await cols.nth(0).boundingBox();
    const d = await cols.nth(1).boundingBox();
    expect(d.y).toBeGreaterThan(c.y + c.height - 1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('shared blocks', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    await page.getByRole('button', { name: /Guarantee/ }).first().click();
    await page.getByRole('button', { name: 'Make this a shared block' }).click();
    await page.getByLabel('Name', { exact: true }).fill('E2E shared promise');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    // The section is now the shared block.
    await expect(page.getByText(/Shared block "E2E shared promise"/)).toBeVisible({ timeout: 20000 });

    // Edit it and save it for all pages: the preview shows the change.
    await page.getByLabel('Headline').first().fill('E2E promise for every page');
    await page.getByRole('button', { name: 'Save for all pages' }).click();
    await expect(page.getByText(/Saved\. \d+ page\(s\) show this block\./)).toBeVisible({ timeout: 20000 });
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('.bpr-guarantee')).toContainText('E2E promise for every page', { timeout: 20000 });

    // Back to this page's own copy: a normal Guarantee section with the same text.
    await page.getByRole('button', { name: "Make it this page's own copy" }).click();
    await expect(page.getByRole('heading', { name: /Guarantee/ })).toBeVisible();
    await expect(page.getByLabel('Headline').first()).toHaveValue('E2E promise for every page');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('table and formatted text sections', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    const preview = page.frameLocator('iframe.bpr-editor-iframe');

    // Table: add it, fill a cell, add a row.
    await page.getByRole('button', { name: 'Add section' }).click();
    await page.getByRole('dialog').getByRole('button', { name: /^Table/ }).click();
    await page.getByLabel('Row 1, column 2').fill('38 in');
    await page.getByRole('button', { name: 'Add a row' }).click();
    await page.getByLabel('Row 3, column 1').fill('XL');
    await expect(preview.locator('.bpr-table')).toContainText('38 in', { timeout: 20000 });
    await expect(preview.locator('.bpr-table tbody tr')).toHaveCount(3, { timeout: 20000 });

    // Formatted text: type, select, make bold.
    await page.getByRole('button', { name: /Sections/ }).first().click();
    await page.getByRole('button', { name: 'Add section' }).click();
    await page.getByRole('dialog').getByRole('button', { name: /^Formatted text/ }).click();
    const box = page.getByRole('textbox', { name: 'Text' });
    await box.click();
    await page.keyboard.type('Wash cold');
    await page.keyboard.press('Control+A');
    await page.getByRole('button', { name: 'Bold' }).click();
    await expect(preview.locator('.bpr-rich-body strong, .bpr-rich-body b')).toHaveText('Wash cold', { timeout: 20000 });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('version history', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    // Change the top banner and let it save.
    await page.getByRole('button', { name: /Top banner/ }).first().click();
    const before = (await preview.locator('.bpr-hero h1').first().textContent()).trim();
    await page.locator('.bpr-ed-side').getByLabel('Headline', { exact: true }).first().fill('E2E headline to undo');
    await expect(preview.locator('.bpr-hero h1').first()).toHaveText('E2E headline to undo', { timeout: 20000 });
    await expect(page.getByText('All changes saved')).toBeVisible({ timeout: 30000 });

    // The history has the state before the edit; restore it.
    await page.getByTitle('More publish options').click();
    await page.getByRole('menuitem', { name: 'Version history' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Before editing').first()).toBeVisible({ timeout: 20000 });
    await dialog.getByRole('button', { name: 'Restore' }).first().click();
    await page.getByRole('button', { name: 'Restore' }).last().click();
    await expect(dialog).toBeHidden({ timeout: 20000 });
    await expect(preview.locator('.bpr-hero h1').first()).toHaveText(before, { timeout: 20000 });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('export a page and import it', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages`);
    await page.getByLabel('Search pages').fill('E2E delivery');
    const card = page.locator('.bpr-page-card', { hasText: 'E2E delivery' }).first();
    await card.getByRole('button', { name: 'More actions' }).click();
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      card.getByRole('button', { name: 'Export' }).click(),
    ]);
    const file = await download.path();
    const data = JSON.parse(require('fs').readFileSync(file, 'utf8'));
    expect(data.format).toBe('bepari-page');

    // Import it: a new draft opens in the editor.
    await page.locator('input[type="file"]').setInputFiles(file);
    await expect(page).toHaveURL(/#\/pages\/\d+$/, { timeout: 30000 });
    const newId = Number(page.url().split('/').pop());
    expect(newId).not.toBe(fixture.shipPageId);
    await expect(page.getByRole('button', { name: /Top banner/ }).first()).toBeVisible({ timeout: 30000 });
    // Clean up the copy.
    await page.evaluate(async (id) => {
      await fetch(window.bepariBoot.root + 'pages/' + id, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-WP-Nonce': window.bepariBoot.nonce } });
    }, newId);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('a Bangla copy linked to the page', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${fixture.adminUrl}#/pages/${fixture.shipPageId}`);
    await page.getByRole('button', { name: /Page settings/ }).click();
    await page.getByRole('tab', { name: 'More' }).click();
    await page.getByText('Link & language', { exact: true }).click();
    await page.getByRole('button', { name: 'Make the Bangla copy' }).click();
    await page.getByRole('button', { name: 'Make the Bangla copy' }).last().click();
    await expect(page.getByText('The copy is made as a draft')).toBeVisible({ timeout: 30000 });
    await expect(page.locator('.bpr-translation-linked')).toContainText('(বাংলা)');
    // The preview shows the language switch already.
    const preview = page.frameLocator('iframe.bpr-editor-iframe');
    await expect(preview.locator('.bpr-lang-switch')).toContainText('বাংলা', { timeout: 20000 });

    // The copy is a Bangla page: its order form speaks Bangla.
    await page.getByRole('button', { name: 'Open it' }).click();
    await expect(page).toHaveURL(new RegExp('#/pages/(?!' + fixture.shipPageId + '$)[0-9]+$'), { timeout: 30000 });
    const copyId = Number(page.url().split('/').pop());
    expect(copyId).not.toBe(fixture.shipPageId);
    await expect(preview.locator('.bpr-lang-switch .is-current')).toHaveText('বাংলা', { timeout: 30000 });
    // Clean up: deleting the copy also removes the link.
    await page.evaluate(async (id) => {
      await fetch(window.bepariBoot.root + 'pages/' + id, { method: 'DELETE', credentials: 'same-origin', headers: { 'X-WP-Nonce': window.bepariBoot.nonce } });
    }, copyId);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});
