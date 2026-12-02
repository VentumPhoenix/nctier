/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What users and administrators see (design §8.5 and the admin page), in a
 * real browser against the development instance. dev/test-e2e.sh prepares
 * the files (tests/Integration/E2eFixtureTest.php) and runs this.
 */
import { expect, test } from '@playwright/test'
import { login, openFolder } from './nextcloud.mjs'

const USER = 'e2e-user'
const USER_DE = 'e2e-user-de'
const PASSWORD = 'E2e-Password-7!x'

const row = (page, name) => page.locator(`[data-cy-files-list-row-name="${name}"]`)
const action = (page, name, id) => row(page, name).locator(`[data-cy-files-list-row-action="${id}"]`)

test('the file list marks cold files and files kept local', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await openFolder(page, '/Holiday')

	await expect(row(page, 'cold.jpg')).toBeVisible()
	await expect(action(page, 'cold.jpg', 'nctier-cold')).toBeVisible()
	await expect(action(page, 'hot.jpg', 'nctier-cold')).toHaveCount(0)
	await expect(action(page, 'notes.txt', 'nctier-cold')).toHaveCount(0)
	await expect(action(page, 'pinned.jpg', 'nctier-pinned')).toBeVisible()
	await expect(action(page, 'cold.jpg', 'nctier-pinned')).toHaveCount(0)
})

test('the sidebar tab shows the state and keeps a cold file local', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await openFolder(page, '/Holiday')

	await action(page, 'cold.jpg', 'nctier-cold').click()
	await expect(page.getByText('Cold: stored on the NAS.')).toBeVisible()
	const keep = page.getByLabel('Never move this file to cold storage')
	await expect(keep).not.toBeChecked()
	await expect(page.getByRole('button', { name: 'Bring it back now' })).toBeVisible()

	await keep.check()
	await expect(keep).toBeChecked()
	await expect(page.getByText('It is being brought back from the NAS.')).toBeVisible()
})

test('cold files are marked as not available while the NAS cannot be reached', async ({ page }) => {
	// What the server says while the NAS is offline (tests/Integration/WebDavTest.php).
	await page.route('**/remote.php/dav/**', async (route) => {
		if (route.request().method() !== 'PROPFIND') {
			return route.fallback()
		}
		const response = await route.fetch()
		const body = (await response.text()).replaceAll('<nc:nctier-offline>false<', '<nc:nctier-offline>true<')
		return route.fulfill({ response, body })
	})
	await page.route(/\/apps\/nctier\/api\/files\/\d+$/, async (route) => {
		const response = await route.fetch()
		return route.fulfill({ response, json: { ...(await response.json()), nasOffline: true } })
	})
	// A file no other test keeps local, of the user whose language is German.
	await login(page, USER_DE, PASSWORD)
	await openFolder(page, '/Urlaub')

	await expect(action(page, 'kalt.jpg', 'nctier-cold')).toContainText('Nicht verfügbar')
	await action(page, 'kalt.jpg', 'nctier-cold').click()
	await expect(page.getByText('Diese Datei liegt auf dem NAS, das gerade nicht erreichbar ist. Versuche es später noch einmal. '
		+ 'Wenn das länger so bleibt, wende dich an deine Administration.')).toBeVisible()
	await expect(page.getByRole('button', { name: 'Jetzt zurückholen' })).toBeVisible()
})

test('the sidebar tab says why a file is not moved', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await openFolder(page, '/Holiday')

	await row(page, 'notes.txt').click({ button: 'right' })
	await page.getByRole('menuitem', { name: /details/i }).click()
	await page.getByRole('tab', { name: 'Cold storage' }).click()
	await expect(page.getByText('Hot: stored on this server.')).toBeVisible()
	await expect(page.getByText('Files of this type are not moved to cold storage.')).toBeVisible()
})

test('the Files app speaks the language of the user', async ({ page }) => {
	await login(page, USER_DE, PASSWORD)
	await openFolder(page, '/Urlaub')

	await action(page, 'kalt.jpg', 'nctier-cold').click()
	await expect(page.getByText('Kalt: auf dem NAS gespeichert.')).toBeVisible()
	await expect(page.getByLabel('Diese Datei nie in den Kaltspeicher verschieben')).not.toBeChecked()
	await expect(page.getByRole('button', { name: 'Jetzt zurückholen' })).toBeVisible()
})

