import fs from 'node:fs/promises';
import path from 'node:path';
import crypto from 'node:crypto';
import assert from 'node:assert/strict';
import {fileURLToPath} from 'node:url';
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const version='1.0.0-draft.3', fence=String.fromCharCode(96).repeat(3);
const read=name=>fs.readFile(path.join(root,name),'utf8');
const sha=x=>crypto.createHash('sha256').update(x).digest('hex');
let checks=0;
function check(ok,message){assert.ok(ok,message);checks++;}
function cmp(a,b){const x=Array.from(a,c=>c.codePointAt(0)),y=Array.from(b,c=>c.codePointAt(0));
  for(let i=0;i<Math.min(x.length,y.length);i++)if(x[i]!==y[i])return x[i]-y[i];return x.length-y.length;}
function canonical(x){
  if(x===null)return'null';
  if(typeof x==='string'){let r='"';for(const c of x){const n=c.codePointAt(0);
    assert.ok(n<0xd800||n>0xdfff,'Unpaired surrogate');
    r+=c==='"'?'\\"':c==='\\'?'\\\\':n<32?'\\u'+n.toString(16).padStart(4,'0'):c;}return r+'"';}
  if(typeof x==='number'){assert.ok(Number.isSafeInteger(x)&&x>=0);return String(x);}
  if(typeof x==='boolean')return String(x);
  if(Array.isArray(x))return'['+x.map(canonical).join(',')+']';
  return'{'+Object.keys(x).sort(cmp).map(k=>canonical(k)+':'+canonical(x[k])).join(',')+'}';
}
const uuid=/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const administrative=['federation.request','federation.confirm','federation.cancel'];
const caps=['supports_new_comments','supports_deletions','supports_edits','supports_vote_updates',
  'supports_images','supports_videos','supports_links','links_to_original_comment',
  'links_to_original_website','links_to_original_author_profile'];
