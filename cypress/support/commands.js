import axios from '@nextcloud/axios'
import { addCommands, User } from '@nextcloud/e2e-test-server/cypress'
/**
 * SPDX-FileCopyrightText: 2023 Julius Härtl <jus@bitgrid.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { basename } from 'path'

addCommands()

const url = Cypress.config('baseUrl').replace(/\/index.php\/?$/g, '')

Cypress.Commands.add('logout', () => {
	Cypress.session.clearAllSavedSessions()
	cy.clearCookies()
})

Cypress.Commands.add('createFolder', (user, target) => {
	cy.login(user)
	const rootPath = `${url}/remote.php/dav/files/${encodeURIComponent(user.userId)}`
	const dirPath = target.split('/').map(encodeURIComponent).join('/')

	return cy.request('/csrftoken')
		.then(({ body }) => body.token)
		.then((requesttoken) => {
			return cy.request({
				url: `${rootPath}/${dirPath}`,
				method: 'MKCOL',
				headers: {
					requesttoken,
				},
			})
		})
})

/**
 * cy.uploadedFile - uploads a file from the fixtures folder
 *
 * @param {User} user the owner of the file, e.g. admin
 * @param {string} fixture the fixture file name, e.g. image1.jpg
 * @param {string} mimeType e.g. image/png
 * @param {string} [target] the target of the file relative to the user root
 */
Cypress.Commands.add('uploadFile', (user, fixture, mimeType, target = `/${fixture}`) => {
	cy.login(user)
	const fileName = basename(target)

	// get fixture
	return cy.fixture(fixture, 'base64').then(async (file) => {
		// convert the base64 string to a blob
		const blob = Cypress.Blob.base64StringToBlob(file, mimeType)

		// Process paths
		const rootPath = `${url}/remote.php/dav/files/${encodeURIComponent(user.userId)}`
		const filePath = target.split('/').map(encodeURIComponent).join('/')
		try {
			const file = new File([blob], fileName, { type: mimeType })
			cy.request('/csrftoken')
				.then(({ body }) => body.token)
				.then((requesttoken) => {
					return axios.put(`${rootPath}/${filePath}`, file, {
						headers: {
							requesttoken,
							'Content-Type': mimeType,
						},
					}).then((response) => {
						const fileId = Number(response.headers['oc-fileid']?.split('oc')?.[0])
						cy.log(`Uploaded ${fileName}`, response.status, { fileId })
						cy.wrap(fileId)
					})
				})
		} catch (error) {
			cy.log(error)
			throw new Error(`Unable to process fixture ${fixture}`, { cause: error })
		}
	})
})

Cypress.Commands.add('ocsRequest', (user, options) => {
	const auth = user ? { user: user.userId, password: user.password } : null
	return cy.request({
		form: true,
		auth,
		headers: {
			'OCS-ApiRequest': 'true',
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		...options,
	})
})
Cypress.Commands.add('shareFileToUser', (user, path, targetUser, shareData = {}) => {
	cy.login(user)
	cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`,
		body: {
			path,
			shareType: 0,
			shareWith: targetUser.userId,
			...shareData,
		},
	}).then((response) => {
		cy.log(`${user.userId} shared ${path} with ${targetUser.userId}`, response.status)
	})
})

Cypress.Commands.add('shareFileToTalkRoom', (user, path, roomId, shareData = {}) => {
	cy.login(user)
	cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`,
		body: {
			path,
			shareType: 10,
			shareWith: roomId,
			...shareData,
		},
	}).then((response) => {
		cy.log(`${user.userId} shared ${path} with talk room ${roomId}`, response.status)
	})
})

Cypress.Commands.add('shareFileToRemoteUser', (user, path, targetUser, shareData = {}) => {
	cy.login(user)
	const federatedId = `${targetUser.userId}@${url}`
	return cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`,
		body: {
			path,
			shareType: 6,
			permission: 31,
			shareWith: federatedId,
			...shareData,
		},
	}).then((response) => {
		cy.log(`${user.userId} shared ${path} with ${federatedId}`, response.status)
		cy.login(targetUser)
		return cy.ocsRequest(targetUser, {
			method: 'GET',
			url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/remote_shares/pending?format=json`,
		})
	}).then(({ body }) => {
		for (const index in body.ocs.data) {
			cy.ocsRequest(targetUser, {
				method: 'POST',
				url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/remote_shares/pending/${body.ocs.data[index].id}`,
			})
			return cy.wrap(body.ocs.data[index].id)
		}
	}).then((shareId) => {
		cy.ocsRequest(targetUser, {
			method: 'GET',
			url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/remote_shares/${shareId}?format=json`,
		}).then((response) => {
			cy.login(user)
			return cy.wrap(response.body.ocs.data.file_id)
		})
	})
})

