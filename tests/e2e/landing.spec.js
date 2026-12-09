const { test, expect } = require('@playwright/test');
const fs = require('fs');

const fixture = JSON.parse(fs.readFileSync(process.env.BPR_E2E_FIXTURE, 'utf8'));

// "৳1,350" -> 1350
const amount = (text) => Number(String(text).replace(/[^\d.]/g, '')) || 0;

test.describe('the buyer confirms by the SMS link', () => {
  test('opening the link shows the order; pressing yes confirms it', async ({ page }, testInfo) => {
    expect(fixture.confirmUrl, 'the fixture made an order with a link').toContain('bprc=');
    await page.goto(fixture.confirmUrl);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Your order BP-');
    await expect(page.getByText('E2E Buyer')).toBeVisible();
    await page.setViewportSize({ width: 375, height: 800 });
    await page.screenshot({ path: testInfo.outputPath('confirm-page.png'), fullPage: true });
    await page.getByRole('button', { name: 'Yes, confirm the order' }).click();
    await expect(page.getByText('Your order is confirmed')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Cancel this order' })).toHaveCount(0);
    // Reloading does not send the answer again.
    await page.reload();
    await expect(page.getByText('Your order is confirmed')).toBeVisible();

    const bad = fixture.confirmUrl.replace(/\.[a-f0-9]+$/, '.0000000000');
    const response = await page.goto(bad);
    expect(response.status()).toBe(404);
    await expect(page.getByText('This link is not valid')).toBeVisible();
  });
});

test.describe('fast landing page', () => {
  test('only Bepari\'s scripts load; the pixels come after the page', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(fixture.confirmPageUrl);
    await expect(page.locator('.bpr-landing')).toBeVisible();
    const scripts = await page.locator('script[src]').evaluateAll((nodes) => nodes.map((node) => node.src));
    expect(scripts.filter((src) => /jquery|woocommerce\/assets|wp-emoji/.test(src)), 'no theme or plugin scripts').toEqual([]);
    expect(scripts.some((src) => /\/plugins\/[^/]+\/assets\/landing\.js/.test(src))).toBe(true);
    // The pixel calls still go out once its library is in.
    const pixels = await page.evaluate(() => ({ fbq: typeof window.fbq, gtag: typeof window.gtag }));
    if (pixels.fbq === 'function') {
      await expect.poll(() => page.locator('script[src*="fbevents.js"]').count()).toBe(1);
    }
    if (pixels.gtag === 'function') {
      await expect.poll(() => page.locator('script[src*="googletagmanager.com/gtag/js"]').count()).toBe(1);
    }
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});

test.describe('reviews after delivery', () => {
  test('the buyer reviews with a photo; the seller puts it on the page', async ({ page }, testInfo) => {
    test.setTimeout(120000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    expect(fixture.reviewUrl, 'the fixture made a delivered order').toContain('bprrv=');
    await page.setViewportSize({ width: 375, height: 800 });
    await page.goto(fixture.reviewUrl);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('How was');
    await page.locator('label[for="bpr-star-4"]').click();
    await page.getByLabel('A few words (optional)').fill('E2E review: arrived fast and well packed.');
    // A real photo: a tiny red PNG.
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEklEQVR4nGP4z8CAFWEXHbQKADxdB/nMVzMlAAAAAElFTkSuQmCC', 'base64');
    await page.getByLabel('A photo (optional)').setInputFiles({ name: 'jar.png', mimeType: 'image/png', buffer: png });
    await page.screenshot({ path: testInfo.outputPath('review-form.png'), fullPage: true });
    await page.getByRole('button', { name: 'Send my review' }).click();
    await expect(page.getByText('We have your review')).toBeVisible();

    // The seller approves it and shows it on the page.
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(fixture.loginUrl);
    await page.fill('#user_login', fixture.user);
    await page.fill('#user_pass', fixture.password);
    await page.click('#wp-submit');
    await page.waitForURL(/wp-admin/);
    await page.goto(`${fixture.adminUrl}#/reviews`);
    const row = page.locator('.bpr-review-row', { hasText: 'E2E review: arrived fast' });
    await expect(row).toBeVisible({ timeout: 20000 });
    await expect(row.locator('img')).toHaveAttribute('src', /jar/);
    await expect(row.locator('.bpr-review-stars')).toHaveAttribute('aria-label', '4 of 5 stars');
    await page.screenshot({ path: testInfo.outputPath('reviews-screen.png'), fullPage: true });
    await row.getByRole('button', { name: 'Show on the page' }).click();
    await expect(page.getByText("Added to the page's reviews.")).toBeVisible({ timeout: 20000 });
    await page.goto(fixture.confirmPageUrl);
    const card = page.locator('.bpr-review-card', { hasText: 'E2E review: arrived fast' });
    await expect(card).toBeVisible();
    await expect(card.locator('.bpr-verified')).toBeVisible();
    await expect(card.locator('img')).toBeVisible();
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});

test.describe('offer after the order', () => {
  test('one tap adds the product to the same order', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    expect(fixture.upsellUrl, 'the fixture made an order to answer').toContain('bpr_order=');
    await page.goto(fixture.upsellUrl);
    const card = page.locator('[data-upsell]');
    await expect(card).toContainText('E2E Extra Jar');
    await expect(card).toContainText('same parcel');
    const before = amount(await page.locator('[data-thanks-total]').textContent());
    await page.setViewportSize({ width: 375, height: 800 });
    await card.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('upsell.png') });
    await card.getByRole('button', { name: 'Yes, add it to my order' }).click();
    await expect(card.locator('[data-upsell-msg]')).toContainText('Added to your order');
    await expect(card.locator('[data-upsell-actions]')).toBeHidden();
    expect(amount(await page.locator('[data-thanks-total]').textContent())).toBe(before + 150);
    // Opened again, the order has it and the offer is not shown twice.
    await page.reload();
    await expect(page.locator('[data-upsell]')).toHaveCount(0);
    await expect(page.locator('.bpr-thanks-items')).toContainText('E2E Extra Jar');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});

test.describe('discount for paying now', () => {
  test('choosing bKash shows the discount; cash on delivery does not', async ({ page }) => {
    await page.goto(fixture.advanceUrl);
    const bkash = page.locator('.bpr-pay', { hasText: 'bKash' });
    await expect(bkash.locator('.bpr-pay-save')).toContainText('30');
    const row = page.locator('[data-prepaid-row]');
    await expect(row).toBeHidden();
    const codTotal = amount(await page.locator('[data-total]').textContent());
    await bkash.click();
    await expect(row).toBeVisible();
    await expect(page.locator('[data-prepaid]')).toContainText('30');
    expect(amount(await page.locator('[data-total]').textContent())).toBe(codTotal - 30);
    // Paying in full needs no advance.
    await expect(page.locator('[data-advance]')).toBeHidden();
    await page.locator('.bpr-pay', { hasText: 'Cash on delivery' }).click();
    await expect(row).toBeHidden();
    expect(amount(await page.locator('[data-total]').textContent())).toBe(codTotal);
  });
});

test.describe('order tracking page', () => {
  test('the buyer finds the order by phone and order number', async ({ page }, testInfo) => {
    const number = decodeURIComponent(fixture.confirmUrl.split('bprc=')[1]).split('.')[0];
    await page.setViewportSize({ width: 375, height: 800 });
    await page.goto('/?bprtrack=1&lang=en');
    await expect(page.getByRole('heading', { name: 'Track your order' })).toBeVisible();

    await page.getByLabel('Phone number').fill('01999000111');
    await page.getByLabel('Order number').fill('BP-000000-ZZZZ');
    await page.getByRole('button', { name: 'Show my order' }).click();
    await expect(page.getByRole('alert')).toContainText('No order matches');

    // The SMS link test before this one confirmed the order.
    await page.getByLabel('Order number').fill(number.replace('BP-', '').toLowerCase());
    await page.getByRole('button', { name: 'Show my order' }).click();
    await expect(page.getByRole('heading', { level: 2 })).toHaveText(number);
    await expect(page.locator('[aria-current="step"]')).toHaveText('Confirmed');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    await page.screenshot({ path: testInfo.outputPath('tracking.png'), fullPage: true });
  });
});

test.describe('advance on cash on delivery', () => {
  test('the buyer sends the delivery charge first, and pays the rest on delivery', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(fixture.advanceUrl);
    const box = page.locator('[data-advance]');
    await expect(box).toBeVisible();
    const shipping = amount(await page.locator('[data-shipping]').textContent());
    const total = amount(await page.locator('[data-total]').textContent());
    await expect(box.locator('[data-advance-title]')).toContainText(String(shipping));
    await expect(page.locator('[data-advance-now]')).toContainText(String(shipping));
    expect(amount(await page.locator('[data-advance-later]').textContent())).toBe(total - shipping);

    await page.locator('input[name="name"]').fill('E2E Buyer');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.locator('textarea[name="address"]').fill('House 1, Road 2');
    await page.locator('.bpr-submit').click();
    await expect(page.locator('.bpr-form-error').first()).toContainText(/Transaction ID/);
    await page.locator('input[name="advance_trx"]').fill('E2EADV' + Date.now().toString(36).toUpperCase());
    await page.screenshot({ path: testInfo.outputPath('advance.png'), fullPage: true });
    await page.locator('.bpr-submit').click();
    await page.waitForURL(/bpr_order=/, { timeout: 30000 });
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});

test.describe('landing page with several products', () => {
  test('tick products, set quantities, pick the area and order', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(fixture.manyUrl);
    const cards = page.locator('[data-pick]');
    await expect(cards).toHaveCount(3);
    const addon = page.locator(`[data-pick="${fixture.addonId}"]`);
    const small = page.locator(`[data-pick="${fixture.variations.S}"]`);
    const large = page.locator(`[data-pick="${fixture.variations.L}"]`);
    const lines = page.locator('[data-lines] li');
    const subtotal = page.locator('[data-subtotal]');
    const total = page.locator('[data-total]');

    // The page starts with the ticked product and the first delivery area.
    await expect(addon.locator('[data-pick-check]')).toBeChecked();
    await expect(small.locator('[data-pick-check]')).not.toBeChecked();
    await expect(lines).toHaveCount(1);
    await expect(subtotal).toContainText('200');
    await expect(total).toContainText('285');

    // Pressing + on a card ticks it.
    await small.locator('[data-pick-inc]').click();
    await expect(small.locator('[data-pick-check]')).toBeChecked();
    await expect(small.locator('[data-pick-qty]')).toHaveValue('2');
    await expect(lines).toHaveCount(2);
    await expect(subtotal).toContainText('1,200');
    // Three pieces reach the quantity step.
    await expect(page.locator('[data-tier]')).toContainText('50');
    await expect(total).toContainText('1,235');

    // Size L has 3 in stock.
    await large.locator('[data-pick-qty]').fill('9');
    await large.locator('[data-pick-qty]').dispatchEvent('change');
    await expect(large.locator('[data-pick-qty]')).toHaveValue('3');
    await large.locator('[data-pick-check]').uncheck();
    await expect(lines).toHaveCount(2);

    // The delivery area changes the total.
    await page.getByText('Dhaka city').click();
    await expect(page.locator('[data-shipping]')).toContainText('55');
    await expect(total).toContainText('1,205');

    // Coupon: 10% of the ticked products, asked again when the choice changes.
    await page.locator('#bpr-coupon-code').fill('e2e10');
    await page.locator('[data-coupon-apply]').click();
    await expect(page.locator('[data-discount]')).toContainText('120');
    await addon.locator('[data-pick-check]').uncheck();
    await expect(page.locator('[data-discount]')).toContainText('100');
    await expect(subtotal).toContainText('1,000');
    await expect(page.locator('.bpr-sticky-cta-price')).toContainText('1,000');

    // Nothing ticked: no order.
    await small.locator('[data-pick-check]').uncheck();
    await expect(page.locator('.bpr-lines-empty')).toBeVisible();
    await page.locator('input[name="name"]').fill('E2E Buyer');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.locator('.bpr-submit').click();
    await expect(page.locator('.bpr-form-error').first()).toContainText('Choose at least one product');

    await addon.locator('[data-pick-check]').check();
    await small.locator('[data-pick-check]').check();
    await expect(page.locator('[data-discount]')).toContainText('120');
    await page.screenshot({ path: testInfo.outputPath('many-desktop.png'), fullPage: true });

    // Phone width: one column, no sideways scroll.
    await page.setViewportSize({ width: 375, height: 800 });
    const first = await addon.boundingBox();
    const second = await small.boundingBox();
    expect(second.y).toBeGreaterThan(first.y + first.height - 1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    await page.screenshot({ path: testInfo.outputPath('many-phone.png'), fullPage: true });
    await page.setViewportSize({ width: 1280, height: 800 });

    // One shirt only: the other tests need the rest of the stock.
    await small.locator('[data-pick-dec]').click();
    await expect(small.locator('[data-pick-qty]')).toHaveValue('1');
    await page.locator('.bpr-submit').click();
    await page.waitForURL(/bpr_order=/, { timeout: 30000 });
    await expect(page.locator('.bpr-thanks')).toContainText('E2E Addon');
    await expect(page.locator('.bpr-thanks')).toContainText('E2E Shirt');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});

test.describe('landing page for a WooCommerce product', () => {
  test('options, add-on, coupon and order', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(fixture.url);

    // Options: the page starts on the first size and follows the choice.
    const select = page.locator('[data-variation]');
    await expect(select).toBeVisible();
    await expect(select.locator('option')).toHaveCount(2);
    await expect(page.locator('.bpr-price-now').first()).toContainText('500');

    await select.selectOption(String(fixture.variations.L));
    await expect(page.locator('.bpr-price-now').first()).toContainText('650');
    await expect(page.locator('[data-subtotal]')).toContainText('650');

    // Stock: size L has 3 in stock.
    const qty = page.locator('[name="qty"]');
    await expect(qty).toHaveAttribute('max', '3');
    await qty.fill('9');
    await qty.dispatchEvent('change');
    await expect(qty).toHaveValue('3');
    await qty.fill('2');
    await qty.dispatchEvent('change');

    // Add-on: a store product, 200.
    await page.locator('[data-bump-index="0"]').check();
    await expect(page.locator('[data-subtotal]')).toContainText('1,500');

    // Coupon: 10% of the lines.
    await expect(page.locator('#bpr-coupon-code')).toBeVisible();
    await page.locator('#bpr-coupon-code').fill('e2e10');
    await page.locator('[data-coupon-apply]').click();
    await expect(page.locator('[data-coupon-msg]')).toContainText(/applied/i);
    await expect(page.locator('[data-discount-row]')).toBeVisible();
    await expect(page.locator('[data-discount]')).toContainText('150');
    const subtotal = amount(await page.locator('[data-subtotal]').textContent());
    const shipping = amount(await page.locator('[data-shipping]').textContent());
    const total = amount(await page.locator('[data-total]').textContent());
    // Two pieces reach the first step: 50 off, shown on its own row.
    await expect(page.locator('[data-tier-row]')).toBeVisible();
    const tier = amount(await page.locator('[data-tier]').textContent());
    expect(tier).toBe(50);
    expect(total).toBe(subtotal - tier - 150 + shipping);

    // A wrong coupon shows WooCommerce's reason and takes the discount away.
    await page.locator('#bpr-coupon-code').fill('nope');
    await page.locator('[data-coupon-apply]').click();
    await expect(page.locator('[data-coupon-msg]')).toBeVisible();
    await expect(page.locator('[data-discount-row]')).toBeHidden();
    await page.locator('#bpr-coupon-code').fill('e2e10');
    await page.locator('[data-coupon-apply]').click();
    await expect(page.locator('[data-discount]')).toContainText('150');

    // Changing the quantity asks WooCommerce again.
    await qty.fill('1');
    await qty.dispatchEvent('change');
    await expect(page.locator('[data-discount]')).toContainText('85');

    // Order: name, phone and the page's own "Delivery time" field.
    await expect(page.locator('[data-field="name"]')).toContainText('Your name');
    await page.locator('select[name="custom[c_when01]"]').selectOption('Evening');
    await page.locator('input[name="name"]').fill('E2E Buyer');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.locator('.bpr-submit').click();
    await page.waitForURL(/bpr_order=/, { timeout: 30000 });
    await expect(page.locator('body')).toContainText(/BP-/);

    expect(errors, 'no JavaScript errors on the page').toEqual([]);
  });

  test('delivery charge from WooCommerce zones', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(fixture.shipUrl);
    // The district lists load when the form is first touched.
    await page.locator('input[name="name"]').focus();
    await page.waitForFunction(() => document.querySelectorAll('[data-geo="division"] option').length > 1);

    const pick = (where) => page.evaluate(([division, district]) => {
      const d = document.querySelector('[data-geo="division"]');
      d.value = division;
      d.dispatchEvent(new Event('change', { bubbles: true }));
      const s = document.querySelector('[data-geo="district"]');
      s.value = district;
      s.dispatchEvent(new Event('change', { bubbles: true }));
    }, [where.division, where.district]);
    // What the server says for this district (cost is null when no zone covers it).
    const quote = (where) => page.evaluate(async ([pageId, district]) => {
      const res = await fetch(window.bepariFront.root + 'shipping?page_id=' + pageId + '&district_id=' + district + '&qty=1&_=' + Date.now());
      return res.json();
    }, [fixture.shipPageId, where.district]);

    for (const name of ['dhaka', 'gazipur', 'sylhet']) {
      const where = fixture.districts[name];
      await pick(where);
      const q = await quote(where);
      expect(q.source).toBe('auto');
      if (q.cost !== null) {
        await expect(page.locator('[data-shipping]'), name).toContainText(String(q.cost));
      }
    }

    // Order to the last district: checkout compares the charge shown with its own.
    // Two steps: payment and the order button come after the details.
    await expect(page.locator('.bpr-submit')).toBeHidden();
    await expect(page.locator('.bpr-step-count')).toContainText('Step 1 of 2');
    await page.getByRole('button', { name: 'Next' }).click();
    await expect(page.locator('.bpr-form-error').first()).toBeVisible();
    await expect(page.locator('.bpr-submit')).toBeHidden();
    await page.locator('input[name="name"]').fill('E2E Delivery');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.getByRole('button', { name: 'Next' }).click();
    await expect(page.locator('.bpr-step-count')).toContainText('Step 2 of 2');
    await expect(page.locator('input[name="phone"]')).toBeHidden();
    await page.getByRole('button', { name: 'Back' }).click();
    await expect(page.locator('input[name="phone"]')).toHaveValue('01999000111');
    await page.getByRole('button', { name: 'Next' }).click();
    await page.locator('.bpr-submit').click();
    await page.waitForURL(/bpr_order=/, { timeout: 30000 });
    expect(errors, 'no JavaScript errors on the page').toEqual([]);
  });

  test('ad events use the product and option ids', async ({ page }) => {
    // Catch what would go to Meta, and switch the pixel on for this page only.
    await page.addInitScript(() => {
      window.__events = [];
      window.fbq = function () { window.__events.push(Array.prototype.slice.call(arguments)); };
      let config;
      Object.defineProperty(window, 'bepariFront', {
        configurable: true,
        get() { return config; },
        set(value) { config = value; config.pixels = Object.assign({}, config.pixels, { meta: '1' }); },
      });
    });
    await page.goto(fixture.url);
    const events = () => page.evaluate(() => window.__events.filter((e) => e[0] === 'track').map((e) => ({ name: e[1], ids: (e[2] || {}).content_ids, contents: (e[2] || {}).contents })));
    await expect.poll(async () => (await events()).map((e) => e.name)).toContain('ViewContent');
    const view = (await events()).find((e) => e.name === 'ViewContent');
    expect(view.ids).toEqual([String(fixture.variations.S)]);

    // Choose size L, then start the form: InitiateCheckout carries L's id.
    await page.locator('[data-variation]').selectOption(String(fixture.variations.L));
    await page.locator('input[name="name"]').focus();
    await expect.poll(async () => (await events()).map((e) => e.name)).toContain('InitiateCheckout');
    const start = (await events()).find((e) => e.name === 'InitiateCheckout');
    expect(start.ids).toEqual([String(fixture.variations.L)]);
    expect(start.contents[0].id).toBe(String(fixture.variations.L));
  });

  test('sections for phones only and larger screens only', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(fixture.url);
    await expect(page.locator('.bpr-faq').first()).toBeVisible();
    await expect(page.locator('.bpr-guarantee')).toBeHidden();

    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.bpr-guarantee')).toBeVisible();
    await expect(page.locator('.bpr-faq').first()).toBeHidden();
    // The order form shows on both.
    // One id per element: the section is #bpr-order (scroll target), the form #bpr-order-form,
    // and the quantity box outside the form belongs to it.
    await expect(page.locator('[id="bpr-order"]')).toHaveCount(1);
    expect(await page.evaluate(() => document.querySelector('[name="qty"]').form && document.querySelector('[name="qty"]').form.id)).toBe('bpr-order-form');
    await expect(page.locator('.bpr-submit')).toBeVisible();
  });

  test('sections shown only at some times or stock states', async ({ page }) => {
    await page.goto(fixture.url);
    await expect(page.locator('.bpr-rich', { hasText: 'Coming offer' })).toBeHidden();
    await expect(page.locator('.bpr-rich', { hasText: 'Back soon' })).toBeHidden();
    await expect(page.locator('.bpr-bundles')).toBeVisible();

    // A visitor whose clock is past the start sees it, even from the same (cached) HTML.
    await page.clock.install({ time: Date.now() + 31 * 24 * 3600 * 1000 });
    await page.goto(fixture.url);
    await expect(page.locator('.bpr-rich', { hasText: 'Coming offer' })).toBeVisible();
    await expect(page.locator('.bpr-rich', { hasText: 'Back soon' })).toBeHidden();
  });

  test('live words follow the chosen option', async ({ page }) => {
    await page.goto(fixture.url);
    const heading = page.locator('.bpr-product h2');
    await expect(heading).toContainText('Now ৳500');
    await page.locator('[data-variation]').selectOption(String(fixture.variations.L));
    await expect(heading).toContainText('Now ৳650');
    await expect(heading.locator('[data-bpr-token="stock"]')).toHaveText(/^\d+$/);
  });

  test('bundle cards', async ({ page }) => {
    await page.goto(fixture.url);
    const cards = page.locator('[data-bundle-qty]');
    await expect(cards).toHaveCount(3);
    await expect(page.locator('.bpr-bundle.is-popular')).toHaveAttribute('data-bundle-qty', '2');
    await expect(cards.nth(1).locator('[data-bundle-pay]')).toHaveText('৳950');

    // A card sets the quantity, and the totals follow (3 pieces: 100 off).
    await cards.nth(2).click();
    await expect(page.locator('[name="qty"]')).toHaveValue('3');
    await expect(cards.nth(2)).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-tier]')).toContainText('100');

    // Size L: the cards follow the price (3 x 650 - 100).
    await page.locator('[data-variation]').selectOption(String(fixture.variations.L));
    await expect(cards.nth(2).locator('[data-bundle-pay]')).toHaveText('৳1,850');
  });

  test('several add-ons', async ({ page }) => {
    await page.goto(fixture.url);
    await expect(page.locator('[name="bump"]')).toHaveCount(2);
    const sub = async () => amount(await page.locator('[data-subtotal]').textContent());
    const base = await sub();
    await page.locator('[data-bump-index="1"]').check();
    await expect(page.locator('[data-subtotal]')).toContainText(String(base + 30));
    await page.locator('[data-bump-index="0"]').check();
    await expect(page.locator('[data-subtotal]')).toContainText(String(base + 230));
    await page.locator('[data-bump-index="1"]').uncheck();
    await expect(page.locator('[data-subtotal]')).toContainText(String(base + 200));
  });

  test('quantity steps', async ({ page }) => {
    await page.goto(fixture.url);
    const steps = page.locator('[data-tier-qty]');
    await expect(steps).toHaveCount(2);
    await expect(page.locator('[data-tier-row]')).toBeHidden();

    await page.locator('[data-tier-qty="3"]').click();
    await expect(page.locator('[name="qty"]')).toHaveValue('3');
    await expect(page.locator('[data-tier-qty="3"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-tier]')).toContainText('100');
    const subtotal = amount(await page.locator('[data-subtotal]').textContent());
    const shipping = amount(await page.locator('[data-shipping]').textContent());
    await expect(page.locator('[data-total]')).toContainText(String(subtotal - 100 + shipping).replace(/\B(?=(\d{3})+(?!\d))/g, ','));

    // Back to one piece: no step.
    await page.locator('[name="qty"]').fill('1');
    await page.locator('[name="qty"]').dispatchEvent('change');
    await expect(page.locator('[data-tier-row]')).toBeHidden();
    await expect(page.locator('[data-tier-qty="3"]')).toHaveAttribute('aria-pressed', 'false');
  });

  test('gallery and rating', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(fixture.url);

    // Three pictures: the main one and two from the gallery.
    const thumbs = page.locator('.bpr-thumb');
    await expect(thumbs).toHaveCount(3);
    const main = page.locator('.bpr-hero-media > img');
    await expect(main).toHaveAttribute('src', /bpr-e2e-front/);
    await expect(thumbs.first()).toHaveAttribute('aria-current', 'true');

    await thumbs.nth(1).click();
    await expect(main).toHaveAttribute('src', /bpr-e2e-back/);
    await expect(thumbs.nth(1)).toHaveAttribute('aria-current', 'true');
    await expect(thumbs.first()).not.toHaveAttribute('aria-current', 'true');

    // Choosing size L shows that variation's own picture; the thumbnails stay.
    await page.locator('[data-variation]').selectOption(String(fixture.variations.L));
    await expect(main).toHaveAttribute('src', /bpr-e2e-variation/);
    await expect(thumbs).toHaveCount(3);

    // Search engines get the same facts as Product data in <head>.
    const ld = await page.evaluate(() => {
      const node = document.querySelector('head script[type="application/ld+json"]');
      return node ? JSON.parse(node.textContent) : null;
    });
    expect(ld && ld['@type']).toBe('Product');
    expect(ld.name).toBe('E2E Shirt');
    expect(ld.offers['@type']).toBe('AggregateOffer');
    expect([ld.offers.lowPrice, ld.offers.highPrice]).toEqual(['500.00', '650.00']);
    expect(ld.aggregateRating.reviewCount).toBe(3);
    expect(ld.image.length).toBe(3);

    // The product's real rating counts every approved review (5, 4 and 3 stars): 4.0 from 3.
    await expect(page.locator('.bpr-rating')).toContainText('4.0');
    await expect(page.locator('.bpr-rating')).toContainText('(3)');
    expect(errors, 'no JavaScript errors on the page').toEqual([]);
  });

  test('a cached page with an old price corrects itself, and shows the real stock', async ({ page }) => {
    // Serve the page as an old cache would: a lower price baked into the HTML.
    await page.route('**/offer/e2e-bepari/**', async (route) => {
      const response = await route.fetch();
      let body = await response.text();
      body = body.replace(/"price":500(\.0+)?,/, '"price":1,').replace(/৳500/g, '৳1');
      await route.fulfill({ response, body });
    });
    await page.goto(fixture.url);
    // The live check fixes the price shown, before the buyer does anything.
    await expect(page.locator('.bpr-price-now').first()).toContainText('500');
    expect(await page.evaluate(() => window.bepariFront.price)).toBe(500);

    // Low stock from the real numbers (other tests may have bought some): ask the live check.
    const live = await page.evaluate(async (pageId) => (await fetch(window.bepariFront.root + 'live?page_id=' + pageId + '&_=' + Date.now())).json(), fixture.pageId);
    const small = live.variations.find((row) => row.id === fixture.variations.S);
    await expect(page.locator('[data-stock-hint]')).toContainText('Only ' + small.stock + ' left');
    await page.locator('[data-variation]').selectOption(String(fixture.variations.L));
    await expect(page.locator('[data-stock-hint]')).toContainText(/Only \d left/);
  });

  test('a stale price is caught before the order is placed', async ({ page }) => {
    await page.goto(fixture.url);
    await page.waitForLoadState('networkidle');
    // Pretend the page came from a cache with an old price.
    await page.evaluate(() => {
      window.bepariFront.price = 1;
      document.querySelectorAll('.bpr-price-now').forEach((el) => { el.textContent = '৳1'; });
    });
    await page.locator('input[name="name"]').fill('E2E Buyer');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.locator('.bpr-submit').click();
    await expect(page.locator('.bpr-form-error')).toBeVisible();
    await expect(page.locator('.bpr-form-error')).toContainText(/price changed/i);
    // The page now shows the real price.
    await expect(page.locator('.bpr-price-now').first()).toContainText('500');
    await expect(page).not.toHaveURL(/bpr_order=/);
  });
});

test.describe('newer section looks and the order button', () => {
  test('a copied tabs section switches its own panels, by tap and by arrow keys', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(fixture.looksUrl);
    const first = page.locator('.bpr-tabs').nth(0);
    const second = page.locator('.bpr-tabs').nth(1);
    await second.getByRole('tab', { name: 'Delivery' }).click();
    await expect(second.getByRole('tabpanel')).toHaveText('Second panel text.');
    await expect(first.getByRole('tabpanel')).toHaveText('First panel text.');
    await page.keyboard.press('ArrowRight');
    await expect(second.getByRole('tab', { name: 'About' })).toBeFocused();
    await expect(second.getByRole('tabpanel')).toHaveText('First panel text.');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('a phone in Bangla digits is sent in English ones; the delivery charge shows by the button', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(fixture.looksUrl);
    await expect(page.locator('.bpr-assurance')).toHaveText('Pay when it arrives.');
    await expect(page.locator('.bpr-sticky-cta a')).toHaveText('Buy it now');
    const hint = page.locator('[data-ship-hint]');
    await expect(hint).toBeHidden();
    await page.locator('input[name="name"]').fill('E2E Bangla');
    await page.waitForFunction(() => document.querySelectorAll('[data-geo="division"] option').length > 1);
    const where = fixture.districts.sylhet;
    await page.locator('[data-geo="division"]').selectOption(where.division);
    await page.locator('[data-geo="district"]').selectOption(where.district);
    // The same amount as in the order summary.
    const charge = (await page.locator('[data-shipping]').innerText()).trim();
    expect(charge).toMatch(/[1-9]/);
    await expect(hint).toHaveText(`Delivery to your area: ${charge}`);
    const phone = page.locator('input[name="phone"]');
    await phone.pressSequentially('০১৯৯৯০০০১১১');
    await expect(phone).toHaveValue('01999000111');
    await page.locator('[name="address"]').fill('Road 1, House 2');
    // The order is stopped on its way out: earlier tests use up this phone's order limit.
    let sent = null;
    await page.route(/bepari\/v1\/checkout/, async (route) => {
      sent = route.request().postDataJSON();
      await route.fulfill({ status: 429, json: { code: 'bepari_e2e', message: 'Stopped by the test.' } });
    });
    await page.locator('.bpr-submit').click();
    await expect.poll(() => sent && sent.phone).toBe('01999000111');
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  for (const [name, width, perRow] of [['phone', 390, 1], ['tablet', 800, 2], ['laptop', 1366, 4], ['large', 1920, 4]]) {
    test(`full and wide sections fit a ${name} screen`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width, height: 900 });
      await page.goto(fixture.looksUrl);
      const seen = await page.evaluate(() => document.documentElement.clientWidth);
      const full = await page.locator('.bpr-width-full').boundingBox();
      expect(Math.abs(full.x), 'full width starts at the left edge').toBeLessThanOrEqual(1);
      expect(Math.abs(full.width - seen), 'and is as wide as the screen').toBeLessThanOrEqual(1);
      const wide = await page.locator('.bpr-width-wide').boundingBox();
      expect(Math.abs(wide.width - Math.min(1440, seen))).toBeLessThanOrEqual(1);
      expect(Math.abs(wide.x - (seen - wide.width) / 2), 'wide is centred').toBeLessThanOrEqual(1);
      const tops = await page.locator('.bpr-col').evaluateAll((nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().top)));
      expect(tops.filter((top) => top === tops[0]).length, 'columns in the first row').toBe(perRow);
      expect(await page.evaluate(() => document.documentElement.scrollWidth), 'nothing scrolls sideways').toBeLessThanOrEqual(seen);
      await page.screenshot({ path: testInfo.outputPath(`looks-${name}.png`), fullPage: true });
    });
  }
});

