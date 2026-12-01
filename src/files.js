/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * nctier in the Files app (design §8.5):
 *
 * - cold files carry a "Cold" mark in the file list, files kept local a pin
 * - while the NAS cannot be reached, cold files are marked "Not available"
 *   instead, with what to do (design §10.1)
 * - the "Cold storage" tab of the sidebar shows the state of a file or
 *   folder, keeps it local ("never move to cold storage") and brings a cold
 *   file back
 *
 * Every value from the server is inserted as text, never as HTML.
 *
 * Nextcloud 31 and 32 run version 3 of @nextcloud/files and their own
 * sidebar; Nextcloud 33 and later run version 4, with separate registries
 * and sidebar tabs that are web components. Each release reads only its
 * own registries, so everything is registered with both.
 */
import { mdiCloudOffOutline, mdiCloudOutline, mdiPin } from '@mdi/js'
import { getRequestToken } from '@nextcloud/auth'
import { FileAction, registerDavProperty, registerFileAction } from '@nextcloud/files'
import { getSidebar, registerFileAction as registerFileActionV4, registerSidebarTab } from '@nextcloud/files-v4'
import { registerDavProperty as registerDavPropertyV4 } from '@nextcloud/files-v4/dav'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const svg = (path) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="${path}"/></svg>`
const COLD_ICON = svg(mdiCloudOutline)
const OFFLINE_ICON = svg(mdiCloudOffOutline)
const PIN_ICON = svg(mdiPin)
const TAB_ID = 'nctier'
const TAB_TAG = 'nctier-files-sidebar-tab'
const NAMESPACE = { nc: 'http://nextcloud.org/ns' }

for (const register of [registerDavProperty, registerDavPropertyV4]) {
	register('nc:nctier-state', NAMESPACE)
	register('nc:nctier-pinned', NAMESPACE)
	register('nc:nctier-offline', NAMESPACE)
}

const stateOf = (node) => String(node?.attributes?.['nctier-state'] ?? '')
const isPinned = (node) => String(node?.attributes?.['nctier-pinned'] ?? '') === 'true'
const isOffline = (node) => String(node?.attributes?.['nctier-offline'] ?? '') === 'true'

/**
 * Why a cold file cannot be opened while the NAS cannot be reached, and what
 * to do: the same words as the server's message.
 */
const offlineMessage = () => [
	t('nctier', 'This file is stored on the NAS, which cannot be reached at the moment.'),
	t('nctier', 'Try again later.'),
	t('nctier', 'If this lasts, contact your administrator.'),
].join(' ')

/**
 * Open the "Cold storage" tab of the sidebar for a node.
 */
function openTab(node) {
	const sidebar = getSidebar()
	if (sidebar.available) {
		sidebar.open(node, TAB_ID)
		return
	}
	const legacy = window.OCA?.Files?.Sidebar
	legacy?.setActiveTab?.(TAB_ID)
	legacy?.open?.(node.path)
}

/** The marks in the file list: cold (or not available), and kept local. */
const MARKS = [
	{
		id: 'nctier-cold',
		order: 90,
		icon: (node) => isOffline(node) ? OFFLINE_ICON : COLD_ICON,
		shows: (node) => stateOf(node) === 'cold',
		name: (node) => isOffline(node) ? t('nctier', 'Not available') : t('nctier', 'Cold'),
		title: (node) => isOffline(node)
			? offlineMessage()
			: t('nctier', 'Stored on the NAS. Opening it fetches it from there; its preview is kept here.'),
	},
	{
		id: 'nctier-pinned',
		order: 91,
		icon: () => PIN_ICON,
		shows: isPinned,
		name: () => t('nctier', 'Kept local'),
		title: () => t('nctier', 'Never moved to cold storage'),
	},
]

for (const mark of MARKS) {
	// Version 3: functions of (nodes) and (node).
	registerFileAction(new FileAction({
		id: mark.id,
		displayName: (nodes) => mark.name(nodes[0]),
		title: (nodes) => mark.title(nodes[0]),
		iconSvgInline: (nodes) => mark.icon(nodes[0]),
		enabled: (nodes) => nodes.length === 1 && mark.shows(nodes[0]),
		inline: (node) => mark.shows(node),
		exec: async (node) => {
			openTab(node)
			return null
		},
		order: mark.order,
	}))
	// Version 4: functions of a context ({ nodes, view, folder }).
	registerFileActionV4({
		id: mark.id,
		displayName: ({ nodes }) => mark.name(nodes[0]),
		title: ({ nodes }) => mark.title(nodes[0]),
		iconSvgInline: ({ nodes }) => mark.icon(nodes[0]),
		enabled: ({ nodes }) => nodes.length === 1 && mark.shows(nodes[0]),
		inline: ({ nodes }) => mark.shows(nodes[0]),
		exec: async ({ nodes }) => {
			openTab(nodes[0])
			return null
		},
		order: mark.order,
	})
}

/**
 * For a failure the server does not explain: no connection, or an error of
 * the server itself.
 */
const failedMessage = () => [
	t('nctier', 'That did not work.'),
	t('nctier', 'Try again later.'),
	t('nctier', 'If this lasts, contact your administrator.'),
].join(' ')

async function api(method, path, body) {
	let response
	try {
		response = await fetch(generateUrl('/apps/nctier/api' + path), {
			method,
			credentials: 'same-origin',
			headers: {
				Accept: 'application/json',
				'Content-Type': 'application/json',
				requesttoken: getRequestToken() ?? '',
			},
			body: body === undefined ? undefined : JSON.stringify(body),
		})
	} catch {
		throw new Error(failedMessage())
	}
	const data = await response.json().catch(() => ({}))
	if (!response.ok) {
		const errors = Array.isArray(data.errors) ? data.errors.filter((error) => typeof error === 'string' && error !== '') : []
		throw new Error(errors.length > 0 ? errors.join('\n') : failedMessage())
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

	const offline = state.state === 'cold' && state.nasOffline
	if (offline) {
		const notice = element('p', offlineMessage(), 'nctier-tab-offline')
		notice.setAttribute('role', 'status')
		notice.style.marginBottom = '12px'
		card.appendChild(notice)
	}
	if (state.recalling) {
		card.appendChild(element('p', offline
			? t('nctier', 'It will be brought back as soon as the NAS can be reached again.')
			: t('nctier', 'It is being brought back from the NAS.')))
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

/**
 * The tab in the sidebar of Nextcloud 33 and later: a web component, whose
 * node the Files app sets.
 */
class ColdStorageTab extends HTMLElement {
	set node(node) {
		this.nctierNode = node
		this.refresh()
	}

	get node() {
		return this.nctierNode
	}

	set active(active) {
		this.nctierActive = Boolean(active)
		this.refresh()
	}

	get active() {
		return this.nctierActive ?? false
	}

	connectedCallback() {
		this.refresh()
	}

	refresh() {
		const fileId = this.nctierNode?.fileid
		if (!this.isConnected || !fileId || fileId === this.nctierShown) {
			return
		}
		this.nctierShown = fileId
		render(this, fileId)
	}
}

registerSidebarTab({
	id: TAB_ID,
	displayName: t('nctier', 'Cold storage'),
	iconSvgInline: COLD_ICON,
	order: 90,
	tagName: TAB_TAG,
	async onInit() {
		if (!window.customElements.get(TAB_TAG)) {
			window.customElements.define(TAB_TAG, ColdStorageTab)
		}
	},
})

/**
 * The tab in the sidebar of Nextcloud 31 and 32, which the Files app sets up
 * after this script.
 */
function registerTab(attempt = 0) {
	const sidebar = window.OCA?.Files?.Sidebar
	if (!sidebar?.registerTab || !sidebar.Tab) {
		// Not there yet, or a release without it (Nextcloud 33 and later).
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