Cypress.Commands.add('shareLink', (user, path, shareData = {}) => {
	cy.login(user)
	cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json`,
		body: {
			path,
			shareType: 3,
			...shareData,
		},
	}).then((response) => {
		const token = response.body.ocs.data.token
		cy.log(`${user.userId} shared ${path} as a link with token ${token}`, response.status)
		cy.wrap(token)
	})
})

Cypress.Commands.add('openFile', (fileName) => {
	cy.get(`[data-cy-files-list] tr[data-cy-files-list-row-name="${fileName}"] [data-cy-files-list-row-name-link]`).click()
})

Cypress.Commands.add('nextcloudEnableApp', (appId) => {
	cy.login(new User('admin', 'admin'))
	cy.request({
		method: 'POST',
		url: `${url}/ocs/v1.php/cloud/apps/${appId}?format=json`,
		form: true,
		auth: { user: 'admin', pass: 'admin' },
		headers: {
			'OCS-ApiRequest': 'true',
			'Content-Type': 'application/x-www-form-urlencoded',
		},
	}).then((response) => {
		cy.log(`Enabled app ${appId}`, response.status)
	})
})

Cypress.Commands.add('setPersonalTemplateFolder', (user, templateFolder) => {
	cy.login(user)
	templateFolder = templateFolder.split('/').map(encodeURIComponent).join('/')

	return cy.request('/csrftoken')
		.then(({ body }) => body.token)
		.then((requesttoken) => {
			return cy.request({
				url: `${url}/index.php/apps/richdocuments/ajax/personal.php`,
				method: 'POST',
				headers: {
					requesttoken,
				},
				body: {
					templateFolder,
				},
			})
		})
})
Cypress.Commands.add('nextcloudTestingAppConfigSet', (appId, configKey, configValue) => {
	cy.login(new User('admin', 'admin'))
	cy.request({
		method: 'POST',
		url: `${url}/ocs/v1.php/apps/testing/api/v1/app/${appId}/${configKey}?format=json`,
		auth: { user: 'admin', pass: 'admin' },
		headers: {
			'OCS-ApiRequest': 'true',
			Cookie: '',
		},
		body: {
			value: configValue,
		},
	}).then((response) => {
		cy.log(`Set app value app ${appId} ${configKey} ${configValue}`, response.status)
	})
})

Cypress.Commands.add('waitForViewer', () => {
	cy.get('.viewer__modal', { timeout: 50000 })
		.should('be.visible')
		.and('have.class', 'modal-mask')
		.and('not.have.class', 'icon-loading')
})

Cypress.Commands.add('waitForViewerClose', () => {
	cy.get('.viewer__modal', { timeout: 30000 })
		.should('not.exist')
})

// Collabora runs an onboarding tour on the first visit per document type. Its modal
// overlay covers the editor, so the tour is marked as seen and a running one is closed.
Cypress.Commands.add('disableOnboardingTour', () => {
	cy.get('@loleafletframe').then((body) => {
		// The alias is a raw element unless the page exposes jQuery to Cypress.
		const win = (body[0] ?? body).ownerDocument.defaultView

		// The document type decides the preference key, and it is only known once
		// Collabora has loaded the document. #main-document-content is static markup
		// in cool.html, so waiting for it does not mean the editor is up.
		cy.wrap(win, { log: false, timeout: 30000 })
			.should((w) => {
				expect(w.app?.map?.uiManager && w.app.map.getDocType(), 'document type').to.be.a('string')
			})
			.then((w) => {
				w.app.map.uiManager.setDocTypePref('onboardingTourSeen', true)
				// The tour only exists on Collabora 26.04.5.2 and later.
				w.app.onboardingTour?.end()
			})
	})
})

Cypress.Commands.add('waitForCollabora', (wrapped = false, federated = false) => {
	const wrappedFrameIdentifier = federated ? 'coolframe' : 'documentframe'
	if (wrapped) {
		// checkVisibility() reports a frame body as hidden even once it renders.
		cy.get(`[data-cy="${wrappedFrameIdentifier}"]`, { timeout: 30000 })
			.its('0.contentDocument')
			.its('body').should('not.be.empty')
			.as('collaboraframe')
	}

	const coolFrame = wrapped
		? cy.get('@collaboraframe').find('[data-cy="coolframe"]', { timeout: 30000 })
		: cy.get('[data-cy="coolframe"]')

	coolFrame
		.its('0.contentDocument')
		.its('body').should('not.be.empty')
		.as('loleafletframe')

	cy.get('@loleafletframe')
		.within(() => {
			cy.get('#main-document-content').should('be.visible')
		})

	cy.disableOnboardingTour()

	return cy.get('@loleafletframe')
})

/**
 * Check whether a post message matches all of the expected Values.
 *
 * @param {object} message - the parsed WOPI post message
 * @param {object} values - the Values the message must match
 * @return {boolean} whether every expected value matched
 */
function checkExpectedValues(message, values) {
	for (const [key, value] of Object.entries(values)) {
		if (!message.Values[key] || message.Values[key] !== value) {
			return false
		}
	}

	return true
}

/**
 * Collect the post messages recorded by a spy that match the given message ID,
 * optionally narrowed to those whose Values match.
 *
 * @param {object} spy - a sinon spy wrapping a postMessage function
 * @param {string} messageId - the WOPI MessageId to look for
 * @param {object} [expectedValues] - Values the message must also match
 * @return {Array} the matching { message, call } pairs
 */
function findPostMessages(spy, messageId, expectedValues = undefined) {
	const matching = []

	// Find all messages matching the given ID
	// We do it this way to avoid the shallow copy of Array.filter()
	for (const call of spy.getCalls()) {
		if (call.args[0].includes(`"MessageId":"${messageId}"`)) {
			const message = JSON.parse(call.args[0])
			if (!expectedValues || checkExpectedValues(message, expectedValues)) {
				matching.push({ message, call })
			}
		}
	}

	return matching
}

Cypress.Commands.add('waitForPostMessage', (messageId, expectedValues = undefined, options = {}) => {
	const { targetOrigin } = options

	cy.get('@postMessage', { timeout: 20000 }).should((spy) => {
		const messagesMatchingId = findPostMessages(spy, messageId)

		expect(messagesMatchingId.length).to.be.greaterThan(0)

		if (expectedValues) {
			const messagesMatchingValues = findPostMessages(spy, messageId, expectedValues)

			expect(messagesMatchingValues.length).to.be.greaterThan(0)
		}

		if (targetOrigin) {
			for (const { call } of messagesMatchingId) {
				expect(call.args[1]).to.equal(
					targetOrigin,
					`Expected targetOrigin for ${messageId} to be ${targetOrigin}`,
				)
			}
		}
	})
})

/**
 * Assert that a post message was never sent.
 *
 * A negative assertion passes on its first evaluation and is never retried, so
 * it only proves anything once the sending code has had its chance to run.
 * Wait for a message sent by the same handler before calling this.
 */
Cypress.Commands.add('shouldNotHavePostMessage', (messageId, expectedValues = undefined) => {
	cy.get('@postMessage').should((spy) => {
		const matching = findPostMessages(spy, messageId, expectedValues)

		expect(
			matching.length,
			`Expected no ${messageId} post message to have been sent`,
		).to.equal(0)
	})
})

/**
 * Assert that richdocuments does not ask Collabora to insert the
 * "Open in local editor" button.
 *
 * Collabora appends integrator buttons in a deferred layouting task, so
 * asserting on the DOM would pass before the button would have been added.
 * Re-dispatching Document_Loaded re-runs the decision synchronously, and
 * Host_PostmessageReady is sent from the same handler immediately before it.
 */
Cypress.Commands.add('shouldNotOfferOpenLocalEditor', () => {
	cy.get('[data-cy="coolframe"]').then(($iframe) => {
		const collaboraOrigin = $iframe[0].contentWindow.location.origin
		cy.spy($iframe[0].contentWindow, 'postMessage').as('postMessage')

		cy.dispatchMessageFromOrigin(collaboraOrigin, {
			MessageId: 'App_LoadingStatus',
			Values: { Status: 'Document_Loaded' },
		})
		cy.waitForPostMessage('Host_PostmessageReady', undefined, { targetOrigin: collaboraOrigin })
		cy.shouldNotHavePostMessage('Insert_Button', { id: 'Open_Local_Editor' })
	})
})

Cypress.Commands.add('inputCollaboraGuestName', (guestName = 'cloud') => {
	cy.get('[data-cy="guestNameModal"]').should('be.visible')
	// The dialog is visible while it still fades in, and keystrokes sent before
	// it settles never reach the field. Scope to the dialog's own wrapper, the
	// viewer renders a modal of its own that is already faded in.
	cy.get('[data-cy="guestNameModal"]')
		.closest('.modal-wrapper')
		.should('have.css', 'opacity', '1')

	cy.get('[data-cy="guestNameInput"]')
		.type(guestName)
		.should('have.value', guestName)
	cy.get('[data-cy="guestNameSubmit"]').click()
})

/**
 * Modify the open document and wait until the change reached the WOPI host.
 *
 * Typing into the Collabora canvas is not addressable from the host document,
 * so the edit is made through the WOPI post message API the same way an
 * integrator would. Collabora discards Action_* messages until the host has
 * acknowledged the handshake, which it records in WOPIPostmessageReady, and
 * it answers Action_Paste with nothing at all, so both the readiness and the
 * resulting modification are awaited explicitly.
 *
 * Action_Save_Resp reports the save inside Collabora, which happens before the
 * PutFile request it triggers. Doc_LastModifiedTime carries the mtime that
 * PutFile answers with, so it is the first message that proves the file was
 * written on the server.
 *
 * @param {string} [text] - the text to insert into the document
 */
Cypress.Commands.add('editAndSaveInCollabora', (text = 'Guest edit') => {
	cy.get('[data-cy="coolframe"]')
		.its('0.contentWindow.WOPIPostmessageReady', { timeout: 20000 })
		.should('be.true')

	cy.get('[data-cy="coolframe"]').then(($iframe) => {
		const collaboraWindow = $iframe[0].contentWindow
		const collaboraOrigin = collaboraWindow.location.origin

		collaboraWindow.postMessage(JSON.stringify({
			MessageId: 'Action_Paste',
			Values: { Mimetype: 'text/plain;charset=utf-8', Data: text },
		}), collaboraOrigin)

		cy.waitForPostMessage('Doc_ModifiedStatus', { Modified: true })

		// Collabora reports the mtime on load too, only a later one reports the save
		cy.get('@postMessage').invoke('resetHistory')

		collaboraWindow.postMessage(JSON.stringify({
			MessageId: 'Action_Save',
			Values: { Notify: true, DontTerminateEdit: false, DontSaveIfUnmodified: false },
		}), collaboraOrigin)
	})

	cy.waitForPostMessage('Action_Save_Resp', { success: true })
	cy.waitForPostMessage('Doc_LastModifiedTime')
})

/**
 * Read the change activities recorded for a file from a user's stream.
 *
 * @param {object} user - the user whose stream to read
 * @param {string} fileName - the file to read the activities of
 * @return {Cypress.Chainable} the change activities for the file
 */
Cypress.Commands.add('getFileChangeActivities', (user, fileName) => {
	cy.login(user)
	return cy.ocsRequest(user, {
		method: 'GET',
		url: `${url}/ocs/v2.php/apps/activity/api/v2/activity/all?format=json&search=${encodeURIComponent(fileName)}`,
		// An empty stream is answered with 204 and an unchanged one with 304, both without a body
		failOnStatusCode: false,
	}).then(({ status, body }) => {
		const activities = status === 200 ? body.ocs.data : []
		return cy.wrap(activities.filter((activity) => activity.type === 'file_changed'))
	})
})

Cypress.Commands.add('closeDocument', () => {
	cy.get('@loleafletframe').within(() => {
		cy.get('#closebutton').click()
	})

	cy.get('.viewer__modal', { timeout: 5000 }).should('not.exist')
})

Cypress.Commands.add('closeDirectDocument', () => {
	cy.get('@loleafletframe').within(() => {
		cy.get('#closebutton').click()
	})

	cy.get('#mainContainer').should('not.exist')
})

Cypress.Commands.add('deleteFile', (user, target) => {
	cy.login(user)
	const rootPath = `${url}/remote.php/dav/files/${encodeURIComponent(user.userId)}`
	const filePath = target.split('/').map(encodeURIComponent).join('/')

	return cy.request('/csrftoken')
		.then(({ body }) => body.token)
		.then((requesttoken) => {
			return cy.request({
				url: `${rootPath}/${filePath}`,
				method: 'DELETE',
				headers: {
					requesttoken,
				},
				failOnStatusCode: false,
			})
		})
})

Cypress.Commands.add('verifyOpen', (filename) => {
	cy.get('input#document-name-input').should(($docName) => {
		expect($docName.val()).to.equal(filename)
	})
})

Cypress.Commands.add('selectSystemTemplate', ({ fixturePath, fileName, mimeType }) => {
	cy.get('.settings-section input[type="file"]').selectFile({
		contents: `cypress/fixtures/${fixturePath}`,
		fileName,
		mimeType,
	}, { force: true })
})

Cypress.Commands.add('uploadSystemTemplate', ({ fixturePath, fileName, mimeType }) => {
	cy.login(new User('admin', 'admin'))
	cy.visit('/settings/admin/richdocuments')

	cy.get('.settings-section__name')
		.contains('Global Templates')
		.scrollIntoView()

	cy.selectSystemTemplate({ fixturePath, fileName, mimeType })
})

Cypress.Commands.add('submitTemplateFields', (fields) => {
	// Enter test values into the template filler
	cy.get('.template-field-modal__content').as('templateFiller')
	cy.get('.template-field-modal__buttons').as('templateFillerButtons')

	for (const field of fields) {
		switch (field.type) {
			case 'rich-text':
				if (!field.alias) {
					cy.get('@templateFiller')
						.find(`label[for="text-field${field.index}"]`)
						.should('not.exist')
				} else {
					cy.get('@templateFiller')
						.find(`input[placeholder="${field.alias}"]`)
						.type(field.content)
				}

				break

			case 'checkbox':
				if (!field.alias) {
					cy.get('@templateFiller')
						.find(`input[id="checkbox-field${field.index}`)
						.should('not.exist')
				} else {
					cy.get('@templateFiller')
						.find('span.checkbox-radio-switch__text').contains(field.alias)
						.click()
				}

				break

			default:
				expect.fail('Using a field type not yet supported')
		}
	}

	// Submit the template fields
	cy.get('@templateFillerButtons').find('button[aria-label="Submit button"]').click()
})

