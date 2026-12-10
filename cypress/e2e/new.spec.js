/**
 * SPDX-FileCopyrightText: 2023 Julius Härtl <jus@bitgrid.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

describe('New file menu', function() {
	let randUser
	before(function() {
		cy.createRandomUser().then((user) => {
			randUser = user
			cy.login(user)
		})
	})
	beforeEach(function() {
		cy.login(randUser)
		cy.visit('/apps/files')
	})

	describe('Creates a new file', function() {
		const newFileTypeLabels = [
			'document',
			'spreadsheet',
			'presentation',
			'diagram',
		]

		newFileTypeLabels.forEach((filetype) => {
			it('Create empty ' + filetype + ' file', function() {
				cy.newFileFromMenu(filetype, 'MyNewFile')
				cy.waitForViewer()
				cy.waitForCollabora()

				cy.screenshot('new-file-' + filetype)

				cy.closeDocument()
			})
		})
	})
})
