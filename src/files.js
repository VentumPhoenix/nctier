/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * nctier in the Files app (design §8.5):
 *
 * - cold files carry a "Cold" mark in the file list, files kept local a pin
 * - the "Cold storage" tab of the sidebar shows the state of a file or
 *   folder, keeps it local ("never move to cold storage") and brings a cold
 *   file back
 *
 * Every value from the server is inserted as text, never as HTML.
 */
import { mdiCloudOutline, mdiPin } from '@mdi/js'
import { getRequestToken } from '@nextcloud/auth'
import { FileAction, registerDavProperty, registerFileAction } from '@nextcloud/files'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const svg = (path) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="${path}"/></svg>`
const COLD_ICON = svg(mdiCloudOutline)
const PIN_ICON = svg(mdiPin)
const TAB_ID = 'nctier'

registerDavProperty('nc:nctier-state', { nc: 'http://nextcloud.org/ns' })
registerDavProperty('nc:nctier-pinned', { nc: 'http://nextcloud.org/ns' })

const stateOf = (node) => String(node?.attributes?.['nctier-state'] ?? '')
const isPinned = (node) => String(node?.attributes?.['nctier-pinned'] ?? '') === 'true'

function openTab(node) {
	const sidebar = window.OCA?.Files?.Sidebar
	if (!sidebar) {
		return
	}
	sidebar.setActiveTab?.(TAB_ID)
	sidebar.open?.(node.path)
}

registerFileAction(new FileAction({
	id: 'nctier-cold',
	displayName: () => t('nctier', 'Cold'),
	title: () => t('nctier', 'Stored on the NAS. Opening it fetches it from there; its preview is kept here.'),
	iconSvgInline: () => COLD_ICON,
	enabled: (nodes) => nodes.length === 1 && stateOf(nodes[0]) === 'cold',
	inline: (node) => stateOf(node) === 'cold',
	exec: async (node) => {
		openTab(node)
		return null
	},
	order: 90,
}))

registerFileAction(new FileAction({
	id: 'nctier-pinned',
	displayName: () => t('nctier', 'Kept local'),
	title: () => t('nctier', 'Never moved to cold storage'),
	iconSvgInline: () => PIN_ICON,
	enabled: (nodes) => nodes.length === 1 && isPinned(nodes[0]),
	inline: (node) => isPinned(node),
	exec: async (node) => {
		openTab(node)
		return null
	},
	order: 91,
}))

async function api(method, path, body) {
	const response = await fetch(generateUrl('/apps/nctier/api' + path), {
		method,
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			requesttoken: getRequestToken() ?? '',
		},
		body: body === undefined ? undefined : JSON.stringify(body),
	})
	const data = await response.json().catch(() => ({}))
	if (!response.ok) {
		throw new Error((data.errors || [response.statusText]).join('\n'))
	}
	return data
}

function element(tag, text, className) {
	const node = document.createElement(tag)
	if (text !== undefined && text !== null) {
		node.textContent = String(text)
	}
	if (className) {
		node.className = className
	}
	return node
}

function describe(state) {
	switch (state.state) {
	case 'cold':
		return t('nctier', 'Cold: stored on the NAS. Opening it fetches it from there; its preview is kept on this server.')
	case 'cached':
		return t('nctier', 'Hot: stored on this server, with a copy on the NAS.')
	case 'folder':
		return t('nctier', 'Folders always stay on this server, so you can browse them at any time.')
	default:
		return t('nctier', 'Hot: stored on this server.')
	}
}

function draw(container, state) {
	container.textContent = ''
	const card = element('div', null, 'nctier-tab')
	card.style.padding = '8px 0'

	const status = element('p', describe(state), 'nctier-tab-state')
	status.style.marginBottom = '12px'
	status.dataset.state = state.state
	card.appendChild(status)

	if (state.recalling) {
		card.appendChild(element('p', t('nctier', 'It is being brought back from the NAS.')))
	}
	if (!state.isFolder && !state.eligible && state.notEligibleBecause === 'type') {
		card.appendChild(element('p', t('nctier', 'Files of this type are not moved to cold storage.')))
	}
	if (!state.isFolder && !state.eligible && state.notEligibleBecause === 'size') {
		card.appendChild(element('p', t('nctier', 'This file is too small to be moved to cold storage.')))
	}

	const label = element('label')
	label.style.display = 'flex'
	label.style.gap = '8px'
	label.style.alignItems = 'center'
	label.style.margin = '12px 0'
	const box = element('input')
	box.type = 'checkbox'
	box.checked = Boolean(state.pinned || state.pinnedVia)
	box.disabled = !state.canPin || Boolean(state.pinnedVia)
	label.appendChild(box)
	label.appendChild(element('span', state.isFolder
		? t('nctier', 'Never move anything in this folder to cold storage')
		: t('nctier', 'Never move this file to cold storage')))
	card.appendChild(label)

	if (state.pinnedVia) {
		card.appendChild(element('p', t('nctier', 'Kept local because the folder “{folder}” is kept local.', { folder: state.pinnedVia })))
	} else if (!state.canPin) {
		card.appendChild(element('p', t('nctier', 'You cannot change this for this file.')))
	}

	const message = element('p', null, 'nctier-tab-message')
	box.addEventListener('change', async () => {
		box.disabled = true
		try {
			draw(container, await api('PUT', `/files/${state.fileId}/pin`, { pinned: box.checked }))
		} catch (error) {
			message.textContent = error.message
			box.checked = !box.checked
			box.disabled = false
		}
	})

	if (state.state === 'cold' && !state.recalling) {
		const button = element('button', t('nctier', 'Bring it back now'))
		button.type = 'button'
		button.addEventListener('click', async () => {
			button.disabled = true
			try {
				draw(container, await api('POST', `/files/${state.fileId}/recall`))
			} catch (error) {
				message.textContent = error.message
				button.disabled = false
			}
		})
		card.appendChild(button)
	}
	card.appendChild(message)
	container.appendChild(card)
}

async function render(container, fileId) {
	container.textContent = t('nctier', 'Loading…')
	try {
		draw(container, await api('GET', `/files/${fileId}`))
	} catch (error) {
		container.textContent = error.message
	}
}

function registerTab(attempt = 0) {
	const sidebar = window.OCA?.Files?.Sidebar
	if (!sidebar?.registerTab || !sidebar.Tab) {
		// The sidebar is set up by the Files app after this script.
		if (attempt < 50) {
			window.setTimeout(() => registerTab(attempt + 1), 100)
		}
		return
	}
	let current = null
	sidebar.registerTab(new sidebar.Tab({
		id: TAB_ID,
		name: t('nctier', 'Cold storage'),
		iconSvg: COLD_ICON,
		mount(el, fileInfo) {
			current = el
			render(el, fileInfo.id)
		},
		update(fileInfo) {
			if (current) {
				render(current, fileInfo.id)
			}
		},
		destroy() {
			current = null
		},
	}))
}

window.addEventListener('DOMContentLoaded', () => registerTab())
