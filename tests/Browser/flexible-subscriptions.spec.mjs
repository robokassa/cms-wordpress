import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { wp } from '../../scripts/wp-env.mjs';

test.skip(process.env.ROBOKASSA_TEST_SUBSCRIPTIONS !== '1', 'запускается через npm run test:subscriptions');

let productId;
let savedAgreement;
const agreementKeys = ['robokassa_agreement_text', 'robokassa_agreement_pd_link', 'robokassa_agreement_oferta_link'];
const fixtures = JSON.parse(readFileSync(new URL('../../test-results/fixtures.json', import.meta.url), 'utf8'));

test.beforeAll(() => {
  const saved = wp(['eval', `$keys=json_decode('${JSON.stringify(agreementKeys)}',true); $values=array(); foreach($keys as $key){$values[$key]=get_option($key,null);} echo wp_json_encode($values);`], { capture: true });
  savedAgreement = JSON.parse(saved.stdout.trim());
  const configured = Buffer.from(JSON.stringify({
    robokassa_agreement_text: 'Оплачивая подписку, я соглашаюсь на регулярные списания и принимаю <a href="%s">политику</a> и <a href="%s">оферту</a>.',
    robokassa_agreement_pd_link: 'https://shop.example.test/privacy',
    robokassa_agreement_oferta_link: 'https://shop.example.test/offer',
  })).toString('base64');
  wp(['eval', `$values=json_decode(base64_decode('${configured}'),true); foreach($values as $key=>$value){update_option($key,$value);}`], { capture: true });
  const result = wp(['eval', `$p = new WPDesk\\FlexibleSubscriptions\\Product\\SimpleSubscriptionProduct();
    $p->set_name('Robokassa browser subscription'); $p->set_status('publish');
    $p->set_regular_price('100'); $p->set_virtual(true);
    $p->update_meta_data('_fsb_subscription_interval', '1');
    $p->update_meta_data('_fsb_subscription_period', 'M'); echo $p->save();`], { capture: true });
  productId = Number(result.stdout.trim());
  expect(productId).toBeGreaterThan(0);
});

test.afterAll(() => {
  if (productId) wp(['eval', `$p=wc_get_product(${productId}); if ($p) { $p->delete(true); }`]);
  if (savedAgreement) {
    const encoded = Buffer.from(JSON.stringify(savedAgreement)).toString('base64');
    wp(['eval', `$values=json_decode(base64_decode('${encoded}'),true); foreach($values as $key=>$value){if($value===null){delete_option($key);}else{update_option($key,$value);}}`], { capture: true });
  }
});

