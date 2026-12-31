/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { fileRow, uploadFile } from '../support/files.ts'
import { expect, test } from '../support/fixtures/random-user.ts'

test('The Collabora frame fills the viewer while the document loads', async ({ page, request, user }) => {
	await uploadFile(request, user, 'document.odt')

	// Never answer the frame's request, so the document stays loading
	await page.route('**/cool.html*', () => {})

	await page.goto('apps/files')
	await fileRow(page, 'document.odt').locator('[data-cy-files-list-row-name-link]').click()

	await expect(page.locator('[data-cy="officeLoadingIndicator"]')).toBeVisible()

	// Collabora fits the zoom to the frame width when the document loads
	const modalContent = page.locator('.viewer__modal .modal-container__content')
	const frame = page.locator('[data-cy="coolframe"]')
	await expect.poll(async () => (await frame.boundingBox())?.width ?? 0).toBeGreaterThan(0)
	expect((await frame.boundingBox())?.width).toBe((await modalContent.boundingBox())?.width)
})
