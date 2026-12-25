<?php
namespace OCA\DuplicateFinder\Service;
use OCA\DuplicateFinder\Db\PlanMapper;
use OCA\DuplicateFinder\Db\ReviewMapper;
use OCA\DuplicateFinder\Exception\EvidenceConflictException;
/** Decision persistence only: no approval, execution, index mutation or file access. */
class PlanService {
    private PlanMapper $mapper;
    private ReviewService $review;
    private ReviewMapper $index;
    private EvidenceService $evidence;
    private PreviewArtifactService $previews;
    private PlanShareService $sharing;
    private DetailArtifactService $details;
    private PlanGroupService $groups;
    private ContentEvidenceService $content;
    public function __construct(PlanMapper $mapper,ReviewService $review,ReviewMapper $index,EvidenceService $evidence,PreviewArtifactService $previews, PlanShareService $sharing, DetailArtifactService $details, PlanGroupService $groups, ContentEvidenceService $content) {
        $this->mapper=$mapper;
        $this->review=$review;
        $this->index=$index;
        $this->evidence=$evidence;
        $this->previews=$previews;
        $this->sharing=$sharing;
        $this->details=$details;
        $this->groups=$groups;
        $this->content=$content;
    }
    public function create(array $payload,string $creator):array {
        return $this->write(null,0,$payload,$creator);
    }
    public function append(string $planId,array $payload,string $creator):array {
        $this->id($planId);
        $prev=$payload['expectedPredecessor']??null;
        if(!is_int($prev)||$prev<1) {
            throw new \InvalidArgumentException('Expected predecessor required');
        }
        return $this->write($planId,$prev,$payload,$creator);
    }
    private function write(?string $planId,int $prev,array $p,string $creator):array {
        if(strlen(json_encode($p,JSON_THROW_ON_ERROR))>262144) {
            throw new \InvalidArgumentException('Plan request too large');
        }
        $allowed=['hash','members','indexActions','note','idempotencyKey'];
        if($planId!==null) {
            $allowed[]='expectedPredecessor';
        }
        if(array_diff(array_keys($p),$allowed)) {
            throw new \InvalidArgumentException('Unknown plan fields');
        }
        if(!is_string($p['hash']??null)||!preg_match('/\A[a-f0-9]{64}\z/',$p['hash'])) {
            throw new \InvalidArgumentException('SHA-256 required');
        }
        $key=$p['idempotencyKey']??null;
        if(!is_string($key)||!preg_match('/\A[A-Za-z0-9_-]{8,128}\z/',$key)) {
            throw new \InvalidArgumentException('Invalid idempotency key');
        }
        if(($p['indexActions']??null)!==[]) {
            throw new \InvalidArgumentException('Index actions are not supported');
        }
        $this->note($p['note']??null,4096);
        if(!is_array($p['members']??null)||!array_is_list($p['members'])||count($p['members'])<1||count($p['members'])>100) {
            throw new \InvalidArgumentException('Select 1 to 100 references');
        }
        $digest=hash('sha256',$this->canonical(['planId'=>$planId,'predecessor'=>$prev,'payload'=>$p]));
        $retry=$this->mapper->retry($creator,$key,$digest);
        if($retry!==null) {
            return $retry;
        }
        $record=['schemaVersion'=>1,'planId'=>$planId??bin2hex(random_bytes(16)),'revision'=>$prev+1,'creator'=>$creator,'createdAt'=>time(),'state'=>'decision_draft','executable'=>false,'hash'=>$p['hash'],'members'=>[],'indexActions'=>[],'note'=>$p['note'],'limitations'=>['indexed_hash_not_revalidated','native_revision_not_rechecked','no_execution_authorization']];
        $recordBytes = strlen(json_encode($record, JSON_THROW_ON_ERROR));
        $members=[];
        $seen=[];
        $physical=[];
        $keep=0;
        $remove=0;
        $sharingPageCount=0;
        $groupPageCount=0;
        foreach($p['members'] as $m) {
            if(!is_array($m)||array_diff(array_keys($m),['appRef','action','expected','evidenceIds','manualAssessment','reason','sharePages','groupPages','keepRef','contentEvidenceId'])) {
                throw new \InvalidArgumentException('Invalid member fields');
            }
            $ref=$m['appRef']??null;
            $action=$m['action']??null;
            if(!is_int($ref)||$ref<1||isset($seen[$ref])||!in_array($action,['keep','remove','exclude'],true)) {
                throw new \InvalidArgumentException('Invalid or repeated reference/action');
            }
            $seen[$ref]=true;
            $keepRef=$m['keepRef']??null;
            if ($action==='remove' ? (!is_int($keepRef) || $keepRef<1 || $keepRef===$ref) : $keepRef!==null) {
                throw new \InvalidArgumentException('Select a kept reference for each removal');
            }

            $this->note($m['reason']??null,2048);
            $manual=$m['manualAssessment']??null;
            if(!is_array($manual)||array_diff(array_keys($manual),['status','note','source'])||!in_array($manual['status']??null,['not_assessed','content_visible','problem'],true)) {
                throw new \InvalidArgumentException('Invalid manual assessment');
            }
            $this->note($manual['note']??null,2048);
            $current=$this->review->reference($ref);
            if($current===null||$this->index->candidateHash($ref)!==$p['hash']||!is_array($m['expected']??null)||$this->canonical($current)!==$this->canonical($m['expected'])) {
                throw new EvidenceConflictException('Reference, candidate hash or observed metadata changed');
            }
            if(($current['availability']??null)!=='available'&&$action!=='exclude') {
                throw new \InvalidArgumentException('Unavailable references may only be excluded');
            }
            if($action!=='exclude') {
                foreach(['storageId','nodeId','etag','size','mtime','owner','path'] as $field) {
                    if(!isset($current[$field])) {
                        throw new EvidenceConflictException('Incomplete observed identity');
                    }
                }
                // File IDs identify entries globally within this Nextcloud instance.
                // A shared mount has a different storage ID but retains the source file ID.
                $identity='node:' . $current['nodeId'];
                if(isset($physical[$identity])&&($physical[$identity]!==$action||$action==='remove')) {
                    throw new \InvalidArgumentException('Conflicting or repeated physical action');
                }
                $physical[$identity]=$action;
            }
            if($action==='keep') {
                $keep++;
            }
            if($action==='remove') {
                $remove++;
            }
            $ids=$m['evidenceIds']??null;
            if(!is_array($ids)||!array_is_list($ids)||count($ids)>20||count(array_unique($ids,SORT_REGULAR))!==count($ids)) {
                throw new \InvalidArgumentException('Invalid evidence selection');
            }
            $this->validateManualSource($manual, $ref, $ids, $current);
            $sharePages=$m['sharePages']??[];
            if (!is_array($sharePages) || !array_is_list($sharePages) || ($sharingPageCount+=count($sharePages))>20) {
                throw new \InvalidArgumentException('Plan is limited to 20 selected sharing pages');
            }
            $sharing=$this->sharing->capture($ref,$sharePages,$current);
            $groupPages=$m['groupPages']??[];
            if (!is_array($groupPages) || !array_is_list($groupPages) || ($groupPageCount+=count($groupPages))>20) {
                throw new \InvalidArgumentException('Plan is limited to 20 selected membership pages');
            }
            $groupMembership=$this->groups->capture($ref,$groupPages,$current);
            $member = ['appRef' => $ref, 'action' => $action, 'keepRef' => $keepRef, 'observed' => $current,
                'candidateHash' => $p['hash'], 'evidence' => [],
                'contentEvidence' => $this->captureContent($m['contentEvidenceId']??null,$ref,$current),
                'manualAssessment' => $manual, 'reason' => $m['reason'], 'sharing' => $sharing, 'groupMembership' => $groupMembership];
            // Account for the member and array comma before loading any findings.
            $this->addRecordBytes($recordBytes,
                strlen(json_encode($member, JSON_THROW_ON_ERROR)) + ($members === [] ? 0 : 1));
            $findings=[];
            foreach($ids as $id) {
                if(!is_int($id)||$id<1) {
                    throw new \InvalidArgumentException('Invalid evidence ID');
                }
                $finding=$this->evidence->getEvidence($id,$ref);
                if($finding===null) {
                    throw new \InvalidArgumentException('Evidence does not belong to reference');
                }
                // Each finding replaces content inside the already counted []:
                // only subsequent findings need an additional separator byte.
                $this->addRecordBytes($recordBytes,
                    strlen(json_encode($finding, JSON_THROW_ON_ERROR)) + ($findings === [] ? 0 : 1));
                $findings[]=$finding;
            }
            $member['evidence'] = $findings;
            $members[] = $member;
        }
        // Resolve only references explicitly kept in this same immutable proposal.
        // Indexed hash equality is still a candidate relationship, not fresh byte equality.
        $byRef=[];
        foreach ($members as $member) $byRef[$member['appRef']]=$member;
        foreach ($members as $member) {
            if ($member['action']!=='remove') continue;
            $target=$byRef[$member['keepRef']]??null;
            if ($target===null || $target['action']!=='keep' ||
                $target['observed']['nodeId']===$member['observed']['nodeId']) {
                throw new \InvalidArgumentException('Replacement must be a distinct kept file in this proposal');
            }
        }
        // Re-read after evidence resolution; this remains metadata-only, not a lock.
        foreach ($members as $member) {
            $current = $this->review->reference($member['appRef']);
            if ($current === null || $this->index->candidateHash($member['appRef']) !== $p['hash'] || $this->canonical($current) !== $this->canonical($member['observed'])) {
                throw new EvidenceConflictException('Selection changed while preparing plan');
            }
        }
        if($remove>0&&$keep===0) {
            throw new \InvalidArgumentException('Removal decisions require a kept reference');
        }
        $record['members'] = $members;
        if(strlen(json_encode($record,JSON_THROW_ON_ERROR))>2097152) {
            throw new \InvalidArgumentException('Saved revision too large');
        }
        return $this->mapper->save($planId,$prev,$key,$digest,$record);
    }

