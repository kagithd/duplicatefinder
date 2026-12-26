<template>
	<section class="folder-inventory" aria-labelledby="folder-inventory-heading">
		<h2 id="folder-inventory-heading">{{ t('duplicatefinder', 'Review a whole folder') }}</h2>
		<p>{{ t('duplicatefinder', 'This lists native Nextcloud home files from the file cache and possible copies from the stored duplicate index. It does not prove a complete filesystem inventory, current byte equality or file integrity.') }}</p>
		<form @submit.prevent="start">
			<label>{{ t('duplicatefinder', 'Source folder (absolute path)') }}
				<input v-model.trim="folder" data-source-folder :disabled="collecting" maxlength="4096" placeholder="/user/files/folder">
			</label>
			<label>{{ t('duplicatefinder', 'Preferred folder for kept copies (optional)') }}
				<input v-model.trim="preferredFolder" data-preferred-folder :disabled="collecting" maxlength="4096" placeholder="/user/files/folder">
			</label>
			<button type="submit" :disabled="loading || collecting">{{ t('duplicatefinder', 'List folder files') }}</button>
		</form>
		<p v-if="error" role="alert">{{ error }}</p>
		<p v-if="loading" role="status">{{ t('duplicatefinder', 'Loading folder page') }}</p>
		<template v-if="activeFolder">
			<p>{{ t('duplicatefinder', 'Selected source folder') }}: {{ activeFolder }} · {{ t('duplicatefinder', 'Files on this page') }}: {{ items.length }}</p>
			<p v-if="!indexPageComplete" role="status">{{ t('duplicatefinder', 'The duplicate index page is incomplete. Its files remain visible but no pairs can be selected from this page.') }}</p>
			<div class="folder-inventory__collect">
				<button type="button" data-collect-folder :disabled="collecting || batchBusy || !preferredFolder || selectedPairs.length >= 100 || collectEnd" @click="collectFolder">{{ t('duplicatefinder', 'Collect matching pairs from folder') }}</button>
				<button v-if="collecting" type="button" data-stop-collect @click="stopCollect">{{ t('duplicatefinder', 'Stop folder collection') }}</button>
				<p role="status">{{ t('duplicatefinder', 'Folder files examined') }}: {{ collectScanned }} · {{ t('duplicatefinder', 'Unique preferred candidates found') }}: {{ collectEligible }} · {{ t('duplicatefinder', 'Files without a unique preferred candidate') }}: {{ collectUnresolved }}</p>
				<p v-if="collectIncompletePages" role="status">{{ t('duplicatefinder', 'Folder pages with incomplete duplicate index') }}: {{ collectIncompletePages }}</p>
				<p v-if="collectEnd">{{ t('duplicatefinder', 'Reached the end of the Nextcloud filecache folder listing. This does not prove complete filesystem coverage.') }}</p>
				<p v-if="collectLimit">{{ t('duplicatefinder', 'Draft limit reached. Save this selection, then start the next draft to continue at the saved cursor.') }}</p>
				<p v-if="collectScanned && !collecting && !collectEnd && !collectLimit">{{ t('duplicatefinder', 'More folder pages may remain. Click collect again to continue from the last completed page.') }}</p>
				<p v-if="collectError" role="alert">{{ collectError }}</p>
			</div>
			<p>{{ t('duplicatefinder', 'Preferred-pair candidates on this page') }}: {{ preferredPairs().length }}. {{ t('duplicatefinder', 'Only pairs with exactly one independent, available copy in the preferred folder are selected for byte checks.') }}</p>
			<button type="button" data-folder-batch-check :disabled="loading || !preferredPairs().length" @click="$emit('add-byte-checks', preferredCheckMembers())">{{ t('duplicatefinder', 'Add preferred pairs to SHA-256 check selection') }}</button>
			<button type="button" data-add-folder-page :disabled="loading || batchBusy || !preferredPairs().length" @click="addPagePairs">{{ t('duplicatefinder', 'Add preferred pairs to folder draft') }}</button>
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
							<button v-if="item.sourceObserved && peer.availability === 'available' && !peer.sameFileId && item.peerStatus === 'indexed_page_complete' && (!preferredFolder || preferred(peer))" data-add-folder-pair type="button" :disabled="batchBusy" @click="addPair(item.sourceObserved, peer)">{{ t('duplicatefinder', 'Add pair to folder draft') }}</button>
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
		<section class="folder-inventory__batch" aria-labelledby="folder-batch-heading">
			<h3 id="folder-batch-heading">{{ t('duplicatefinder', 'Folder decision draft') }}</h3>
			<p>{{ t('duplicatefinder', 'Selected pairs across folder pages') }}: {{ selectedPairs.length }}/100. {{ t('duplicatefinder', 'This selection does not prove complete folder coverage and cannot execute any file action.') }}</p>
			<p v-if="draftFolder">{{ t('duplicatefinder', 'Draft source folder') }}: {{ draftFolder }} · {{ t('duplicatefinder', 'Draft preferred folder') }}: {{ draftPreferredFolder || '—' }}</p>
			<ol>
				<li v-for="(pair, index) in selectedPairs" :key="pair.sourceRef" data-selected-folder-pair>
					{{ pair.expectedSource.indexOwner }} · {{ pair.expectedSource.indexPath }} → {{ pair.expectedKeep.indexOwner }} · {{ pair.expectedKeep.indexPath }}
					<button type="button" :disabled="batchBusy" @click="removePair(index)">{{ t('duplicatefinder', 'Remove pair from draft') }}</button>
				</li>
			</ol>
			<div v-if="selectedPairs.length" class="folder-inventory__checks">
				<p>{{ t('duplicatefinder', 'Byte-check pair page') }} {{ checkOffset + 1 }}–{{ Math.min(checkOffset + 10, selectedPairs.length) }} / {{ selectedPairs.length }}</p>
				<button type="button" :disabled="checkOffset === 0" @click="checkOffset -= 10">{{ t('duplicatefinder', 'Previous check pairs') }}</button>
				<button type="button" :disabled="checkOffset + 10 >= selectedPairs.length" @click="checkOffset += 10">{{ t('duplicatefinder', 'Next check pairs') }}</button>
				<button type="button" data-folder-draft-check :disabled="batchBusy" @click="$emit('add-byte-checks', selectedCheckMembers())">{{ t('duplicatefinder', 'Add these pairs to SHA-256 check selection') }}</button>
			</div>
			<label>{{ t('duplicatefinder', 'Folder draft note') }}<textarea v-model="batchNote" :disabled="batchBusy" maxlength="4096" @input="batchSaved = false" /></label>
			<button type="button" data-save-folder-batch :disabled="batchBusy || batchSaved || !selectedPairs.length" @click="saveBatch">{{ t('duplicatefinder', 'Save exact folder draft revision') }}</button>
			<button type="button" :disabled="batchBusy || !selectedPairs.length" @click="discardBatch">{{ t('duplicatefinder', 'Discard folder draft selection') }}</button>
			<p v-if="batchError" role="alert">{{ batchError }}</p>
			<p v-if="batchSaved" role="status">{{ t('duplicatefinder', 'Folder draft saved. No files or index entries were changed.') }}</p>
			<h4>{{ t('duplicatefinder', 'Saved folder drafts') }}</h4>
			<button type="button" :disabled="batchBusy" @click="loadBatches(0)">{{ t('duplicatefinder', 'Load saved folder drafts') }}</button>
			<ul><li v-for="batch in batches" :key="batch.batchId">
				<button type="button" :disabled="batchBusy" @click="openBatch(batch.batchId, batch.revision)">{{ batch.batchId }} · {{ t('duplicatefinder', 'Revision') }} {{ batch.revision }}</button>
			</li></ul>
			<button v-if="nextBatchCursor !== null" type="button" :disabled="batchBusy" @click="loadBatches(nextBatchCursor)">{{ t('duplicatefinder', 'Next saved folder drafts') }}</button>
			<template v-if="batchRecord">
				<h4>{{ t('duplicatefinder', 'Exact saved folder draft') }} {{ batchRecord.batchId }} / {{ batchRecord.revision }}</h4>
				<p>{{ batchRecord.creator }} · {{ new Date(batchRecord.createdAt * 1000).toLocaleString() }} · {{ t('duplicatefinder', 'Not executable') }}</p>
				<p>{{ t('duplicatefinder', 'Source folder') }}: {{ batchRecord.folder }} · {{ t('duplicatefinder', 'Selected pairs') }}: {{ batchRecord.pairs.length }}</p>
				<p v-if="batchRecord.navigation">{{ t('duplicatefinder', 'Saved navigation cursor') }}: {{ batchRecord.navigation.nextFileId === null ? '—' : batchRecord.navigation.nextFileId }} · {{ t('duplicatefinder', 'Folder files examined') }}: {{ batchRecord.navigation.filesExamined }} · {{ t('duplicatefinder', 'Folder pages with incomplete duplicate index') }}: {{ batchRecord.navigation.incompleteIndexPages || 0 }}. {{ t('duplicatefinder', 'This cursor is a navigation hint, not verified folder coverage.') }}</p>
				<p>{{ t('duplicatefinder', 'Folder coverage and current bytes are not proven by this draft. Every file action still needs a separate reviewed plan and authorization.') }}</p>
				<details><summary>{{ t('duplicatefinder', 'Technical record fingerprint') }}</summary><code>{{ batchRecord.recordSha256 }}</code></details>
				<ol><li v-for="pair in batchRecord.pairs" :key="pair.sourceRef" data-saved-folder-pair>
					{{ pair.source.indexOwner }} · {{ pair.source.indexPath }} → {{ pair.kept.indexOwner }} · {{ pair.kept.indexPath }}
					<button type="button" data-prepare-saved-pair :disabled="batchBusy" @click="$emit('prepare-pair', { sourceRef: pair.sourceRef, keepRef: pair.keepRef, fileId: pair.source.nodeId, path: pair.source.indexPath })">{{ t('duplicatefinder', 'Prepare individual plan for this pair') }}</button>
				</li></ol>
				<button type="button" :disabled="batchBusy || selectedPairs.length > 0 || batchRecord.headRevision !== batchRecord.revision" @click="editBatch">{{ t('duplicatefinder', 'Edit as new folder revision') }}</button>
				<button v-if="batchRecord.navigation && batchRecord.preferredFolders.length === 1 && !batchRecord.navigation.listingEnd" type="button" data-continue-folder :disabled="batchBusy || selectedPairs.length > 0 || batchRecord.headRevision !== batchRecord.revision" @click="continueBatch">{{ t('duplicatefinder', 'Start next draft from saved cursor') }}</button>
			</template>
		</section>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export default {
	name: 'ReviewFolderInventory',
	data() { return { folder: '', preferredFolder: '', activeFolder: '', owner: '', cursor: 0, nextCursor: null, items: [], loading: false, error: '', request: 0, indexPageComplete: true,
		selectedPairs: [], draftFolder: '', draftPreferredFolder: '', batchNote: '', batchId: '', batchRevision: 0,
		batchRecord: null, batchBusy: false, batchError: '', batchSaved: false, batchKey: '', batchSignature: '', batches: [], nextBatchCursor: null,
		collecting: false, collectStop: false, collectScope: '', collectCursor: 0, collectScanned: 0,
		collectEligible: 0, collectUnresolved: 0, collectIncompletePages: 0, collectEnd: false, collectLimit: false, collectError: '', checkOffset: 0 } },
	beforeDestroy() { this.request++; this.collectStop = true },
	methods: {
		start() {
			if (this.collecting) return
			const match = this.folder.match(/^\/([^/]+)\/files(?:\/.*)?$/)
			if (!match || this.folder.split('/').some(part => part === '.' || part === '..')) {
				this.error = this.t('duplicatefinder', 'Enter a native home folder path such as /user/files/folder.')
				return
			}
			if (this.preferredFolder && (!/^\/[^/]+\/files(?:\/.*)?$/.test(this.preferredFolder)
				|| this.preferredFolder.split('/').some(part => part === '.' || part === '..'))) {
				this.error = this.t('duplicatefinder', 'Enter a native preferred folder path or leave it empty.')
				return
			}
			this.preferredFolder = this.preferredFolder.replace(/\/$/, '')
			if (this.selectedPairs.length && (this.draftFolder !== this.folder || this.draftPreferredFolder !== this.preferredFolder)) {
				this.error = this.t('duplicatefinder', 'Discard or save the current folder draft before changing folders.')
				return
			}
			const scope = JSON.stringify([this.folder.replace(/\/$/, ''), this.preferredFolder.replace(/\/$/, '')])
			if (this.collectScope !== scope) this.resetCollect(scope)
			this.owner = match[1]
			this.activeFolder = this.folder.replace(/\/$/, '')
			this.load(0)
		},
		async load(cursor) {
			const request = ++this.request
			this.loading = true
			this.error = ''
			this.items = []
			this.indexPageComplete = true
			this.cursor = cursor
			this.nextCursor = null
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/folder-inventory'), { params: { owner: this.owner, folder: this.activeFolder, cursor, pageSize: 10 } })
				if (request !== this.request) return
				this.items = data.items
				this.indexPageComplete = data.indexPageComplete !== false
				this.nextCursor = data.nextCursor
			} catch (error) {
				if (request === this.request) this.error = this.t('duplicatefinder', 'Folder page could not be loaded. No files were changed.')
			} finally { if (request === this.request) this.loading = false }
		},
		independentPeers(item) { return item.peers.filter(peer => peer.nodeId !== null && !peer.sameFileId) },
		preferredPairs(items = this.items) {
			if (!this.preferredFolder) return []
			return items.flatMap(item => {
				if (item.indexStatus !== 'indexed' || item.peerStatus !== 'indexed_page_complete' || !item.sourceObserved) return []
				const peers = this.independentPeers(item).filter(peer => peer.availability === 'available' && this.preferred(peer)
					&& !peer.indexPath.startsWith(this.activeFolder + '/'))
				const physical = new Map()
				for (const peer of peers) if (!physical.has(peer.nodeId)) physical.set(peer.nodeId, peer)
				return physical.size === 1 ? [{ source: item.sourceObserved, kept: [...physical.values()][0] }] : []
			})
		},
		preferredCheckMembers() {
			const selected = new Map()
			for (const pair of this.preferredPairs()) for (const member of [pair.source, pair.kept]) selected.set(member.id, member)
			return [...selected.values()]
		},
		addPagePairs() { for (const pair of this.preferredPairs()) this.addPair(pair.source, pair.kept) },
		resetCollect(scope = '') {
			this.collectScope = scope; this.collectCursor = 0; this.collectScanned = 0; this.collectEligible = 0
			this.collectUnresolved = 0; this.collectIncompletePages = 0; this.collectEnd = false; this.collectLimit = false; this.collectError = ''
		},
		stopCollect() { this.collectStop = true },
		selectedCheckMembers() {
			const members = new Map()
			for (const pair of this.selectedPairs.slice(this.checkOffset, this.checkOffset + 10)) {
				for (const member of [pair.expectedSource, pair.expectedKeep]) members.set(member.id, member)
			}
			return [...members.values()]
		},
		async collectFolder() {
			if (this.collecting || !this.activeFolder || !this.preferredFolder || this.selectedPairs.length >= 100) return
			if (!/^\/[^/]+\/files(?:\/.*)?$/.test(this.preferredFolder) || this.preferredFolder.split('/').some(part => part === '.' || part === '..')) {
				this.collectError = this.t('duplicatefinder', 'Enter a native preferred folder path or leave it empty.')
				return
			}
			this.preferredFolder = this.preferredFolder.replace(/\/$/, '')
			const scope = JSON.stringify([this.activeFolder, this.preferredFolder.replace(/\/$/, '')])
			if (this.selectedPairs.length && (this.draftFolder !== this.activeFolder || this.draftPreferredFolder !== this.preferredFolder)) {
				this.collectError = this.t('duplicatefinder', 'Discard or save the current folder draft before changing folders.')
				return
			}
			if (this.collectScope !== scope) this.resetCollect(scope)
			if (this.collectEnd) return
			this.collecting = true; this.collectStop = false; this.collectError = ''; this.collectLimit = false
			try {
				for (let page = 0; page < 25 && !this.collectStop; page++) {
					const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/folder-inventory'),
						{ params: { owner: this.owner, folder: this.activeFolder, cursor: this.collectCursor, pageSize: 10 } })
					if (this.collectStop) break
					if (data.nextCursor !== null && (!Number.isSafeInteger(data.nextCursor) || data.nextCursor <= this.collectCursor || !data.items.length)) throw new Error('Invalid folder cursor')
					const candidates = this.preferredPairs(data.items)
					const pairs = candidates.filter(pair => !this.selectedPairs.some(selected => selected.expectedSource.nodeId === pair.source.nodeId))
					if (pairs.length > 100 - this.selectedPairs.length) { this.collectLimit = true; break }
					for (const pair of pairs) this.addPair(pair.source, pair.kept)
					this.collectScanned += data.items.length
					this.collectEligible += candidates.length
					this.collectUnresolved += data.items.length - candidates.length
					if (data.indexPageComplete === false) this.collectIncompletePages++
					this.collectCursor = data.nextCursor
					this.batchSaved = false; this.batchKey = ''; this.batchSignature = ''
					if (data.nextCursor === null) { this.collectEnd = true; break }
					if (this.selectedPairs.length >= 100) { this.collectLimit = true; break }
				}
			} catch (error) {
				this.collectError = this.t('duplicatefinder', 'Folder collection paused after the last completed page. Retry to continue; no files were changed.')
			} finally { this.collecting = false }
		},
		addPair(source, kept) {
			this.batchError = ''
			if (!this.activeFolder || !source || !kept || source.nodeId === kept.nodeId || source.candidateHash !== kept.candidateHash
				|| !source.indexPath.startsWith(this.activeFolder + '/') || kept.indexPath.startsWith(this.activeFolder + '/')
				|| (this.preferredFolder && !this.preferred(kept))) return
			if (this.selectedPairs.length && (this.draftFolder !== this.activeFolder || this.draftPreferredFolder !== this.preferredFolder)) {
				this.batchError = this.t('duplicatefinder', 'Discard or save the current folder draft before changing folders.')
				return
			}
			if (this.selectedPairs.some(pair => pair.expectedSource.nodeId === source.nodeId)) return
			if (this.selectedPairs.length >= 100) {
				this.batchError = this.t('duplicatefinder', 'A folder draft can contain at most 100 pairs.')
				return
			}
			this.draftFolder = this.activeFolder
			this.draftPreferredFolder = this.preferredFolder
			const { sameFileId, ...expectedKeep } = kept
			this.selectedPairs.push({ sourceRef: source.id, keepRef: kept.id, expectedSource: { ...source }, expectedKeep })
			if (this.checkOffset >= this.selectedPairs.length) this.checkOffset = Math.floor((this.selectedPairs.length - 1) / 10) * 10
			this.batchSaved = false; this.batchKey = ''; this.batchSignature = ''
		},
		removePair(index) {
			this.selectedPairs.splice(index, 1)
			if (this.checkOffset >= this.selectedPairs.length) this.checkOffset = Math.max(0, Math.floor((this.selectedPairs.length - 1) / 10) * 10)
			if (!this.selectedPairs.length) { this.draftFolder = ''; this.draftPreferredFolder = '' }
			this.batchSaved = false; this.batchKey = ''; this.batchSignature = ''
		},
		discardBatch() {
			if (!this.batchSaved) this.resetCollect(this.collectScope)
			else this.collectLimit = false
			this.selectedPairs = []; this.draftFolder = ''; this.draftPreferredFolder = ''; this.batchNote = ''
			this.checkOffset = 0
			this.batchId = ''; this.batchRevision = 0; this.batchKey = ''; this.batchSignature = ''; this.batchSaved = false; this.batchError = ''
		},
		async saveBatch() {
			if (this.batchBusy || !this.selectedPairs.length) return
			const payload = { folder: this.draftFolder, preferredFolders: this.draftPreferredFolder ? [this.draftPreferredFolder] : [],
				pairs: this.selectedPairs, note: this.batchNote,
				navigation: { nextFileId: this.collectCursor, filesExamined: this.collectScanned,
					preferredCandidates: this.collectEligible, withoutPreferredCandidate: this.collectUnresolved,
					incompleteIndexPages: this.collectIncompletePages,
					listingEnd: this.collectEnd } }
			if (this.batchId) payload.expectedPredecessor = this.batchRevision
			const signature = JSON.stringify([this.batchId, payload])
			if (signature !== this.batchSignature) {
				this.batchSignature = signature
				this.batchKey = 'folder_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 14)
			}
			payload.idempotencyKey = this.batchKey
			this.batchBusy = true; this.batchError = ''; this.batchSaved = false
			try {
				const url = '/apps/duplicatefinder/api/review/folder-batches' + (this.batchId ? '/' + this.batchId + '/revisions' : '')
				const { data } = await axios.post(generateUrl(url), { payload })
				this.batchId = data.batchId; this.batchRevision = data.revision; this.batchRecord = { ...data, headRevision: data.revision }
				this.batchSaved = true; this.batchKey = ''; this.batchSignature = ''
			} catch (error) {
				this.batchError = this.t('duplicatefinder', 'Folder draft was not confirmed. Retry without changing the selection, or load saved drafts to check its status.')
			} finally { this.batchBusy = false }
		},
		async loadBatches(cursor) {
			this.batchBusy = true; this.batchError = ''
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/folder-batches'), { params: { cursor, limit: 25 } })
				this.batches = data.items; this.nextBatchCursor = data.nextCursor
			} catch (error) { this.batchError = this.t('duplicatefinder', 'Saved folder drafts could not be loaded.') }
			finally { this.batchBusy = false }
		},
		async openBatch(batchId, revision) {
			this.batchBusy = true; this.batchError = ''
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/folder-batches/' + batchId + '/revisions/' + revision))
				this.batchRecord = data
			} catch (error) { this.batchError = this.t('duplicatefinder', 'Folder draft revision could not be loaded.') }
			finally { this.batchBusy = false }
		},
		editBatch() {
			if (!this.batchRecord || this.selectedPairs.length || this.batchRecord.headRevision !== this.batchRecord.revision) return
			this.batchId = this.batchRecord.batchId; this.batchRevision = this.batchRecord.headRevision || this.batchRecord.revision
			this.draftFolder = this.batchRecord.folder; this.draftPreferredFolder = this.batchRecord.preferredFolders[0] || ''
			this.folder = this.draftFolder; this.preferredFolder = this.draftPreferredFolder
			this.activeFolder = this.draftFolder; this.owner = this.draftFolder.split('/')[1]
			this.batchNote = this.batchRecord.note
			this.selectedPairs = this.batchRecord.pairs.map(pair => ({ sourceRef: pair.sourceRef, keepRef: pair.keepRef,
				expectedSource: pair.source, expectedKeep: pair.kept }))
			this.restoreNavigation(this.batchRecord)
			this.checkOffset = 0
			this.batchSaved = false; this.batchKey = ''; this.batchSignature = ''
			this.load(0)
		},
		restoreNavigation(record) {
			this.resetCollect(JSON.stringify([record.folder, record.preferredFolders[0] || '']))
			if (!record.navigation) return
			this.collectCursor = record.navigation.nextFileId
			this.collectScanned = record.navigation.filesExamined
			this.collectEligible = record.navigation.preferredCandidates
			this.collectUnresolved = record.navigation.withoutPreferredCandidate
			this.collectIncompletePages = record.navigation.incompleteIndexPages || 0
			this.collectEnd = record.navigation.listingEnd
		},
		continueBatch() {
			const record = this.batchRecord
			if (!record || this.selectedPairs.length || record.headRevision !== record.revision ||
				record.preferredFolders.length !== 1 || !record.navigation || record.navigation.listingEnd) return
			const match = record.folder.match(/^\/([^/]+)\/files(?:\/.*)?$/)
			if (!match) return
			this.selectedPairs = []; this.batchId = ''; this.batchRevision = 0; this.batchNote = ''
			this.batchSaved = false; this.batchKey = ''; this.batchSignature = ''; this.batchError = ''; this.checkOffset = 0
			this.folder = record.folder; this.activeFolder = record.folder; this.owner = match[1]
			this.preferredFolder = record.preferredFolders[0]; this.restoreNavigation(record)
			this.load(this.collectCursor)
		},
		preferred(peer) {
			const prefix = this.preferredFolder.replace(/\/$/, '') + '/'
			return this.preferredFolder !== '' && peer.indexPath.startsWith(prefix)
		},
		orderedPeers(item) { return [...item.peers].sort((a, b) => Number(this.preferred(b)) - Number(this.preferred(a))) },
		indexLabel(status) {
			const labels = { missing: 'Not in duplicate index', indexed: 'Stored hash available; not rechecked', ignored: 'Ignored by duplicate index', multiple_index_rows: 'Conflicting index rows', invalid_hash: 'Invalid stored hash', index_page_incomplete: 'Duplicate index page incomplete' }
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