const docs=['README.md','SPECIFICATION.md','CONFORMANCE.md','IMPLEMENTATION.md','EXTENSIONS.md','OEP.md','CHANGELOG.md'];
const texts={},examples=[];
for(const name of docs){
  const text=await read(name);texts[name]=text;check(text.includes(version),name+': version');
  check((text.match(new RegExp('^'+fence,'gm'))||[]).length%2===0,name+': fences');
  for(const m of text.matchAll(new RegExp(fence+' ?json\\s*\\n([\\s\\S]*?)\\n'+fence,'g'))){
    const obj=JSON.parse(m[1]);canonical(obj);examples.push({name,obj});checks++;
  }
  for(const m of text.matchAll(/\[[^\]]+\]\(([^)]+)\)/g)){
    if(/^(https?:|mailto:|#)/.test(m[1]))continue;
    check(!!await fs.stat(path.join(root,m[1].split('#')[0])).catch(()=>null),name+': link '+m[1]);
  }
}
const attribution={
  protocol_author:'Rafael Pastor',
  contact_email:'oncfprotocol@proton.me',
  copyright:'Copyright (c) 2026 Rafael Pastor',
  documentation_license:'CC BY 4.0',
  license_file:'LICENSE',
  license_url:'https://creativecommons.org/licenses/by/4.0/'
};
for(const name of docs){
  const text=texts[name],header=text.split('\n').slice(0,20).join('\n');
  check(header.includes('**Protocol author:** '+attribution.protocol_author),name+': author');
  check(header.includes('['+attribution.contact_email+'](mailto:'+attribution.contact_email+')'),name+': author contact');
  const licenseLine=header.split('\n').find(line=>line.startsWith('**Documentation license:**'));
  check(!!licenseLine&&licenseLine.includes(attribution.license_url)&&licenseLine.includes('[LICENSE](LICENSE)'),name+': license reference');
}
const licenseText=await read('LICENSE'),inventory=await read('REPOSITORY_CONTENTS.txt');
check(licenseText.startsWith('Creative Commons Attribution 4.0 International (CC BY 4.0)'), 'Established license identity');
check(licenseText.includes('Original protocol author: '+attribution.protocol_author)
  &&licenseText.includes('Contact: '+attribution.contact_email)&&licenseText.includes(attribution.copyright),'License attribution');
check(licenseText.includes(attribution.license_url+'legalcode.en'),'Official full license reference');
check(inventory.includes('Protocol author: '+attribution.protocol_author)
  &&inventory.includes('Contact: '+attribution.contact_email)&&inventory.includes(attribution.license_url),'Inventory attribution');
for(const name of ['TEST_VECTORS.json','FEDERATION_SCENARIOS.json']){
  const data=JSON.parse(await read(name));
  for(const [key,value]of Object.entries(attribution))check(data.documentation_attribution?.[key]===value,name+': attribution '+key);
}

function table(header){
  const lines=texts['SPECIFICATION.md'].split('\n'),at=lines.indexOf(header);
  check(at>=0,'Normative table exists: '+header);
  const rows=[];for(let i=at+2;i<lines.length&&lines[i].startsWith('|');i++)
    rows.push(lines[i].split('|').slice(1,-1).map(x=>x.trim()));
  return rows;
}
const stateRows=table('| request_state | HTTP | status | code | Final? |');
const states=new Map(stateRows.map(([name,http,status,code,final])=>[name,{http:Number(http),status,code,final:final==='yes'}]));
check(states.size===6,'Six defined request states');
const transitions=table('| From | Event | To | Event HTTP | Event code |').map(
  ([from,event,to,http,code])=>({from,event,to,http:Number(http),code}));
check(new Set(transitions.map(t=>t.from+':'+t.event)).size===transitions.length,'Unique state/event transitions');
for(const t of transitions)check(states.has(t.from)&&states.has(t.to),'Known transition states');
function validate(obj,label,http){
  if(obj.protocol_version)check(obj.protocol_version===version,label+': version');
  if(obj.operation){
    check(uuid.test(obj.operation_id),label+': operation UUID');
    if(administrative.includes(obj.operation)){
      check(typeof obj.requesting_domain==='string'&&typeof obj.target_domain==='string',label+': domains');
      check(!('sequence'in obj)&&!('comment_id'in obj)&&!('control_sequence'in obj)&&!('comment'in obj),label+': admin envelope');
      const allowed=['protocol_version','operation','operation_id','requesting_domain','target_domain'];
      if(obj.operation==='federation.request'){
        allowed.push('contact_emails');check(!('agreement_id'in obj)&&!('request_operation_id'in obj),label+': initial request');
      }else{
        allowed.push('request_operation_id');check(uuid.test(obj.request_operation_id),label+': referenced request');
        if(obj.operation==='federation.confirm'){allowed.push('agreement_id');check(uuid.test(obj.agreement_id),label+': agreement');}
      }
      check(Object.keys(obj).every(k=>allowed.includes(k)),label+': standard administrative fields');
    }else if(['federation.pause','federation.resume'].includes(obj.operation)){
      check(Number.isSafeInteger(obj.control_sequence)&&obj.control_sequence>0,label+': control order');
      check(!('sequence'in obj)&&!('comment_id'in obj),label+': control envelope');
    }else{
      check(['create','update','delete','skip'].includes(obj.operation),label+': comment operation');
      check(Number.isSafeInteger(obj.sequence)&&obj.sequence>0,label+': comment sequence');
      check(typeof obj.comment_id==='string',label+': explicit comment ID');
      if(['create','update'].includes(obj.operation))check(obj.comment?.id===obj.comment_id,label+': comment identity');
      else check(!('comment'in obj),label+': content-free delete/skip');
      if(obj.operation==='create'){
        check(obj.sequence===1,label+': create sequence');
        for(const k of ['id','original_domain','news_url','author_id','author_name','content','published_at','language'])
          check(typeof obj.comment[k]==='string',label+': required '+k);
      }
      if(obj.operation==='update'){
        check(['content','votes'].includes(obj.update_type),label+': update type');
        const allowed=obj.update_type==='content'?['id','content','language','comment_url','images','videos','links','updated_at']:['id','upvotes','downvotes'];
        check(Object.keys(obj.comment).every(k=>allowed.includes(k)),label+': mutable fields');
        if(obj.update_type==='content')check(!!obj.comment.updated_at,label+': updated_at');
      }
    }
  }
  if(obj.protocol==='ONCF'){
    check(typeof obj.supports_automatic_federation==='boolean',label+': workflow flag');
    if(obj.supports_automatic_federation)check(new URL(obj.endpoints.federation_requests).protocol==='https:',label+': request endpoint');
    check(obj.protocol_versions.includes(version),label+': discovery version');
  }
  if(obj.capabilities){
    check(caps.every(k=>typeof obj.capabilities[k]==='boolean'),label+': complete capabilities');
    check(obj.capabilities.supports_new_comments&&obj.capabilities.supports_deletions,label+': Core support');
    if(obj.protocol!=='ONCF'){
      check(typeof obj.authorized==='boolean'&&typeof obj.accepting_operations==='boolean',label+': health authorization');
      if(obj.authorized)check(uuid.test(obj.relationship_id)&&uuid.test(obj.agreement_id),label+': current health IDs');
      else{
        check(obj.relationship_id===null&&obj.agreement_id===null,label+': no authorization IDs');
        check(obj.federation_status==='paused'&&obj.accepting_operations===false,label+': unauthorized health permissions');
        check(caps.filter(k=>k.startsWith('links_to_')).every(k=>obj.capabilities[k]===false),label+': no effective link agreement');
      }
    }
  }
  if('contact_emails'in obj)check(Array.isArray(obj.contact_emails)&&obj.contact_emails.length<=5
    &&obj.contact_emails.every(x=>typeof x==='string'&&!/[\r\n]/.test(x)&&Array.from(x).length<=254),label+': contacts');
  if(obj.request_state){
    const state=states.get(obj.request_state);check(!!state,label+': known request state');
    const cancelCommand=obj.request_state==='cancelled'&&!!obj.request_operation_id;
    check(obj.code===state.code&&obj.status===(cancelCommand?'processed':state.status),label+': state outcome');
    if(http)check(http===state.http,label+': HTTP outcome');
    check(uuid.test(obj.operation_id)&&typeof obj.requesting_domain==='string'&&typeof obj.responding_domain==='string',label+': state identity');
    check(Number.isFinite(Date.parse(obj.expires_at)),label+': fixed deadline');
    if(['accepted','confirmed'].includes(obj.request_state)){
      check(uuid.test(obj.agreement_id)&&Number.isFinite(Date.parse(obj.approved_at)),label+': manual approval');
      check(Date.parse(obj.approved_at)<Date.parse(obj.expires_at),label+': approval before deadline');
    }
    if(state.final)check(Number.isFinite(Date.parse(obj.decided_at)),label+': terminal timestamp');
    if(obj.request_state==='confirmed'){
      check(obj.relationship_id===(obj.request_operation_id||obj.operation_id),label+': relationship binds original request');
      check(Date.parse(obj.decided_at)<Date.parse(obj.expires_at),label+': confirmation before deadline');
    }
    if(obj.request_state==='expired')check(Date.parse(obj.decided_at)>=Date.parse(obj.expires_at),label+': expiry boundary');
    check(!('decision'in obj),label+': no contradictory duplicate decision field');
  }
  if(http===202||['sequence_gap','federation_pending','federation_accepted'].includes(obj.code)||http===429){
    check(Number.isSafeInteger(obj.retry_after)&&obj.retry_after>=(http===429?1:60),label+': signed retry delay');
  }
  if(obj.results){
    check(obj.code==='batch_processed'&&obj.status==='processed',label+': batch envelope');
    obj.results.forEach((r,i)=>check(r.index===i&&Number.isInteger(r.http_status),label+': indexed result'));
  }
}
for(const {name,obj}of examples)validate(obj,name);
const vectors=JSON.parse(await read('TEST_VECTORS.json'));
check(vectors.test_only&&vectors.protocol_version===version,'Fixture metadata');
const exchanges=[{description:'comment create',request:vectors.request,response:vectors.response},...vectors.federation_exchanges];
const seen=new Set(),requestFingerprints=new Set();
for(const exchange of exchanges){
  const q=exchange.request,p=exchange.response,a=q.headers,b=p.headers;
  const body=JSON.parse(q.body_utf8),result=JSON.parse(p.body_utf8);
  validate(body,exchange.description+' request');validate(result,exchange.description+' response',p.http_status);
  check(body.protocol_version===version&&result.protocol_version===version,'Signed versions');
  if(body.requesting_domain)check(body.requesting_domain===a['ONCF-Domain'],'Signed requester identity');
  if(body.target_domain)check(body.target_domain===q.receiver_domain,'Signed target identity');
  if(result.responding_domain)check(result.responding_domain===b['ONCF-Domain']&&result.requesting_domain===a['ONCF-Domain'],'Signed responder and requester identity');
  if(body.operation_id)check(body.operation_id===result.operation_id,'Operation correlation');
  if(result.request_operation_id)check(result.request_operation_id===body.request_operation_id,'Referenced request correlation');
  if(body.operation==='federation.request')requestFingerprints.add(sha(canonical(body)));
  if(result.request_state)seen.add(result.request_state);
  const qc=['ONCF-SIGNATURE-V1',version,q.method,q.path,a['ONCF-Domain'],q.receiver_domain,
    a['ONCF-Key-Id'],a['ONCF-Timestamp'],a['ONCF-Nonce'],sha(q.body_utf8),a['ONCF-Request-Id']].join('\n');
  const pc=['ONCF-RESPONSE-V1',version,String(p.http_status),q.method,q.path,b['ONCF-Domain'],
    a['ONCF-Domain'],b['ONCF-Key-Id'],b['ONCF-Timestamp'],b['ONCF-Request-Id'],sha(p.body_utf8)].join('\n');
  check(qc===q.canonical_utf8&&pc===p.canonical_utf8,'Canonical signature ordering');
  check(uuid.test(a['ONCF-Request-Id'])&&a['ONCF-Request-Id']===b['ONCF-Request-Id'],'Fresh attempt correlation');
  check(Buffer.from(a['ONCF-Nonce'],'base64url').length>=16,'Nonce width');
  for(const fixture of [q,p]){
    const h=fixture.headers;check(sha(fixture.body_utf8)===h['ONCF-Content-Hash'],'Exact body hash');
    check(Buffer.from(fixture.canonical_utf8).toString('hex')===fixture.canonical_hex,'Canonical hex bytes');
    check(!fixture.canonical_utf8.endsWith('\n')&&fixture.canonical_utf8.split('\n').length===11,'Eleven LF-separated fields');
    const record=vectors.keys.find(k=>k.domain===h['ONCF-Domain']&&k.key_id===h['ONCF-Key-Id']);
    check(!!record&&Buffer.from(record.public_key,'base64url').length===32,'Fixture public key');
    const key=crypto.createPublicKey({format:'der',type:'spki',key:Buffer.concat([
      Buffer.from('302a300506032b6570032100','hex'),Buffer.from(record.public_key,'base64url')])});
    const sig=Buffer.from(h['ONCF-Signature'],'base64url');
    check(crypto.verify(null,Buffer.from(fixture.canonical_utf8),key,sig),'Ed25519 signature');
    for(const changed of [fixture.canonical_utf8+'!',fixture.canonical_utf8.replace(a['ONCF-Request-Id'],'550e8400-e29b-41d4-a716-446655449999'),
      fixture.canonical_utf8.replace(q.path,'/oncf/v1/tampered')])
      check(!crypto.verify(null,Buffer.from(changed),key,sig),'Tampered canonical input fails');
    const tamperedHash=sha(fixture.body_utf8+' ');
    check(!crypto.verify(null,Buffer.from(fixture.canonical_utf8.replace(h['ONCF-Content-Hash'],tamperedHash)),key,sig),'Rehashed altered body fails');
    if(fixture===p)check(!crypto.verify(null,Buffer.from(pc.replace('\n'+p.http_status+'\n','\n418\n')),key,sig),'HTTP status bound');
  }
  if(p.http_status===202||p.http_status===429)check(String(result.retry_after)===b['Retry-After'],'HTTP retry header matches signed JSON');
}
check(seen.size===6,'All six administrative request states covered');
check(requestFingerprints.size===1,'Original-request polls preserve operation identity');
for(const fixture of vectors.fingerprints)for(const body of fixture.bodies_utf8){
  const normalized=canonical(JSON.parse(body));
  check(normalized===fixture.canonical_utf8&&sha(normalized)===fixture.sha256,'Canonical fingerprint equivalence');
}
const blocks=[...texts['SPECIFICATION.md'].matchAll(new RegExp(fence+' ?text\\n([\\s\\S]*?)\\n'+fence,'g'))];
check(blocks.length===2,'Two canonical input examples');
for(const block of blocks)check(block[1].split('\n').length===11,'Canonical example field count');
const scenarios=JSON.parse(await read('FEDERATION_SCENARIOS.json'));
check(scenarios.protocol_version===version,'Scenario version');
for(const scenario of scenarios.cases){
  let state=scenarios.initial_state,grant=false,confirmedResult;
  const count=scenario.events.length;
  check(['states','codes','http','grants'].every(k=>scenario[k].length===count),'Complete scenario expectations');
  for(let i=0;i<count;i++){
    let event=scenario.events[i],http,code;
    if(event.endsWith('_at_deadline')){
      if(!states.get(state).final)state=transitions.find(t=>t.from===state&&t.event==='deadline').to;
      event=event.slice(0,-12);
    }
    if(event==='revoke_local'){grant=false;http=null;code='local_revocation';}
    else if(event==='retry_confirm'){
      check(!!confirmedResult,'Confirmation retry has a stored result');
      ({http,code}=confirmedResult);
    }else if(event==='poll'||event==='deadline'&&states.get(state).final){
      ({http,code}=states.get(state));
    }else if(states.get(state).final){http=409;code='federation_request_closed';}
    else{
      const transition=transitions.find(t=>t.from===state&&t.event===event);
      check(!!transition,'Defined scenario transition: '+state+'/'+event);
      ({http,code}=transition);state=transition.to;
      if(event==='confirm'&&state==='confirmed'){grant=true;confirmedResult={http,code};}
    }
    check(state===scenario.states[i]&&http===scenario.http[i]&&code===scenario.codes[i],
      scenario.name+': expected state/code at '+i);
    check(grant===scenario.grants[i],scenario.name+': authorization invariant at '+i);
  }
}
const manifest=JSON.parse(await read('versions/0.2.0/SHA256SUMS.json'));
for(const[name,hash]of Object.entries(manifest))check(
  sha(await fs.readFile(path.join(root,'versions/0.2.0',name)))===hash,'Historical file unchanged: '+name);
check(sha(await fs.readFile(path.join(root,'versions/0.2.0/SHA256SUMS.json'))) === "990deb03a8b844cc8bc6ea421c7493f223d4c8e546aad1bc6fa8121950650313",'Historical hash manifest unchanged');
console.log('Passed '+checks+' checks: '+docs.length+' documents, '+examples.length+' JSON examples, '
  +exchanges.length+' signed exchanges, '+scenarios.cases.length+' state/race scenarios, '
  +(Object.keys(manifest).length+1)+' archived files.');
console.log('Scope: documentation, cryptographic fixtures and reference transitions; no live federation server or independent interoperability is tested.');
