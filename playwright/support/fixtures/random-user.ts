/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { User } from '@nextcloud/e2e-test-server'

import { runOcc } from '@nextcloud/e2e-test-server/docker'
import { createRandomUser, login } from '@nextcloud/e2e-test-server/playwright'
import { test as baseTest } from '@playwright/test'

/**
 * A fresh random `user`, deleted again after the test, and a `page` logged in as that user.
 */
export const test = baseTest.extend<{ user: User }>({
	user: async ({}, use) => {
		const user = await createRandomUser()
		await use(user)
		await runOcc(['user:delete', user.userId], { failOnError: false })
	},

	page: async ({ context, page, user }, use) => {
		await login(context.request, user)
		await use(page)
	},
})

export { expect } from '@playwright/test'
