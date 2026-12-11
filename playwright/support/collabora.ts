/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { FrameLocator, Page } from '@playwright/test'

import { expect } from '@playwright/test'

type CollaboraWindow = Window & {
	app?: {
		map?: {
			getDocType(): string | undefined
			uiManager?: {
				setDocTypePref(name: string, value: boolean): void
			}
		}
		onboardingTour?: {
			end(): void
		}
	}
}

/**
 * Wait until the viewer shows a document loaded in Collabora, and return the Collabora frame.
 *
 * @param page The page that opened the document
 */
export async function waitForCollabora(page: Page): Promise<FrameLocator> {
	await expect(page.locator('.viewer__modal')).toBeVisible({ timeout: 50_000 })

	const frame = page.locator('[data-cy="coolframe"]').contentFrame()
	// Static markup in cool.html, so it is visible before the document has loaded
	await expect(frame.locator('#main-document-content')).toBeVisible({ timeout: 30_000 })

	await disableOnboardingTour(frame)

	return frame
}

/**
 * Mark Collabora's onboarding tour as seen and close it if it is running.
 * The tour runs on the first visit per document type, and its overlay covers the editor.
 *
 * @param frame The Collabora frame
 */
async function disableOnboardingTour(frame: FrameLocator): Promise<void> {
	const body = frame.locator('body')

	// The preference is stored per document type, which is only known once the document has loaded
	await expect(async () => {
		expect(await body.evaluate(() => {
			const map = (window as CollaboraWindow).app?.map
			return map?.uiManager && map.getDocType()
		})).toBeTruthy()
	}).toPass({ timeout: 30_000 })

	await body.evaluate(() => {
		const app = (window as CollaboraWindow).app
		app?.map?.uiManager?.setDocTypePref('onboardingTourSeen', true)
		// The tour only exists on Collabora 26.04.5.2 and later
		app?.onboardingTour?.end()
	})
}

/**
 * Close the document through Collabora's close button and wait for the viewer to go away.
 *
 * @param page The page that opened the document
 * @param frame The Collabora frame returned by `waitForCollabora`
 */
export async function closeDocument(page: Page, frame: FrameLocator): Promise<void> {
	await frame.locator('#closebutton').click()
	await expect(page.locator('.viewer__modal')).toHaveCount(0)
}
