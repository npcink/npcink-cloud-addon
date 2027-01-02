import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const source = readFileSync(new URL('../assets/native-description-search.js', import.meta.url), 'utf8');
const token = 'a'.repeat(32);
function view(status = 'publish', response = {token, degraded: false, fallback: false}, empty = false) {
	const node = () => ({style: {}, events: {}, setAttribute() {}, after(...els) {this.next = els;}, append(...els) {this.children = els;}, addEventListener(key, fn) {
		const old = this.events[key];
		this.events[key] = old ? event => { old(event); return fn(event); } : fn;
	}});
	const button = node(), form = node(), field = node(), window = node();
	Object.assign(form, {id:'posts-filter', elements:{namedItem: () => null}, querySelector: key => key === '#search-submit' ? button : null});
	Object.assign(field, {form, value:''});
	const document = {readyState:'complete',getElementById:id=>id==='posts-filter'?form:null,querySelector:key=>key.startsWith('#posts-filter')?(empty?null:field):node(),createElement:node};
	const location = {href:`https://example.test/edit.php?post_status=${status}&npcink_results=${token}&paged=2`,pathname:'/edit.php',assign(path){this.to = path;}};
	window.npcinkArticleSearch = {action:'find', busy:'Busy',blocked:'Blocked',waiting:'Slow',error:'Error'};
	const calls = [], timers = {};
	window.userSettings = {uid:1};
	window.sessionStorage = {getItem:()=>JSON.stringify({id:token,query:'网页上的小人',expires:Date.now()+60000}),setItem(){}};
	const fetch = async (_, req) => {calls.push(req.body);return {ok:true,status:response.status,json:async()=>({success:true,data:response})};};
	const submit = () => form.events.submit({submitter:button,preventDefault(){}});
	button.click = submit;
	runInNewContext(source,{URL, URLSearchParams, AbortController, FormData:URLSearchParams, document,location,window,fetch,setTimeout(fn,n){timers[n]=fn;},clearTimeout(){}});
	return {field,form,button,submit,location,calls,timers,window};
}
// Follow the actual tab-scoped snapshot across a page navigation.
for (const scenario of ['fresh','expired','mismatch','blocked','stale','fallback','degraded','missing','fresh-limited','changed','other-user']) {
	const first = view('publish', {token, degraded:scenario === 'degraded', fallback:scenario === 'fallback'});
	const storage = new Map();
	first.window.sessionStorage.setItem = (key, value) => storage.set(key, value);
	first.field.value = 'AI生成封面';
	const start = Date.now();
	await first.submit();
	assert.equal(first.calls.length, 1);
	const [key, raw] = [...storage][0];
	const saved = JSON.parse(raw);
	if (scenario === 'fallback' || scenario === 'degraded') assert.equal(saved.reuseUntil, 0);
	else assert.ok(saved.reuseUntil >= start + 30000 && saved.reuseUntil <= Date.now() + 30000);
	if (scenario === 'expired') saved.reuseUntil = Date.now() - 1;
	if (scenario === 'missing') delete saved.reuseUntil;
	if (scenario === 'mismatch') saved.id = 'b'.repeat(32);
	const flags = scenario === 'fresh-limited' ? '&npcink_limited=1' : '';
	const {window, field, submit, calls, location} = view('publish' + flags);
	window.npcinkArticleSearch.stale = scenario === 'stale';
	if (scenario === 'other-user') window.userSettings.uid = 2;
	window.sessionStorage.getItem = id => {
		if (scenario === 'blocked') throw new Error();
		return key === id ? JSON.stringify(saved) : null;
	};
	let writes = 0;
	window.sessionStorage.setItem = () => writes++;
	field.value = scenario === 'changed' ? '不同描述' : saved.query;
	await submit();
	assert.equal(calls.length, scenario.startsWith('fresh') ? 0 : 1, scenario);
	assert.equal(writes, calls.length, 'reuse must not extend the deadline');
	assert.ok(location.to.includes(token) && !location.to.includes('paged') && !location.to.includes(encodeURIComponent(field.value)));
	if (scenario === 'fresh-limited') assert.ok(location.to.includes('npcink_limited=1'));
}
for (const status of ['draft','pending','private','future','trash']) assert.equal(view(status).button.next,undefined);
for (const status of ['','all','publish']) {
	const {form,field,submit,button,location,calls,timers} = view(status);
	assert.equal(field.value,'网页上的小人');
	const formData = new URLSearchParams();
	await form.events.submit({submitter:{id:'post-query-submit'}});
	form.events.formdata({formData});
	assert.deepEqual(Object.fromEntries(formData),{npcink_results:token,orderby:'post__in'});
	field.value = 'AI生成封面';
	field.events.keydown({key:'Enter',isComposing:true});
	assert.equal(calls.length,0);
	field.events.keydown({key:'Enter',preventDefault(){}});
	assert.equal(button.disabled,true);
	assert.equal(button.value,'Busy');
	timers[5000]();
	assert.equal(button.next[1].children[1].textContent,'Slow');
	await submit(); await new Promise(resolve => setImmediate(resolve));
	assert.equal(calls.length,1);
	assert.equal(calls[0].get('hybrid'),'1');
	assert.ok(location.to.includes(token) && !location.to.includes('paged') && !location.to.includes('生成'));
}
{
	const {button,field,calls,submit,location,timers} = view();
	field.value='example';
	const local = button.next[0].children[0];
	local.checked=true;await submit();assert.equal(calls.length,0);
	local.checked=false;const promise=submit();timers[5000]();button.next[1].children[3].events.click();await promise;
	assert.equal(location.to,undefined);assert.equal(button.disabled,false);
}
for (const [response,msg] of [[{status:422},'Blocked'],[{token:'bad',degraded:false,fallback:false},'Error']]) {
	const {button,field,submit,location}=view('publish',response);field.value='test';await submit();
	assert.equal(location.to,undefined);assert.equal(button.next[1].children[1].textContent,msg);
}
{
	const {form, calls} = view();
	let stopped = 0;
	for (const href of ['/edit.php?paged=2', `/edit.php?npcink_results=${token}&paged=2`]) {
		form.events.click({target: {closest: () => ({href})}, stopPropagation() { stopped++; }});
	}
	assert.equal(stopped, 1);
	assert.equal(calls.length, 0);
	assert.equal(view('publish&s=test').button.next[0].children[0].checked, true);
}

