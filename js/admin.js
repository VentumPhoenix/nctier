/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Admin page of nctier. Plain JavaScript without a build step; every value
 * coming from the server is inserted as text, never as HTML.
 */
(function () {
	'use strict'

	const translate = (text, vars) => (typeof window.t === 'function' ? window.t('nctier', text, vars) : text)
	const url = (path) => window.OC.generateUrl('/apps/nctier' + path)

	async function api(method, path, body) {
		const response = await fetch(url(path), {
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				requesttoken: window.OC.requestToken,
			},
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		const data = await response.json().catch(() => ({}))
		if (!response.ok) {
			throw new Error((data.errors || [response.statusText]).join('\n'))
		}
		return data
	}

	function el(tag, text, className) {
		const node = document.createElement(tag)
		if (text !== undefined && text !== null) {
			node.textContent = String(text)
		}
		if (className) {
			node.className = className
		}
		return node
	}

	function bytes(value) {
		const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB']
		let size = Number(value) || 0
		let unit = 0
		while (size >= 1024 && unit < units.length - 1) {
			size /= 1024
			unit++
		}
		return size.toFixed(unit === 0 ? 0 : 1) + ' ' + units[unit]
	}

	function date(seconds) {
		return seconds ? new Date(seconds * 1000).toLocaleString() : '—'
	}

	function showResult(id, text, isError) {
		const node = document.getElementById(id)
		node.hidden = false
		node.textContent = text
		node.classList.toggle('nctier-problem', Boolean(isError))
	}

	function renderStatus(status) {
		const card = document.getElementById('nctier-status')
		card.textContent = ''
		const table = el('table')
		const row = (label, value) => {
			const tr = el('tr')
			tr.appendChild(el('td', label))
			tr.appendChild(el('td', value))
			table.appendChild(tr)
		}
		const files = status.files || {}
		const objects = status.objects || {}
		row(translate('Mode'), status.effective.mode)
		row(translate('Cold storage'), status.store ? status.store.type : translate('not configured'))
		row(translate('Store id'), status.storeId || translate('not initialised'))
		row(translate('Cold files'), ((files.cold || {}).count || 0) + ' (' + bytes((files.cold || {}).bytes) + ')')
		row(translate('Local copies of cold files'), ((files.cached || {}).count || 0) + ' (' + bytes((files.cached || {}).bytes) + ')')
		row(translate('Objects on the NAS'), ((objects.present || {}).count || 0) + ' (' + bytes((objects.present || {}).bytes) + ')')
		row(translate('In NAS trash'), ((objects.trashed || {}).count || 0) + ' (' + bytes((objects.trashed || {}).bytes) + ')')
		row(translate('Waiting to be brought back'), status.recallQueue)
		row(translate('Files and folders kept local by users'), status.pins || 0)
		if (status.lastSweep) {
			row(translate('Last sweep'), date(status.lastSweep.startedAt) + ' — ' + status.lastSweep.status)
		}
		if (status.health) {
			row(translate('Last health check'), date(status.health.at))
		}
		card.appendChild(table)

		const problems = Object.assign({}, (status.health && status.health.problems) || {}, status.problems || {})
		const keys = Object.keys(problems)
		if (keys.length > 0) {
			const list = el('ul')
			keys.forEach((key) => list.appendChild(el('li', problems[key], 'nctier-problem')))
			card.appendChild(el('h4', translate('Needs attention')))
			card.appendChild(list)
		}

		const checks = document.getElementById('nctier-selftest')
		checks.textContent = ''
		;(status.selfTest || []).forEach((check) => checks.appendChild(el('li', check.message, check.status)))
	}

	function selectedType(form) {
		const checked = form.querySelector('input[name="type"]:checked')
		return checked ? checked.value : 'sftp'
	}

	function showFieldsetFor(form) {
		const type = selectedType(form)
		form.querySelectorAll('fieldset[data-type]').forEach((fieldset) => {
			fieldset.hidden = fieldset.dataset.type !== type
		})
	}

	function fillStoreForm(form, store) {
		if (!store) {
			showFieldsetFor(form)
			return
		}
		const radio = form.querySelector('input[name="type"][value="' + store.type + '"]')
		if (radio) {
			radio.checked = true
		}
		const fieldset = form.querySelector('fieldset[data-type="' + store.type + '"]')
		Object.entries(store.options || {}).forEach(([name, value]) => {
			const input = fieldset && fieldset.querySelector('[name="' + name + '"]')
			if (!input) {
				return
			}
			if (input.type === 'checkbox') {
				input.checked = value === true || value === '1' || value === 'yes' || value === 'true'
			} else if (input.type === 'password') {
				input.value = ''
				input.placeholder = value ? translate('unchanged') : ''
			} else {
				input.value = value
			}
		})
		showFieldsetFor(form)
	}

	function storeFormData(form) {
		const type = selectedType(form)
		const options = {}
		form.querySelectorAll('fieldset[data-type="' + type + '"] [name]').forEach((input) => {
			options[input.name] = input.type === 'checkbox' ? (input.checked ? 'yes' : 'no') : input.value.trim()
		})
		return { type, options }
	}

	const CHECKBOX_DEFAULTS = {
		previews_before_tiering: 'yes',
		recall_on_access: 'yes',
		never_delete: 'no',
		read_only_store: 'no',
		allow_user_pins: 'yes',
		use_fs_atime: 'no',
	}

	// ----- Simple and Advanced view -----

	const VIEW_KEY = 'nctier-admin-view'

	function showView(view) {
		const root = document.getElementById('nctier-admin')
		root.classList.toggle('nctier-advanced', view === 'advanced')
		root.querySelectorAll('.nctier-tabs [data-view]').forEach((tab) => {
			tab.setAttribute('aria-selected', String(tab.dataset.view === view))
		})
		try {
			window.localStorage.setItem(VIEW_KEY, view)
		} catch (error) {
			// Private browsing: the choice is just not remembered.
		}
	}

	function savedView() {
		try {
			return window.localStorage.getItem(VIEW_KEY) === 'advanced' ? 'advanced' : 'simple'
		} catch (error) {
			return 'simple'
		}
	}

	// ----- Kinds of files: checkboxes kept in step with the pattern list -----

	let fileTypes = {}

	const splitPatterns = (text) => text.split(',').map((pattern) => pattern.trim().toLowerCase()).filter((pattern) => pattern !== '')

	function categoryPatterns(id) {
		return ((fileTypes[id] || {}).patterns || []).map((pattern) => pattern.toLowerCase())
	}

	function checkboxesFromPatterns(form) {
		const patterns = splitPatterns(form.querySelector('[name="mimetypes"]').value)
		form.querySelectorAll('input[data-category]').forEach((box) => {
			const own = categoryPatterns(box.dataset.category)
			// Chosen as soon as one of its patterns is; saving completes it.
			box.checked = own.some((pattern) => patterns.includes(pattern))
		})
	}

	function patternsFromCheckboxes(form) {
		const input = form.querySelector('[name="mimetypes"]')
		const known = new Set(Object.keys(fileTypes).flatMap((id) => categoryPatterns(id)))
		const custom = splitPatterns(input.value).filter((pattern) => !known.has(pattern))
		const chosen = []
		form.querySelectorAll('input[data-category]').forEach((box) => {
			if (box.checked) {
				chosen.push(...categoryPatterns(box.dataset.category))
			}
		})
		input.value = [...new Set([...chosen, ...custom])].join(', ')
	}

	function fillPolicyForm(form, settings, effective) {
		form.querySelectorAll('[name]').forEach((input) => {
			const value = settings[input.name]
			if (input.type === 'checkbox') {
				input.checked = (value || CHECKBOX_DEFAULTS[input.name]) === 'yes'
			} else if (input.tagName === 'SELECT') {
				input.value = value || 'off'
			} else {
				input.value = value || ''
			}
		})
		// The list in effect, also when it is the default.
		form.querySelector('[name="mimetypes"]').value = ((effective && effective.mimetypes) || []).join(', ')
		checkboxesFromPatterns(form)
	}

	function policyFormData(form) {
		const settings = {}
		form.querySelectorAll('[name]').forEach((input) => {
			if (input.type === 'checkbox') {
				settings[input.name] = input.checked ? 'yes' : 'no'
			} else if (input.type === 'number' && input.value.trim() === '') {
				// keep the current value (or the default)
			} else {
				settings[input.name] = input.value.trim()
			}
		})
		return settings
	}

	async function refresh() {
		try {
			const status = await api('GET', '/api/status')
			renderStatus(status)
			return status
		} catch (error) {
			document.getElementById('nctier-status').textContent = translate('Could not load the status: {error}', { error: error.message })
			return null
		}
	}

	async function withButton(button, action) {
		button.disabled = true
		try {
			await action()
		} finally {
			button.disabled = false
		}
	}

	document.addEventListener('DOMContentLoaded', async () => {
		const storeForm = document.getElementById('nctier-store-form')
		const policyForm = document.getElementById('nctier-policy-form')
		if (!storeForm || !policyForm) {
			return
		}

		document.querySelectorAll('#nctier-admin .nctier-tabs [data-view]').forEach((tab) => {
			tab.addEventListener('click', () => showView(tab.dataset.view))
		})
		showView(savedView())

		const status = await refresh()
		if (status) {
			fileTypes = status.fileTypes || {}
			fillStoreForm(storeForm, status.store)
			fillPolicyForm(policyForm, status.settings, status.effective)
		}
		policyForm.querySelectorAll('input[data-category]').forEach((box) => box.addEventListener('change', () => patternsFromCheckboxes(policyForm)))
		policyForm.querySelector('[name="mimetypes"]').addEventListener('input', () => checkboxesFromPatterns(policyForm))

		storeForm.querySelectorAll('input[name="type"]').forEach((radio) => radio.addEventListener('change', () => showFieldsetFor(storeForm)))

		storeForm.addEventListener('submit', (event) => {
			event.preventDefault()
			withButton(event.submitter || storeForm.querySelector('button[type="submit"]'), async () => {
				try {
					await api('POST', '/api/store', storeFormData(storeForm))
					showResult('nctier-store-result', translate('Saved. Use "Test connection" next.'))
					await refresh()
				} catch (error) {
					showResult('nctier-store-result', error.message, true)
				}
			})
		})

		storeForm.addEventListener('click', (event) => {
			const button = event.target.closest('button[data-action]')
			if (!button) {
				return
			}
			const action = button.dataset.action
			withButton(button, async () => {
				try {
					if (action === 'host-key') {
						const host = storeForm.querySelector('[name="host"]').value.trim()
						const port = Number(storeForm.querySelector('[name="port"]').value) || 22
						const result = await api('POST', '/api/store/host-key', { host, port })
						storeForm.querySelector('[name="hostKey"]').value = result.fingerprint
						showResult('nctier-store-result', translate('Host key: {fingerprint}\nCompare it with the NAS (ssh-keygen -lf /etc/ssh/ssh_host_*.pub), then save.', { fingerprint: result.fingerprint }))
					} else if (action === 'key-pair') {
						const result = await api('POST', '/api/store/key-pair')
						const area = document.getElementById('nctier-public-key')
						area.hidden = false
						area.value = result.publicKey
						showResult('nctier-store-result', translate('Add this public key to ~/.ssh/authorized_keys of the NAS user (TrueNAS: Credentials → Users → SSH public key). It replaces any earlier key nctier generated.'))
					} else if (action === 'test') {
						const result = await api('POST', '/api/store/test')
						showResult('nctier-store-result', (result.steps || []).join('\n') + (result.ok ? '' : '\n' + translate('Error: {error}', { error: result.error })), !result.ok)
					} else if (action === 'init') {
						const result = await api('POST', '/api/store/init')
						showResult('nctier-store-result', translate('Store ready (id {id}).', { id: result.storeId }))
					}
					await refresh()
				} catch (error) {
					showResult('nctier-store-result', error.message, true)
				}
			})
		})

		policyForm.addEventListener('submit', (event) => {
			event.preventDefault()
			withButton(event.submitter || policyForm.querySelector('button[type="submit"]'), async () => {
				try {
					await api('POST', '/api/settings', { settings: policyFormData(policyForm) })
					showResult('nctier-policy-result', translate('Saved.'))
					await refresh()
				} catch (error) {
					showResult('nctier-policy-result', error.message, true)
				}
			})
		})

		policyForm.querySelector('button[data-action="dry-run"]').addEventListener('click', (event) => {
			withButton(event.currentTarget, async () => {
				try {
					showResult('nctier-policy-result', translate('Looking for files… this can take a while.'))
					const result = await api('POST', '/api/dry-run')
					if (result.notRun) {
						showResult('nctier-policy-result', result.notRun, true)
						return
					}
					const lines = [translate('{count} files, {size} would be moved{limited}.', {
						count: result.candidates,
						size: bytes(result.candidateBytes),
						limited: result.limited ? translate(' (stopped counting at 5000)') : '',
					})]
					;(result.sample || []).forEach((item) => lines.push(bytes(item.size).padStart(12) + '  ' + item.path))
					showResult('nctier-policy-result', lines.join('\n'))
				} catch (error) {
					showResult('nctier-policy-result', error.message, true)
				}
			})
		})
	})
})()
