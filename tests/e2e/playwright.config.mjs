/**
 * SPDX-FileCopyrightText: 2026 VentumPhoenix
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { defineConfig } from '@playwright/test'

export default defineConfig({
	testDir: '.',
	timeout: 60_000,
	expect: { timeout: 15_000 },
	retries: 0,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL: process.env.NC_URL || 'http://nextcloud',
		locale: 'en-US',
		screenshot: 'only-on-failure',
		trace: 'retain-on-failure',
	},
	outputDir: './results',
})
