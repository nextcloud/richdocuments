/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

describe('Office version history', function() {
	it('Restores a version while its preview is open', function() {
		const filename = 'version-restore.odt'
		const mimeType = 'application/vnd.oasis.opendocument.text'
		const initialVersion = String(Math.floor(Date.now() / 1000) - 60)
		const versionRow = `#tab-files_versions [data-files-versions-version="${initialVersion}"]`

		cy.nextcloudTestingAppConfigSet('richdocuments', 'uiDefaults-UIMode', 'notebookbar')

		// Give the first upload its own timestamp so the overwrite creates a distinct revision.
		cy.intercept({ method: 'PUT', pathname: `**/${filename}`, times: 1 }, (req) => {
			req.headers['x-oc-mtime'] = initialVersion
		})

		cy.createRandomUser().then((user) => {
			cy.uploadFile(user, 'document.odt', mimeType, `/${filename}`).as('fileId')
			cy.uploadFile(user, 'next & cloud.odt', mimeType, `/${filename}`)

			cy.visit('/apps/files')
			cy.openFile(filename)
			cy.waitForViewer()
			cy.waitForCollabora()
			cy.get('@loleafletframe').within(() => {
				cy.get('button[aria-label="File"]').click()
				cy.get('button[aria-label="See history"]').click()
			})

			cy.intercept('POST', '**/apps/richdocuments/token').as('previewToken')
			cy.get(versionRow).find('a').first().click()
			cy.wait('@previewToken').its('request.body.version').should('equal', initialVersion)
			cy.waitForCollabora()

			cy.intercept({ method: 'MOVE', pathname: '**/remote.php/dav/versions/*/versions/*/*' }).as('restoreVersion')
			cy.get(versionRow).find('button[aria-label^="Actions for version"]').click()
			cy.get('[data-cy-files-versions-version-action="restore"]').click()

			cy.get('@fileId').then((fileId) => {
				cy.wait('@restoreVersion').then(({ request, response }) => {
					expect(new URL(request.url).pathname).to.equal(`/remote.php/dav/versions/${user.userId}/versions/${fileId}/${initialVersion}`)
					expect(response.statusCode).to.equal(201)
				})
			})

			const rootUrl = Cypress.config('baseUrl').replace(/\/index\.php\/?$/g, '')
			cy.fixture('document.odt', 'base64').then((original) => {
				cy.request({
					url: `${rootUrl}/remote.php/dav/files/${user.userId}/${filename}`,
					encoding: 'base64',
				}).its('body').should('equal', original)
			})
		})
	})
})
