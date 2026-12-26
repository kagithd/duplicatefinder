<template>
	<section class="action-reports" aria-labelledby="action-reports-heading">
		<h2 id="action-reports-heading">{{ t('duplicatefinder', 'Saved action reports') }}</h2>
		<p>{{ t('duplicatefinder', 'Reports show earlier observations. A separate approval records a decision but does not move or delete files.') }}</p>
		<button type="button" :disabled="loading" @click="loadReports('')">{{ t('duplicatefinder', 'Load action reports') }}</button>
		<p v-if="loading" role="status">{{ t('duplicatefinder', 'Loading') }}</p>
		<p v-if="listError" role="alert">{{ t('duplicatefinder', 'Action reports could not be loaded.') }}</p>
		<ul>
			<li v-for="item in reports" :key="item.reportId">
				<button type="button" :disabled="reportLoading" @click="openReport(item.reportId)">{{ t('duplicatefinder', 'Review from') }} {{ reportTime(item.reportId) }}</button>
			</li>
		</ul>
		<button v-if="nextCursor !== null" type="button" :disabled="loading" @click="loadReports(nextCursor)">{{ t('duplicatefinder', 'Older action reports') }}</button>
		<p v-if="reportLoading" role="status">{{ t('duplicatefinder', 'Loading') }}</p>
		<p v-if="reportError" role="alert">{{ t('duplicatefinder', 'Action report could not be loaded.') }}</p>
		<article v-if="report" data-action-report>
			<h3>{{ t('duplicatefinder', 'Exact action report') }} · {{ report.planId }} / {{ report.revision }}</h3>
			<p>{{ t('duplicatefinder', 'Current file state may have changed since this report was generated. Execution checks it again.') }}</p>
			<details><summary>{{ t('duplicatefinder', 'Technical report fingerprint') }}</summary><code>{{ report.artifactSha256 }}</code></details>
			<section v-for="action in report.actions" :key="action.removeRef" class="action-reports__action">
				<h4>{{ t('duplicatefinder', 'Proposed quarantine move') }} · {{ action.removeRef }}</h4>
				<div class="action-reports__files">
					<div v-for="entry in fileRows(action)" :key="entry.role">
						<h5>{{ entry.role }}</h5>
						<p>{{ t('duplicatefinder', 'Owner') }}: {{ entry.file.owner }} · {{ t('duplicatefinder', 'Access user') }}: {{ entry.file.accessUser }}</p>
						<p class="action-reports__path">{{ entry.file.path }}</p>
						<p>{{ t('duplicatefinder', 'File ID') }}: {{ entry.file.nodeId }} · {{ t('duplicatefinder', 'Size') }}: {{ entry.file.size }}</p>
						<p>{{ t('duplicatefinder', 'Current metadata') }}: {{ entry.metadata.status }} · {{ t('duplicatefinder', 'Latest byte audit') }}: {{ entry.audit.current.status }}</p>
						<p>{{ t('duplicatefinder', 'Saved content finding') }}: {{ entry.file.contentEvidenceUsability || '—' }} · {{ t('duplicatefinder', 'Manual assessment') }}: {{ (entry.file.manualAssessment || {}).status || '—' }}</p>
						<ul><li v-for="check in entry.file.imageChecks || []" :key="check.id">{{ t('duplicatefinder', 'Image check') }} {{ check.id }}: {{ check.decodeStatus || check.checkerStatus || '—' }} · {{ t('duplicatefinder', 'Decoded frames') }}: {{ check.framesDecoded }}</li></ul>
					</div>
				</div>
				<p>{{ t('duplicatefinder', 'Bytes matched during last audit') }}: {{ action.byteAudit.bytesMatchedDuringAudit === true ? t('duplicatefinder', 'Yes') : t('duplicatefinder', 'Unverified') }}</p>
				<button type="button" @click="beginApproval(action)">{{ t('duplicatefinder', 'Review approval for this move') }}</button>
				<p v-if="approvalReason(action)" role="status">{{ approvalReason(action) }}</p>
				<div v-if="approvalRef === action.removeRef" class="action-reports__approval" data-action-approval>
					<p v-if="approvalLoading" role="status">{{ t('duplicatefinder', 'Loading approval status') }}</p>
					<p v-if="approvalError" role="alert">{{ t('duplicatefinder', 'Approval status or recording failed. No file action was started.') }}</p>
					<template v-if="approvalStatus && approvalStatus.approved">
						<p role="status">{{ t('duplicatefinder', 'Execution status') }}: {{ executionLabel(approvalStatus.executionStatus) }}</p>
						<p v-if="approvalStatus.maintenanceRecoveryNeeded" role="alert">{{ t('duplicatefinder', 'Maintenance mode or review worker needs operator recovery.') }}</p>
						<button type="button" :disabled="approvalLoading || executionBusy" @click="refreshApproval(action)">{{ t('duplicatefinder', 'Refresh execution status') }}</button>
						<p v-if="executionError" role="alert">{{ t('duplicatefinder', 'Request outcome is uncertain. Refresh status before taking further action.') }}</p>
						<template v-if="approvalStatus.executionStatus === 'not_requested'">
							<p><strong>{{ t('duplicatefinder', 'Proposed removal') }}:</strong> <span class="action-reports__path">{{ action.source.path }}</span></p>
							<p><strong>{{ t('duplicatefinder', 'Keep') }}:</strong> <span class="action-reports__path">{{ action.kept.path }}</span></p>
							<p>{{ t('duplicatefinder', 'A maintenance window will start after this request. The final file and byte checks may block the move.') }}</p>
							<label><input v-model="executionAcknowledged" type="checkbox"> {{ t('duplicatefinder', 'I authorize this exact approved quarantine move after the final checks.') }}</label>
							<button type="button" :disabled="!executionAcknowledged || executionBusy || executionError" @click="enqueue(action)">{{ t('duplicatefinder', 'Request quarantine move') }}</button>
						</template>
					</template>
					<template v-else-if="!approvalLoading">
						<p><strong>{{ t('duplicatefinder', 'Proposed removal') }}:</strong> <span class="action-reports__path">{{ action.source.path }}</span></p>
						<p><strong>{{ t('duplicatefinder', 'Keep') }}:</strong> <span class="action-reports__path">{{ action.kept.path }}</span></p>
						<p>{{ t('duplicatefinder', 'Moving the source may remove access through its shared paths. The selected kept file is not shared automatically.') }}</p>
						<label><input v-model="approvalAcknowledged" type="checkbox"> {{ t('duplicatefinder', 'I reviewed both files, their checks, paths and access consequences for this exact report.') }}</label>
						<button type="button" :disabled="!approvalAcknowledged || !mayRequestApproval(action) || approvalBusy || approvalError" @click="approve(action)">{{ t('duplicatefinder', 'Record approval for this one move') }}</button>
					</template>
				</div>
				<p>{{ t('duplicatefinder', 'Proposed destination') }}: <span class="action-reports__path">{{ action.proposedDestination || '—' }}</span> · {{ action.destinationStatus }}</p>
				<h5>{{ t('duplicatefinder', 'Remaining blockers') }}</h5>
				<ul><li v-for="blocker in action.blockers" :key="blocker">{{ blockerLabel(blocker) }}</li></ul>
				<h5>{{ t('duplicatefinder', 'Indexed access paths') }} · {{ action.indexedRoutes.length }}</h5>
				<p>{{ action.indexedRoutesComplete ? t('duplicatefinder', 'Indexed pages complete at observation time.') : t('duplicatefinder', 'Indexed pages incomplete.') }}</p>
				<div class="action-reports__scroll"><table><thead><tr><th>{{ t('duplicatefinder', 'Relation') }}</th><th>{{ t('duplicatefinder', 'Access user') }}</th><th>{{ t('duplicatefinder', 'Indexed user') }}</th><th>{{ t('duplicatefinder', 'Indexed path') }}</th><th>{{ t('duplicatefinder', 'Observed path') }}</th><th>{{ t('duplicatefinder', 'File ID') }}</th></tr></thead>
					<tbody><tr v-for="route in action.indexedRoutes" :key="route.appRef"><td>{{ relationLabel(route.relation) }}</td><td>{{ route.accessUser }}</td><td>{{ route.indexOwner }}</td><td class="action-reports__path">{{ route.indexPath }}</td><td class="action-reports__path">{{ route.path }}</td><td>{{ route.nodeId }}</td></tr></tbody></table></div>
			</section>
			<h4>{{ t('duplicatefinder', 'Report limitations') }}</h4>
			<ul><li v-for="item in report.limitations" :key="item">{{ blockerLabel(item) }}</li></ul>
		</article>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export default {
	name: 'ReviewActionReports',
	data() { return { reports: [], nextCursor: null, loading: false, listError: false,
		report: null, reportId: '', reportLoading: false, reportError: false, requestId: 0,
		approvalRef: null, approvalStatus: null, approvalLoading: false,
		approvalBusy: false, approvalError: false, approvalAcknowledged: false, approvalRequest: 0,
		executionBusy: false, executionError: false, executionAcknowledged: false } },
	methods: {
		executionLabel(status) {
			const labels = { not_requested: 'Not requested', queued: 'Queued', running: 'Final checks running',
				quarantined: 'Moved to quarantine', restored: 'Restored', blocked: 'Blocked; no automatic retry' }
			return this.t('duplicatefinder', labels[status] || 'Unknown')
		},
		reportTime(reportId) {
			const match = /^review-(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z-[a-f0-9]{8}-r(\d+)-/.exec(reportId)
			return match ? `${match[1]}-${match[2]}-${match[3]} ${match[4]}:${match[5]} UTC · ${this.t('duplicatefinder', 'Revision')} ${match[7]}` : reportId
		},
		relationLabel(relation) {
			const labels = {
				proposed_removal: 'Path to the proposed removal',
				selected_kept_file: 'Path to the selected kept file',
				other_file: 'Other physical file',
				unresolved: 'File identity unresolved',
			}
			return labels[relation] ? this.t('duplicatefinder', labels[relation]) : relation
		},
		blockerLabel(blocker) {
			const labels = {
				explicit_approval_missing: 'This exact plan revision has not been approved for execution.',
				locked_preflight_missing: 'A final identity and byte check under lock is still missing.',
				quarantine_destination_not_checked: 'The proposed quarantine destination has not been checked.',
				quarantine_destination_not_qualified: 'The source storage has no qualified quarantine destination.',
				indexed_routes_incomplete: 'The indexed path list is incomplete.',
				unresolved_indexed_path: 'At least one indexed path could not be resolved.',
				selected_metadata_changed_or_plan_not_head: 'Selected metadata changed or this is no longer the latest plan revision.',
				historical_content_evidence_missing_or_unbound: 'Saved content evidence is missing or does not match the selected file.',
				historical_bytes_differ: 'Saved content observations differ.',
				current_bytes_unverified: 'Current bytes could not be fully verified.',
				current_bytes_differ: 'The selected files had different bytes during the latest audit.',
				current_bytes_differ_from_index: 'Current bytes differ from the indexed group hash.',
				bytes_differ_from_saved_observation: 'Current bytes differ from the saved observation.',
				no_execution_authorization: 'This report is not an execution authorization.',
				not_locked_after_observation: 'Files were not kept locked after observation.',
				current_format_not_checked: 'File format was not rechecked during the byte audit.',
				other_access_routes_not_exhaustively_checked: 'Other access paths may exist.',
				index_pages_not_atomic: 'Index pages were read at separate moments.',
				index_cleanup_not_planned: 'This report does not propose index cleanup.',
			}
			return labels[blocker] ? this.t('duplicatefinder', labels[blocker]) : blocker
		},
		fileRows(action) {
			return [
				{ role: this.t('duplicatefinder', 'Proposed removal'), file: action.source, metadata: action.sourceCurrentMetadata, audit: action.byteAudit.source },
				{ role: this.t('duplicatefinder', 'Keep'), file: action.kept, metadata: action.keptCurrentMetadata, audit: action.byteAudit.kept },
			]
		},
		approvalReason(action) {
			const expected = ['explicit_approval_missing', 'locked_preflight_missing', 'quarantine_destination_not_checked']
			if (this.report?.headRevision !== this.report?.revision
				|| action.kind !== 'proposed_quarantine_move'
				|| !Array.isArray(action.blockers)
				|| [...action.blockers].sort().join('|') !== expected.join('|')
				|| action.byteAudit?.bytesMatchedDuringAudit !== true
				|| action.indexedRoutesComplete !== true) {
				return this.t('duplicatefinder', 'This action has unresolved review blockers and cannot be approved.')
			}
			const image = file => /\.(?:jpg|jpeg|png|gif|webp|tif|tiff|bmp|heic|heif|avif)$/i.test(file?.path || '')
			const decoded = file => (file.imageChecks || []).some(check => check.decodeStatus === 'passed'
				&& Number.isInteger(check.framesDecoded) && check.framesDecoded > 0)
			if ([action.source, action.kept].some(file => image(file) && !decoded(file))) {
				return this.t('duplicatefinder', 'Each selected image needs a successful decode check before approval.')
			}
			if (image(action.kept) && action.kept.manualAssessment?.status !== 'content_visible') {
				return this.t('duplicatefinder', 'The kept image needs a visible-content assessment before approval.')
			}
			return ''
		},
		mayRequestApproval(action) {
			return !this.approvalReason(action)
		},
		async beginApproval(action) {
			const request = ++this.approvalRequest
			const reportId = this.reportId
			this.approvalRef = action.removeRef
			this.approvalStatus = null
			this.approvalError = false
			this.approvalAcknowledged = false
			this.executionAcknowledged = false
			this.executionError = false
			this.approvalLoading = true
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/action-reports/'
					+ encodeURIComponent(reportId) + '/approvals/' + action.removeRef))
				if (request === this.approvalRequest) this.approvalStatus = data
			} catch (error) { if (request === this.approvalRequest) this.approvalError = true }
			finally { if (request === this.approvalRequest) this.approvalLoading = false }
		},
		async refreshApproval(action) {
			await this.beginApproval(action)
		},
		async enqueue(action) {
			if (!this.executionAcknowledged || this.executionBusy || this.executionError
				|| this.approvalStatus?.approved !== true || this.approvalStatus?.executionStatus !== 'not_requested') return
			const request = this.approvalRequest
			const reportId = this.reportId
			const digest = this.report.artifactSha256
			this.executionBusy = true
			try {
				const { data } = await axios.post(generateUrl('/apps/duplicatefinder/api/review/action-reports/'
					+ encodeURIComponent(reportId) + '/execution-requests'), { payload: {
						actionRef: action.removeRef, artifactSha256: digest, acknowledged: true,
					} })
				if (request === this.approvalRequest) this.approvalStatus = data
			} catch (error) { if (request === this.approvalRequest) this.executionError = true }
			finally { this.executionBusy = false }
		},
		async approve(action) {
			if (!this.approvalAcknowledged || !this.mayRequestApproval(action) || this.approvalBusy || this.approvalError) return
			const request = this.approvalRequest
			const reportId = this.reportId
			const digest = this.report.artifactSha256
			this.approvalBusy = true
			this.approvalError = false
			try {
				const { data } = await axios.post(generateUrl('/apps/duplicatefinder/api/review/action-reports/'
					+ encodeURIComponent(reportId) + '/approvals'), { payload: {
					actionRef: action.removeRef, artifactSha256: digest, acknowledged: true,
				},
				})
				if (request === this.approvalRequest) this.approvalStatus = data
			} catch (error) { if (request === this.approvalRequest) this.approvalError = true }
			finally { this.approvalBusy = false }
		},
		async loadReports(cursor) {
			this.loading = true
			this.listError = false
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/action-reports'), { params: { cursor, pageSize: 25 } })
				this.reports = cursor ? [...this.reports, ...data.items] : data.items
				this.nextCursor = data.nextCursor
			} catch (error) { this.listError = true } finally { this.loading = false }
		},
		async openReport(reportId) {
			const request = ++this.requestId
			this.approvalRequest++
			this.report = null
			this.reportId = reportId
			this.approvalRef = null
			this.approvalStatus = null
			this.approvalAcknowledged = false
			this.executionAcknowledged = false
			this.executionError = false
			this.reportError = false
			this.reportLoading = true
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/action-reports/' + encodeURIComponent(reportId)))
				if (request === this.requestId) this.report = data
			} catch (error) { if (request === this.requestId) this.reportError = true }
			finally { if (request === this.requestId) this.reportLoading = false }
		},
	},
}
</script>

<style scoped>
.action-reports { border-top: 1px solid var(--color-border); margin-top: 24px; padding-top: 24px; }
.action-reports__action { border: 1px solid var(--color-border); border-radius: var(--border-radius); padding: 16px; margin: 20px 0; }
.action-reports__files { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.action-reports__files > div { min-width: 0; }
.action-reports__path, code { overflow-wrap: anywhere; white-space: pre-wrap; }
.action-reports__scroll { overflow-x: auto; }
.action-reports__approval { margin: 12px 0; padding: 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius); }
.action-reports__approval label { display: block; margin: 12px 0; }
table { border-collapse: collapse; width: 100%; }
th, td { padding: 8px; border-bottom: 1px solid var(--color-border); text-align: left; vertical-align: top; }
@media (max-width: 800px) { .action-reports__files { grid-template-columns: minmax(0, 1fr); } }
</style>
