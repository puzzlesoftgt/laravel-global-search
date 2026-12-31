import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';

export const packageDir = path.resolve(process.env.GS_PACKAGE_DIR || '.');
const php = process.env.GS_PHP || 'php';

/** Exact versions installed next to the package under test. */
export function installedVersions() {
  const { packages } = JSON.parse(readFileSync(path.join(packageDir, 'vendor/composer/installed.json'), 'utf8'));
  const version = name => packages.find(p => p.name === name).version.replace(/^v/, '');

  return { laravel: version('laravel/framework'), livewire: version('livewire/livewire') };
}

export const livewireMajor = Number(installedVersions().livewire.split('.')[0]);

export function livewireAsset(file) {
  return readFileSync(path.join(packageDir, 'vendor/livewire/livewire/dist', file));
}

const freePort = () => new Promise((resolve, reject) => {
  const probe = createServer().once('error', reject).listen(0, '127.0.0.1', () => {
    const { port } = probe.address();
    probe.close(() => resolve(port));
  });
});

/** PHP's own server, one process per Playwright worker, with its own storage. */
export async function startServer() {
  const runtime = mkdtempSync(path.join(tmpdir(), 'gs-browser-'));
  const app = path.join(runtime, 'app');
  cpSync(path.join(packageDir, 'vendor/orchestra/testbench-core/laravel'), app, {
    recursive: true,
    filter: source => !/bootstrap[\\/]cache[\\/].+\.(php|tmp)$/.test(source),
  });
  for (const directory of ['bootstrap/cache', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views']) {
    mkdirSync(path.join(app, directory), { recursive: true });
  }

  const port = await freePort();
  const url = `http://127.0.0.1:${port}`;
  let output = '';
  // On Windows "php" can be a .bat file, which cannot be started or stopped directly. Use php.exe in GS_PHP.
  const server = spawn(php, ['-d', 'opcache.enable_cli=1', '-S', `127.0.0.1:${port}`, path.join(packageDir, 'tests/Browser/app/index.php')], {
    env: { ...process.env, GS_PACKAGE_DIR: packageDir, GS_APP_DIR: app, GS_APP_KEY: `base64:${randomBytes(32).toString('base64')}` },
    stdio: ['ignore', 'pipe', 'pipe'],
    windowsHide: true,
  });
  const collect = data => { output = (output + data).slice(-4000); };
  server.stdout.on('data', collect);
  server.stderr.on('data', collect);
  let failure = null;
  server.once('error', error => { failure = error; });
  const exited = new Promise(resolve => server.once('close', resolve));

  const stop = async () => {
    server.kill();
    if (!failure) await exited;
    rmSync(runtime, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
  };

  // The first answer also compiles the views, so that no test pays for it.
  for (let attempt = 0; ; attempt++) {
    try {
      const response = await fetch(`${url}/host`);
      if (response.ok) return { url, stop };
      throw new Error(`HTTP ${response.status}: ${(await response.text()).slice(0, 1500)}`);
    } catch (error) {
      if (failure || server.exitCode !== null || attempt === 60 || error.message.startsWith('HTTP')) {
        const end = server.exitCode === null ? 'still running' : `exit code ${server.exitCode}`;
        await stop();
        throw new Error(`The test application did not start with "${php}" (${end}, attempt ${attempt + 1}). ${failure ?? error.message}\n${output}`);
      }
      await new Promise(resolve => setTimeout(resolve, 250));
    }
  }
}
