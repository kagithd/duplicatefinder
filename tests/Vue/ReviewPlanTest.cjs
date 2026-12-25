const assert = require('node:assert/strict')
const { test } = require('node:test')
const fs = require('node:fs')
const compiler = require('vue-template-compiler')
const babel = require('@babel/core')
function component(axios) {
 const sfc = compiler.parseComponent(fs.readFileSync('src/components/ReviewPlan.vue', 'utf8'))
 const code = babel.transformSync(sfc.script.content, {babelrc:false, configFile:false, plugins:['@babel/plugin-transform-modules-commonjs']}).code
 const mod = {exports:{}}
 new Function('require','module','exports',code)(n => n === '@nextcloud/axios' ? axios : n === '@nextcloud/router' ? {generateUrl:x=>x} : (n==='./ReviewPreview.vue'||n==='./ReviewShares.vue')?{render:h=>h('div')}:require(n),mod,mod.exports)
 const c = mod.exports.default
 const vm = {...c.data(), t:(_,s)=>s, $set:(o,k,v)=>{o[k]=v}, hash:'a'.repeat(64)}
 for(const [k,v] of Object.entries(c.methods)) vm[k]=v.bind(vm)
 return vm
}
test('current status loads bounded pages for the exact saved revision', async()=>{
 const calls=[]
 const vm=component({get:async(url,options)=>{
  calls.push([url,options.params.cursor])
  return {data:{planId:'p',revision:3,headRevision:3,isHead:true,executable:false,
   items:[{appRef:options.params.cursor+1,status:options.params.cursor?'changed':'unchanged',candidateHashMatches:true}],
   nextCursor:options.params.cursor?null:20}}
 }})
 vm.record={planId:'p',revision:3}
 await vm.loadCurrentStatus(0)
 await vm.loadCurrentStatus(20)
 assert.deepEqual(vm.currentStatus.items.map(x=>x.appRef),[1,21])
 assert.equal(vm.currentStatus.nextCursor,null)
 assert.equal(vm.currentStatus.executable,false)
 assert.deepEqual(calls.map(x=>x[1]),[0,20])
 assert.equal(vm.currentStatusLabel('changed'),'Saved metadata changed')
})
test('indexed routes accumulate bounded pages for the selected removal only', async()=>{
 const calls=[]
 const vm=component({get:async(url,options)=>{
  calls.push([url,options.params.cursor])
  return {data:{planId:'p',revision:3,removeRef:42,keepRef:41,executable:false,
   items:[{id:options.params.cursor+1,relation:options.params.cursor?'selected_kept_file':'proposed_removal',path:'/alice/files/copy'}],
   nextCursor:options.params.cursor?null:7}}
 }})
 vm.record={planId:'p',revision:3,members:[{appRef:42,action:'remove',keepRef:41}]}
 await vm.loadIndexedRoutes(vm.record.members[0],0)
 await vm.loadIndexedRoutes(vm.record.members[0],7)
 assert.deepEqual(vm.indexedRoutes[42].items.map(x=>x.id),[1,8])
 assert.equal(vm.indexedRoutes[42].nextCursor,null)
 assert.equal(vm.indexedRoutes[42].executable,false)
 assert.deepEqual(calls.map(x=>x[1]),[0,7])
 assert.match(calls[0][0],/removals\/42\/indexed-routes$/)
 assert.equal(vm.indexedRouteLabel('proposed_removal'),'Path to proposed removal file')
})
test('captures explicit references across pages and preserves metadata and retry identity', async()=>{
 const calls=[]
 const vm=component({post:async(u,p)=>{calls.push(JSON.parse(JSON.stringify(p.payload)));throw {response:{status:409}}}})
 const m={id:1,nodeId:11,indexOwner:'alice',indexPath:'/alice/files/a',etag:'old'}
 vm.choose(m,'keep',{entry:{id:7}});m.etag='new'
 vm.choose({id:2,nodeId:12,indexOwner:'bob',indexPath:'/bob/files/b'},'remove',null)
 vm.setKeepRef(vm.decisions[1],'1')
 await vm.save();await vm.save()
 assert.equal(calls[0].members[0].expected.etag,'old')
 assert.deepEqual(calls[0].members[0].evidenceIds,[7])
 assert.equal(calls[0].members[0].manualAssessment.status,'not_assessed')
 assert.equal(calls[0].idempotencyKey,calls[1].idempotencyKey)
 assert.match(vm.error,/changed|conflict/i)
 assert.equal(vm.decisions.length,2)
})
test('bound selection and revision edits keep expected predecessor',async()=>{
 let payload
 const vm=component({post:async(u,p)=>{payload=p.payload;return {data:{planId:4,revision:3,members:payload.members,hash:payload.hash}}}})
 for(let i=1;i<=101;i++)vm.choose({id:i},'exclude',null)
 assert.equal(vm.decisions.length,100)
 vm.record={planId:4,revision:2,hash:vm.hash,members:[{appRef:1,action:'keep',expected:{id:1},evidenceIds:[],manualAssessment:{status:'not_assessed',note:''},reason:''}],note:''}
 vm.editRevision();await vm.save()
 assert.equal(payload.expectedPredecessor,2)
 assert.deepEqual(payload.indexActions,[])
})
const { JSDOM } = require('jsdom')
const dom = new JSDOM('<!doctype html><html><body></body></html>')
global.window=dom.window;global.document=dom.window.document;global.navigator=dom.window.navigator
const Vue=require('vue/dist/vue.common.js')
Vue.config.productionTip=false;Vue.config.devtools=false
async function tick(){await Promise.resolve();await Vue.nextTick();await Promise.resolve();await Vue.nextTick()}
test('renders escaped selected owners and paths and reviews an exact immutable revision',async()=>{
 const sfc=compiler.parseComponent(fs.readFileSync('src/components/ReviewPlan.vue','utf8'))
 const code=babel.transformSync(sfc.script.content,{babelrc:false,configFile:false,plugins:['@babel/plugin-transform-modules-commonjs']}).code
 const mod={exports:{}}
 const calls=[]
 const record={planId:'x',revision:2,creator:'reviewer',createdAt:1,hash:'a'.repeat(64),state:'decision_draft',executable:false,note:'saved',indexActions:[],members:[
 {appRef:41,action:'keep',observed:{owner:'owner-a',indexOwner:'recipient-b',indexPath:'/recipient-b/files/<img src=x>',path:'/recipient-b/files/shared.png',nodeId:12,storageId:'home::owner-a'},contentEvidence:{id:23,createdAt:1,record:{report:{digest:'b'.repeat(64)}}},reason:'Best copy',manualAssessment:{status:'content_visible',note:'Blue frame',source:{previewId:5,evidenceId:7,scope:'original_first_frame_scaled'}},evidence:[{id:7,createdAt:1,record:{report:{status:'passed',scope:'original_all_exposed_frames',frames_decoded:2,reason:'decoded',checker:{id:'image',version:'1',ruleVersion:'1'}}}}]},
 {appRef:42,action:'remove',observed:{owner:'owner-b',indexOwner:'owner-b',indexPath:'/owner-b/files/copy.png'},manualAssessment:{status:'not_assessed',note:''},evidence:[]}
 ]}
 new Function('require','module','exports',code)(n=>n==='@nextcloud/axios'?{get:async url=>{calls.push(url);return {data:record}}}:n==='@nextcloud/router'?{generateUrl:x=>x}:(n==='./ReviewPreview.vue'||n==='./ReviewShares.vue')?{render:h=>h('div')}:require(n),mod,mod.exports)
 const c=mod.exports.default
 Object.assign(c,compiler.compileToFunctions(sfc.template.content))
 const vm=new Vue({...c,propsData:{hash:'a'.repeat(64)},methods:{...c.methods,t:(_,s)=>s}}).$mount()
 document.body.append(vm.$el)
 vm.choose({id:1,indexOwner:'<img src=x>',indexPath:'/alice/files/<script>secret</script>'},'keep',null)
 await tick()
 assert.equal(vm.$el.querySelector('img'),null)
 assert.match(vm.$el.textContent,/<script>secret<\/script>/)
 await vm.openRevision('x',2);await tick()
 assert.equal(calls[0],'/apps/duplicatefinder/api/review/plans/x/revisions/2')
 assert.match(vm.$el.querySelector('pre').textContent,/"executable": false/)
 const summary=vm.$el.querySelector('[data-saved-summary]')
 assert.ok(summary, 'saved proposal must be readable without raw JSON')
 assert.match(summary.querySelector('[data-saved-content]').textContent, /#23/)
 assert.match(summary.querySelector('[data-saved-content]').textContent, /b{64}/)
 assert.match(summary.querySelector('[data-saved-content]').textContent, /Historical bytes only/)
 assert.equal(vm.$el.querySelectorAll('[data-load-plan-content]').length,1)
 assert.match(summary.textContent,/Keep: 1/)
 assert.match(summary.textContent,/Propose removal: 1/)
 assert.match(summary.textContent,/owner-a/)
 assert.match(summary.textContent,/recipient-b/)
 assert.match(summary.textContent,/<img src=x>/)
 assert.equal(summary.querySelector('img'),null)
 assert.match(summary.textContent,/Blue frame/)
 assert.match(summary.textContent,/All exposed frames decoded/)
 assert.match(summary.textContent,/No technical finding selected/)
 assert.match(summary.textContent,/Sharing consequences have not been fully determined/)
 assert.equal(summary.querySelectorAll('[data-saved-member]').length,2)
 assert.equal(summary.querySelectorAll('[data-access-consequences]').length,1)
 assert.match(summary.querySelector('[data-access-consequences]').textContent,/No valid kept reference/)
 assert.match(summary.querySelector('[data-access-consequences]').textContent,/continued access is unknown/)
 assert.match(summary.querySelector('[data-access-consequences]').textContent,/owner-b/)
 assert.equal(vm.$el.querySelector('details').hasAttribute('open'),false)
 assert.equal(summary.querySelectorAll('button[data-load-indexed-routes]').length,1)
 assert.equal(summary.querySelectorAll('select,input,textarea').length,0)
 assert.equal(vm.decisions.length,1)
 vm.saved=true;await tick()
 const note=vm.$el.querySelector('textarea');note.value='changed';note.dispatchEvent(new window.Event('input'));await tick()
 assert.equal(vm.saved,false)
 vm.saved=true;await tick()
 const reason=vm.$el.querySelector('li input');reason.value='changed reason';reason.dispatchEvent(new window.Event('input'));await tick()
 assert.equal(vm.saved,false)
 vm.$destroy();vm.$el.remove()
})
test('editing a stored revision preserves historical finding references and protects unsaved changes',()=>{
 const vm=component({})
 vm.record={planId:4,revision:2,hash:vm.hash,note:'',members:[{appRef:1,action:'keep',observed:{id:1},evidence:[{id:7},{id:8}],manualAssessment:{status:'not_assessed',note:''},reason:''}]}
 vm.editRevision()
 assert.deepEqual(vm.decisions[0].evidenceIds,[7,8])
 let prevented=false
 const event={preventDefault(){prevented=true}}
 vm.guardUnload(event)
 assert.equal(prevented,true)
 assert.equal(event.returnValue,'')
})
test('rejects oversized UTF8 notes and reasons before submitting and preserves content',async()=>{
 let calls=0
 const vm=component({post:async()=>{calls++}})
 vm.choose({id:1},'keep',null)
 vm.decisions[0].reason='ä'.repeat(1025)
 await vm.save();assert.equal(calls,0);assert.match(vm.error,/UTF-8/);assert.equal(vm.decisions[0].reason.length,1025)
 vm.decisions[0].reason='';vm.note='ä'.repeat(2049)
 await vm.save();assert.equal(calls,0);assert.match(vm.error,/UTF-8/)
})

test('explicit assessments retain source and note through saving and reject another reference',async()=>{
 let payload
 const vm=component({post:async(u,p)=>{payload=p.payload;return {data:{revision:1}}}})
 vm.choose({id:9},'keep',{entry:{id:7}})
 const d=vm.decisions[0];const source={kind:'original_preview',evidenceId:7,previewId:1,sha256:'a'.repeat(64),scope:'original_first_frame_scaled'}
 assert.equal(typeof vm.assess,'function')
 vm.assess(d,{appRef:10,status:'content_visible',source});assert.equal(d.manualAssessment.status,'not_assessed')
 vm.assess(d,{appRef:9,status:'content_visible',source});d.manualAssessment.note='Visible first frame'
 source.sha256='b'.repeat(64)
 await vm.save();assert.equal(payload.members[0].manualAssessment.source.sha256,'a'.repeat(64))
 assert.equal(payload.members[0].manualAssessment.note,'Visible first frame')
 vm.clearAssessment(d);assert.deepEqual(d.manualAssessment,{status:'not_assessed',note:''});assert.equal(vm.saved,false)
})

test('changing the judgement of the same artifact preserves the written note',()=>{
 const vm=component({});vm.choose({id:9},'keep',{entry:{id:7}})
 const d=vm.decisions[0];const source={kind:'original_preview',evidenceId:7,previewId:1,sha256:'a'.repeat(64),scope:'original_first_frame_scaled'}
 vm.assess(d,{appRef:9,status:'content_visible',source});d.manualAssessment.note='Keep this explanation'
 vm.assess(d,{appRef:9,status:'problem',source})
 assert.equal(d.manualAssessment.note,'Keep this explanation')
 assert.equal(d.manualAssessment.status,'problem')
})

test('explicit sharing selection is bounded, copied, replaceable and preserved for revision edits', async()=>{
 let payload;const vm=component({post:async(u,p)=>{payload=p.payload;throw {response:{status:409}}}})
 const observed={id:7,indexOwner:'alice',indexPath:'/alice/files/a',etag:'v1'}
 vm.choose(observed,'keep',null);const d=vm.decisions[0]
 const event={appRef:7,query:{depth:1,type:0,offset:0},expected:{appRef:7,observed:{...observed},observedAt:10,items:[{recipient:'bob'}]}}
 vm.selectSharing(d,event);event.expected.items[0].recipient='changed'
 assert.equal(d.sharePages[0].expected.items[0].recipient,'bob')
 vm.selectSharing(d,{...event,expected:{...event.expected,observed:{...observed,etag:'v2'}}});assert.equal(d.sharePages.length,1)
 await vm.save();assert.equal(payload.members[0].sharePages[0].expected.items[0].recipient,'bob');assert.equal(d.sharePages.length,1)
 for(let i=1;i<20;i++)vm.selectSharing(d,{...event,query:{depth:1,type:0,offset:i*25}})
 assert.equal(d.sharePages.length,20)
 vm.selectSharing(d,{...event,query:{depth:2,type:0,offset:0}});assert.equal(d.sharePages.length,20)
 vm.selectSharing(d,event);assert.equal(d.sharePages.length,20);assert.equal(d.sharePages[0].expected.items[0].recipient,'changed')
 vm.removeSharing(d,d.sharePages[0]);assert.equal(d.sharePages.length,19)
 vm.record={planId:'x',revision:1,hash:vm.hash,note:'',members:[{appRef:7,action:'keep',observed,evidence:[],manualAssessment:{status:'not_assessed',note:''},sharing:{pages:[{query:event.query,page:event.expected}]}}]}
 vm.editRevision();assert.deepEqual(vm.decisions[0].sharePages,[{query:event.query,expected:event.expected}])
})

test('detail assessment requires an existing matching finding and resets notes on changed regions',()=>{
 const vm=component({});const source={kind:'original_detail',evidenceId:7,detailId:31,sha256:'a'.repeat(64),scope:'original_selected_frame_region',frameIndex:1,region:{x:4,y:5,width:1,height:1}}
 assert.equal(vm.assessDetail({appRef:9,status:'content_visible',source}),false)
 vm.choose({id:9},'keep',{entry:{id:8}})
 assert.equal(vm.assessDetail({appRef:9,status:'content_visible',source}),false)
 assert.deepEqual(vm.decisions[0].evidenceIds,[8])
 vm.discard();vm.choose({id:9},'keep',{entry:{id:7}})
 assert.equal(vm.assessDetail({appRef:9,status:'content_visible',source}),true)
 const d=vm.decisions[0];d.manualAssessment.note='region one'
 vm.assessDetail({appRef:9,status:'problem',source});assert.equal(d.manualAssessment.note,'region one')
 vm.assessDetail({appRef:9,status:'content_visible',source:{...source,detailId:32,frameIndex:2}})
 assert.equal(d.manualAssessment.note,'')
 assert.match(vm.sourceLabel(d.manualAssessment.source),/32.*3/)
 vm.busy=true;assert.equal(vm.assessDetail({appRef:9,status:'problem',source}),false)
})

test('same detail source with reordered JSON fields preserves the assessment note',()=>{
 const vm=component({});vm.choose({id:9},'keep',{entry:{id:7}})
 const source={kind:'original_detail',evidenceId:7,detailId:31,sha256:'a'.repeat(64),scope:'original_selected_frame_region',frameIndex:1,region:{x:4,y:5,width:1,height:1}}
 vm.assessDetail({appRef:9,status:'content_visible',source});vm.decisions[0].manualAssessment.note='Keep note'
 const reordered={region:{height:1,width:1,y:5,x:4},frameIndex:1,scope:source.scope,sha256:source.sha256,detailId:31,evidenceId:7,kind:source.kind}
 vm.assessDetail({appRef:9,status:'problem',source:reordered})
 assert.equal(vm.decisions[0].manualAssessment.note,'Keep note')
})

test('membership selections are revision-bound, copied, capped globally and restored for editing',async()=>{
 const vm=component({});vm.choose({id:7,etag:'v1'},'keep',null);const decision=vm.decisions[0]
 const selection={appRef:7,query:{depth:0,shareOffset:0,shareId:'1',offset:0},expected:{appRef:7,observed:{id:7,etag:'v1'},members:[{uid:'a'}]}}
 vm.selectGroup(decision,selection);assert.equal(decision.groupPages.length,1)
 selection.expected.members[0].uid='b';assert.equal(decision.groupPages[0].expected.members[0].uid,'a')
 vm.selectGroup(decision,{...selection,expected:{...selection.expected,observed:{id:7,etag:'v2'}}});assert.equal(decision.groupPages[0].expected.members[0].uid,'a')
 for(let i=1;i<=20;i++)vm.selectGroup(decision,{...selection,query:{...selection.query,offset:i*25}})
 assert.equal(vm.groupCount(),20);assert.match(vm.error,/20/)
 vm.record={planId:'p',revision:1,hash:vm.hash,note:'',members:[{...decision,observed:decision.expected,groupMembership:{pages:[{query:selection.query,page:selection.expected}]}}]}
 vm.editRevision();assert.equal(vm.decisions[0].groupPages[0].expected.members[0].uid,'b')
 vm.removeGroup(vm.decisions[0],vm.decisions[0].groupPages[0]);assert.equal(vm.groupCount(),0)
})

test('removal needs explicit keeper and changing or removing that keeper blocks saving',async()=>{
 const calls=[];const vm=component({post:async(u,p)=>{calls.push(p);return {data:{revision:1}}}})
 vm.choose({id:1,nodeId:11,indexPath:'/a'},'keep',null)
 vm.choose({id:2,nodeId:12,indexPath:'/b'},'remove',null)
 const removal=vm.decisions[1];await vm.save();assert.equal(calls.length,0)
 vm.setKeepRef(removal,'1');await vm.save();assert.equal(calls[0].payload.members[1].keepRef,1)
 vm.changeAction(vm.decisions[0],'exclude');assert.equal(removal.keepRef,null)
 await vm.save();assert.equal(calls.length,1)
 vm.changeAction(vm.decisions[0],'keep');assert.equal(removal.keepRef,null)
 vm.setKeepRef(removal,'1');vm.removeDecision(vm.decisions[0]);assert.equal(removal.keepRef,null)
 await vm.save();assert.equal(calls.length,1)
})
test('keeper options exclude aliases and historical absent links remain unselected',()=>{
 const vm=component({})
 vm.choose({id:1,nodeId:11},'keep',null);vm.choose({id:2,nodeId:11},'remove',null)
 assert.deepEqual(vm.keepOptions(vm.decisions[1]),[])
 vm.setKeepRef(vm.decisions[1],'1');assert.equal(vm.decisions[1].keepRef,null)
 vm.record={planId:'old',revision:1,hash:vm.hash,note:'',members:[
  {appRef:1,action:'keep',observed:{id:1,nodeId:11},manualAssessment:{status:'not_assessed',note:''}},
  {appRef:2,action:'remove',observed:{id:2,nodeId:12},manualAssessment:{status:'not_assessed',note:''}}]}
 vm.editRevision();assert.equal(vm.decisions[1].keepRef,null)
 vm.record.members[1].keepRef=1;vm.editRevision();assert.equal(vm.decisions[1].keepRef,1)
 assert.match(vm.keptLabel(vm.record.members[1]),/1/)
})

test('content history is explicit, bounded and binds only the selected file revision', async()=>{
 const observed={id:3,indexOwner:'alice',indexPath:'/alice/files/a',owner:'alice',path:'/alice/files/a',nodeId:13,storageId:'home::alice',etag:'v1',size:5,mtime:1}
 const snapshot={...observed,appRef:3};delete snapshot.id
 const good={id:21,appRef:3,createdAt:1,record:{report:{status:'read',algorithm:'sha256',digest:'b'.repeat(64),before:snapshot,after:snapshot}}}
 const stale=JSON.parse(JSON.stringify(good));stale.id=22;stale.record.report.after.etag='old'
 const calls=[];let payload
 const vm=component({get:async(u,o)=>{calls.push([u,o]);return {data:{items:[good,stale],nextCursor:20}}},post:async(u,p)=>{payload=p.payload;return {data:{revision:1}}}})
 vm.choose(observed,'keep',null);const d=vm.decisions[0]
 assert.equal(typeof vm.loadContentHistory,'function')
 await vm.loadContentHistory(d,0)
 assert.deepEqual(calls[0][1].params,{cursor:0,pageSize:25})
 assert.equal(d.contentEvidenceId,null)
 vm.selectContent(d,stale);assert.equal(d.contentEvidenceId,null)
 vm.selectContent(d,good);assert.equal(d.contentEvidenceId,21)
 good.record.report.digest='c'.repeat(64)
 assert.equal(vm.selectedContent[3].record.report.digest,'b'.repeat(64))
 await vm.save();assert.equal(payload.members[0].contentEvidenceId,21)
 assert.equal('contentEvidence' in payload.members[0],false)
 vm.selectContent(d,null);assert.equal(d.contentEvidenceId,null);assert.equal(vm.saved,false)
})

test('content lookup cannot refill a discarded draft and saved edits retain the chosen observation', async()=>{
 let resolve;const vm=component({get:()=>new Promise(r=>{resolve=r})})
 vm.choose({id:1},'keep',null);const d=vm.decisions[0]
 const request=vm.loadContentHistory(d,0);vm.discard();resolve({data:{items:[{id:8}],nextCursor:null}});await request
 assert.deepEqual(vm.contentPages,{})
 const finding={id:9,appRef:1,record:{report:{digest:'a'.repeat(64)}}}
 vm.record={planId:'test',revision:2,hash:vm.hash,note:'',members:[{appRef:1,action:'keep',observed:{id:1},contentEvidence:finding,evidence:[],manualAssessment:{status:'not_assessed',note:''}}]}
 vm.editRevision();assert.equal(vm.decisions[0].contentEvidenceId,9)
 assert.deepEqual(vm.selectedContent[1],finding)
 finding.record.report.digest='b'.repeat(64);assert.equal(vm.selectedContent[1].record.report.digest,'a'.repeat(64))
})

test('removing and readding a reference clears its old selected content and history', async()=>{
 const vm=component({get:async()=>({data:{items:[],nextCursor:null}})})
 vm.choose({id:3},'keep',null)
 await vm.loadContentHistory(vm.decisions[0],0)
 vm.selectedContent[3]={id:21};vm.decisions[0].contentEvidenceId=21
 vm.removeDecision(vm.decisions[0]);vm.choose({id:3},'keep',null)
 assert.equal(vm.decisions[0].contentEvidenceId,null)
 assert.equal(vm.selectedContent[3],undefined)
 assert.equal(vm.contentPages[3],undefined)
})

test('saved removal consequences compare recorded people without claiming access preservation',()=>{
 const vm=component({})
 const keep={appRef:1,action:'keep',observed:{owner:'bob',indexOwner:'bob',indexPath:'/bob/files/keep'}}
 const remove={appRef:2,action:'remove',keepRef:1,observed:{owner:'alice',indexOwner:'alice',indexPath:'/alice/files/copy'},sharing:{pages:[{page:{items:[{id:'7',type:0,recipient:'bob',recipientPath:'/bob/files/shared',pathStatus:'observed'},{id:'8',type:3,recipient:null}]}}]},groupMembership:{pages:[{page:{groupId:'team',members:[{uid:'carol',enabled:false}]}}]}}
 vm.record={members:[keep,remove]};const before=JSON.stringify(vm.record)
 const summary=vm.consequences(remove)
 assert.equal(summary.keeper.appRef,1)
 assert.deepEqual(summary.people.map(p=>p.uid),['alice','bob','carol'])
 assert.equal(summary.people.find(p=>p.uid==='alice').kept.length,0)
 assert.ok(summary.people.find(p=>p.uid==='bob').kept.some(p=>p.kind==='owner'))
 assert.equal(summary.people.find(p=>p.uid==='carol').source[0].enabled,false)
 assert.equal(summary.publicLinks,1);assert.equal(summary.complete,false)
 assert.equal(JSON.stringify(vm.record),before)
})

test('consequences preserve unknown coverage and do not substitute another kept file',()=>{
 const vm=component({});const remove={appRef:2,action:'remove',keepRef:99,observed:{owner:'alice',indexOwner:'recipient',indexPath:'/recipient/files/shared'}}
 vm.record={members:[{appRef:1,action:'keep',observed:{owner:'alice'}},remove]}
 const summary=vm.consequences(remove)
 assert.equal(summary.keeper,null);assert.equal(summary.complete,false)
 assert.equal(summary.people.find(p=>p.uid==='alice').source[0].path,null)
 assert.equal(summary.people.find(p=>p.uid==='recipient').source[0].path,'/recipient/files/shared')
 assert.ok(summary.people.every(p=>p.kept.length===0))
})

test('consequences use bound saved owner paths without confusing recipient paths',()=>{
 const vm=component({});const observed={owner:'alice',indexOwner:'bob',indexPath:'/bob/files/shared',nodeId:12}
 const member={appRef:2,action:'remove',observed,sharing:{pages:[{page:{observed:{...observed},ownerPath:'/alice/files/original',items:[]}}]}}
 vm.record={members:[member]}
 assert.equal(vm.consequences(member).people.find(p=>p.uid==='alice').source[0].path,'/alice/files/original')
 member.sharing.pages[0].page.observed.nodeId=13
 assert.equal(vm.consequences(member).people.find(p=>p.uid==='alice').source[0].path,null)
 member.groupMembership={pages:[{page:{members:[],sharePage:{observed:{...observed},ownerPath:'/alice/files/from-group'}}}]}
 assert.equal(vm.consequences(member).people.find(p=>p.uid==='alice').source[0].path,'/alice/files/from-group')
 member.sharing.pages[0].page.observed.nodeId=12
 assert.equal(vm.consequences(member).people.find(p=>p.uid==='alice').source[0].path,null)
})
