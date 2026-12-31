import { defineConfig, devices } from '@playwright/test';

/** Only for fixture.test.js. Some of these tests must fail. */
export default defineConfig({
  testDir: '.',
  testMatch: 'fixture.spec.js',
  outputDir: process.env.GS_META_OUTPUT,
  fullyParallel: true,
  workers: 2,
  timeout: 15_000,
  expect: { timeout: 2_000 },
  reporter: 'json',
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
    { name: 'webkit', use: { ...devices['Desktop Safari'] } },
  ],
});
