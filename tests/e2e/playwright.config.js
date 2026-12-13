// Accessibility and keyboard end-to-end tests (ADR-024). Development and CI only.
import { defineConfig, devices } from '@playwright/test';

const port = process.env.E2E_PORT ?? '8099';
const baseURL = `http://127.0.0.1:${port}`;
const updatePort = process.env.E2E_UPDATE_PORT ?? '8098';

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
    projects: [{
        name: 'chromium',
        use: {
            ...devices['Desktop Chrome'],
            // Screenshot baselines must not depend on the machine's font settings
            // (hinting, subpixel positioning), which differ between CI and laptops.
            launchOptions: { args: ['--font-render-hinting=none', '--disable-font-subpixel-positioning', '--disable-lcd-text', '--force-color-profile=srgb'] },
        },
    }],
    webServer: [{
        command: 'sh server/serve.sh',
        url: `${baseURL}/login`,
        env: { E2E_PORT: port, E2E_BASE_URL: baseURL },
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
        stdout: 'ignore',
        stderr: 'pipe',
    }, {
        // A separate copy of the code for specs/update.spec.js, which replaces its files.
        command: 'sh server/serve-update.sh',
        url: `http://127.0.0.1:${updatePort}/login`,
        env: { E2E_UPDATE_PORT: updatePort, E2E_UPDATE_BASE_URL: `http://127.0.0.1:${updatePort}` },
        reuseExistingServer: false,
        timeout: 120_000,
        stdout: 'ignore',
        stderr: 'pipe',
    }],
});
