import { test, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { root, wp } from '../../scripts/wp-env.mjs';

const mainUrl = '/wp-admin/admin.php?page=robokassa_payment_main_settings_rb';
const smsUrl = '/wp-admin/admin.php?page=robokassa_payment_sms_rb';
const settingsForm = 'form[action="options.php"]';
const credentials = {
  robokassa_payment_shoppass1: 'fixture-password-one',
  robokassa_payment_shoppass2: 'fixture-password-two',
  robokassa_payment_shoppass3: 'fixture-password-three',
  robokassa_payment_testshoppass1: 'fixture-password-one',
  robokassa_payment_testshoppass2: 'fixture-password-two',
};

function setOptions(options) {
  const encoded = Buffer.from(JSON.stringify(options)).toString('base64');
  wp(['eval', `$values=json_decode(base64_decode('${encoded}'),true); foreach($values as $key=>$value){update_option($key,$value);}`], { capture: true });
}

function readOptions(names) {
  const encoded = Buffer.from(JSON.stringify(names)).toString('base64');
  const result = wp(['eval', `$names=json_decode(base64_decode('${encoded}'),true); $values=array(); foreach($names as $name){$values[$name]=get_option($name);} echo wp_json_encode($values);`], { capture: true });
  return JSON.parse(result.stdout.trim());
}

function snapshotOptions() {
  const result = wp(['eval', `if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true) { throw new RuntimeException('требуется изолированный wp-env'); }
    global $wpdb; $values=array(); foreach($wpdb->get_col("SELECT option_name FROM {$wpdb->options}") as $name){
      if(preg_match('/^(robokassa|Robokassa)/',$name)){$values[$name]=get_option($name);}
    } echo wp_json_encode($values);`], { capture: true });
  return JSON.parse(result.stdout.trim());
}

function restoreOptions(values) {
  const encoded = Buffer.from(JSON.stringify(values)).toString('base64');
  wp(['eval', `$values=json_decode(base64_decode('${encoded}'),true); global $wpdb;
    foreach($wpdb->get_col("SELECT option_name FROM {$wpdb->options}") as $name){
      if(preg_match('/^(robokassa|Robokassa)/',$name) && !array_key_exists($name,$values)){delete_option($name);}
    } foreach($values as $name=>$value){update_option($name,$value);}`], { capture: true });
}

async function capturePreview(page, name) {
  const directory = resolve(root, 'artifacts/admin-preview');
  mkdirSync(directory, { recursive: true });
  const header = page.locator('.robokassa-admin-top');
  const position = await header.boundingBox();
  const toolbarHeight = await page.locator('#wpadminbar').evaluate((element) => getComputedStyle(element).position === 'fixed' ? element.getBoundingClientRect().height : 0);
  await page.mouse.move(page.viewportSize().width - 20, 100);
  await page.mouse.wheel(0, position.y - toolbarHeight);
  await expect.poll(async () => Math.abs((await header.boundingBox()).y - toolbarHeight)).toBeLessThan(2);
  await page.screenshot({ path: resolve(directory, name) });
}

async function login(page) {
  await page.goto('/wp-login.php');
  await expect(page.locator('#user_login')).toBeFocused();
  await page.locator('#user_login').fill('admin');
  await page.locator('#user_pass').fill('password');
  await expect(page.locator('#user_login')).toHaveValue('admin');
  await expect(page.locator('#user_pass')).toHaveValue('password');
  await page.locator('#wp-submit').click();
  await page.waitForURL((url) => !url.pathname.includes('wp-login.php'));
}

async function openMain(page) {
  await login(page);
  await page.goto(mainUrl);
  await expect(page.getByRole('tab', { name: 'Подключение', exact: true })).toBeVisible();
}

async function formData(page) {
  return page.locator(settingsForm).evaluate((form) => Array.from(new FormData(form).entries()));
}

async function save(page) {
  await Promise.all([
    page.waitForURL((url) => url.pathname.endsWith('/admin.php') && url.searchParams.get('settings-updated') === 'true'),
    page.locator(`${settingsForm} input[type="submit"]`).click(),
  ]);
}

let originalOptions;
test.beforeEach(() => {
  originalOptions = snapshotOptions();
  setOptions({
    robokassa_country_code: 'RU',
    robokassa_payment_wc_robokassa_enabled: 'yes',
    robokassa_payment_test_onoff: 'true',
    robokassa_payment_MerchantLogin: 'fixture-merchant',
    ...credentials,
  });
});

test.afterEach(() => {
  if (originalOptions) restoreOptions(originalOptions);
});

test('admin: registration iframe fills its container on desktop and mobile', async ({ page }) => {
  await page.route('https://reg2.robokassa.ru/**', (route) => route.fulfill({
    contentType: 'text/html',
    body: '<h1>Registration provider fixture</h1>',
  }));
  await login(page);
  await page.goto('/wp-admin/admin.php?page=robokassa_payment_registration');
  const frame = page.locator('#robokassa-registration-frame');
  await expect(frame).toBeVisible();
  for (const width of [1280, 390]) {
    await page.setViewportSize({ width, height: 844 });
    await expect.poll(async () => {
      const container = await page.locator('.robokassa-frame-wrapper').boundingBox();
      const bounds = await frame.boundingBox();
      return Math.abs(bounds.width - container.width);
    }).toBeLessThan(1);
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
  }
});

test('admin: panel navigation and keyboard preserve the complete settings payload', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await openMain(page);
  const initial = await formData(page);
  expect(initial).toContainEqual(['option_page', 'robokassa_main']);
  for (const [name, value] of Object.entries(credentials)) expect(initial).toContainEqual([name, value]);
  expect(initial.some(([name, value]) => name === '_wpnonce' && value.length > 0)).toBe(true);
  await expect(page.locator(`${settingsForm} [data-settings-section]:visible`)).toHaveCount(1);

  for (const label of ['Способы оплаты', 'Чеки и налоги', 'Подписки', 'Дополнительно', 'Подключение']) {
    const tab = page.getByRole('tab', { name: label, exact: true });
    await tab.click();
    await expect(tab).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator(`${settingsForm} [data-settings-section]:visible`)).toHaveCount(1);
    expect(await formData(page)).toEqual(initial);
  }
  const connection = page.getByRole('tab', { name: 'Подключение', exact: true });
  await connection.focus();
  await connection.press('End');
  await expect(page.getByRole('tab', { name: 'Дополнительно', exact: true })).toBeFocused();
  await page.getByRole('tab', { name: 'Дополнительно', exact: true }).press('Home');
  await expect(connection).toBeFocused();
  await connection.press('ArrowRight');
  await expect(page.getByRole('tab', { name: 'Способы оплаты', exact: true })).toBeFocused();
  expect(await formData(page)).toEqual(initial);
  await expect(page.locator('.robokassa-save-state')).toHaveText('Изменений нет');
  expect(errors).toEqual([]);
  await page.goto(mainUrl + '#robokassa-receipts');
  await expect(page.getByRole('tab', { name: 'Чеки и налоги', exact: true })).toHaveAttribute('aria-selected', 'true');
  await page.getByRole('tab', { name: 'Дополнительно', exact: true }).click();
  await page.reload();
  await expect(page.getByRole('tab', { name: 'Дополнительно', exact: true })).toHaveAttribute('aria-selected', 'true');
  await page.getByRole('tab', { name: 'Подключение', exact: true }).click();
  await capturePreview(page, 'desktop.png');
});

