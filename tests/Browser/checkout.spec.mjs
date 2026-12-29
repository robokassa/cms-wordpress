import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { wp } from '../../scripts/wp-env.mjs';

const fixtures = JSON.parse(readFileSync(new URL('../../test-results/fixtures.json', import.meta.url), 'utf8'));

for (const type of ['classic', 'blocks']) {
  test(`${type}: checkout creates an order and submits only to a provider fixture`, async ({ page }) => {
    wp(['option', 'update', 'woocommerce_checkout_page_id', String(fixtures[`${type}Id`])]);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const blockAssets = [];
    page.on('response', (response) => {
      if (new URL(response.url()).pathname.endsWith('/assets/js/robokassa-blocks.js')) blockAssets.push({ url: response.url(), status: response.status() });
    });
    let payment;
    await page.route(/https:\/\/(?:[^/]+\.)?(?:robokassa\.(?:ru|kz|com)|roboxchange\.com)\//, async (route) => {
      if (route.request().isNavigationRequest()) payment = route.request().postData();
      await route.fulfill({ contentType: 'text/html', body: '<h1>Payment provider fixture</h1>' });
    });
    await page.goto(`/?add-to-cart=${fixtures.productId}`);
    await page.goto(fixtures[`${type}Url`]);
    if (type === 'classic') {
      await expect(page.locator('form.checkout')).toBeVisible();
      for (const [name, value] of Object.entries({ billing_first_name: 'Fixture', billing_last_name: 'Buyer', billing_address_1: 'Test address 1', billing_city: 'Moscow', billing_state: 'Moscow', billing_postcode: '101000', billing_phone: '79001234567', billing_email: 'fixture@example.test' })) {
        await page.locator(`[name="${name}"]`).fill(value);
      }
      await page.locator('#payment_method_robokassa').check();
      await page.locator('#place_order').click();
    } else {
      await expect(page.locator('.wp-block-woocommerce-checkout')).toBeVisible();
      const values = { email: 'fixture@example.test', 'billing-first_name': 'Fixture', 'billing-last_name': 'Buyer', 'billing-address_1': 'Test address 1', 'billing-city': 'Moscow', 'billing-state': 'Moscow', 'billing-postcode': '101000', 'billing-phone': '79001234567' };
      for (const [id, value] of Object.entries(values)) {
        const input = page.locator(`[id="${id}"]`);
        if (await input.count()) await input.fill(value);
      }
      const method = page.getByRole('radio', { name: /Robokassa/i });
      if (await method.count()) await method.first().check();
      await expect(page.locator('.robokassa-subscription-agreement')).toHaveCount(0);
      await page.getByRole('button', { name: /Place order/i }).click();
    }
    await expect(page.getByRole('heading', { name: 'Payment provider fixture' })).toBeVisible({ timeout: 20000 });
    const payload = new URLSearchParams(payment);
    expect(payload.get('MrchLogin')).toBe('fixture-merchant');
    expect(Number(payload.get('OutSum'))).toBe(100);
    expect(Number(payload.get('InvId'))).toBeGreaterThan(0);
    expect(payload.get('IsTest')).toBe('1');
    expect(payload.get('SignatureValue')).toMatch(/^[a-f0-9]{32}$/i);
    expect(errors).toEqual([]);
    if (type === 'blocks') {
      expect(blockAssets.length).toBeGreaterThan(0);
      expect(blockAssets.every((asset) => asset.status === 200)).toBe(true);
      if (process.env.ROBOKASSA_PACKAGED_SLUG) {
        expect(blockAssets.every((asset) => new URL(asset.url).pathname.includes(`/plugins/${process.env.ROBOKASSA_PACKAGED_SLUG}/assets/js/robokassa-blocks.js`))).toBe(true);
      }
    }
  });
}

