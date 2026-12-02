/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import './init-shared.js'
import '@nextcloud/dialogs/style.css'

import { getCapabilities } from './services/capabilities.ts'
import { registerHandler } from '@nextcloud/viewer'

const supportedMimes = getCapabilities().mimetypes
const AsyncViewerComponent = () => import('./view/Viewer.vue')

const viewerHandler = {
	id: 'richdocuments',
	group: null,
	mimes: supportedMimes,
	component: AsyncViewerComponent,
	theme: 'default',
	canCompare: true,
}

registerHandler(viewerHandler)

// The viewer only picks up handlers queued before its own init script ran, which on public shares runs before ours.
// Register right away, so the files app knows the office mimetypes when it picks the default action of a file.
if (window.OCA?.Viewer && !window.OCA.Viewer.availableHandlers.some(({ id }) => id === viewerHandler.id)) {
	window.OCA.Viewer.registerHandler(viewerHandler)
}