for (const value of ['', 'unsent text']) {
	const {form, field, location, calls} = view();
	field.value = value;
	let prevented = false;
	form.events.keydown({key: 'Enter', target: {id: 'current-page-selector', value: '3'}, preventDefault() {prevented = true;}, stopPropagation() {}});
	assert.ok(prevented && location.to.includes('paged=3') && location.to.includes(token));
	assert.equal(calls.length, 0);
}
{
	const {form} = view('publish', undefined, true);
	form.events.submit({submitter: {id: 'post-query-submit'}});
	const formData = new URLSearchParams('s=unsent');
	form.events.formdata({formData});
	assert.deepEqual(Object.fromEntries(formData), {npcink_results: token, orderby: 'post__in'});
	assert.equal(view('all&show_sticky=1').button.next, undefined);
}

// WordPress can mount the media search and grid after load.
{
	let field, button, observe, disconnected = 0, created = 0, result = [2,3], sent = 0, offline = false;
	const timers = {}, props = {get(){return 'date';}, unset(k){delete this[k];},set(data){Object.assign(this,data);}};
	const window = {npcinkMediaSearch:{defaultDescription:'0',notice:'May charge',action:'findMedia',working:'Working',failed:'Failed',keywords:'Keywords',label:'Search',waiting:'Slow',error:'Error'}};
	const node = () => ({events:{},style:{},setAttribute(){},append(...items){this.children=items;},
		addEventListener(name,fn){this.events[name]=fn;},after(...items){this.next=items;},
		click(){return this.events.click({preventDefault(){}});}});
	const filter = node();
	const document = {readyState:'complete',body:{},querySelector:k=>k==='#media-attachment-filters'?filter:null,
		getElementById:id=>id==='media-search-input'?field:button,
		createElement:()=>{created++;return node();}};
	class MutationObserver {
		constructor(fn){observe=fn;}
		observe(target){assert.equal(target,document.body);}
		disconnect(){disconnected++;}
	}
	const fetch = async (_, {body}) => {
		const local = body.get('action') === 'query-attachments';
		if (window.npcinkMediaSearch.managed) { assert.equal(local,false); assert.equal(body.get('managed'),'1'); }
		if (!local) sent++;
		if (local && offline === 'hang') return new Promise(()=>{});
		if (local && offline) throw Error('offline');
		return {ok:true,json:async()=>({success:true,data:local ? [{id:1},{id:2}] : result})};
	};
	const context = {window,document,MutationObserver,URL,URLSearchParams,AbortController,fetch,location:{href:'https://example.test/upload.php'},
		setTimeout(fn,t){timers[t]=fn;return t;},clearTimeout(t){delete timers[t];}};
	runInNewContext(source,context);
	field={...node(),focus(){},value:'',parentElement:{classList:{add(){}}},closest:()=>null,after(el){button=el;}};
	observe();assert.equal(created,0);
	window.wp={media:{frames:{browse:{browserView:{toolbar:{get:()=>({search:{}})}},state:()=>({get:()=>({props})})}}}};
	observe();assert.equal(button.id,'findMedia');assert.equal(disconnected,1);assert.equal(timers[15000],undefined);
	const total=created;runInNewContext(source,context);assert.equal(created,total);
	const [box,note]=button.next;
	const type = value => {field.value=value;field.events.input({stopImmediatePropagation(){}});};
	type('camel');assert.equal(timers[400],undefined);assert.equal(sent,0);
	assert.equal(box.children[0].checked,false);assert.equal(button.hidden,true);
	await button.click();assert.equal(sent,0);
	assert.equal(note.hidden,true);
	box.children[0].checked=true;type('camel');
	assert.equal(note.hidden,false);assert.equal(note.children[1].textContent,'May charge');assert.equal(sent,0);
	field.events.keydown({key:'Enter',isComposing:true});assert.equal(sent,0);
	const first=button.click();timers[5000]();assert.equal(note.children[1].textContent,'Slow');
	await button.click();await first;await button.click();assert.equal(sent,1);
	assert.deepEqual([...props.include],[2,1,3]);
	type('cancel');const pending=button.click();note.children[3].click();await pending;
	assert.equal(button.disabled,false);assert.equal(props.include,undefined);assert.equal(field.value,'');
	type('');assert.equal(props.include,undefined);assert.equal(props.orderby,'date');
	result=[-1];type('bad');await button.click();assert.equal(note.children[1].textContent,'Error');
	box.children[0].checked=false;field.dispatchEvent=()=>{};context.Event=class{};
	await button.click();assert.equal(sent,3);
	box.children[0].checked=true;
	for (const mime of ['audio','video','application/pdf']) {
		filter.value=mime;filter.events.change();type('song');await button.click();assert.equal(sent,3);
	}
	filter.value='all';filter.events.change();result=[];offline=true;type('retry');
	await button.click();assert.equal(note.children[1].textContent,'Keywords · Failed');assert.equal(sent,4);assert.equal(props.include,undefined);
	offline=false;await button.click();assert.equal(sent,4);assert.deepEqual([...props.include],[1,2]);
	offline='hang';type('timeout');button.click();await new Promise(resolve=>setImmediate(resolve));
	timers[25000]();assert.equal(note.children[1].textContent,'Keywords · Failed');
	offline=false;await button.click();assert.equal(sent,5);
	window.npcinkMediaSearch.managed=true;result=[7];type('managed');await button.click();
	assert.equal(sent,6);assert.deepEqual([...props.include],[7]);
	field=button=null;runInNewContext(source,context);timers[15000]();assert.equal(disconnected,2);
}

