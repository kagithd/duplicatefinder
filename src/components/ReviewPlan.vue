<template>
	<section class="review-plan" aria-labelledby="plan-heading">
		<h2 id="plan-heading">
			{{ t('duplicatefinder', 'Decision proposal') }}
		</h2>
		<p>{{ t('duplicatefinder', 'Proposals do not execute file or index actions. Only explicitly selected references are included, up to 100. A selection is not a complete group snapshot.') }}</p>
		<p v-if="draftHash">
			<code>{{ draftHash }}</code> · {{ decisions.length }}/100
		</p>
		<p v-if="decisions.length">
			{{ t('duplicatefinder', 'The draft is retained when changing groups or pages. Discard it explicitly before selecting another group.') }}
		</p>
		<ol>
			<li v-for="decision in decisions" :key="decision.appRef">
				<p>{{ decision.expected.indexOwner }} · {{ decision.expected.indexPath }} · {{ decision.appRef }}</p>
				<label>{{ t('duplicatefinder', 'Proposed action') }}
					<select :value="decision.action" :disabled="busy" @change="changeAction(decision, $event.target.value)">
						<option value="keep">{{ t('duplicatefinder', 'Keep') }}</option>
						<option value="remove">{{ t('duplicatefinder', 'Propose removal') }}</option>
						<option value="exclude">{{ t('duplicatefinder', 'Exclude from proposal') }}</option>
					</select>
				</label>
                <div v-if="decision.action === 'remove'">
                    <label>{{ t('duplicatefinder', 'File selected to keep for this removal') }}
                        <select data-keep-ref :value="decision.keepRef === null ? '' : decision.keepRef" :disabled="busy" @change="setKeepRef(decision, $event.target.value)">
                            <option value="">{{ t('duplicatefinder', 'Choose a kept file explicitly') }}</option>
                            <option v-for="candidate in keepOptions(decision)" :key="candidate.appRef" :value="candidate.appRef">{{ candidate.appRef }} · {{ candidate.expected.indexOwner }} · {{ candidate.expected.indexPath }}</option>
                        </select>
                    </label>
                    <p v-if="!validKeepRef(decision)" role="status">{{ t('duplicatefinder', 'A distinct kept file must be selected before saving. No replacement is chosen automatically.') }}</p>
                    <p>{{ t('duplicatefinder', 'This relationship records your choice; current byte equality, integrity and access preservation are not established by it.') }}</p>
                </div>
				<label>{{ t('duplicatefinder', 'Reason') }}<input v-model="decision.reason"
					:disabled="busy"
					maxlength="4000"
					@input="saved = false"></label>
				<p>{{ assessmentLabel(decision.manualAssessment.status, decision.manualAssessment.source) }} · {{ t('duplicatefinder', 'Finding IDs') }}: {{ decision.evidenceIds.join(', ') || '—' }}</p>
				<p v-if="decision.manualAssessment.source">{{ sourceLabel(decision.manualAssessment.source) }}</p>
				<label v-if="decision.manualAssessment.status !== 'not_assessed'">{{ t('duplicatefinder', 'Assessment note') }}<textarea v-model="decision.manualAssessment.note" :disabled="busy" maxlength="2048" @input="saved = false" /></label>
				<button v-if="decision.manualAssessment.status !== 'not_assessed'" type="button" :disabled="busy" @click="clearAssessment(decision)">{{ t('duplicatefinder', 'Clear assessment') }}</button>
				<p>{{ t('duplicatefinder', 'Selected sharing pages in this proposal') }}: {{ sharingCount() }}/20</p>
				<ol><li v-for="entry in decision.sharePages" :key="shareKey(entry.query)">
					<p>{{ entry.expected.anchor.path }} · {{ t('duplicatefinder', 'Share type') }} {{ entry.query.type }} · {{ t('duplicatefinder', 'Page offset') }} {{ entry.query.offset }}</p>
					<button type="button" :disabled="busy" @click="removeSharing(decision, entry)">{{ t('duplicatefinder', 'Remove sharing page from proposal') }}</button>
				</li></ol>
                <p>{{ t('duplicatefinder', 'Selected membership pages in this proposal') }}: {{ groupCount() }}/20</p>
                <ol><li v-for="entry in decision.groupPages" :key="groupKey(entry.query)">
                    <p>{{ entry.expected.groupId }} · {{ t('duplicatefinder', 'Share reference') }} {{ entry.query.shareId }} · {{ t('duplicatefinder', 'Page offset') }} {{ entry.query.offset }}</p>
                    <p>{{ t('duplicatefinder', 'Membership does not prove file access.') }}</p>
                    <ul><li v-for="member in entry.expected.members" :key="member.uid">{{ member.uid }} · {{ t('duplicatefinder', member.enabled ? 'Account enabled' : 'Account disabled') }}</li></ul>
                    <button type="button" :disabled="busy" @click="removeGroup(decision, entry)">{{ t('duplicatefinder', 'Remove membership page from proposal') }}</button>
                </li></ol>
                <section data-plan-content :aria-label="t('duplicatefinder', 'Content observation for this proposal')">
                    <h4>{{ t('duplicatefinder', 'Content observation for this proposal') }}</h4>
                    <p>{{ t('duplicatefinder', 'Historical bytes only. File format and current original revision are not verified; no removal authorization.') }}</p>
                    <p v-if="selectedContent[decision.appRef]" data-selected-content>{{ contentLabel(selectedContent[decision.appRef]) }}</p>
                    <p v-else>{{ t('duplicatefinder', 'No content observation selected') }}</p>
                    <button v-if="decision.contentEvidenceId" type="button" :disabled="busy" @click="selectContent(decision, null)">{{ t('duplicatefinder', 'Clear content observation') }}</button>
                    <button data-load-plan-content type="button" :disabled="busy || !!(contentPages[decision.appRef] && contentPages[decision.appRef].loading)" @click="loadContentHistory(decision, 0)">{{ t('duplicatefinder', 'Load content observations') }}</button>
                    <template v-if="contentPages[decision.appRef]">
                        <p v-if="contentPages[decision.appRef].loading" role="status">{{ t('duplicatefinder', 'Loading') }}</p>
                        <p v-if="contentPages[decision.appRef].error" role="alert">{{ contentPages[decision.appRef].error }}</p>
                        <ul><li v-for="finding in contentPages[decision.appRef].items" :key="finding.id">
                            <p>{{ contentLabel(finding) }}</p>
                            <button data-select-plan-content type="button" :disabled="busy || !contentCompatible(decision, finding)" @click="selectContent(decision, finding)">{{ t('duplicatefinder', 'Select this content observation') }}</button>
                            <p v-if="!contentCompatible(decision, finding)">{{ t('duplicatefinder', 'Does not match the selected file metadata') }}</p>
                        </li></ul>
                        <button v-if="contentPages[decision.appRef].nextCursor !== null" type="button" :disabled="busy || contentPages[decision.appRef].loading" @click="loadContentHistory(decision, contentPages[decision.appRef].nextCursor)">{{ t('duplicatefinder', 'Older content observations') }}</button>
                    </template>
                </section>
				<ReviewShares :app-ref="decision.appRef" :selectable="true" :disabled="busy" @selected="selectSharing(decision, $event)" @group-selected="selectGroup(decision, $event)" />
				<ReviewPreview v-for="evidenceId in decision.evidenceIds" :key="decision.appRef + ':' + evidenceId" :app-ref="decision.appRef" :evidence-id="evidenceId" :allow-assessment="true" :disabled="busy" @assessed="assess(decision, $event)" />
				<button type="button" :disabled="busy" @click="removeDecision(decision)">
					{{ t('duplicatefinder', 'Remove selection') }}
				</button>
			</li>
		</ol>
		<label>{{ t('duplicatefinder', 'Proposal note') }}<textarea v-model="note"
			:disabled="busy"
			maxlength="4000"
			@input="saved = false" /></label>
		<button type="button"
			data-save-plan
			:disabled="busy || !decisions.length"
			@click="save">
			{{ t('duplicatefinder', 'Save proposal revision') }}
		</button>
		<button type="button" :disabled="busy || !draftHash" @click="discard">
			{{ t('duplicatefinder', 'Discard draft') }}
		</button>
		<p v-if="error" role="alert">
			{{ error }}
		</p>
		<p v-if="saved" role="status">
			{{ t('duplicatefinder', 'Proposal saved. No file or index actions were executed.') }}
		</p>
		<h3>{{ t('duplicatefinder', 'Saved proposals') }}</h3>
		<button type="button" :disabled="busy" @click="loadPlans(0)">
			{{ t('duplicatefinder', 'Load saved proposals') }}
		</button>
		<ul>
			<li v-for="plan in plans" :key="plan.planId">
				<button type="button" :disabled="busy" @click="openRevision(plan.planId, plan.revision)">
					{{ plan.planId }} · {{ t('duplicatefinder', 'Revision') }} {{ plan.revision }}
				</button>
			</li>
		</ul>
		<button v-if="nextCursor !== null"
			type="button"
			:disabled="busy"
			@click="loadPlans(nextCursor)">
			{{ t('duplicatefinder', 'Next proposals') }}
		</button>
		<template v-if="record">
			<h3>{{ t('duplicatefinder', 'Exact saved revision') }} {{ record.planId }} / {{ record.revision }}</h3>
			<p>{{ record.creator }} · {{ timestamp(record.createdAt) }} · {{ t('duplicatefinder', 'Not executable') }}</p>
			<label>{{ t('duplicatefinder', 'Revision') }}<input v-model.number="revisionInput" type="number" min="1"></label>
			<button type="button" :disabled="busy" @click="openRevision(record.planId, revisionInput)">
				{{ t('duplicatefinder', 'Read revision') }}
			</button>
			<button type="button" :disabled="busy" @click="download">
				{{ t('duplicatefinder', 'Download exact JSON') }}
			</button>
			<button type="button" :disabled="busy || decisions.length > 0" @click="editRevision">
				{{ t('duplicatefinder', 'Edit as new revision') }}
			</button>
			<button type="button" data-check-current :disabled="busy" @click="loadCurrentStatus(0)">
				{{ t('duplicatefinder', 'Check current metadata') }}
			</button>
			<section v-if="currentStatus" data-current-status :aria-label="t('duplicatefinder', 'Current metadata check')">
				<h4>{{ t('duplicatefinder', 'Current metadata check') }}</h4>
				<p>{{ t('duplicatefinder', 'This check reads metadata only. It does not read current file bytes, lock files or authorize removal.') }}</p>
				<p>{{ currentStatus.isHead ? t('duplicatefinder', 'This is the current proposal revision.') : t('duplicatefinder', 'A newer proposal revision exists.') }}</p>
				<ul><li v-for="item in currentStatus.items" :key="item.appRef">
					{{ item.appRef }} · {{ currentStatusLabel(item.status) }} · {{ t('duplicatefinder', 'Indexed group hash') }}: {{ item.candidateHashMatches ? t('duplicatefinder', 'unchanged') : t('duplicatefinder', 'changed') }}
					<span v-if="item.status === 'changed' && item.current"> · {{ item.current.accessUser || item.current.owner || '—' }} · {{ item.current.path || item.current.indexPath || '—' }}</span>
				</li></ul>
				<button v-if="currentStatus.nextCursor !== null" type="button" :disabled="busy" @click="loadCurrentStatus(currentStatus.nextCursor)">{{ t('duplicatefinder', 'Check next references') }}</button>
			</section>
			<section data-saved-summary :aria-label="t('duplicatefinder', 'Saved decisions')">
				<p>{{ t('duplicatefinder', 'Saved decisions') }} · {{ t('duplicatefinder', 'Keep') }}: {{ countAction('keep') }} · {{ t('duplicatefinder', 'Propose removal') }}: {{ countAction('remove') }} · {{ t('duplicatefinder', 'Exclude from proposal') }}: {{ countAction('exclude') }}</p>
				<p><strong>{{ t('duplicatefinder', 'The saved proposal is historical. A metadata check above is a separate observation; current bytes and file format are not checked here. No execution authorization.') }}</strong></p>
				<p>{{ t('duplicatefinder', 'Sharing consequences have not been fully determined. Multiple references may point to the same physical file; counts do not represent recoverable space.') }}</p>
				<p>{{ t('duplicatefinder', 'Proposal note') }}: {{ record.note || '—' }}</p>
				<p>{{ t('duplicatefinder', 'Group hash') }}: <code>{{ record.hash }}</code></p>
				<p>{{ t('duplicatefinder', 'Index actions') }}: {{ (record.indexActions || []).length }}</p>
				<ol>
					<li v-for="member in record.members" :key="member.appRef" data-saved-member>
						<h4>{{ actionLabel(member.action) }} · {{ t('duplicatefinder', 'Reference') }} {{ member.appRef }}</h4>
                        <p v-if="member.action === 'remove'">{{ t('duplicatefinder', 'Selected kept file') }}: {{ keptLabel(member) }}</p>
                        <section v-if="member.action === 'remove'" data-access-consequences>
                            <h5>{{ t('duplicatefinder', 'Possible access consequences of this choice') }}</h5>
                            <p>{{ t('duplicatefinder', 'Removing this reference may remove access through the paths below. Recorded routes to the kept file are shown for comparison, not as a guarantee of continued access.') }}</p>
                            <p>{{ t('duplicatefinder', 'Access loss may be accepted. No replacement share is created and this view does not authorize removal.') }}</p>
                            <p v-if="!consequences(member).keeper">{{ t('duplicatefinder', 'No valid kept reference in this revision; alternative access is unknown.') }}</p>
                            <ul>
                                <li v-for="person in consequences(member).people" :key="person.uid" data-affected-person>
                                    <strong>{{ person.uid }}</strong>
                                    <p>{{ t('duplicatefinder', 'Recorded routes for the proposed removal') }}</p>
                                    <ul><li v-for="(route, index) in person.source" :key="index">{{ consequenceRoute(route) }}</li></ul>
                                    <p>{{ t('duplicatefinder', 'Recorded routes to the selected kept file') }}</p>
                                    <ul v-if="person.kept.length"><li v-for="(route, index) in person.kept" :key="index">{{ consequenceRoute(route) }}</li></ul>
                                    <p v-else>{{ t('duplicatefinder', 'No route recorded; continued access is unknown, not proven absent.') }}</p>
                                </li>
                            </ul>
                            <p>{{ t('duplicatefinder', 'Recorded public links potentially affected') }}: {{ consequences(member).publicLinks }}</p>
                            <p>{{ t('duplicatefinder', 'Selected observations only. Other users, group members, public-link visitors and other access routes remain unknown. Historical paths, memberships and permissions have not been rechecked.') }}</p>
                            <button type="button" data-load-indexed-routes :disabled="busy" @click="loadIndexedRoutes(member, 0)">{{ t('duplicatefinder', 'Check indexed paths for both files') }}</button>
                            <section v-if="indexedRoutes[member.appRef]" data-indexed-routes>
                                <h5>{{ t('duplicatefinder', 'Current indexed paths in this duplicate group') }}</h5>
                                <p>{{ t('duplicatefinder', 'This is a paged metadata observation. Other shares and unindexed paths remain unknown. Pages are not an atomic snapshot; no file bytes or deletion permission are checked.') }}</p>
                                <p v-if="!indexedRoutes[member.appRef].isHead">{{ t('duplicatefinder', 'A newer proposal revision exists.') }}</p>
                                <ul><li v-for="route in indexedRoutes[member.appRef].items" :key="route.id" data-indexed-route>
                                    {{ indexedRouteLabel(route.relation) }} · {{ route.accessUser || route.indexOwner || '—' }} · {{ route.path || route.indexPath || '—' }} · {{ t('duplicatefinder', 'Reference') }} {{ route.id }}
                                </li></ul>
                                <button v-if="indexedRoutes[member.appRef].nextCursor !== null" type="button" :disabled="busy" @click="loadIndexedRoutes(member, indexedRoutes[member.appRef].nextCursor)">{{ t('duplicatefinder', 'Check next indexed paths') }}</button>
                            </section>
                        </section>
						<dl>
							<dt>{{ t('duplicatefinder', 'Observed owner') }}</dt><dd>{{ observation(member).owner || '—' }}</dd>
							<dt>{{ t('duplicatefinder', 'Indexed user') }}</dt><dd>{{ observation(member).indexOwner || '—' }}</dd>
							<dt>{{ t('duplicatefinder', 'Indexed path') }}</dt><dd>{{ observation(member).indexPath || '—' }}</dd>
							<dt>{{ t('duplicatefinder', 'Observed path') }}</dt><dd>{{ observation(member).path || '—' }}</dd>
							<dt>{{ t('duplicatefinder', 'Storage / node ID') }}</dt><dd>{{ observation(member).storageId || '—' }} / {{ observation(member).nodeId || '—' }}</dd>
						</dl>
						<p>{{ t('duplicatefinder', 'Reason') }}: {{ member.reason || '—' }}</p>
						<p>{{ assessmentLabel((member.manualAssessment || {}).status, (member.manualAssessment || {}).source) }} · {{ (member.manualAssessment || {}).note || '—' }}</p>
						<p v-if="member.manualAssessment && member.manualAssessment.source">{{ sourceLabel(member.manualAssessment.source) }}</p>
                        <div data-saved-content>
                            <h5>{{ t('duplicatefinder', 'Saved content observation') }}</h5>
                            <p v-if="member.contentEvidence">{{ contentLabel(member.contentEvidence) }}</p>
                            <p v-else>{{ t('duplicatefinder', 'No content observation selected') }}</p>
                            <p>{{ t('duplicatefinder', 'Historical bytes only. File format and current original revision are not verified; no removal authorization.') }}</p>
                        </div>
						<h5>{{ t('duplicatefinder', 'Saved sharing observations') }}</h5>
						<p>{{ t('duplicatefinder', 'Selected pages only; unobserved sharing consequences remain unknown.') }}</p>
						<p v-if="!storedSharing(member).length">{{ t('duplicatefinder', 'No sharing pages were included in this revision.') }}</p>
						<div v-for="entry in storedSharing(member)" :key="shareKey(entry.query)" data-saved-sharing>
							<p>{{ t('duplicatefinder', 'Share anchor') }}: {{ entry.page.anchor.path }} · {{ t('duplicatefinder', 'Share type') }} {{ entry.query.type }} · {{ t('duplicatefinder', 'Page offset') }} {{ entry.query.offset }}</p>
							<p>{{ t('duplicatefinder', 'Server rechecked at') }}: {{ timestamp(entry.page.observedAt) }}</p>
							<p v-if="!entry.page.items.length">{{ t('duplicatefinder', 'No entries on this saved page; other shares are not excluded.') }}</p>
							<ul><li v-for="share in entry.page.items" :key="share.id">
								<p>{{ share.recipient || t('duplicatefinder', 'Public link') }} · {{ share.recipientPath || t('duplicatefinder', 'Not determined') }}</p>
								<p>{{ sharingPathStatus(share.pathStatus) }}</p>
								<p>{{ t('duplicatefinder', 'Deletion permission at observed recipient path') }}: {{ sharingPermission(share.deletable) }}</p>
								<p>{{ t('duplicatefinder', 'Recorded expiration') }}: {{ share.expiration || '—' }} · {{ t('duplicatefinder', 'Recorded share status') }}: {{ share.status }}</p>
								<p>{{ t('duplicatefinder', 'Share permissions (bitmask)') }}: {{ share.permissions }} · {{ t('duplicatefinder', 'Effective file permissions (bitmask)') }}: {{ share.effectivePermissions == null ? '—' : share.effectivePermissions }}</p>
							</li></ul>
						</div>
                        <h5>{{ t('duplicatefinder', 'Saved group membership observations') }}</h5>
                        <p>{{ t('duplicatefinder', 'Membership does not prove file access. Unselected members and other access paths remain unknown.') }}</p>
                        <p v-if="!storedGroups(member).length">{{ t('duplicatefinder', 'No membership pages were included in this revision.') }}</p>
                        <div v-for="entry in storedGroups(member)" :key="groupKey(entry.query)" data-saved-membership>
                            <p>{{ entry.page.groupId }} · {{ t('duplicatefinder', 'Share reference') }} {{ entry.query.shareId }} · {{ t('duplicatefinder', 'Page offset') }} {{ entry.query.offset }}</p>
                            <p>{{ t('duplicatefinder', 'Share anchor') }}: {{ entry.page.sharePage.anchor.path }} · {{ t('duplicatefinder', 'Server rechecked at') }}: {{ timestamp(entry.page.observedAt) }}</p>
                            <p v-if="entry.page.status === 'backend_not_qualified'">{{ t('duplicatefinder', 'Group provider not qualified; members not queried.') }}</p>
                            <p v-else-if="!entry.page.members.length">{{ t('duplicatefinder', 'No members on this observed page.') }}</p>
                            <ul><li v-for="person in entry.page.members" :key="person.uid">{{ person.uid }} · {{ t('duplicatefinder', person.enabled ? 'Account enabled' : 'Account disabled') }} · {{ t('duplicatefinder', 'File access not verified') }}</li></ul>
                        </div>
						<p v-if="!(member.evidence || []).length">{{ t('duplicatefinder', 'No technical finding selected') }}</p>
						<ul v-else>
							<li v-for="finding in member.evidence" :key="finding.id">
								<p>{{ t('duplicatefinder', 'Finding IDs') }}: {{ finding.id }} · {{ findingLabel(finding) }} · {{ timestamp(finding.createdAt) }}</p>
								<p>{{ t('duplicatefinder', 'Saved finding usability') }}: {{ finding.usability || '—' }} · {{ finding.reason || '—' }}</p>
								<p>{{ t('duplicatefinder', 'Check scope') }}: {{ reportOf(finding).scope || '—' }} · {{ t('duplicatefinder', 'Decoded frames') }}: {{ reportOf(finding).frames_decoded == null ? '—' : reportOf(finding).frames_decoded }}</p>
								<p>{{ t('duplicatefinder', 'Reason') }}: {{ reportOf(finding).reason || '—' }}</p>
							</li>
						</ul>
					</li>
				</ol>
			</section>
			<details><summary>{{ t('duplicatefinder', 'Technical JSON record') }}</summary><pre>{{ JSON.stringify(record, null, 2) }}</pre></details>
		</template>
	</section>
