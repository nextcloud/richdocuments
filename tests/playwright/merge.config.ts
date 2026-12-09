/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Used by the Playwright workflow to merge the blob reports of all shards
export default {
	testDir: 'tests/playwright/e2e',
	reporter: [['html', { open: 'never' }]],
}