// Switching the list from image results to another type must drop include IDs.
{
	const filter = {value:'post_mime_type:image',addEventListener(key,fn){this[key]=fn;}};
	const handlers=[];
	const form={id:'posts-filter',addEventListener:(type,fn)=>handlers.push([type,fn])};
	const field={value:'',form};
	const document={readyState:'complete',getElementById:id=>id==='media-search-input'?field:null,
		querySelector:key=>key==='#attachment-filter'?filter:null,querySelectorAll:()=>[]};
	let notice;
	form.querySelector=key=>key==='#search-submit'?{after(box,note){notice=note;}}:null;
	field.parentElement={classList:{add(){}}};field.addEventListener=(key,fn)=>{field[key]=fn;};
	document.createElement=()=>({style:{},setAttribute(){},addEventListener(){},append(){}});
	runInNewContext(source,{document,URL,location:{href:'https://example.test/upload.php?mode=list&npcink_matches=11,12'},
		window:{userSettings:{uid:'1'},sessionStorage:{getItem:()=>JSON.stringify({id:'11,12',query:'camel',expires:Date.now()+10000})},addEventListener(){},npcinkMediaSearch:{defaultDescription:'0',action:'media',working:'Busy',notice:'May charge'}}});
	const submit=()=>handlers.filter(([type])=>type==='submit').forEach(([,fn])=>fn({submitter:{id:'post-query-submit'}}));
	assert.equal(field.value,'camel');assert.equal(field.name,'');
	assert.equal(notice.hidden,false);
	filter.value='post_mime_type:audio';filter.change();assert.equal(notice.hidden,true);
	const serialize=()=>new URLSearchParams(field.name ? [[field.name,field.value]] : []);
	assert.equal(serialize().get('s'),'');
	for (const ch of 'camelot') { field.value+=ch;field.input({}); }
	assert.equal(serialize().get('s'),'camelot');
	submit();assert.equal(handlers.some(([type])=>type==='formdata'),false);
	filter.value='post_mime_type:image';filter.change();field.value='camel';submit();assert.equal(handlers.some(([type])=>type==='formdata'),true);
}

