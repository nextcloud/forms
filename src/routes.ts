/*!
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { RouteLocationNormalized, RouteRecordRaw } from 'vue-router'

const Create = () => import('./views/Create.vue')
const Results = () => import('./views/Results.vue')
const Submit = () => import('./views/Submit.vue')
const EmptyContent = () => import('./FormsEmptyContent.vue')

/** The editor and the responses of a form */
export const viewRoutes = [
	{
		path: '/:hash/edit',
		components: { default: Create },
		name: 'edit',
		props: { default: true },
	},
	{
		path: '/:hash/results',
		children: [
			{
				path: '',
				name: 'results',
				props: { default: true },
				redirect: (to: RouteLocationNormalized) => {
					const validViews = ['summary', 'responses']
					const storedView = localStorage.getItem(
						`nextcloud_forms_${to.params.hash as string}_activeResponseView`,
					)
					const lastViewId =
						storedView && validViews.includes(storedView)
							? storedView
							: 'summary'
					return {
						name: `results.${lastViewId}`,
						params: { hash: to.params.hash },
					}
				},
			},
			{
				path: 'summary',
				name: 'results.summary',
				props: { default: true },
				components: { default: Results },
			},
			{
				path: 'responses',
				name: 'results.responses',
				props: { default: true },
				components: { default: Results },
			},
		],
	},
] as unknown as RouteRecordRaw[]

export const routes = [
	{
		path: '/',
		name: 'root',
		components: { default: EmptyContent },
	},
	{
		path: '/archived',
		name: 'archived',
		components: { default: EmptyContent },
	},
	{
		path: '/labels',
		name: 'labels',
		components: { default: EmptyContent },
	},
	{
		path: '/trash',
		name: 'trash',
		components: { default: EmptyContent },
	},
	{
		path: '/:hash',
		redirect: { name: 'submit' },
		name: 'formRoot',
		props: true,
	},
	...viewRoutes,
	{
		path: '/:hash/submit/:submissionId?',
		components: { default: Submit },
		name: 'submit',
		props: { default: true },
	},
	{
		path: '/:hash/prefill',
		components: { default: Submit },
		name: 'prefill',
		props: { default: true },
	},
] as unknown as RouteRecordRaw[]
