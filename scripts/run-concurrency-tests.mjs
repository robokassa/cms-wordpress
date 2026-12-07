import { spawn } from 'node:child_process';
import { resolve } from 'node:path';
import { root, wp } from './wp-env.mjs';

const path = '/var/www/html/wp-content/plugins/robokassa/tests/WooCommerce';
const worker = (mode) => new Promise((resolveWorker, reject) => {
  const child = spawn(resolve(root, 'node_modules/.bin/wp-env'), ['run', 'tests-cli', 'wp', 'eval-file', `${path}/concurrency-worker.php`], {
    cwd: root,
    env: { ...process.env, WP_ENV_HOME: resolve(root, '.wp-env-home') },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  let output = '';
  child.stdout.on('data', (data) => { output += data; });
  child.stderr.on('data', (data) => { output += data; });
  child.on('error', reject);
  const expected = mode === 'mismatch' ? /CONCURRENCY_RESULT=robokassa_result_context_mismatch/ : /CONCURRENCY_RESULT=OK\d+/;
  child.on('close', (code) => code === 0 && expected.test(output) ? resolveWorker(output) : reject(new Error(output)));
});
for (const mode of ['paid', 'mismatch']) {
  wp(['eval-file', `${path}/concurrency-fixture.php`, mode]);
  await Promise.all([worker(mode), worker(mode)]);
  wp(['eval-file', `${path}/concurrency-assert.php`]);
}