    /** Retain a selected historical byte observation; this does not authorize any action. */
    private function captureContent($id, int $ref, array $current): ?array {
        if ($id===null) return null;
        if (!is_int($id) || $id<1 || $id>=PHP_INT_MAX) {
            throw new \InvalidArgumentException('Invalid content evidence ID');
        }
        $finding=$this->content->getEvidence($id,$ref);
        $report=$finding['record']['report']??null;
        if ($finding===null || ($finding['id']??null)!==$id || ($finding['appRef']??null)!==$ref ||
            !is_array($report) || ($report['status']??null)!=='read' || ($report['algorithm']??null)!=='sha256' ||
            !is_string($report['digest']??null) || !preg_match('/\A[a-f0-9]{64}\z/',$report['digest'])) {
            throw new EvidenceConflictException('Selected content observation unavailable');
        }
        foreach (['before','after'] as $phase) {
            $snapshot=$report[$phase]??null;
            if (!is_array($snapshot) || ($snapshot['appRef']??null)!==$ref) {
                throw new EvidenceConflictException('Content observation belongs to another reference');
            }
            foreach (['indexOwner','indexPath','owner','path','nodeId','storageId','etag','size','mtime'] as $field) {
                if (!array_key_exists($field,$current) || !array_key_exists($field,$snapshot) || $snapshot[$field]!==$current[$field]) {
                    throw new EvidenceConflictException('Content observation does not match selected file metadata');
                }
            }
        }
        // Digest may differ from the candidate index: keep that discrepancy reviewable.
        return $finding;
    }