test('the admin page has a simple and an advanced view', async ({ page }) => {
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')

	// Removing the app does not bring cold files back: say how, up front.
	await expect(page.locator('#nctier-removal')).toContainText('Before you disable or remove nctier, run occ nctier:recall --all')
	await expect(page.locator('#nctier-removal code')).toHaveText('occ nctier:recall --all')

	// Where the data is: the user folders by place, the NAS, the disk.
	const usage = page.locator('#nctier-usage')
	await expect(usage.getByRole('heading', { name: 'Where the data is' })).toBeVisible()
	await expect(usage.getByRole('group', { name: 'Files in the user folders by place' })).toBeVisible()
	await expect(usage.locator('.nctier-segment.nctier-series-3')).toHaveAttribute('aria-label', /^Only on the NAS: /)
	for (const name of ['Only on this server', 'On this server and on the NAS', 'Only on the NAS']) {
		await expect(usage.locator('.nctier-legend').getByText(name, { exact: true })).toBeVisible()
	}
	await expect(usage.getByRole('meter', { name: 'Disk of this server' })).toBeVisible()
	await usage.getByText('Show as a table').click()
	await expect(usage.locator('.nctier-usage-table td', { hasText: 'Total' })).toBeVisible()

	await page.getByRole('tab', { name: 'Simple' }).click()
	await expect(page.getByLabel('Pictures (also raw photos)')).toBeChecked()
	await expect(page.getByLabel('Archives (zip, 7z, rar, tar, gz, …)')).toBeChecked()
	await expect(page.getByLabel('Audio')).not.toBeChecked()
	await expect(page.getByLabel('Minimum size (KiB)')).toBeHidden()

	await page.getByRole('tab', { name: 'Advanced' }).click()
	await expect(page.getByLabel('Minimum size (KiB)')).toBeVisible()
	// Never set: shown as the server has it, on.
	await expect(page.getByLabel('Also count file system access times as use')).toBeChecked()
	const patterns = page.getByLabel(/^File types/)
	await expect(patterns).not.toHaveValue(/audio\/\*/)

	await page.getByLabel('Audio').check()
	await expect(patterns).toHaveValue(/audio\/\*/)
	await page.locator('#nctier-policy-form button[type="submit"]').click()
	await expect(page.locator('#nctier-policy-result')).toHaveText('Saved.')

	await page.reload()
	await expect(page.getByLabel('Audio')).toBeChecked()
	await page.getByLabel('Audio').uncheck()
	await page.locator('#nctier-policy-form button[type="submit"]').click()
	await expect(page.locator('#nctier-policy-result')).toHaveText('Saved.')
})

/**
 * The NAS connection: an SFTP server set up through the form, with its host
 * key detected and a key pair generated; a new store is refused while files
 * are cold. The local store of the other tests is put back at the end.
 */
test('the admin page connects an SFTP server', async ({ page }) => {
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')
	await page.getByRole('tab', { name: 'Advanced' }).click()
	const form = page.locator('#nctier-store-form')
	const result = page.locator('#nctier-store-result')
	const localDirectory = await form.getByLabel('Directory on this server').inputValue()
	expect(localDirectory).toMatch(/^\/srv\/nas\//)

	try {
		await form.getByLabel('SFTP (recommended for TrueNAS)').check()
		await form.getByLabel('Host', { exact: true }).fill('sftp-shell')
		await form.getByLabel('Port').fill('2222')
		await form.getByLabel('User', { exact: true }).fill('nas')
		await form.getByLabel('Directory on the NAS').fill('e2e-' + Date.now())
		await form.getByLabel('Password (leave empty to keep, or use a key)').fill('nas-password')
		await form.getByRole('button', { name: 'Detect' }).click()
		await expect(form.getByLabel('Host key fingerprint')).toHaveValue(/^SHA256:/)
		await expect(result).toContainText('Compare it with the NAS')
		await form.locator('button[type="submit"]').click()
		await expect(result).toContainText('Saved.')

		// Reached, but it is not where the configured store is.
		await form.getByRole('button', { name: 'Test connection' }).click()
		await expect(result).toContainText('Connected to sftp://nas@sftp-shell:2222')
		await expect(result).toContainText('The store marker nctier.json is missing')

		// The generated key replaces the password; the NAS does not know it yet.
		await form.getByRole('button', { name: 'Generate key pair' }).click()
		await expect(page.getByLabel('Public key for the NAS')).toHaveValue(/^ssh-rsa \S+ nctier@/)
		await form.getByRole('button', { name: 'Test connection' }).click()
		await expect(result).toContainText('login refused')

		// Cold files name the configured store: a new one is refused.
		await form.getByLabel('Password (leave empty to keep, or use a key)').fill('nas-password')
		await form.locator('button[type="submit"]').click()
		await expect(result).toContainText('Saved.')
		await form.getByRole('button', { name: 'Initialize store' }).click()
		await expect(result).toContainText('objects belong to the configured store')
	} finally {
		await form.getByLabel('Local directory (e.g. NFS mount)').check()
		await form.getByLabel('Directory on this server').fill(localDirectory)
		await form.locator('button[type="submit"]').click()
		await expect(result).toContainText('Saved.')
	}
	await form.getByRole('button', { name: 'Test connection' }).click()
	await expect(result).toContainText('Store marker matches')
})

test('the admin page tests the connection and shows what would be moved', async ({ page }) => {
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')
	await page.getByRole('tab', { name: 'Simple' }).click()

	await page.getByRole('button', { name: 'Test connection' }).click()
	const store = page.locator('#nctier-store-result')
	await expect(store).toContainText('Connected to')
	await expect(store).toContainText('Store marker matches')
	await expect(store).toContainText('Upload, verification and read-back')
	await expect(store).not.toContainText('Error')

	await page.getByRole('button', { name: 'Show what would be moved' }).click()
	await expect(page.locator('#nctier-policy-result')).toContainText(/\d+ files, .+ would be moved/)
})