</template>
<script>
import ReviewShares from './ReviewShares.vue'
import ReviewPreview from './ReviewPreview.vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
const copy = value => JSON.parse(JSON.stringify(value))
export default {
	name: 'ReviewPlan',
	components: { ReviewPreview, ReviewShares },
	props: { hash: { type: String, default: '' } },
	data() {
		return { contentPages: {}, selectedContent: {}, decisions: [], draftHash: '', note: '', predecessor: null, planId: null, signature: '', retryKey: '', busy: false, error: '', saved: false, plans: [], nextCursor: null, record: null, revisionInput: 1, currentStatus: null, indexedRoutes: {} }
	},
	mounted() { window.addEventListener('beforeunload', this.guardUnload) },
	beforeDestroy() { window.removeEventListener('beforeunload', this.guardUnload) },
    methods: {
        indexedRouteLabel(relation) {
            return this.t('duplicatefinder', {
                proposed_removal: 'Path to proposed removal file', selected_kept_file: 'Path to selected kept file',
                other_file: 'Path to another file in the indexed group', unresolved: 'Indexed path could not be resolved',
            }[relation] || 'Unknown path relation')
        },
        async loadIndexedRoutes(member, cursor) {
            if (this.busy || !this.record || member.action !== 'remove') return
            const { planId, revision } = this.record
            const removeRef = member.appRef
            this.busy = true; this.error = ''
            if (cursor === 0) this.$set(this.indexedRoutes, removeRef, null)
            try {
                const url = '/apps/duplicatefinder/api/review/plans/' + encodeURIComponent(planId) + '/revisions/' + encodeURIComponent(revision) + '/removals/' + encodeURIComponent(removeRef) + '/indexed-routes'
                const { data } = await axios.get(generateUrl(url), { params: { cursor } })
                if (this.record.planId !== planId || this.record.revision !== revision || data.planId !== planId || data.revision !== revision || data.removeRef !== removeRef) throw new Error('Revision changed')
                const previous = this.indexedRoutes[removeRef]
                this.$set(this.indexedRoutes, removeRef, cursor === 0 ? data : { ...data, items: [...(previous?.items || []), ...data.items] })
            } catch (error) { this.error = this.t('duplicatefinder', 'Indexed paths could not be checked. The saved proposal was not changed.') }
            finally { this.busy = false }
        },
        currentStatusLabel(status) {
            return this.t('duplicatefinder', status === 'unchanged' ? 'Saved metadata still matches' : status === 'missing' ? 'Reference missing' : 'Saved metadata changed')
        },
        async loadCurrentStatus(cursor) {
            if (this.busy || !this.record) return
            const { planId, revision } = this.record
            this.busy = true; this.error = ''
            if (cursor === 0) this.currentStatus = null
            try {
                const url = '/apps/duplicatefinder/api/review/plans/' + encodeURIComponent(planId) + '/revisions/' + encodeURIComponent(revision) + '/current-status'
                const { data } = await axios.get(generateUrl(url), { params: { cursor } })
                if (this.record.planId !== planId || this.record.revision !== revision || data.planId !== planId || data.revision !== revision) throw new Error('Revision changed')
                this.currentStatus = cursor === 0 ? data : { ...data, items: [...(this.currentStatus?.items || []), ...data.items] }
            } catch (error) { this.error = this.t('duplicatefinder', 'Current metadata check failed. The saved proposal was not changed.') }
            finally { this.busy = false }
        },
        consequences(member) {
            const keeper = (this.record?.members || []).find(candidate => candidate.appRef === member.keepRef && candidate.action === 'keep' && candidate.appRef !== member.appRef) || null
            const routes = holder => {
                const result = [], observed = holder ? this.observation(holder) : {}
                const add = (uid, route) => { if (typeof uid === 'string' && uid) result.push({ uid, ...route }) }
                const ownerPaths = new Set()
                if (observed.indexOwner === observed.owner && observed.indexPath) ownerPaths.add(observed.indexPath)
                const pages = [...(holder?.sharing?.pages || []).map(entry => entry.page), ...(holder?.groupMembership?.pages || []).map(entry => entry.page.sharePage)]
                for (const page of pages) {
                    if (Number.isSafeInteger(observed.nodeId) && observed.nodeId > 0 && page?.observed?.owner === observed.owner
                        && page.observed.nodeId === observed.nodeId && typeof page.ownerPath === 'string' && page.ownerPath.startsWith('/')) ownerPaths.add(page.ownerPath)
                }
                add(observed.owner, { kind: 'owner', path: ownerPaths.size === 1 ? [...ownerPaths][0] : null })
                if (observed.indexOwner !== observed.owner) add(observed.indexOwner, { kind: 'indexed', path: observed.indexPath || null })
                for (const entry of holder?.sharing?.pages || []) {
                    for (const share of entry.page.items || []) {
                        if (share.type === 0) add(share.recipient, { kind: 'direct', path: share.pathStatus === 'observed' ? share.recipientPath : null })
                    }
                }
                for (const entry of holder?.groupMembership?.pages || []) {
                    for (const person of entry.page.members || []) add(person.uid, { kind: 'group', group: entry.page.groupId, enabled: person.enabled, path: null })
                }
                return result
            }
            const source = routes(member), kept = routes(keeper), people = []
            for (const uid of new Set(source.map(route => route.uid))) {
                people.push({ uid, source: source.filter(route => route.uid === uid), kept: kept.filter(route => route.uid === uid) })
            }
            const links = new Set()
            for (const entry of member.sharing?.pages || []) for (const share of entry.page.items || []) if (share.type === 3) links.add(share.id)
            return { keeper, people, publicLinks: links.size, complete: false }
        },
        consequenceRoute(route) {
            const labels = { owner: 'Recorded file owner', indexed: 'Indexed user reference', direct: 'Recorded direct share', group: 'Recorded group membership; file access unknown' }
            return this.t('duplicatefinder', labels[route.kind]) + (route.group ? ' · ' + route.group : '')
                + (route.enabled === false ? ' · ' + this.t('duplicatefinder', 'Account disabled') : '')
                + ' · ' + (route.path || this.t('duplicatefinder', 'Path not determined'))
        },
        contentCompatible(decision, finding) {
            const report = finding?.record?.report
            return Number.isSafeInteger(finding?.id) && finding.id > 0 && finding.appRef === decision.appRef
                && report?.status === 'read' && report.algorithm === 'sha256' && /^[a-f0-9]{64}$/.test(report.digest)
                && ['before', 'after'].every(phase => report[phase]?.appRef === decision.appRef
                    && ['indexOwner', 'indexPath', 'owner', 'path', 'nodeId', 'storageId', 'etag', 'size', 'mtime']
                        .every(field => decision.expected[field] !== undefined && report[phase][field] === decision.expected[field]))
        },
        contentLabel(finding) {
            return '#' + finding.id + ' · ' + this.timestamp(finding.createdAt) + ' · SHA-256 ' + (finding.record?.report?.digest || '—')
        },
        async loadContentHistory(decision, cursor) {
            if (this.busy || !this.decisions.includes(decision) || this.contentPages[decision.appRef]?.loading) return
            const page = { loading: true, items: [], nextCursor: null, error: '' }
            this.$set(this.contentPages, decision.appRef, page)
            try {
                const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/members/' + decision.appRef + '/content-evidence'), { params: { cursor, pageSize: 25 } })
                if (!this.decisions.includes(decision) || this.contentPages[decision.appRef] !== page) return
                page.items = data.items; page.nextCursor = data.nextCursor
            } catch (error) {
                if (this.decisions.includes(decision) && this.contentPages[decision.appRef] === page) page.error = this.t('duplicatefinder', 'Content observations could not be loaded. The selected observation is retained.')
            } finally { page.loading = false }
        },
        selectContent(decision, finding) {
            if (this.busy || !this.decisions.includes(decision) || (finding && !this.contentCompatible(decision, finding))) return
            this.$set(decision, 'contentEvidenceId', finding?.id ?? null)
            this.$set(this.selectedContent, decision.appRef, finding ? copy(finding) : null)
            this.saved = false
        },
        keepOptions(decision) {
            return this.decisions.filter(item => item.action === 'keep' && item.appRef !== decision.appRef
                && Number.isInteger(item.expected.nodeId) && Number.isInteger(decision.expected.nodeId)
                && item.expected.nodeId !== decision.expected.nodeId)
        },
        validKeepRef(decision) { return this.keepOptions(decision).some(item => item.appRef === decision.keepRef) },
        setKeepRef(decision, value) {
            if (this.busy || !this.decisions.includes(decision) || decision.action !== 'remove') return
            const ref = value === '' ? null : Number(value)
            this.$set(decision, 'keepRef', this.keepOptions(decision).some(item => item.appRef === ref) ? ref : null)
            this.saved = false
        },
        clearKeepLinks(ref) {
            for (const item of this.decisions) if (item.keepRef === ref) this.$set(item, 'keepRef', null)
        },
        keptLabel(member) {
            const target = (this.record?.members || []).find(item => item.appRef === member.keepRef && item.action === 'keep')
            if (!target) return this.t('duplicatefinder', 'No explicit kept file recorded in this revision')
            const observed = this.observation(target)
            return target.appRef + ' · ' + (observed.indexOwner || observed.owner || '—') + ' · ' + (observed.indexPath || observed.path || '—')
        },

        groupKey(query) { return [query.depth, query.shareOffset, query.shareId, query.offset].join(':') },
        groupCount() { return this.decisions.reduce((count, member) => count + (member.groupPages || []).length, 0) },
        storedGroups(member) { return member.groupMembership?.pages || [] },
        selectGroup(decision, selection) {
            if (this.busy || !this.decisions.includes(decision) || selection.appRef !== decision.appRef || selection.expected?.appRef !== decision.appRef) return
            const stable = value => JSON.stringify(Object.entries(value || {}).sort(([a], [b]) => a.localeCompare(b)))
            if (stable(selection.expected.observed) !== stable(decision.expected)) { this.error = this.t('duplicatefinder', 'Membership observation belongs to another file revision. Refresh the selection before saving.'); return }
            const pages = decision.groupPages || []
            const index = pages.findIndex(entry => this.groupKey(entry.query) === this.groupKey(selection.query))
            if (index < 0 && this.groupCount() >= 20) { this.error = this.t('duplicatefinder', 'A proposal can include at most 20 membership pages.'); return }
            const entry = { query: copy(selection.query), expected: copy(selection.expected) }
            if (index < 0) pages.push(entry); else pages.splice(index, 1, entry)
            this.$set(decision, 'groupPages', pages); this.saved = false; this.error = ''
        },
        removeGroup(decision, entry) { if (this.busy) return; const index = (decision.groupPages || []).indexOf(entry); if (index >= 0) { decision.groupPages.splice(index, 1); this.saved = false } },

		shareKey(query) { return [query.depth, query.type, query.offset].join(':') },
		sharingCount() { return this.decisions.reduce((count, member) => count + (member.sharePages || []).length, 0) },
		selectSharing(decision, selection) {
			if (this.busy || !this.decisions.includes(decision) || selection.appRef !== decision.appRef || selection.expected?.appRef !== decision.appRef) return
			const stable = value => JSON.stringify(Object.entries(value || {}).sort(([a], [b]) => a.localeCompare(b)))
			if (stable(selection.expected.observed) !== stable(decision.expected)) { this.error = this.t('duplicatefinder', 'Sharing observation belongs to another file revision. Refresh the selection before saving.'); return }
			const pages = decision.sharePages || []
			const index = pages.findIndex(entry => this.shareKey(entry.query) === this.shareKey(selection.query))
			if (index < 0 && this.sharingCount() >= 20) { this.error = this.t('duplicatefinder', 'A proposal can include at most 20 sharing pages.'); return }
			const entry = { query: copy(selection.query), expected: copy(selection.expected) }
			if (index < 0) pages.push(entry); else pages.splice(index, 1, entry)
			this.$set(decision, 'sharePages', pages); this.saved = false; this.error = ''
		},
		removeSharing(decision, entry) { if (this.busy) return; const index = (decision.sharePages || []).indexOf(entry); if (index >= 0) { decision.sharePages.splice(index, 1); this.saved = false } },
		sharingPermission(value) { return ReviewShares.methods.permission.call(this, value) },
		sharingPathStatus(value) { return ReviewShares.methods.pathStatus.call(this, value) },
		storedSharing(member) { return member.sharing?.pages || [] },
		observation(member) { return member.observed || member.expected || {} },
		countAction(action) { return (this.record.members || []).filter(member => member.action === action).length },
		actionLabel(action) { return this.t('duplicatefinder', { keep: 'Keep', remove: 'Propose removal', exclude: 'Exclude from proposal' }[action] || 'Unknown action') },
		timestamp(seconds) {
			if (typeof seconds !== 'number' || !Number.isFinite(seconds)) return '—'
			const date = new Date(seconds * 1000)
			return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString()
		},
		reportOf(finding) { return finding.record?.report || {} },
		findingLabel(finding) {
			const report = this.reportOf(finding)
			const labels = { passed: report.scope === 'original_all_exposed_frames' ? 'All exposed frames decoded' : 'Check completed', corrupt: 'Decoder reported corruption', unsupported: 'Format not supported', inaccessible: 'Original inaccessible', limit: 'Check limit reached', stale: 'File revision changed', error: 'Check failed' }
			return this.t('duplicatefinder', labels[report.status] || 'Unknown finding')
		},
		sourceLabel(source) {
            if (source.kind === 'original_detail') {
                const r = source.region || {}
                return this.t('duplicatefinder', 'Assessed historical detail') + ': ' + source.detailId + ' · '
                    + this.t('duplicatefinder', 'Finding IDs') + ': ' + source.evidenceId + ' · '
                    + this.t('duplicatefinder', 'Frame or page') + ' ' + (source.frameIndex + 1)
                    + ' · x=' + r.x + ', y=' + r.y + ' · ' + r.width + ' × ' + r.height + ' px · ' + source.scope
            }
            return this.t('duplicatefinder', 'Assessed historical preview') + ': ' + source.previewId + ' · '
                + this.t('duplicatefinder', 'Finding IDs') + ': ' + source.evidenceId + ' · ' + source.scope
        },
        assessDetail(assessment) {
            const decision = this.decisions.find(item => item.appRef === assessment.appRef)
            if (this.busy || !decision || assessment.source?.kind !== 'original_detail'
                || !decision.evidenceIds.includes(assessment.source.evidenceId)
                || !['content_visible', 'problem'].includes(assessment.status)) return false
            this.assess(decision, assessment)
            return true
        },
        assessmentLabel(status, source) {
            if (source?.kind === 'original_detail') return this.t('duplicatefinder', status === 'content_visible' ? 'Content visible in this detail' : status === 'problem' ? 'Problem visible in this detail' : 'Visual content has not been assessed.')
			return this.t('duplicatefinder', status === 'content_visible' ? 'Content visible in this preview' : status === 'problem' ? 'Problem visible in this preview' : 'Visual content has not been assessed.')
		},
		assess(decision, assessment) {
			if (this.busy || !this.decisions.includes(decision) || assessment.appRef !== decision.appRef || !decision.evidenceIds.includes(assessment.source?.evidenceId) || !['content_visible', 'problem'].includes(assessment.status)) return
			const previous = decision.manualAssessment.source
			const next = assessment.source
            const sameSource = previous && ['kind', 'evidenceId', 'previewId', 'detailId', 'sha256', 'scope', 'frameIndex'].every(key => previous[key] === next[key])
                && (next.kind !== 'original_detail' || ['x', 'y', 'width', 'height'].every(key => previous.region?.[key] === next.region?.[key]))
			decision.manualAssessment = { status: assessment.status, note: sameSource ? decision.manualAssessment.note : '', source: copy(assessment.source) }
			this.saved = false
		},
		clearAssessment(decision) { if (this.busy) return; decision.manualAssessment = { status: 'not_assessed', note: '' }; this.saved = false },
		guardUnload(event) {
			if (this.draftHash && !this.saved) { event.preventDefault(); event.returnValue = '' }
		},
		choose(member, action, evidence) {
			if (this.busy) return
			if (this.draftHash && this.draftHash !== this.hash) {
				this.error = this.t('duplicatefinder', 'The retained draft belongs to another group. Discard it first.')
				return
			}
			const existing = this.decisions.find(item => item.appRef === member.id)
			if (existing) { this.changeAction(existing, action); return }
			if (this.decisions.length >= 100) { this.error = this.t('duplicatefinder', 'The proposal is limited to 100 explicitly selected references.'); return }
			this.draftHash = this.hash
			this.decisions.push({ appRef: member.id, action, keepRef: null, contentEvidenceId: null, expected: copy(member), evidenceIds: evidence?.entry ? [evidence.entry.id] : [], manualAssessment: { status: 'not_assessed', note: '' }, reason: '', sharePages: [], groupPages: [] })
			this.saved = false
			this.error = ''
		},
		changeAction(decision, action) {
            if (this.busy || !this.decisions.includes(decision)) return
            if (decision.action !== action) {
                this.clearKeepLinks(decision.appRef)
                this.$set(decision, 'keepRef', null)
                decision.action = action; this.saved = false
            }
        },
		removeDecision(decision) {
            if (this.busy || !this.decisions.includes(decision)) return
            this.clearKeepLinks(decision.appRef)
            this.$set(this.selectedContent, decision.appRef, undefined)
            this.$set(this.contentPages, decision.appRef, undefined)
            this.decisions.splice(this.decisions.indexOf(decision), 1); this.saved = false
        },
		discard() { this.contentPages = {}; this.selectedContent = {}; this.decisions = []; this.draftHash = ''; this.note = ''; this.predecessor = null; this.planId = null; this.signature = ''; this.retryKey = ''; this.saved = false; this.error = '' },
		async save() {
			if (this.busy || !this.decisions.length) return
            if (this.decisions.some(item => item.action === 'remove' && !this.validKeepRef(item))) {
                this.error = this.t('duplicatefinder', 'Select a distinct kept file for every proposed removal before saving. Your draft is retained.')
                return
            }
			const bytes = value => new TextEncoder().encode(value).length
			if (bytes(this.note) > 4096 || this.decisions.some(member => bytes(member.reason) > 2048 || bytes(member.manualAssessment.note) > 2048)) {
				this.error = this.t('duplicatefinder', 'Text exceeds the UTF-8 byte limit: reason 2048, notes 4096. Shorten it before saving. Your draft is retained.')
				return
			}
			const body = { hash: this.draftHash, members: copy(this.decisions), note: this.note, indexActions: [] }
			if (this.planId !== null) body.expectedPredecessor = this.predecessor
			const signature = JSON.stringify({ planId: this.planId, body })
			if (signature !== this.signature) { this.signature = signature; this.retryKey = globalThis.crypto?.randomUUID?.() || Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) }
			body.idempotencyKey = this.retryKey
			this.busy = true; this.error = ''; this.saved = false
			try {
				const url = '/apps/duplicatefinder/api/review/plans' + (this.planId === null ? '' : '/' + encodeURIComponent(this.planId) + '/revisions')
				const { data } = await axios.post(generateUrl(url), { payload: body })
				this.record = data; this.revisionInput = data.revision; this.currentStatus = null; this.indexedRoutes = {}; this.saved = true
			} catch (error) {
				this.error = this.t('duplicatefinder', error.response?.status === 409 ? 'Conflict: file metadata, selected sharing or membership pages or the predecessor revision changed. The draft remains unchanged. Review the conflict before trying again.' : 'Proposal could not be saved. The draft remains available for retry.')
			} finally { this.busy = false }
		},
		async loadPlans(cursor) {
			this.busy = true; this.error = ''
			try { const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/plans'), { params: { cursor, limit: 25 } }); this.plans = data.items; this.nextCursor = data.nextCursor } catch (error) { this.error = this.t('duplicatefinder', 'Saved proposals could not be loaded.') } finally { this.busy = false }
		},
		async openRevision(planId, revision) {
			this.busy = true; this.error = ''
			try { const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/plans/' + encodeURIComponent(planId) + '/revisions/' + encodeURIComponent(revision))); this.record = data; this.revisionInput = data.revision; this.currentStatus = null; this.indexedRoutes = {} } catch (error) { this.error = this.t('duplicatefinder', 'Saved revision could not be loaded.') } finally { this.busy = false }
		},
		editRevision() {
            this.contentPages = {}; this.selectedContent = {}
            for (const member of this.record.members) if (member.contentEvidence) this.$set(this.selectedContent, member.appRef, copy(member.contentEvidence))
			this.decisions = this.record.members.map(member => ({ appRef: member.appRef, action: member.action, keepRef: member.keepRef ?? null, contentEvidenceId: member.contentEvidence?.id ?? null, expected: copy(member.observed || member.expected), evidenceIds: copy(member.evidenceIds || (member.evidence || []).map(entry => entry.id)), manualAssessment: copy(member.manualAssessment), reason: member.reason || '', groupPages: (member.groupMembership?.pages || []).map(entry => ({ query: copy(entry.query), expected: copy(entry.page) })), sharePages: (member.sharing?.pages || []).map(entry => ({ query: copy(entry.query), expected: copy(entry.page) })) })); this.draftHash = this.record.hash; this.note = this.record.note; this.planId = this.record.planId; this.predecessor = this.record.revision; this.signature = ''; this.saved = false
		},
		async download() {
			this.busy = true; this.error = ''
			try {
				const { data } = await axios.get(generateUrl('/apps/duplicatefinder/api/review/plans/' + encodeURIComponent(this.record.planId) + '/revisions/' + encodeURIComponent(this.record.revision) + '/export'), { responseType: 'blob' })
				const url = URL.createObjectURL(data instanceof Blob ? data : new Blob([data], { type: 'application/json' }))
				const anchor = document.createElement('a'); anchor.href = url; anchor.download = 'review-plan-' + this.record.planId + '-revision-' + this.record.revision + '.json'; document.body.appendChild(anchor); anchor.click(); anchor.remove(); URL.revokeObjectURL(url)
			} catch (error) { this.error = this.t('duplicatefinder', 'JSON export could not be downloaded.') } finally { this.busy = false }
		},
	},
}
</script>
<style scoped>
.review-plan { margin-top: 32px; padding: 16px; border: 1px solid var(--color-border); }
p, label { display: block; margin: 8px 0; overflow-wrap: anywhere; }
pre { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 500px; overflow: auto; }
input, textarea, select { max-width: 100%; }
button { margin: 4px; }
[data-saved-member] { border-top: 1px solid var(--color-border); padding: 16px 0; }
[data-saved-member] dl { display: grid; grid-template-columns: 180px minmax(0, 1fr); gap: 8px 16px; }
[data-saved-member] dt, [data-saved-member] dd { float: none; width: auto; min-width: 0; }
dt { font-weight: 600; }
@media (max-width: 700px) { [data-saved-member] dl { grid-template-columns: minmax(0, 1fr); gap: 4px; } }
dd { margin: 0 0 8px; overflow-wrap: anywhere; white-space: pre-wrap; }
h4 { font-weight: 600; margin-bottom: 12px; }
summary { cursor: pointer; padding: 12px 0; }
h2, h3 { font-weight: 600; margin: 12px 0; }
</style>