    /** A human statement concerns this historical artifact, never current native integrity. */
    private function validateManualSource(array $manual, int $ref, array $ids, array $current): void {
        if ($manual['status'] === 'not_assessed') {
            if (array_key_exists('source', $manual)) throw new \InvalidArgumentException('Unassessed content cannot have an assessment source');
            return;
        }
        $source = $manual['source'] ?? null;
        if (!is_array($source)) throw new \InvalidArgumentException('An assessment source is required');
        $detail = ($source['kind'] ?? null) === 'original_detail';
        $fields = $detail ? ['kind','evidenceId','detailId','sha256','scope','frameIndex','region']
            : ['kind','evidenceId','previewId','sha256','scope'];
        $scope = $detail ? 'original_selected_frame_region' : 'original_first_frame_scaled';
        $idField = $detail ? 'detailId' : 'previewId';
        if (count($source) !== count($fields) || array_diff(array_keys($source), $fields) ||
            ($source['kind'] ?? null) !== ($detail ? 'original_detail' : 'original_preview') ||
            ($source['scope'] ?? null) !== $scope ||
            !is_int($source['evidenceId'] ?? null) || $source['evidenceId'] < 1 || $source['evidenceId'] >= PHP_INT_MAX ||
            !is_int($source[$idField] ?? null) || $source[$idField] < 1 || $source[$idField] >= PHP_INT_MAX ||
            !is_string($source['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $source['sha256']) ||
            !in_array($source['evidenceId'], $ids, true)) {
            throw new \InvalidArgumentException('A selected original artifact source is required');
        }
        if ($detail) {
            $region=$source['region'] ?? null;
            if (!is_int($source['frameIndex'] ?? null) || $source['frameIndex']<0 || $source['frameIndex']>2147483647 ||
                !is_array($region) || count($region)!==4 || array_diff(array_keys($region),['x','y','width','height'])) {
                throw new \InvalidArgumentException('Invalid assessed detail selection');
            }
            foreach (['x','y','width','height'] as $field) {
                $dimension=in_array($field,['width','height'],true);
                if (!is_int($region[$field] ?? null) || $region[$field]<($dimension?1:0) ||
                    $region[$field]>($dimension?512:2147483647)) {
                    throw new \InvalidArgumentException('Invalid assessed detail rectangle');
                }
            }
        }
        $artifact = $detail ? $this->details->getDetail($ref, $source['evidenceId'], $source['detailId'])
            : $this->previews->getPreview($ref, $source['evidenceId']);
        if ($artifact === null || ($artifact['id'] ?? null) !== $source[$idField] ||
            ($artifact['appRef'] ?? null) !== $ref || ($artifact['evidenceId'] ?? null) !== $source['evidenceId'] ||
            ($artifact['validityScope'] ?? null) !== $source['scope'] ||
            ($artifact['record']['sha256'] ?? null) !== $source['sha256'] ||
            ($artifact['record']['boundSnapshot']['appRef'] ?? null) !== $ref) {
            throw new EvidenceConflictException('Assessed artifact binding changed or is unavailable');
        }
        if ($detail && (($artifact['record']['descriptor']['frameIndex'] ?? null) !== $source['frameIndex'] ||
            $this->canonical($artifact['record']['descriptor']['region'] ?? []) !== $this->canonical($source['region']))) {
            throw new EvidenceConflictException('Assessed frame or region does not match the artifact');
        }
        foreach (['indexOwner','indexPath','owner','path','nodeId','storageId','etag','size','mtime'] as $field) {
            if (!array_key_exists($field, $current) ||
                !array_key_exists($field, $artifact['record']['boundSnapshot']) ||
                $artifact['record']['boundSnapshot'][$field] !== $current[$field]) {
                throw new EvidenceConflictException('Assessed artifact belongs to a different observed revision');
            }
        }
    }
    public function listing(int $cursor=0,int $limit=25):array {
        if($cursor<0||$limit<1||$limit>100) {
            throw new \InvalidArgumentException('Invalid plan page');
        }
        $rows=$this->mapper->listing($cursor,$limit+1);
        $more=count($rows)>$limit;
        $rows=array_slice($rows,0,$limit);
        return ['items'=>$rows,'nextCursor'=>$more?(int)end($rows)['id']:null];
    }
    public function revision(string $planId,int $revision):?array {
        $this->id($planId);
        if($revision<1) {
            throw new \InvalidArgumentException('Invalid revision');
        }
        return $this->mapper->revision($planId,$revision);
    }
    /** Bounded current metadata observation; no file bytes, lock or action approval. */
    public function currentStatus(string $planId,int $revision,int $cursor=0):?array {
        $record=$this->revision($planId,$revision);
        if($record===null) return null;
        $members=$record['members']??[];
        if(!is_array($members)||count($members)>100||$cursor<0||$cursor>count($members)) {
            throw new \InvalidArgumentException('Invalid status page');
        }
        $head=$this->mapper->headRevision($planId);
        if($head===null) throw new EvidenceConflictException('Plan head unavailable');
        $items=[];
        foreach(array_slice($members,$cursor,20) as $member) {
            $ref=$member['appRef'];
            $current=$this->review->reference($ref);
            $hash=$this->index->candidateHash($ref);
            $match=$current!==null && $hash===$record['hash']
                && $this->canonical($current)===$this->canonical($member['observed']);
            $items[]=['appRef'=>$ref,'action'=>$member['action'],
                'status'=>$current===null?'missing':($match?'unchanged':'changed'),
                'current'=>$current,'candidateHashMatches'=>$hash===$record['hash']];
        }
        $next=$cursor+count($items);
        return ['planId'=>$planId,'revision'=>$revision,'headRevision'=>$head,
            'isHead'=>$head===$revision,'scope'=>'current_metadata_only',
            'executable'=>false,'items'=>$items,'nextCursor'=>$next<count($members)?$next:null];
    }
    /** Current indexed routes to the selected physical files, one bounded page at a time. */
    public function indexedRoutes(string $planId,int $revision,int $removeRef,int $cursor=0):?array {
        $record=$this->revision($planId,$revision);
        if($record===null) return null;
        if($removeRef<1||$cursor<0) throw new \InvalidArgumentException('Invalid indexed route request');
        $selected=[];
        foreach($record['members']??[] as $member) $selected[$member['appRef']]=$member;
        $source=$selected[$removeRef]??null;
        $kept=$selected[$source['keepRef']??0]??null;
        if($source===null||$source['action']!=='remove'||$kept===null||$kept['action']!=='keep') {
            throw new \InvalidArgumentException('Removal and kept file required');
        }
        $head=$this->mapper->headRevision($planId);
        if($head===null) throw new EvidenceConflictException('Plan head unavailable');
        foreach([$source,$kept] as $member) {
            $current=$this->review->reference($member['appRef']);
            if($current===null||$this->index->candidateHash($member['appRef'])!==$record['hash']
                ||$this->canonical($current)!==$this->canonical($member['observed'])) {
                throw new EvidenceConflictException('Selected file metadata changed');
            }
        }
        // Nextcloud filecache.fileid is global. Recipient mounts can expose the
        // same file ID through a different virtual storage ID.
        $identity=static fn(array $item):?int => ($item['availability']??null)==='available'
            && is_int($item['nodeId']??null) && $item['nodeId']>0
            ? $item['nodeId'] : null;
        $sourceId=$identity($source['observed']);
        $keptId=$identity($kept['observed']);
        if($sourceId===null||$keptId===null||$sourceId===$keptId) {
            throw new EvidenceConflictException('Distinct selected files unavailable');
        }
        $page=$this->review->members($record['hash'],$cursor,50);
        foreach($page['items'] as &$item) {
            $id=$identity($item);
            $item['relation']=$id===null?'unresolved':($id===$sourceId?'proposed_removal':($id===$keptId?'selected_kept_file':'other_file'));
        }
        unset($item);
        return ['planId'=>$planId,'revision'=>$revision,'headRevision'=>$head,'isHead'=>$head===$revision,
            'removeRef'=>$removeRef,'keepRef'=>$kept['appRef'],'scope'=>'current_indexed_group_page_only',
            'executable'=>false,'items'=>$page['items'],'nextCursor'=>$page['nextCursor']];
    }
    private function addRecordBytes(int &$total, int $additional): void
    {
        $total += $additional;
        if ($total > 2097152) {
            throw new \InvalidArgumentException('Saved revision too large');
        }
    }
    private function id(string $id):void {
        if(!preg_match('/\A[a-f0-9]{32}\z/',$id)) {
            throw new \InvalidArgumentException('Invalid plan ID');
        }
    }
    private function note($value,int $max):void {
        if(!is_string($value)||strlen($value)>$max) {
            throw new \InvalidArgumentException('Invalid or oversized note');
        }
    }
    private function canonical(array $a):string {
        $sort=function(&$v)use(&$sort) {
            if(!is_array($v)) {
                return;
            }
            if(!array_is_list($v)) {
                ksort($v,SORT_STRING);
            }
            foreach($v as &$item) {
                $sort($item);
            }
        }
        ;
        $sort($a);
        return json_encode($a,JSON_THROW_ON_ERROR);
    }
}
