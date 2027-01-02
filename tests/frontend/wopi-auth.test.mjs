/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { test } from 'node:test'
import { getWopiAuthFields } from '../../src/helpers/wopiAuth.js'

test('sends the token as header line when Collabora supports it', () => {
	assert.deepEqual(getWopiAuthFields({ hasWopiAccessHeader: true }, 'abc', 1700000000000), {
		access_header: 'X-Richdocuments-Access-Token: abc',
		access_token_ttl: '1700000000000',
	})
})

test('falls back to the access_token parameter', () => {
	for (const capabilities of [{}, undefined, { hasWopiAccessHeader: false }]) {
		assert.deepEqual(getWopiAuthFields(capabilities, 'abc', 1700000000000), {
			access_token: 'abc',
			access_token_ttl: '1700000000000',
			no_auth_header: '1',
		})
	}
})
