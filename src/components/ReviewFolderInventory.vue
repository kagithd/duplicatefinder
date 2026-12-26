<template>
	<section class="folder-inventory" aria-labelledby="folder-inventory-heading">
		<h2 id="folder-inventory-heading">{{ t('duplicatefinder', 'Review a whole folder') }}</h2>
		<p>{{ t('duplicatefinder', 'This lists native Nextcloud home files from the file cache and possible copies from the stored duplicate index. It does not prove a complete filesystem inventory, current byte equality or file integrity.') }}</p>
		<form @submit.prevent="start">
			<label>{{ t('duplicatefinder', 'Source folder (absolute path)') }}
				<input v-model.trim="folder" data-source-folder maxlength="4096" placeholder="/user/files/folder">
			</label>
			<label>{{ t('duplicatefinder', 'Preferred folder for kept copies (optional)') }}
				<input v-model.trim="preferredFolder" data-preferred-folder maxlength="4096" placeholder="/user/files/folder">
			</label>
			<button type="submit" :disabled="loading">{{ t('duplicatefinder', 'List folder files') }}</button>
		</form>
		<p v-if="error" role="alert">{{ error }}</p>
		<p v-if="loading" role="status">{{ t('duplicatefinder', 'Loading folder page') }}</p>
		<template v-if="activeFolder">
			<p>{{ t('duplicatefinder', 'Selected source folder') }}: {{ activeFolder }} · {{ t('duplicatefinder', 'Files on this page') }}: {{ items.length }}</p>
			<p>{{ t('duplicatefinder', 'Preferred-pair candidates on this page') }}: {{ preferredPairs().length }}. {{ t('duplicatefinder', 'Only pairs with exactly one independent, available copy in the preferred folder are selected for byte checks.') }}</p>
			<button type="button" data-folder-batch-check :disabled="loading || !preferredPairs().length" @click="$emit('add-byte-checks', preferredCheckMembers())">{{ t('duplicatefinder', 'Add preferred pairs to SHA-256 check selection') }}</button>
			<p v-if="!loading && !items.length">{{ t('duplicatefinder', 'No files on this page') }}</p>
			<ol>
				<li v-for="item in items" :key="item.fileId" data-folder-file>
					<strong>{{ item.path }}</strong>
					<p>{{ t('duplicatefinder', 'File ID') }} {{ item.fileId }} · {{ formatSize(item.size) }} · {{ indexLabel(item.indexStatus) }}</p>
					<p v-if="item.indexStatus === 'source_identity_unavailable'" role="status">{{ t('duplicatefinder', 'Current source identity could not be confirmed; no action is prepared.') }}</p>
					<p v-if="item.peerStatus === 'too_many_index_references'" role="status">{{ t('duplicatefinder', 'More than 100 indexed references; this list is incomplete.') }}</p>
					<p v-if="!independentPeers(item).length && item.peerStatus === 'too_many_index_references'">{{ t('duplicatefinder', 'No independent copy in the displayed references; result unresolved.') }}</p>
					<p v-else-if="!independentPeers(item).length">{{ t('duplicatefinder', 'No independent native copy shown. Keep this file.') }}</p>
					<ul v-else>
						<li v-for="peer in orderedPeers(item)" :key="peer.id">
							{{ peer.indexOwner }} · {{ peer.indexPath }}
							<span v-if="peer.sameFileId"> · {{ t('duplicatefinder', 'Same physical file through another path') }}</span>
							<span v-else-if="preferred(peer)"> · {{ t('duplicatefinder', 'Preferred folder') }}</span>
							<span v-if="peer.availability !== 'available'"> · {{ t('duplicatefinder', 'Current file unavailable') }}</span>
							<button v-if="item.sourceObserved && peer.availability === 'available' && !peer.sameFileId && item.peerStatus === 'indexed_page_complete'" data-prepare-pair type="button" @click="$emit('prepare-pair', { sourceRef: item.appRef, keepRef: peer.id, fileId: item.fileId, path: item.path })">{{ t('duplicatefinder', 'Prepare proposal with this kept copy') }}</button>
						</li>
					</ul>
					<button v-if="item.appRef && independentPeers(item).length" type="button" @click="$emit('open-reference', item.appRef)">{{ t('duplicatefinder', 'Open this duplicate group') }}</button>
				</li>
			</ol>
			<nav :aria-label="t('duplicatefinder', 'Folder pages')">
				<button type="button" :disabled="loading || cursor === 0" @click="load(0)">{{ t('duplicatefinder', 'First page') }}</button>
				<button type="button" :disabled="loading || nextCursor === null" @click="load(nextCursor)">{{ t('duplicatefinder', 'Next files') }}</button>
			</nav>
		</template>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export default {
	name: 'ReviewFolderInventory',
	data() { return { folder: '', preferredFolder: '', activeFolder: '', owner: '', cursor: 0, nextCursor: null, items: [], loading: false, error: '', request: 0 } },
	beforeDestroy() { this.request++ },
	methods: {
		start() {
			const match = this.folder.match(/^\/([^/]+)\/files(?:\/.*)?$/)
			if (!match || this.folder.split('/').some(part => part === '.' || part === '..')) {
				this.error = this.t('duplicatefinder', 'Enter a native home folder path such as /user/files/folder.')
				return
			}
			this.owner = match[1]
			this.activeFolder = this.folder.replace(/\/$/, '')
			this.load(0)
		},
		async load(cursor) {
			const request = ++this.request
			this.loading = true
			this.error = ''
			this.items = []
			this.cursor = cursor
			this.nextCursor = null
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/folder-inventory'), { params: { owner: this.owner, folder: this.activeFolder, cursor, pageSize: 10 } })
				if (request !== this.request) return
				this.items = data.items
				this.nextCursor = data.nextCursor
			} catch (error) {
				if (request === this.request) this.error = this.t('duplicatefinder', 'Folder page could not be loaded. No files were changed.')
			} finally { if (request === this.request) this.loading = false }
		},
		independentPeers(item) { return item.peers.filter(peer => peer.nodeId !== null && !peer.sameFileId) },
		preferredPairs() {
			if (!this.preferredFolder) return []
			return this.items.flatMap(item => {
				if (item.indexStatus !== 'indexed' || item.peerStatus !== 'indexed_page_complete' || !item.sourceObserved) return []
				const peers = this.independentPeers(item).filter(peer => peer.availability === 'available' && this.preferred(peer)
					&& !peer.indexPath.startsWith(this.activeFolder + '/'))
				return peers.length === 1 ? [{ source: item.sourceObserved, kept: peers[0] }] : []
			})
		},
		preferredCheckMembers() {
			const selected = new Map()
			for (const pair of this.preferredPairs()) for (const member of [pair.source, pair.kept]) selected.set(member.id, member)
			return [...selected.values()]
		},
		preferred(peer) {
			const prefix = this.preferredFolder.replace(/\/$/, '') + '/'
			return this.preferredFolder !== '' && peer.indexPath.startsWith(prefix)
		},
		orderedPeers(item) { return [...item.peers].sort((a, b) => Number(this.preferred(b)) - Number(this.preferred(a))) },
		indexLabel(status) {
			const labels = { missing: 'Not in duplicate index', indexed: 'Stored hash available; not rechecked', ignored: 'Ignored by duplicate index', multiple_index_rows: 'Conflicting index rows', invalid_hash: 'Invalid stored hash' }
			return this.t('duplicatefinder', labels[status] || 'Unknown index state')
		},
		formatSize(value) { return new Intl.NumberFormat(undefined).format(value) + ' B' },
	},
}
</script>

<style scoped>
.folder-inventory { border: 1px solid var(--color-border); border-radius: var(--border-radius); padding: 16px; margin: 16px 0; }
.folder-inventory label { display: block; margin: 8px 0; }
.folder-inventory input { display: block; width: min(100%, 650px); }
.folder-inventory li { overflow-wrap: anywhere; margin: 8px 0; }
.folder-inventory > ol > li { border-top: 1px solid var(--color-border); padding: 12px 0; }
.folder-inventory button { margin: 4px; }
</style>
