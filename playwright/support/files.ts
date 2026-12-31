/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'
import type { APIRequestContext, Page } from '@playwright/test'

import { expect } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'

/**
 * Upload a file from the Cypress fixtures to the user's root folder.
 *
 * @param request A request context without the browser session, which Nextcloud would CSRF-check
 * @param user The owner of the new file
 * @param name The fixture's file name, also used as the target name
 */
export async function uploadFile(request: APIRequestContext, user: User, name: string): Promise<void> {
	const data = readFileSync(join(__dirname, '../../cypress/fixtures', name))
	const auth = Buffer.from(`${user.userId}:${user.password}`).toString('base64')
	// The leading slash resolves past the `index.php/` of the base URL
	const response = await request.put(`/remote.php/dav/files/${user.userId}/${name}`, {
		data,
		headers: { Authorization: `Basic ${auth}` },
	})
	expect(response.ok()).toBeTruthy()
}

/**
 * A row of the files list.
 *
 * @param page The files app page
 * @param name The file name
 */
export function fileRow(page: Page, name: string) {
	return page.locator(`[data-cy-files-list] tr[data-cy-files-list-row-name="${name}"]`)
}