test.describe('several written products', () => {
  test('required stays, optional adds, and the total follows', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(fixture.cartUrl);
    const card = (id) => page.locator(`[data-pick="${id}"]`);
    const sub = page.locator('[data-subtotal]');
    await expect(card(111111).locator('[data-pick-check]')).toBeChecked();
    await expect(card(111111).locator('[data-pick-check]')).toBeDisabled();
    await expect(card(111111).locator('.bpr-pick-included')).toHaveText('Included');
    await expect(card(222222).locator('[data-pick-check]')).toBeChecked();
    await expect(card(333333).locator('[data-pick-check]')).not.toBeChecked();
    expect(amount(await sub.innerText())).toBe(550);
    await card(333333).locator('[data-pick-check]').check();
    await expect.poll(async () => amount(await sub.innerText())).toBe(630);
    await card(222222).locator('[data-pick-check]').uncheck();
    await expect.poll(async () => amount(await sub.innerText())).toBe(580);
    await card(111111).locator('[data-pick-inc]').click();
    await expect.poll(async () => amount(await sub.innerText())).toBe(1080);
    await page.screenshot({ path: testInfo.outputPath('written-products.png'), fullPage: true });

    let sent = null;
    await page.route(/bepari\/v1\/checkout/, async (route) => {
      sent = route.request().postDataJSON();
      await route.fulfill({ status: 429, json: { code: 'bepari_e2e', message: 'Stopped by the test.' } });
    });
    await page.locator('input[name="name"]').fill('E2E Cart');
    await page.locator('input[name="phone"]').fill('01999000111');
    await page.locator('.bpr-submit').click();
    await expect.poll(() => sent && sent.items).toEqual([{ id: 111111, qty: 2 }, { id: 333333, qty: 1 }]);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });

  test('the confirmation on a screen of its own, and on a store page', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(fixture.cartThanksUrl);
    await expect(page.locator('.bpr-thanks')).toContainText('Honey jar');
    await expect(page.locator('.bpr-hero, .bpr-form, .bpr-sticky-cta')).toHaveCount(0);
    await page.screenshot({ path: testInfo.outputPath('thanks-separate.png'), fullPage: true });

    expect(fixture.wpThanksUrl).toContain('e2e-bepari-thank-you');
    await page.goto(fixture.wpThanksUrl);
    await expect(page.getByText('Our own thank-you words.')).toBeVisible();
    await expect(page.locator('.bpr-thanks')).toHaveCount(1);
    await expect(page.locator('.bpr-thanks')).toContainText('Honey jar');
    await page.screenshot({ path: testInfo.outputPath('thanks-wp-page.png'), fullPage: true });
    // Without the key the page is just itself.
    await page.goto(fixture.wpThanksUrl.split('?')[0]);
    await expect(page.getByText('Our own thank-you words.')).toBeVisible();
    await expect(page.locator('.bpr-thanks')).toHaveCount(0);
    expect(errors, 'no JavaScript errors').toEqual([]);
  });
});