Cypress.Commands.add('verifyTemplateFields', (fields, fileId) => {
	const apiEndpoint = '/ocs/v2.php/apps/richdocuments/api/v1/template/fields/extract/'

	cy.request('/csrftoken')
		.then(({ body }) => body.token)
		.as('requestToken')

	cy.get('@requestToken').then((requesttoken) => {
		cy.request({
			method: 'GET',
			url: url + apiEndpoint + fileId + '?format=json',
			headers: {
				requesttoken,
			},
		}).then(({ body }) => {
			for (const index in body.ocs.data) {
				const field = body.ocs.data[index]

				// If a field has no name or alias, we don't need
				// to check it because it is not shown in the template filler
				if (!field.alias) {
					continue
				}

				switch (field.type) {
					case 'rich-text':
						expect(field.content).to.equal(fields[index].content)
						break
					case 'checkbox':
						expect(field.checked).to.equal(fields[index].checked)
						break
					default:
						expect.fail('Using a field type not yet supported')
				}
			}
		})
	})
})

Cypress.Commands.add('pickFile', (filename) => {
	cy.get('.office-target-picker')
		.find(`tr[data-filename="${filename}"]`)
		.click()
	cy.get('.office-target-picker')
		.find('button[aria-label="Select file"]')
		.click()
})

