import { wp, wpEnv } from './wp-env.mjs';

const path = '/var/www/html/wp-content/plugins/robokassa/tests/WooCommerce';
const workers = `
wp eval-file '${path}/concurrency-worker.php' &
first=$!
wp eval-file '${path}/concurrency-worker.php' &
second=$!
status=0
wait "$first" || status=1
wait "$second" || status=1
exit "$status"
`;

for (const mode of ['paid', 'mismatch']) {
  wp(['eval-file', `${path}/concurrency-fixture.php`, mode]);
  const result = wpEnv(['run', 'tests-cli', 'bash', '-c', workers], { capture: true });
  const output = result.stdout + result.stderr;
  const expected = mode === 'mismatch' ? /CONCURRENCY_RESULT=robokassa_result_context_mismatch/g : /CONCURRENCY_RESULT=OK\d+/g;
  if ((output.match(expected) || []).length !== 2) throw new Error(output);
  wp(['eval-file', `${path}/concurrency-assert.php`]);
}
