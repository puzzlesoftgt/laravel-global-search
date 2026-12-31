import { defineConfig, devices } from '@playwright/test';

const ci = !!process.env.CI;

export default defineConfig({
  testDir: './tests/Browser',
  testMatch: '**/*.spec.js',
  outputDir: process.env.GS_ARTIFACTS ? `${process.env.GS_ARTIFACTS}/test-results` : './test-results',
  fullyParallel: true,
  forbidOnly: ci,
  // A retry would hide an unstable test.
  retries: 0,
  workers: Number(process.env.GS_WORKERS) || (ci ? 2 : 4),
  // Only the time to wait for something that must happen. A slow computer needs more of it.
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [
    ['list'],
    ...(process.env.GS_ARTIFACTS ? [['json', { outputFile: `${process.env.GS_ARTIFACTS}/browser.json` }]] : []),
  ],
  use: { trace: 'retain-on-failure', screenshot: 'only-on-failure' },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
    // The WebKit engine built by Playwright. It is not Safari.
    { name: 'webkit', use: { ...devices['Desktop Safari'] } },
  ],
});
