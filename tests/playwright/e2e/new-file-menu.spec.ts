/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { closeDocument, waitForCollabora } from '../support/collabora.ts'
import { expect, test } from '../support/fixtures/random-user.ts'

const entries = ['Document', 'Spreadsheet', 'Presentation', 'Diagram']

/**
 * The "New" button of the files list header.
 *
 * @param page The files app page
 */
function newButton(page: Page) {
	// A new user's empty folder renders a second picker in its placeholder; the list header's comes first
	return page.locator('[data-cy-upload-picker]')
		.getByRole('button', { name: 'New' })
		.first()
}

/**
 * An entry of the open "New" menu.
 *
 * @param page The files app page
 * @param name The entry's label
 */
function entry(page: Page, name: string) {
	return page.getByRole('menuitem', { name, exact: true })
}

test.beforeEach(async ({ page }) => {
	await page.goto('apps/files')
})

test('New file menu shows and hides the office entries', async ({ page }) => {
	await newButton(page).click()
	for (const name of entries) {
		await expect(entry(page, name)).toBeVisible()
	}

	await newButton(page).click()
	for (const name of entries) {
		await expect(entry(page, name)).toHaveCount(0)
	}
})

for (const name of entries) {
	test(`Create empty ${name.toLowerCase()} file`, async ({ page }) => {
		// Loading a document in Collabora takes longer than the default timeout
		test.slow()

		await newButton(page).click()
		await entry(page, name).click()
		// The dialog pre-selects the name without its extension, so typing over it keeps the extension
		await expect(page.locator('[data-cy-files-new-node-dialog-input]')).toBeFocused()
		await page.keyboard.type('MyNewFile')
		await page.keyboard.press('Enter')

		const frame = await waitForCollabora(page)
		await closeDocument(page, frame)
	})
}
