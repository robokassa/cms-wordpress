import { spawnSync } from 'node:child_process';
import { resolve } from 'node:path';
import { root } from './wp-env.mjs';

const args = process.argv.slice(2);
const command = args[0] === 'install' ? ['install', 'chromium', ...args.slice(1)] : ['test', ...args];
const result = spawnSync(resolve(root, 'node_modules/.bin/playwright'), command, {
  cwd: root,
  env: { ...process.env, PLAYWRIGHT_BROWSERS_PATH: resolve(root, '.cache/ms-playwright') },
  stdio: 'inherit',
});
if (result.error) throw result.error;
process.exit(result.status ?? 1);