test('admin: saving another panel preserves hidden credentials and fields', async ({ page }) => {
  await openMain(page);
  const newSecret = 'fixture-password-one +&"<unchanged>';
  await page.locator('[name="robokassa_payment_shoppass1"]').fill(newSecret);
  await page.getByRole('tab', { name: 'Способы оплаты', exact: true }).click();
  await page.locator('[name="RobokassaOrderPageTitle_robokassa"]').fill('Оплата Robokassa: проверка сохранения');
  await page.getByRole('tab', { name: 'Дополнительно', exact: true }).click();
  await expect(page.locator('[name="robokassa_payment_shoppass1"]')).toBeHidden();
  await expect(page.locator('[name="robokassa_payment_shoppass1"]')).toBeEnabled();
  await expect(page.locator('.robokassa-save-state')).toHaveText('Есть несохранённые изменения');
  await save(page);
  await expect(page.locator('.robokassa-save-state')).toHaveText('Изменений нет');
  expect(readOptions([...Object.keys(credentials), 'RobokassaOrderPageTitle_robokassa', 'robokassa_country_code'])).toEqual({
    ...credentials,
    robokassa_payment_shoppass1: newSecret,
    RobokassaOrderPageTitle_robokassa: 'Оплата Robokassa: проверка сохранения',
    robokassa_country_code: 'RU',
  });
  await page.getByRole('tab', { name: 'Подключение', exact: true }).click();
  await expect(page.locator('[name="robokassa_payment_shoppass1"]')).toHaveValue(newSecret);
});

test('admin: revealing a password changes visibility without changing values or dirty state', async ({ page }) => {
  await openMain(page);
  const initial = await formData(page);
  const password = page.locator('[name="robokassa_payment_shoppass1"]');
  await expect(password).toHaveAttribute('type', 'password');
  const reveal = page.getByRole('button', { name: 'Показать: Пароль магазина #1', exact: true });
  await reveal.click();
  await expect(password).toHaveAttribute('type', 'text');
  await expect(page.getByRole('button', { name: 'Скрыть: Пароль магазина #1', exact: true })).toHaveAttribute('aria-pressed', 'true');
  expect(await formData(page)).toEqual(initial);
  await page.getByRole('button', { name: 'Скрыть: Пароль магазина #1', exact: true }).click();
  await expect(password).toHaveAttribute('type', 'password');
  await expect(page.locator('.robokassa-save-state')).toHaveText('Изменений нет');
});

