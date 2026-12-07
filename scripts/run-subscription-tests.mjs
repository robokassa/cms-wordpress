import { spawnSync } from 'node:child_process';
import { root, wp } from './wp-env.mjs';

const pluginPath = '/var/www/html/wp-content/plugins/robokassa';
const version = '1.8.11';
wp(['eval', `if (!defined('ROBOKASSA_TEST_ENVIRONMENT') || ROBOKASSA_TEST_ENVIRONMENT !== true) { throw new RuntimeException('требуется изолированный wp-env'); }`]);
const installed = wp(['plugin', 'get', 'flexible-subscriptions', '--format=json'], { capture: true, allowFailure: true });
const plugin = installed.status === 0 ? JSON.parse(installed.stdout) : null;
const wasActive = plugin?.status === 'active';
const originalHpos = wp(['option', 'get', 'woocommerce_custom_orders_table_enabled'], { capture: true }).stdout.trim();
const originalSync = wp(['option', 'get', 'woocommerce_custom_orders_table_data_sync_enabled'], { capture: true }).stdout.trim();

try {
  if (plugin && plugin.version !== version) throw new Error(`тесты рассчитаны на Flexible Subscriptions ${version}, установлена ${plugin.version}`);
  if (!plugin) wp(['plugin', 'install', `https://downloads.wordpress.org/plugin/flexible-subscriptions.${version}.zip`]);
  wp(['plugin', 'activate', 'woocommerce', 'robokassa', 'flexible-subscriptions']);
  wp(['wc', 'hpos', 'sync']);
  wp(['option', 'update', 'woocommerce_custom_orders_table_data_sync_enabled', 'no']);
  for (const hpos of ['no', 'yes']) {
    wp(['wc', 'hpos', 'sync']);
    wp(['option', 'update', 'woocommerce_custom_orders_table_enabled', hpos]);
    for (const scenario of ['hooks', 'lifecycle', 'timeout', 'variable', 'cancel-before-callback', 'snapshot']) {
      wp(['eval-file', `${pluginPath}/tests/WooCommerce/flexible-subscriptions.php`, scenario]);
    }
  }
  if (!process.argv.includes('--no-browser')) {
    const result = spawnSync(process.execPath, ['scripts/run-browser-tests.mjs', 'flexible-subscriptions.spec.mjs'], {
      cwd: root,
      env: { ...process.env, ROBOKASSA_TEST_SUBSCRIPTIONS: '1' },
      stdio: 'inherit',
    });
    if (result.status !== 0) throw new Error('проверки подписок в браузере завершились с ошибкой');
  }
} finally {
  wp(['wc', 'hpos', 'sync']);
  wp(['option', 'update', 'woocommerce_custom_orders_table_enabled', originalHpos]);
  wp(['option', 'update', 'woocommerce_custom_orders_table_data_sync_enabled', originalSync]);
  if (!wasActive) wp(['plugin', 'deactivate', 'flexible-subscriptions']);
}
