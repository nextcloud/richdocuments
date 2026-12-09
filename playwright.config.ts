/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
	testDir: './tests/playwright/e2e',
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	// All tests share one Nextcloud and one Collabora
	workers: 1,
	reporter: process.env.CI ? [['blob'], ['dot'], ['github']] : 'html',
	use: {
		baseURL: 'http://localhost:8081/index.php/',
		trace: 'on-first-retry',
	},

	projects: [
		{
			name: 'chromium',
			use: { ...devices['Desktop Chrome'] },
		},
	],

	webServer: {
		command: 'node scripts/dev-server.mjs serve',
		// No `url`: it would take precedence over `wait.stdout`, and Nextcloud answers before Collabora is configured
		wait: {
			stdout: /Nextcloud and Collabora are ready for Playwright/,
		},
		gracefulShutdown: {
			signal: 'SIGTERM',
			timeout: 10_000,
		},
		stdout: 'pipe',
		stderr: 'pipe',
		// Pulling the Collabora image and installing Nextcloud on a cold runner
		timeout: 10 * 60 * 1000,
	},
})