test('SBP: the full QR stays visible when the payment card resizes', async ({ page, baseURL }) => {
  const form = wp(['eval', `echo (new Robokassa\\Payment\\PaymentRenderer('fixture', 'test'))->render('', [
    'MrchLogin' => 'fixture', 'OutSum' => '100.00', 'InvId' => 42, 'Email' => 'buyer@example.test'
  ], 'robokassa_sbp');`], { capture: true }).stdout;
  const assets = `${baseURL}/wp-content/plugins/${process.env.ROBOKASSA_PACKAGED_SLUG || 'robokassa'}/assets`;
  await page.route('https://auth.robokassa.ru/**', (route) => route.fulfill({
    contentType: 'application/javascript',
    body: `window.Robokassa = { pay: { startOp({ qrContainerId, qrContainerSize }) {
      const frame = document.createElement('iframe');
      frame.style.cssText = 'width:100%;border:none;height:' + qrContainerSize + 'px';
      frame.style.maxWidth = qrContainerSize + 'px';
      document.getElementById(qrContainerId).appendChild(frame);
    } } };`,
  }));
  await page.setViewportSize({ width: 402, height: 874 });
  await page.setContent(`<!doctype html>
    <link rel="stylesheet" href="${assets}/css/robokassa-redirect.css">
    <body style="margin:0;padding:0 7.5%;font-size:17px">
    ${form}<script src="${assets}/js/robokassa-redirect.js"></script>`);

  const frame = page.locator('.robokassa-sbp-qr iframe');
  for (const width of [402, 874, 320]) {
    await page.setViewportSize({ width, height: 874 });
    await expect.poll(() => frame.evaluate((iframe) => {
      const shell = iframe.closest('.robokassa-sbp-qr-shell');
      const card = shell.closest('.robokassa-sbp-card').getBoundingClientRect();
      const box = shell.getBoundingClientRect();
      const qr = iframe.getBoundingClientRect();
      const gap = parseFloat(getComputedStyle(shell).paddingLeft) + shell.clientLeft;
      const gaps = [qr.left - box.left, box.right - qr.right, qr.top - box.top, box.bottom - qr.bottom];
      return {
        fitsCard: box.left >= card.left && box.right <= card.right,
        fillsSquare: gaps.every((value) => Math.abs(value - gap) < 1),
        frameSize: [iframe.clientWidth, iframe.clientHeight],
      };
    })).toEqual({ fitsCard: true, fillsSquare: true, frameSize: [280, 280] });
  }
});

test('admin: settings are saved through the registered Settings API', async ({ page }) => {
  await page.goto('/wp-login.php');
  await expect(page.locator('#user_login')).toBeFocused();
  await page.locator('#user_login').fill('admin');
  await page.locator('#user_pass').fill('password');
  await expect(page.locator('#user_login')).toHaveValue('admin');
  await expect(page.locator('#user_pass')).toHaveValue('password');
  await page.locator('#wp-submit').click();
  await page.goto('/wp-admin/admin.php?page=robokassa_payment_main_settings_rb');
  await expect(page.locator('[name="robokassa_payment_MerchantLogin"]')).toBeVisible();
  await expect(page.locator('input[name="option_page"]')).toHaveValue('robokassa_main');
  const credentials = {
    robokassa_payment_MerchantLogin: 'fixture-merchant',
    robokassa_payment_shoppass1: 'fixture-password-one',
    robokassa_payment_shoppass2: 'fixture-password-two',
    robokassa_payment_shoppass3: 'fixture-password-three',
    robokassa_payment_testshoppass1: 'fixture-password-one',
    robokassa_payment_testshoppass2: 'fixture-password-two',
  };
  for (const [name, value] of Object.entries(credentials)) await expect(page.locator(`[name="${name}"]`)).toHaveValue(value);
  await page.locator('[name="robokassa_payment_MerchantLogin"]').fill('fixture-merchant');
  await page.locator('form[action="options.php"] input[type="submit"]').click();
  for (const [name, value] of Object.entries(credentials)) await expect(page.locator(`[name="${name}"]`)).toHaveValue(value);
});

