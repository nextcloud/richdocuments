/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Keep in sync with OCA\Richdocuments\Helper::ACCESS_TOKEN_HEADER
export const ACCESS_TOKEN_HEADER = 'X-Richdocuments-Access-Token'

/**
 * Form fields that hand the WOPI access token to Collabora. Servers that announce
 * hasWopiAccessHeader get it as a request header instead of an URL parameter.
 *
 * @param {object} collaboraCapabilities capabilities of the Collabora server
 * @param {string} token WOPI access token
 * @param {number} tokenTtl token expiry in milliseconds since the epoch
 * @return {Record<string, string>} form field names and values
 */
export function getWopiAuthFields(collaboraCapabilities, token, tokenTtl) {
	if (collaboraCapabilities?.hasWopiAccessHeader) {
		return { access_header: `${ACCESS_TOKEN_HEADER}: ${token}`, access_token_ttl: String(tokenTtl) }
	}
	return { access_token: token, access_token_ttl: String(tokenTtl), no_auth_header: '1' }
}
