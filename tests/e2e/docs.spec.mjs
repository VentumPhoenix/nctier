/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The screenshots of the documentation (docs/screenshots). They are taken
 * only by dev/screenshots.sh, which sets NCTIER_SCREENSHOTS=1.
 */
import { expect, test } from '@playwright/test'
import { login, openFolder } from './nextcloud.mjs'

test.skip(process.env.NCTIER_SCREENSHOTS !== '1', 'Only for dev/screenshots.sh')
test.use({ viewport: { width: 1440, height: 900 } })

test('the Files app with a cold file and its tab', async ({ page }) => {
	await login(page, 'e2e-user', 'E2e-Password-7!x')
	await openFolder(page, '/Holiday')
	await page.locator('[data-cy-files-list-row-name="cold.jpg"] [data-cy-files-list-row-action="nctier-cold"]').click()
	await expect(page.getByText('Cold: stored on the NAS.')).toBeVisible()
	// Let the thumbnails and the preview in the sidebar load.
	await page.waitForLoadState('networkidle')
	await page.screenshot({ path: 'results/screenshots/files.png' })
})

test('the admin page, where the data is', async ({ page }) => {
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')
	const usage = page.locator('#nctier-usage')
	await expect(usage.getByRole('group', { name: 'Files in the user folders by place' })).toBeVisible()
	await usage.screenshot({ path: 'results/screenshots/usage.png' })
})

test('the admin page, simple view', async ({ page }) => {
	// Tall enough that the settings do not scroll inside the page.
	await page.setViewportSize({ width: 1440, height: 1800 })
	await login(page, 'admin', 'admin')
	await page.goto('/index.php/settings/admin/nctier')
	await page.getByRole('tab', { name: 'Simple' }).click()
	await expect(page.getByLabel('Pictures (also raw photos)')).toBeChecked()
	// The default, not the test setting (not saved).
	await page.getByLabel('Move files not opened for (days)').fill('60')
	// What to move: the part of the page that is the same everywhere.
	const heading = await page.getByRole('heading', { name: '2. What to move' }).boundingBox()
	const form = await page.locator('#nctier-policy-form').boundingBox()
	await page.screenshot({
		path: 'results/screenshots/admin.png',
		clip: { x: form.x - 24, y: heading.y - 16, width: Math.min(form.width, 900) + 48, height: form.y + form.height - heading.y + 32 },
	})
})