Cypress.Commands.add('createTalkRoom', (user, options = {}) => {
	cy.login(user)
	return cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/spreed/api/v4/room?format=json`,
		body: {
			roomType: options.roomType || 3, // Default to group conversation
			roomName: options.roomName,
			invite: options.invite || '',
			source: options.source || '',
			objectType: options.objectType || '',
			objectId: options.objectId || '',
			password: options.password || '',
		},
	}).then((response) => {
		cy.log(`Created talk room "${options.roomName}"`, response.status)
		return cy.wrap(response.body.ocs.data)
	})
})

Cypress.Commands.add('makeTalkRoomPublic', (user, token, password = '') => {
	cy.login(user)
	return cy.ocsRequest(user, {
		method: 'POST',
		url: `${url}/ocs/v2.php/apps/spreed/api/v4/room/${token}/public?format=json`,
		body: {
			password,
		},
	}).then((response) => {
		cy.log('Made talk room public', response.status)
		return cy.wrap(response.body.ocs.data)
	})
})

Cypress.Commands.add('dispatchMessageFromOrigin', (origin, message) => {
	cy.window().then((win) => {
		win.dispatchEvent(new win.MessageEvent('message', {
			origin,
			data: JSON.stringify(message),
		}))
	})
})

Cypress.Commands.add('newFileFromMenu', (fileType = 'document', fileName = 'MyNewFile') => {
	cy.get('form[data-cy-upload-picker=""]')
		.first()
		.should('be.visible')
		.click()

	// UI labels are capitalised ('Document', 'Spreadsheet', …); callers
	// historically pass them lowercased, so normalise before matching.
	const label = fileType.charAt(0).toUpperCase() + fileType.slice(1).toLowerCase()
	cy.get('button[role="menuitem"]')
		.contains(label)
		.should('be.visible')
		.click()

	cy.get('input[data-cy-files-new-node-dialog-input=""]')
		.should('be.visible')
		.type(fileName + '{enter}')
})
