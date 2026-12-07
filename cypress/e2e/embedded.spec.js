/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const url = Cypress.config('baseUrl').replace(/\/index.php\/?$/g, '')

describe('Embedded document', function() {
	let randUser

	before(function() {
		cy.createRandomUser().then((user) => {
			randUser = user
		})
	})

	it('Fits into the reference widget of a chat message', function() {
		cy.uploadFile(randUser, 'spreadsheet.ods', 'application/vnd.oasis.opendocument.spreadsheet', '/spreadsheet.ods')
			.then((fileId) => {
				cy.createTalkRoom(randUser, { roomName: 'Embedded room' }).then((room) => {
					cy.ocsRequest(randUser, {
						method: 'POST',
						url: `${url}/ocs/v2.php/apps/spreed/api/v1/chat/${room.token}`,
						body: { message: `${url}/index.php/f/${fileId}` },
					})
					cy.visit(`/call/${room.token}`)
				})
			})

		cy.contains('button', 'Enable interactive view', { timeout: 30000 }).click()
		cy.get('.widget-file--interactive .office-viewer', { timeout: 30000 })
			.should('have.class', 'office-viewer__embedding')
		cy.waitForCollabora()

		cy.get('.widget-file--interactive').then(($widget) => {
			const widgetHeight = $widget[0].getBoundingClientRect().height
			cy.get('.widget-file--interactive .office-viewer')
				.should(($viewer) => {
					expect($viewer[0].getBoundingClientRect().height).to.be.at.most(widgetHeight)
				})
		})
		cy.get('.widget-file--interactive .toggle-interactive')
			.should('be.visible')
			.and('contain.text', 'Edit')
	})
})