test('admin: cancelling navigation keeps an unsaved draft on the current page', async ({ page }) => {
  await openMain(page);
  const merchant = page.locator('[name="robokassa_payment_MerchantLogin"]');
  await merchant.fill('fixture-unsaved-draft');
  await expect(page.locator('.robokassa-save-state')).toHaveText('Есть несохранённые изменения');
  const dialogPromise = page.waitForEvent('dialog');
  const clickPromise = page.locator('.robokassa-admin-nav__item[href*="robokassa_payment_sms_rb"]').click({ noWaitAfter: true });
  const dialog = await dialogPromise;
  expect(dialog.type()).toBe('beforeunload');
  await dialog.dismiss();
  await clickPromise;
  await expect(page).toHaveURL(/page=robokassa_payment_main_settings_rb/);
  await expect(merchant).toHaveValue('fixture-unsaved-draft');
  expect(readOptions(['robokassa_payment_MerchantLogin'])).toEqual({ robokassa_payment_MerchantLogin: 'fixture-merchant' });
});

test('admin: country guidance appears only for an unsaved country change', async ({ page }) => {
  await openMain(page);
  const note = page.locator('[data-country-change-note]');
  const country = page.locator('#robokassa_country_code');
  await expect(note).toBeHidden();
  await country.selectOption('KZ');
  await expect(note).toBeVisible();
  await expect(note).toContainText('сохраните настройки');
  await expect(page.locator('.robokassa-admin-nav__item[href*="robokassa_payment_credit"]')).toBeHidden();
  await country.selectOption('RU');
  await expect(note).toBeHidden();
  await expect(page.locator('.robokassa-admin-nav__item[href*="robokassa_payment_credit"]')).toBeVisible();
  await expect(page.locator('.robokassa-save-state')).toHaveText('Изменений нет');
});

test('admin: all sections and native settings submission work without JavaScript', async ({ page, browser, baseURL }) => {
  await login(page);
  const context = await browser.newContext({ baseURL, javaScriptEnabled: false, storageState: await page.context().storageState() });
  try {
    const plain = await context.newPage();
    await plain.goto(mainUrl);
    const sections = plain.locator('[data-settings-section]');
    await expect(sections).toHaveCount(5);
    for (let i = 0; i < 5; i++) await expect(sections.nth(i)).toBeVisible();
    await expect(plain.locator(`${settingsForm} input[name="option_page"]`)).toHaveValue('robokassa_main');
    for (const [name, value] of Object.entries(credentials)) await expect(plain.locator(`[name="${name}"]`)).toHaveValue(value);
    await plain.locator('[name="RobokassaOrderPageTitle_robokassa"]').fill('Robokassa без JavaScript');
    await save(plain);
    await expect(plain.locator('[name="RobokassaOrderPageTitle_robokassa"]')).toHaveValue('Robokassa без JavaScript');
    expect(readOptions(Object.keys(credentials))).toEqual(credentials);
  } finally {
    await context.close();
  }
});

test('admin: disabling SMS preserves the edited template in the submitted payload', async ({ page }) => {
  setOptions({ robokassa_payment_sms1_enabled: 'on', robokassa_payment_sms1_text: 'Исходное сообщение' });
  await login(page);
  await page.goto(smsUrl);
  const template = page.locator('#sms1_text');
  const draft = 'Updated template for order {order_number}';
  const counter = page.locator('#counterX1');
  await expect(template).toBeEditable();
  const originalCount = await counter.innerText();
  await template.fill(draft);
  await template.press('End');
  await expect(counter).toHaveText(/^\d+$/);
  await expect(counter).not.toHaveText(originalCount);
  await page.locator('#sms1_enabled').uncheck();
  await expect(counter).toHaveText(/^\d+$/);
  await expect(template).toBeEnabled();
  await expect(template).toHaveJSProperty('readOnly', true);
  expect(await formData(page)).toContainEqual(['robokassa_payment_sms1_text', draft]);
  await save(page);
  await expect(page.locator('#sms1_enabled')).not.toBeChecked();
  await expect(template).toHaveValue(draft);
  expect(readOptions(['robokassa_payment_sms1_enabled', 'robokassa_payment_sms1_text'])).toEqual({
    robokassa_payment_sms1_enabled: '',
    robokassa_payment_sms1_text: draft,
  });
});

test('admin: mobile sections remain inside the viewport and expose the save action', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await openMain(page);
  for (const name of ['Подключение', 'Способы оплаты', 'Подписки', 'Дополнительно', 'Чеки и налоги']) {
    await page.getByRole('tab', { name, exact: true }).click();
    const layout = await page.locator('.robokassa-settings-main').evaluate((element) => ({
      scrollWidth: element.scrollWidth,
      clientWidth: element.clientWidth,
      right: element.getBoundingClientRect().right,
      viewport: window.innerWidth,
    }));
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth + 1);
    expect(layout.right).toBeLessThanOrEqual(layout.viewport + 1);
  }
  await expect(page.locator('.robokassa-save-bar input[type="submit"]')).toBeInViewport();
  await expect(page.getByRole('tab', { name: 'Чеки и налоги', exact: true })).toHaveAttribute('aria-selected', 'true');
  await capturePreview(page, 'mobile.png');
});
