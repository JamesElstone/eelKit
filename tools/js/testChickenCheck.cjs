// Run the existing chicken-check functions with a small DOM fixture; no browser or backend mutation.
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(process.argv[2] || path.resolve(__dirname, '../..'), 'web_root/js/index.js'), 'utf8');
const start = source.indexOf('    function clearChickenCheck(');
const end = source.indexOf("    document.addEventListener('submit'", start);
assert(start >= 0 && end > start, 'Existing chicken-check functions not found');
class Element {
  constructor(tag) { this.tag = tag; this.children = []; this.dataset = {}; this.events = {}; this.className = ''; this.isConnected = true; }
  append(...nodes) { for (const node of nodes) { node.parent = this; this.children.push(node); } }
  appendChild(node) { this.append(node); return node; }
  remove() { if (this.parent) this.parent.children = this.parent.children.filter(node => node !== this); this.isConnected = false; }
  setAttribute(name, value) { this[name] = value; }
  addEventListener(name, handler) { this.events[name] = handler; }
  focus() { this.focused = true; }
}
class Button extends Element { constructor() { super('button'); } }
class Form extends Element {
  constructor() { super('form'); this.submissions = 0; }
  requestSubmit(button) { if (context.passChickenCheck(button)) this.submissions++; }
}
const document = {
  body: new Element('body'),
  createElement: tag => tag === 'button' ? new Button() : new Element(tag),
  querySelectorAll(selector) { return this.body.children.filter(node => node.className.split(' ').includes(selector.slice(1))); },
};
const context = { document, HTMLButtonElement: Button, HTMLFormElement: Form };
vm.createContext(context);
vm.runInContext('let activeChickenCheckButton = null;\n' + source.slice(start, end), context);
const form = new Form();
const button = new Button();
button.form = form;
button.dataset = { chickenCheck: 'true', chickenTitle: 'Allow all cards?',
  chickenMessage: 'Set every card to Allowed for oidc:editor?',
  chickenConfirmText: 'Allow all', chickenButtonClass: 'button danger' };
button.textContent = 'Allow all';
assert.equal(context.passChickenCheck(button), false, 'First click must not submit');
assert.equal(form.submissions, 0);
let dialog = document.querySelectorAll('.chicken-check-window')[0];
assert.equal(dialog.children[0].textContent, 'Allow all cards?');
assert.equal(dialog.children[1].textContent, 'Set every card to Allowed for oidc:editor?');
let actions = dialog.children[2].children;
assert.equal(actions[0].textContent, 'Allow all');
assert.equal(actions[0].className, 'button danger');
actions[1].events.click();
assert.equal(form.submissions, 0, 'Cancel must not submit');
assert.equal(document.body.children.length, 0, 'Cancel must close the confirmation');
assert.equal(button.dataset.chickenArmed, undefined);
assert.equal(context.passChickenCheck(button), false, 'After cancellation a new confirmation is required');
dialog = document.querySelectorAll('.chicken-check-window')[0];
dialog.children[2].children[0].events.click();
assert.equal(form.submissions, 1, 'Confirmation must submit exactly once');
assert.equal(document.body.children.length, 0);
assert.equal(button.dataset.chickenArmed, undefined);
assert.equal(context.passChickenCheck(button), false, 'Confirmation state must not carry to later actions');
assert.equal(context.passChickenCheck(button), true, 'Existing second-press confirmation must still work');
assert.equal(document.body.children.length, 0);
console.log('PASS: existing chicken check blocks initial submit, cancels without submitting, confirms once and resets.');