// A slow image must not hold list results hostage. Don't enable the grid early,
// overwrite a new keyword, or submit anything while restoring a description.
for (const kind of ['post','media','typed','grid','ordinary']) {
	const events = {}, ready = [], field = {value:'',addEventListener(){},parentElement:{classList:{add(){}}}};
	const node = () => ({style:{},setAttribute(){},addEventListener(){},append(){},after(){}});
	const form = {id:'posts-filter',elements:{namedItem:()=>null},addEventListener(){},querySelector:k=>k==='#search-submit'?node():null};
	field.form = form;
	const article = kind === 'post';
	const id = article ? token : '11,12';
	const document = {readyState:'loading',createElement:node,addEventListener:(k,fn)=>{events[k]=fn;},
		getElementById:k=>k==='posts-filter' && kind!=='grid'?form:k==='media-search-input'?field:null,
		querySelector:k=>k.startsWith('#posts-filter')?field:null};
	const window = {userSettings:{uid:1},sessionStorage:{getItem:()=>JSON.stringify({id,query:'camel',expires:Date.now()+10000})},
		jQuery:fn=>ready.push(fn),addEventListener:(k,fn)=>{events[k]=fn;}};
	window[article?'npcinkArticleSearch':'npcinkMediaSearch']={action:'find',defaultDescription:'0'};
	const href = 'https://example.test/' + (article ? 'edit.php?npcink_results='+id : kind==='ordinary'?'upload.php?mode=list':'upload.php?npcink_matches='+id);
	runInNewContext(source,{document,window,URL,location:{href}});
	if (kind==='grid'||kind==='ordinary') { assert.equal(typeof events.load,'function');assert.equal(events.DOMContentLoaded,undefined);continue; }
	assert.equal(events.load,undefined);
	events.DOMContentLoaded();
	assert.equal(field.value,'');assert.equal(ready.length,1);
	if (kind==='typed') field.value='new';
	ready[0]();
	assert.equal(field.value,kind==='typed'?'new':'camel');
	assert.equal(field.name,kind==='typed'?'s':'');
}
