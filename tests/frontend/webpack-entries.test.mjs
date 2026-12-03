/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')

const entries = [...read('webpack.js').matchAll(/path\.join\(__dirname, 'src', '([^']+)'\)/g)]
	.map(([, file]) => file)

test('webpack.js declares entries', () => {
	assert.ok(entries.length > 0)
})

// Without init-shared.js an entry keeps the build-time public path /apps/richdocuments/js/
// and lazy chunks fail to load when the app is installed elsewhere, e.g. custom_apps
for (const file of entries) {
	test(`${file} imports init-shared.js`, () => {
		assert.match(read(`src/${file}`), /^import '\.\/init-shared\.js'$/m)
	})
}
