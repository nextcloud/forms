/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'

/**
 * Create a small PNG image or a one second WebM video in the browser.
 *
 * @param page the page to create the file in
 * @param type the type of file
 * @return the bytes of the file
 */
export async function createMedia(
	page: Page,
	type: 'image' | 'video',
): Promise<Buffer> {
	const bytes = await page.evaluate(async (type) => {
		const canvas = document.createElement('canvas')
		canvas.width = 64
		canvas.height = 48
		const context = canvas.getContext('2d')!
		context.fillStyle = '#0082c9'
		context.fillRect(0, 0, 64, 48)
		let blob: Blob
		if (type === 'image') {
			blob = await new Promise<Blob>((resolve) => {
				canvas.toBlob((result) => resolve(result!), 'image/png')
			})
		} else {
			const recorder = new MediaRecorder(canvas.captureStream(10), {
				mimeType: 'video/webm',
			})
			const chunks: Blob[] = []
			recorder.ondataavailable = (event) => chunks.push(event.data)
			const stopped = new Promise((resolve) => {
				recorder.onstop = resolve
			})
			recorder.start()
			const timer = setInterval(() => context.fillRect(0, 0, 64, 48), 100)
			await new Promise((resolve) => setTimeout(resolve, 1000))
			recorder.stop()
			await stopped
			clearInterval(timer)
			blob = new Blob(chunks, { type: 'video/webm' })
		}
		return Array.from(new Uint8Array(await blob.arrayBuffer()))
	}, type)
	return Buffer.from(bytes)
}

/**
 * Create a half second 440 Hz tone as a WAV file.
 *
 * @return the bytes of the file
 */
export function createAudio(): Buffer {
	const rate = 8000
	const samples = rate / 2
	const wav = Buffer.alloc(44 + samples * 2)
	wav.write('RIFF', 0)
	wav.writeUInt32LE(36 + samples * 2, 4)
	wav.write('WAVEfmt ', 8)
	wav.writeUInt32LE(16, 16)
	wav.writeUInt16LE(1, 20)
	wav.writeUInt16LE(1, 22)
	wav.writeUInt32LE(rate, 24)
	wav.writeUInt32LE(rate * 2, 28)
	wav.writeUInt16LE(2, 32)
	wav.writeUInt16LE(16, 34)
	wav.write('data', 36)
	wav.writeUInt32LE(samples * 2, 40)
	for (let i = 0; i < samples; i++) {
		wav.writeInt16LE(
			Math.round(Math.sin((2 * Math.PI * 440 * i) / rate) * 8000),
			44 + i * 2,
		)
	}
	return wav
}

/**
 * Upload a file to the logged in user's files and share it by public link.
 *
 * @param page the page of the logged in user
 * @param name the file name
 * @param content the file content
 * @param permissions the permissions of the share link, reading only by default
 * @return the public link of the share
 */
export async function sharePublicly(
	page: Page,
	name: string,
	content: Buffer,
	permissions = 1,
): Promise<string> {
	const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json' }
	const user = await page.request.get('../ocs/v2.php/cloud/user', { headers })
	const userId = (await user.json()).ocs.data.id
	const upload = await page.request.put(
		`../remote.php/dav/files/${encodeURIComponent(userId)}/${name}`,
		{ headers, data: content },
	)
	expect(upload.ok()).toBeTruthy()
	const share = await page.request.post(
		'../ocs/v2.php/apps/files_sharing/api/v1/shares',
		{
			headers,
			form: { path: `/${name}`, shareType: 3, permissions },
		},
	)
	expect(share.ok()).toBeTruthy()
	return (await share.json()).ocs.data.url
}

/**
 * Change the permissions of the public link share of a file of the logged in user.
 *
 * @param page the page of the logged in user
 * @param name the file name
 * @param permissions the new permissions of the share link
 */
export async function setSharePermissions(
	page: Page,
	name: string,
	permissions: number,
): Promise<void> {
	const headers = { 'OCS-APIRequest': 'true', Accept: 'application/json' }
	const shares = await page.request.get(
		'../ocs/v2.php/apps/files_sharing/api/v1/shares',
		{ headers, params: { path: `/${name}` } },
	)
	const [share] = (await shares.json()).ocs.data
	const updated = await page.request.put(
		`../ocs/v2.php/apps/files_sharing/api/v1/shares/${share.id}`,
		{ headers, form: { permissions } },
	)
	expect(updated.ok()).toBeTruthy()
}