for (const type of ['classic', 'blocks']) {
  test(`${type}: subscription checkout creates a recurring parent payment`, async ({ page }) => {
    wp(['option', 'update', 'woocommerce_checkout_page_id', String(fixtures[`${type}Id`])]);
    let orderId;
    let payment;
    const username = `robokassa-fsub-${type}-${Date.now()}`;
    const customer = wp(['eval', `echo wp_insert_user(array('user_login'=>'${username}', 'user_pass'=>'fixture-subscription-password', 'user_email'=>'${username}@example.test', 'role'=>'customer'));`], { capture: true });
    const customerId = Number(customer.stdout.trim());
    expect(customerId).toBeGreaterThan(0);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(/https:\/\/(?:[^/]+\.)?(?:robokassa\.(?:ru|kz|com)|roboxchange\.com)\//, async (route) => {
      if (route.request().isNavigationRequest()) payment = route.request().postData();
      await route.fulfill({ contentType: 'text/html', body: '<h1>Subscription provider fixture</h1>' });
    });
    try {
      await page.goto('/wp-login.php');
      await expect(page.locator('#user_login')).toBeFocused();
      await page.locator('#user_login').fill(username);
      await page.locator('#user_pass').fill('fixture-subscription-password');
      await expect(page.locator('#user_login')).toHaveValue(username);
      await expect(page.locator('#user_pass')).toHaveValue('fixture-subscription-password');
      await page.locator('#wp-submit').click();
      await page.waitForURL((url) => !url.pathname.includes('wp-login.php'), { waitUntil: 'domcontentloaded' });
      await page.goto(`/?add-to-cart=${productId}`, { waitUntil: 'domcontentloaded' });
      await page.goto(fixtures[`${type}Url`], { waitUntil: 'domcontentloaded' });
      if (type === 'classic') {
        await expect(page.locator('form.checkout')).toBeVisible();
        const values = { billing_first_name: 'Fixture', billing_last_name: 'Buyer', billing_address_1: 'Test address 1', billing_city: 'Moscow', billing_state: 'Moscow', billing_postcode: '101000', billing_phone: '79001234567', billing_email: 'fixture@example.test' };
        for (const [name, value] of Object.entries(values)) await page.locator(`[name="${name}"]`).fill(value);
        await page.locator('#payment_method_robokassa').check();
        const agreement = page.locator('.woocommerce-privacy-policy-text');
        await expect(agreement).toContainText('я соглашаюсь на регулярные списания');
        await expect(agreement.getByRole('link', { name: 'политику', exact: true })).toHaveAttribute('href', 'https://shop.example.test/privacy');
        await expect(agreement.getByRole('link', { name: 'оферту', exact: true })).toHaveAttribute('href', 'https://shop.example.test/offer');
        await expect(page.locator('input[name="payment_method"][value^="robokassa_"]')).toHaveCount(0);
        await page.locator('#place_order').click();
      } else {
        await expect(page.locator('.wp-block-woocommerce-checkout')).toBeVisible();
        await page.getByRole('radio', { name: /Robokassa/i }).check();
        const agreement = page.locator('.robokassa-subscription-agreement');
        await expect(agreement).toBeVisible();
        await expect(agreement).toContainText('я соглашаюсь на регулярные списания');
        await expect(agreement.getByRole('link', { name: 'политику', exact: true })).toHaveAttribute('href', 'https://shop.example.test/privacy');
        await expect(agreement.getByRole('link', { name: 'оферту', exact: true })).toHaveAttribute('href', 'https://shop.example.test/offer');
        await page.evaluate(async ({ normalId, subscriptionId }) => {
          const actions = window.wp.data.dispatch('wc/store/cart');
          await actions.addItemToCart(normalId, 1);
          const subscription = window.wp.data.select('wc/store/cart').getCartData().items.find((item) => item.id === subscriptionId);
          await actions.removeItemFromCart(subscription.key);
        }, { normalId: fixtures.productId, subscriptionId: productId });
        await expect(agreement).toHaveCount(0);
        await page.evaluate(async ({ normalId, subscriptionId }) => {
          const actions = window.wp.data.dispatch('wc/store/cart');
          await actions.addItemToCart(subscriptionId, 1);
          const normal = window.wp.data.select('wc/store/cart').getCartData().items.find((item) => item.id === normalId);
          await actions.removeItemFromCart(normal.key);
        }, { normalId: fixtures.productId, subscriptionId: productId });
        await expect(agreement).toBeVisible();
        const values = { email: 'fixture@example.test', 'billing-first_name': 'Fixture', 'billing-last_name': 'Buyer', 'billing-address_1': 'Test address 1', 'billing-city': 'Moscow', 'billing-state': 'Moscow', 'billing-postcode': '101000', 'billing-phone': '79001234567' };
        for (const [id, value] of Object.entries(values)) {
          const input = page.locator(`[id="${id}"]`);
          if (await input.isVisible()) await input.fill(value);
        }
        await expect(page.locator('input[value^="robokassa_"]')).toHaveCount(0);
        await page.locator('.wc-block-components-checkout-place-order-button').click();
      }
      await expect(page.getByRole('heading', { name: 'Subscription provider fixture' })).toBeVisible({ timeout: 20000 });
      const payload = new URLSearchParams(payment);
      orderId = Number(payload.get('InvId'));
      expect(orderId).toBeGreaterThan(0);
      expect(payload.get('recurring')).toBe('true');
      expect(payload.get('IsTest')).toBe('1');
      expect(Number(payload.get('OutSum'))).toBe(100);
      expect(errors).toEqual([]);
      const result = wp(['eval', `$s=wcs_get_subscriptions_for_order(${orderId});
        if (count($s)!==1 || reset($s)->is_manual()) { throw new RuntimeException('автоматическая подписка не создана'); } echo 'OK';`], { capture: true });
      expect(result.stdout.trim()).toBe('OK');
    } finally {
      if (orderId) wp(['eval', `foreach (wcs_get_subscriptions_for_order(${orderId}) as $s) { $s->delete(true); }
        $o=wc_get_order(${orderId}); if ($o) { $o->delete(true); }`]);
      wp(['user', 'delete', String(customerId), '--yes']);
    }
  });
}
