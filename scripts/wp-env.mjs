import { spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

export const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');

export function wpEnv(args, { capture = false, allowFailure = false } = {}) {
  const result = spawnSync(resolve(root, 'node_modules/.bin/wp-env'), args, {
    cwd: root,
    env: { ...process.env, WP_ENV_HOME: resolve(root, '.wp-env-home') },
    encoding: 'utf8',
    stdio: capture ? 'pipe' : 'inherit',
  });
  if (result.error) throw result.error;
  if (result.status !== 0 && !allowFailure) {
    throw new Error(`wp-env exited with ${result.status}: ${capture ? result.stderr + result.stdout : args.join(' ')}`);
  }
  return result;
}

export function wp(args, options) {
  return wpEnv(['run', 'tests-cli', 'wp', ...args], options);
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  process.exit(wpEnv(process.argv.slice(2), { allowFailure: true }).status ?? 1);
}
