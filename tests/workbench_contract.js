// Dependency-free JS interaction harness. Not a real browser or FreePBX GUI test.
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '..');
const fixture = name => fs.readFileSync(path.join(__dirname,'fixtures',name+'.json'),'utf8');
const element = (value='') => ({
    value, textContent:'', innerHTML:'', children:[], dataset:{}, files:[], handlers:{},
    addEventListener(name, callback) {
        const previous = this.handlers[name];
        this.handlers[name] = previous ? (...args) => { previous(...args); return callback(...args); } : callback;
    },
    appendChild(child) { this.children.push(child); this.textContent += child.textContent || ''; },
    focus() {}, select() { this.selected = true; },
});
const ids = Object.fromEntries(['orchestrator-reference','orchestrator-target','orchestrator-reference-file',
    'orchestrator-target-file','orchestrator-command','orchestrator-copy','orchestrator-copy-status',
    'orchestrator-file-status','orchestrator-download','orchestrator-export','orchestrator-local-capture-command','orchestrator-profile','orchestrator-capture-status','orchestrator-compare'].map(id=>[id,element()]));
ids['orchestrator-media-reference']=element();
const mediaFile=element();
const captureAction=element();
captureAction.value='capture_target';
const ref = ids['orchestrator-reference'];
const target = ids['orchestrator-target'];
ids['orchestrator-capture-status'].className='alert alert-info orchestrator-capture-status';
const refFile = ids['orchestrator-reference-file'];
const targetFile = ids['orchestrator-target-file'];
const localCopy = element();
localCopy.dataset.copy='orchestrator-local-capture-command';
ids['orchestrator-local-capture-command'].value='fwconsole orchestrator capture --profile=all';
ids['orchestrator-local-capture-command'].dataset.commandPrefix='fwconsole orchestrator capture --profile=';
ids['orchestrator-profile'].value='all';
refFile.dataset.target='orchestrator-reference'; targetFile.dataset.target='orchestrator-target';
mediaFile.dataset.target='orchestrator-media-reference'; mediaFile.dataset.kind='media envelope';
ids['orchestrator-command'].value='candidate command';
ids['orchestrator-copy'].dataset.copy='orchestrator-command';
ids['orchestrator-export'].value=fixture('reference');
let downloaded, blob;
ids['orchestrator-workbench'] = {
    querySelectorAll(selector) { if (selector.includes('input')) return [refFile,targetFile,mediaFile]; if (selector==='[data-copy]') return [ids['orchestrator-copy'],localCopy]; if (selector==='[data-download-command]') return []; if (selector==='.orchestrator-drop') return [ref,target,ids['orchestrator-media-reference']]; if (selector==='button[name="orchestrator_action"][value="capture_target"]') return [captureAction]; return []; }
};
const context = { document: {
    getElementById: id=>ids[id],
    querySelector: selector=>selector==='#orchestrator-profile'?ids['orchestrator-profile']:null,
    createElement: tag=>Object.assign(element(),{tagName:tag,click(){downloaded=this.download;}}),
    createTextNode: text=>Object.assign(element(),{textContent:text}),
}, navigator: {clipboard:{writeText: async()=>{throw new Error('no clipboard')}}},
    URL:{createObjectURL:(b)=>(blob=b,'blob:stub'),revokeObjectURL(){}},
    Blob, setTimeout: fn=>fn(),
};
vm.runInNewContext(fs.readFileSync(path.join(root,'assets/js/workbench.js'),'utf8'),context);
const file = text=>({size:Buffer.byteLength(text),text:async()=>text});
(async()=>{
    refFile.files=[file(fixture('reference'))];
    await refFile.handlers.change();
    assert.equal(ref.value,fixture('reference'));
    console.log('PASS: choose reference configuration capture');
    await target.handlers.drop({preventDefault(){},dataTransfer:{files:[file(fixture('target'))]}});
    assert.equal(target.value,fixture('target'));
    console.log('PASS: drop target configuration capture');
    assert.match(ids['orchestrator-capture-status'].textContent,/Both capture fields contain JSON/);
    assert.match(ids['orchestrator-capture-status'].textContent,/Continue to Compare/);
    console.log('PASS: loaded capture status guides toward Compare');
    target.value='not json';
    target.handlers.input();
    assert.match(ids['orchestrator-capture-status'].textContent,/Target capture is missing or malformed/);
    assert.doesNotMatch(ids['orchestrator-capture-status'].textContent,/Both capture fields/);
    target.value=fixture('target');
    target.handlers.input();
    refFile.files=[file('bad')];
    await refFile.handlers.change();
    assert.equal(ref.value,fixture('reference'));
    assert.match(ids['orchestrator-file-status'].textContent,/Invalid JSON/);
    console.log('PASS: malformed configuration capture leaves previous input intact');
    const mediaEnvelope={schema:1,configuration_capture:JSON.parse(fixture('recordings'))};
    mediaFile.files=[file(JSON.stringify(mediaEnvelope))];
    await mediaFile.handlers.change();
    await Promise.resolve();
    assert.equal(ids['orchestrator-media-reference'].value,JSON.stringify(mediaEnvelope));
    assert.equal(ref.value,fixture('reference'));
    assert.equal(ids['orchestrator-profile'].value,'all');
    console.log('PASS: media envelope import fills its media field without overwriting reference configuration');
    refFile.files=[{size:2097153,text:async()=>{throw new Error('must not read');}}];
    await refFile.handlers.change();
    assert.match(ids['orchestrator-file-status'].textContent,/2 MB/);
    console.log('PASS: oversized file rejected before read');
    await ids['orchestrator-copy'].handlers.click();
    assert.equal(ids['orchestrator-command'].selected,true);
    console.log('PASS: clipboard fallback selects command');
    await localCopy.handlers.click();
    assert.equal(ids['orchestrator-local-capture-command'].selected,true);
    assert.match(ids['orchestrator-copy-status'].textContent,/Command selected/);
    console.log('PASS: preferred local CLI capture command can be copied');
    assert.match(ids['orchestrator-local-capture-command'].value,/^fwconsole orchestrator capture --profile=all$/);
    console.log('PASS: alternative local CLI capture command is available in technical details');
    ids['orchestrator-profile'].value='extensions';
    ids['orchestrator-profile'].handlers.change();
    assert.equal(ids['orchestrator-local-capture-command'].value,'fwconsole orchestrator capture --profile=extensions');
    console.log('PASS: local capture command follows selected profile');
    assert.equal(captureAction.value,'capture_target');
    console.log('PASS: Capture local PBX is submitted as a named workbench action');
    ids['orchestrator-download'].handlers.click();
    assert.equal(downloaded,'demo-reference-all-orchestrator.json');
    assert.equal(await blob.text(),fixture('reference'));
    console.log('PASS: configuration capture export keeps exact content and source filename');
})().catch(e=>{console.error(e);process.exitCode=1});
