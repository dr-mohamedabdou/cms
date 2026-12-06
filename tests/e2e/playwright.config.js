// Accessibility and keyboard end-to-end tests (ADR-024). Development and CI only.
import { defineConfig, devices } from '@playwright/test';

const port = process.env.E2E_PORT ?? '8099';
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig({
    testDir: './specs',
    // The specs share one installed site, so they run one at a time.
    workers: 1,
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    retries: 0,
    reporter: process.env.CI ? [['list'], ['github']] : 'list',
    use: {
        baseURL,
        trace: 'off',
        screenshot: 'only-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: {
        command: 'sh server/serve.sh',
        url: `${baseURL}/login`,
        env: { E2E_PORT: port, E2E_BASE_URL: baseURL },
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
        stdout: 'ignore',
        stderr: 'pipe',
    },
});
