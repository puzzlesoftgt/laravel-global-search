import { execFileSync } from 'node:child_process';
import { readFileSync, realpathSync } from 'node:fs';
import { test, expect } from './support/test.js';
import { installedVersions, packageDir } from './support/server.js';

test('the intended versions are under test', async ({ browser, page, palette, request }, testInfo) => {
  // The answer of the running application, compared with the files on disk.
  const { package: directory, ...running } = await (await request.get('/versions')).json();
  expect(running).toEqual({
    php: execFileSync(process.env.GS_PHP || 'php', ['-r', 'echo PHP_VERSION;']).toString(),
    ...installedVersions(),
  });
  expect(realpathSync(directory).toLowerCase()).toBe(realpathSync(packageDir).toLowerCase());

  const locked = JSON.parse(readFileSync('package-lock.json', 'utf8')).packages;
  const installed = name => JSON.parse(readFileSync(`node_modules/${name}/package.json`, 'utf8')).version;
  for (const name of ['@playwright/test', 'playwright-core', 'bootstrap']) expect(installed(name), name).toBe(locked[`node_modules/${name}`].version);

  const versions = { ...running, [testInfo.project.name]: browser.version(), playwright: installed('@playwright/test'), node: process.versions.node };
  console.log(`VERSIONS ${JSON.stringify(versions)}`);
  testInfo.annotations.push({ type: 'versions', description: JSON.stringify(versions) });

  for (const name of ['php', 'laravel', 'livewire']) {
    const expected = process.env[`GS_EXPECT_${name.toUpperCase()}`];
    if (expected) expect(`${versions[name]}.`, name).toMatch(new RegExp(`^${expected.replaceAll('.', '\\.')}\\.`));
  }
  await palette.visit('/one');
  await expect(page.locator('h1')).toHaveText('one');
});
