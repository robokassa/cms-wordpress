import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/Browser',
  globalSetup: './scripts/seed-woocommerce.mjs',
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 1 : 0,
  timeout: 60000,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: process.env.ROBOKASSA_TEST_BASE_URL || 'http://localhost:8889',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
});
