/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What users and administrators see (design §8.5 and the admin page), in a
 * real browser against the development instance. dev/test-e2e.sh prepares
 * the files (tests/Integration/E2eFixtureTest.php) and runs this.
 */
import { expect, test } from '@playwright/test'

const USER = 'e2e-user'
const USER_DE = 'e2e-user-de'
const PASSWORD = 'E2e-Password-7!x'

async function login(page, user, password) {
	await page.goto('/index.php/login')
	await page.locator('#user').fill(user)
	await page.locator('#password').fill(password)
	await page.locator('form button[type="submit"]').first().click()
	await page.waitForURL((url) => !url.pathname.endsWith('/login'))
}

const row = (page, name) => page.locator(`[data-cy-files-list-row-name="${name}"]`)
const action = (page, name, id) => row(page, name).locator(`[data-cy-files-list-row-action="${id}"]`)

test('the file list marks cold files and files kept local', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await page.goto('/index.php/apps/files/files?dir=/Holiday')

	await expect(row(page, 'cold.jpg')).toBeVisible()
	await expect(action(page, 'cold.jpg', 'nctier-cold')).toBeVisible()
	await expect(action(page, 'hot.jpg', 'nctier-cold')).toHaveCount(0)
	await expect(action(page, 'notes.txt', 'nctier-cold')).toHaveCount(0)
	await expect(action(page, 'pinned.jpg', 'nctier-pinned')).toBeVisible()
	await expect(action(page, 'cold.jpg', 'nctier-pinned')).toHaveCount(0)
})

test('the sidebar tab shows the state and keeps a cold file local', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await page.goto('/index.php/apps/files/files?dir=/Holiday')

	await action(page, 'cold.jpg', 'nctier-cold').click()
	await expect(page.getByText('Cold: stored on the NAS.')).toBeVisible()
	const keep = page.getByLabel('Never move this file to cold storage')
	await expect(keep).not.toBeChecked()
	await expect(page.getByRole('button', { name: 'Bring it back now' })).toBeVisible()

	await keep.check()
	await expect(keep).toBeChecked()
	await expect(page.getByText('It is being brought back from the NAS.')).toBeVisible()
})

test('the sidebar tab says why a file is not moved', async ({ page }) => {
	await login(page, USER, PASSWORD)
	await page.goto('/index.php/apps/files/files?dir=/Holiday')

	await row(page, 'notes.txt').click({ button: 'right' })
	await page.getByRole('menuitem', { name: /details/i }).click()
	await page.getByRole('tab', { name: 'Cold storage' }).click()
	await expect(page.getByText('Hot: stored on this server.')).toBeVisible()
	await expect(page.getByText('Files of this type are not moved to cold storage.')).toBeVisible()
})

test('the Files app speaks the language of the user', async ({ page }) => {
	await login(page, USER_DE, PASSWORD)
	await page.goto('/index.php/apps/files/files?dir=/Urlaub')

	await action(page, 'kalt.jpg', 'nctier-cold').click()
	await expect(page.getByText('Kalt: auf dem NAS gespeichert.')).toBeVisible()
	await expect(page.getByLabel('Diese Datei nie in den Kaltspeicher verschieben')).not.toBeChecked()
	await expect(page.getByRole('button', { name: 'Jetzt zurückholen' })).toBeVisible()
})

test('the admin page has a simple and an advanced view', async ({ page }) => {
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')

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
