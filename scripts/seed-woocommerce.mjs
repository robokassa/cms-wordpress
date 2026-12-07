import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { root, wp } from './wp-env.mjs';

export function seed() {
  const result = wp(['eval-file', '/var/www/html/wp-content/plugins/robokassa/tests/WooCommerce/seed.php'], { capture: true });
  const match = result.stdout.match(/ROBOKASSA_FIXTURES=(\{.*\})/);
  if (!match) throw new Error(`fixtures were not created: ${result.stdout}\n${result.stderr}`);
  mkdirSync(resolve(root, 'test-results'), { recursive: true });
  const data = JSON.parse(match[1]);
  writeFileSync(resolve(root, 'test-results/fixtures.json'), JSON.stringify(data, null, 2));
  return data;
}

export default async function globalSetup() {
  seed();
}