function setOptions(options) {
  const encoded = Buffer.from(JSON.stringify(options)).toString('base64');
  wp(['eval', `$values=json_decode(base64_decode('${encoded}'),true); foreach($values as $key=>$value){update_option($key,$value);}`]);
}

for (const type of ['classic', 'blocks']) {
  test(`${type}: Robokassa markup is removed when switching to another gateway`, async ({ page }) => {
    setOptions({ robokassa_patyment_markup: '10', woocommerce_bacs_settings: { enabled: 'yes', title: 'Direct bank transfer' }, woocommerce_checkout_page_id: fixtures[`${type}Id`] });
    try {
      await page.goto(`/?add-to-cart=${fixtures.productId}`);
      await page.goto(fixtures[`${type}Url`]);
      const robo = type === 'classic' ? page.locator('#payment_method_robokassa') : page.getByRole('radio', { name: /Robokassa/i });
      const bacs = type === 'classic' ? page.locator('#payment_method_bacs') : page.getByRole('radio', { name: 'Direct bank transfer' });
      await robo.check();
      await expect(page.getByText('Наценка', { exact: true })).toBeVisible();
      const total = type === 'classic' ? page.locator('.order-total .amount') : page.locator('.wc-block-components-totals-footer-item .wc-block-components-totals-item__value');
      await expect(total).toContainText('110.00');
      await bacs.check();
      await expect(page.getByText('Наценка', { exact: true })).toHaveCount(0);
      await expect(total).toContainText('100.00');
    } finally {
      setOptions({ robokassa_patyment_markup: '0', woocommerce_bacs_settings: { enabled: 'no' } });
    }
  });
}

test('blocks: partner limits use the prospective total including markup', async ({ page }) => {
  const { createHash } = await import('node:crypto');
  const catalog = (max) => ({ version: 1, context: createHash('sha256').update('fixture-merchant|RU').digest('hex'), aliases: { PODELI: { Alias: 'PODELI', MinValue: '100', MaxValue: max } }, updated_at: Math.floor(Date.now() / 1000) });
  setOptions({
    robokassa_patyment_markup: '10',
    robokassa_payment_method_podeli_enabled: 'yes',
    woocommerce_robokassa_podeli_settings: { enabled: 'yes' },
    woocommerce_bacs_settings: { enabled: 'yes', title: 'Direct bank transfer' },
    woocommerce_checkout_page_id: fixtures.blocksId,
    woocommerce_default_gateway: 'bacs',
    robokassa_currency_catalog: catalog('110'),
  });
  wp(['eval', `$p=wc_get_product(${fixtures.productId});$p->set_regular_price('95');$p->save();`]);
  try {
    await page.goto(`/?add-to-cart=${fixtures.productId}`);
    await page.goto(fixtures.blocksUrl);
    const partner = page.getByRole('radio', { name: /Подели/i });
    await expect(partner).toBeVisible();
    await partner.check();
    await expect(page.getByText('Наценка', { exact: true })).toBeVisible();
    await expect(page.locator('.wc-block-components-totals-footer-item .wc-block-components-totals-item__value')).toContainText('104.50');
    await page.getByRole('radio', { name: 'Direct bank transfer' }).check();
    await expect(page.getByText('Наценка', { exact: true })).toHaveCount(0);
    setOptions({ robokassa_currency_catalog: catalog('100') });
    await page.reload();
    await expect(partner).toHaveCount(0);
  } finally {
    wp(['eval', `$p=wc_get_product(${fixtures.productId});$p->set_regular_price('100');$p->save();`]);
    setOptions({ robokassa_patyment_markup: '0', woocommerce_bacs_settings: { enabled: 'no' }, robokassa_payment_method_podeli_enabled: 'no', robokassa_currency_catalog: { version: 1, context: createHash('sha256').update('fixture-merchant|RU').digest('hex'), aliases: {}, updated_at: Math.floor(Date.now() / 1000) } });
  }
});
