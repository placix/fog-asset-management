'use strict';
// Event/unit simulation using real FOG 1.7.1 submit blocker + processForm, not a browser/auth test.
const fs=require('fs'), vm=require('vm'), assert=require('assert');
const root=process.argv[2];if(!root)throw Error('Pass pinned FOG packages/web');
const core=fs.readFileSync(root+'/management/js/fog/fog.common.js','utf8');
const blocker=core.match(/function disableFormDefaults\(\) \{[\s\S]*?\n\}/)[0];
const processForm=core.match(/\$\.fn\.processForm = function\(cb, input\) \{[\s\S]*?\n\};/)[0];
const plugin=fs.readFileSync(__dirname+'/../assetmanagement/js/fog.fogassetmanagement.list.js','utf8');
const form={method:'post',action:'?node=fogassetmanagement&sub=list&view=mappings',fields:{_csrf:'synthetic-token',action:'saveModels',code:'QA'},store:{},valid:true};
const unrelated={unrelated:true,fields:{},store:{},valid:true};
const forms=[form,unrelated];let delegated=[],direct=new Map(),queue=[],fullPosts=0;
const document={documentElement:{contains:()=>true},querySelectorAll:()=>forms};
class Wrap {
 constructor(element=null,attrs=null){this.element=element;this.attrs=attrs;this.length=element||attrs?1:0;this[0]=element;}
 attr(name,value){if(value!==undefined)return this;if(this.element)return this.element[name];return undefined;}
 find(name){const w=new Wrap();if(this.element&&name==='[name=_assetFeedback]'&&this.element.fields._assetFeedback){w.length=1;w.removeName='_assetFeedback';w.owner=this.element;}return w;}
 remove(){if(this.removeName)delete this.owner.fields[this.removeName];return this;}
 data(name,value){if(!this.element)return undefined;if(value===undefined)return this.element.store[name];this.element.store[name]=value;return this;}
 off(name,selector){if(this.element===document)delegated=delegated.filter(e=>e.name!==name||e.selector!==selector);return this;}
 on(name,selector,handler){if(this.element===document)delegated.push({name,selector,handler});else if(this.element)direct.set(this.element,selector);return this;}
 appendTo(target){if(this.attrs?.name)target.element.fields[this.attrs.name]=this.attrs.value;return this;}
 setContainerDisable(value){this.element.disabled=value;return this;}
 validateForm(){return this.element.valid;}
 processForm(cb,input){return $.fn.processForm.call(this,cb,input);}
 triggerHandler(){return this;}toArray(){return [];}each(){return this;}filter(){return this;}first(){return this;}
 removeClass(){return this;}addClass(){return this;}removeAttr(){return this;}prop(){return this;}empty(){return this;}
 append(){return this;}prependTo(){return this;}text(){return this;}trigger(){return this;}replaceWith(){return this;}
}
function $(element,attrs){if(element instanceof Wrap)return element;if(element===document||forms.includes(element))return new Wrap(element);return new Wrap(null,typeof element==='string'&&element.startsWith('<')?attrs||{}:null);}
$.fn={};$.apiCall=(method,action,data,cb)=>queue.push({method,action,data,cb});
class FormData {constructor(element){this.fields={...element.fields};}}
const context=vm.createContext({jQuery:$,$,document,FormData,Map,HTMLFormElement:{prototype:{submit(){fullPosts++;}}}});
vm.runInContext(processForm,context);vm.runInContext(blocker,context);vm.runInContext('disableFormDefaults()',context);
function submit(element){const e={preventDefault(){this.defaultPrevented=true;}};if(direct.has(element))direct.get(element)(e);delegated.filter(d=>!element.unrelated).forEach(d=>d.handler.call(element,e));return e;}
assert(submit(form).defaultPrevented);assert.equal(queue.length,0,'native blocker alone cancels submission');
vm.runInContext(plugin,context);submit(form);submit(form);
assert.equal(queue.length,1,'native processForm submits exactly once while pending');
assert.equal(queue[0].data.fields._csrf,'synthetic-token');assert.equal(queue[0].data.fields._assetFeedback,'1');
assert.equal(queue[0].action,form.action,'existing POST/list route is retained');
queue.shift().cb({status:400},{error:'Review is required',errors:{form:'Review is required'}});
assert.equal(form.fields.code,'QA','server failure preserves entered values');assert.equal(fullPosts,0,'failure does not navigate');
vm.runInContext(plugin,context);vm.runInContext('disableFormDefaults()',context);submit(form);
assert.equal(queue.length,1,'AJAX script reinitialization does not duplicate handlers');queue.shift().cb(null,{msg:'Saved'});
form.valid=false;submit(form);assert.equal(queue.length,0,'native validation refusal sends no request');assert.equal(form.store.assetSubmitting,false);
submit(unrelated);assert.equal(queue.length,0,'unrelated forms retain native behavior');
$.fn.processForm=null;submit(form);assert.equal(fullPosts,1,'HTML fallback still submits if native form helper is unavailable');
assert.equal(form.fields._assetFeedback,undefined,'HTML fallback cannot navigate to a JSON-only response');
console.log('PASS: native blocker/processForm, pending dedupe, CSRF, same-page error, reinitialization and HTML fallback (event simulation).');
