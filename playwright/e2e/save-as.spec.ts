/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'
import type { APIRequestContext, Page } from '@playwright/test'

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { closeDocument, waitForCollabora } from '../support/collabora.ts'
import { expect, test } from '../support/fixtures/random-user.ts'

/**
 * Upload a file from the Cypress fixtures to the user's root folder.
 *
 * @param request A request context without the browser session, which Nextcloud would CSRF-check
 * @param user The owner of the new file
 * @param name The fixture's file name, also used as the target name
 */
async function uploadFile(request: APIRequestContext, user: User, name: string): Promise<void> {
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
function fileRow(page: Page, name: string) {
	return page.locator(`[data-cy-files-list] tr[data-cy-files-list-row-name="${name}"]`)
}

test('Save as switches the editor to the exported file', async ({ page, request, user }) => {
	// Two documents load in Collabora, the original and the exported one
	test.slow()

	await uploadFile(request, user, 'document.odt')
	await page.goto('apps/files')
	await fileRow(page, 'document.odt').locator('[data-cy-files-list-row-name-link]').click()

	const frame = await waitForCollabora(page)
	const urlBeforeSave = page.url()

	await frame.locator('button[aria-label="File"]').click()
	await frame.locator('button[aria-label="Save As"]').click()
	await frame.locator('#saveas-entries > div', { hasText: 'Rich Text (.rtf)' }).click()

	const dialog = page.getByRole('dialog', { name: 'Save as' })
	await expect(dialog.getByRole('textbox', { name: 'Path to save' })).toHaveValue('/document.rtf')
	await dialog.getByRole('button', { name: 'Save' }).click()

	// The editor reloads with the exported file, which replaces the close button of the original document
	await expect(page).not.toHaveURL(urlBeforeSave)
	await expect(page.locator('[data-cy="officeLoadingIndicator"]')).toHaveCount(0)
	await expect(frame.locator('#document-name-input')).toHaveValue('document.rtf')

	await closeDocument(page, frame)
	await expect(fileRow(page, 'document.rtf')).toBeVisible()
})
