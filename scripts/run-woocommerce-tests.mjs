import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';
import { readFileSync, unlinkSync } from 'node:fs';
import { root, wp } from './wp-env.mjs';
import { seed } from './seed-woocommerce.mjs';

const pluginPath = '/var/www/html/wp-content/plugins/robokassa';


function build(args) {
  const result = spawnSync('python3', ['scripts/build-release.py', ...args], { cwd: root, stdio: 'inherit' });
  if (result.status !== 0) throw new Error('release build failed');
}

wp(['plugin', 'activate', 'woocommerce', 'robokassa']);
wp(['rewrite', 'structure', '/%postname%/']);
wp(['option', 'update', 'woocommerce_custom_orders_table_data_sync_enabled', 'no']);
if (process.argv.includes('--release')) {
  build(['--slug', 'robokassa-release', '--output', 'artifacts/robokassa-release-smoke.zip']);
  build(['--slug', 'robokassa-release', '--output', 'artifacts/robokassa-release-repeat.zip']);
  const repeatedArchive = resolve(root, 'artifacts/robokassa-release-repeat.zip');
  if (!readFileSync(resolve(root, 'artifacts/robokassa-release-smoke.zip')).equals(readFileSync(repeatedArchive))) {
    throw new Error('release archive is not reproducible');
  }
  unlinkSync(repeatedArchive);
  wp(['plugin', 'deactivate', 'robokassa']);
  try {
    for (const hpos of ['no', 'yes']) {
      wp(['wc', 'hpos', 'sync']);
      wp(['option', 'update', 'woocommerce_custom_orders_table_enabled', hpos]);
      for (const revision of ['95fef00', 'f573836']) {
        build(['--revision', revision, '--slug', 'robokassa-release', '--output', 'artifacts/robokassa-upgrade-from.zip']);
        wp(['plugin', 'deactivate', 'robokassa-release'], { allowFailure: true });
        wp(['plugin', 'install', `${pluginPath}/artifacts/robokassa-upgrade-from.zip`, '--force', '--activate']);
        wp(['eval-file', `${pluginPath}/tests/WooCommerce/upgrade-fixture.php`]);
        wp(['plugin', 'install', `${pluginPath}/artifacts/robokassa-release-smoke.zip`, '--force']);
        wp(['plugin', 'activate', 'robokassa-release']);
        wp(['eval-file', `${pluginPath}/tests/WooCommerce/upgrade-assert.php`]);
      }
      wp(['eval-file', `${pluginPath}/tests/WooCommerce/run.php`]);
      wp(['eval-file', `${pluginPath}/tests/WooCommerce/result-url2-contract.php`]);
      wp(['eval-file', `${pluginPath}/tests/WooCommerce/checkout-request-contract.php`]);
    }
    const browser = spawnSync(process.execPath, ['scripts/run-browser-tests.mjs'], {
      cwd: root,
      env: { ...process.env, ROBOKASSA_PACKAGED_SLUG: 'robokassa-release' },
      stdio: 'inherit',
    });
    if (browser.status !== 0) throw new Error('packaged checkout browser smoke failed');
  } finally {
    wp(['plugin', 'deactivate', 'robokassa-release'], { allowFailure: true });
    wp(['plugin', 'delete', 'robokassa-release'], { allowFailure: true });
    wp(['plugin', 'activate', 'robokassa']);
  }
} else {
  for (const hpos of ['no', 'yes']) {
    wp(['wc', 'hpos', 'sync']);
    wp(['option', 'update', 'woocommerce_custom_orders_table_enabled', hpos]);
    wp(['eval-file', `${pluginPath}/tests/WooCommerce/run.php`]);
    wp(['eval-file', `${pluginPath}/tests/WooCommerce/result-url2-contract.php`]);
    wp(['eval-file', `${pluginPath}/tests/WooCommerce/checkout-request-contract.php`]);
    const concurrency = spawnSync(process.execPath, ['scripts/run-concurrency-tests.mjs'], { cwd: root, stdio: 'inherit' });
    if (concurrency.status !== 0) throw new Error('concurrency test failed');
  }
  seed();
}
