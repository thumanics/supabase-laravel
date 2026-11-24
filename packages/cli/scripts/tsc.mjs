// Runs the TypeScript compiler without requiring `npm install` here: uses the
// local one when present, otherwise the one of apps/web (monorepo checkout).
import { spawnSync } from 'node:child_process';
import { existsSync, rmSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const candidates = [
  join(root, 'node_modules/typescript/bin/tsc'),
  join(root, '../../apps/web/node_modules/typescript/bin/tsc')
];
const tsc = candidates.find((path) => existsSync(path));

function run(args) {
  if (!tsc) {
    console.error('TypeScript not found: run `npm install` in packages/cli.');
    process.exit(1);
  }
  const result = spawnSync(process.execPath, [tsc, ...args], { cwd: root, stdio: 'inherit' });
  if (result.status !== 0) {
    process.exit(result.status ?? 1);
  }
}

const command = process.argv[2] ?? 'build';

if (command === 'clean') {
  rmSync(join(root, 'dist'), { recursive: true, force: true });
} else if (command === 'typecheck') {
  run(['-p', 'tsconfig.json', '--noEmit']);
} else if (command === 'build') {
  rmSync(join(root, 'dist'), { recursive: true, force: true });
  run(['-p', 'tsconfig.json']);
  mkdirSync(join(root, 'dist'), { recursive: true });
  writeFileSync(join(root, 'dist/package.json'), '{"type":"commonjs"}' + String.fromCharCode(10));
} else {
  console.error(`Unknown command: ${command}`);
  process.exit(1);
}
