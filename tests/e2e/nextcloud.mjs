/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Steps through Nextcloud that every browser test needs.
 */

export async function login(page, user, password) {
	await page.goto('/index.php/login')
	await page.locator('#user').fill(user)
	await page.locator('#password').fill(password)
	await page.locator('form button[type="submit"]').first().click()
	await page.waitForURL((url) => !url.pathname.endsWith('/login'))
}

/**
 * Open a folder in the Files app at the address Nextcloud itself links to:
 * /apps/files where pretty URLs work, /index.php/apps/files elsewhere. The
 * Files app of Nextcloud 36 renders nothing when opened at /index.php/…
 * while pretty URLs work, as links in its own pages never are.
 */
export async function openFolder(page, dir) {
	const files = await page.evaluate(() => window.OC.generateUrl('/apps/files/files'))
	await page.goto(`${files}?dir=${encodeURI(dir)}`)
}
