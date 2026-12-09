const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const element = value => ({
    value, textContent: '', max: '', min: '', disabled: false, dataset: {}, events: {},
    addEventListener(name, fn) { this.events[name] = fn; }, dispatchEvent() {}
});
const radio = city => {
    const span = Object.assign(element(''), {hidden: false});
    return Object.assign(element('0'), {
        dataset: {city}, checked: false, span, parentElement: {
            classList: {toggle(name, disabled) { this.grey = disabled; }},
            querySelector() { return span; }
        }
    });
};
async function test() {
    const radios = [radio(6), radio(4)];
    const fields = {slots: element(16), qty: element(1), tier_key: element(''), home_cfg_id: element(10), add_to_cart: element('')};
    const price = element('');
    const slotRange = fields.slots;
    const slotValue = element('');
    const slotMax = element('');
    const total = element('');
    const duration = element('');
    const form = {elements: fields, querySelectorAll: s => s === '[data-city]' ? radios : [],
        querySelector: s => ({'#slotRange': slotRange, '#slotValue': slotValue, '#slotMax': slotMax,
            '#totalPrice': total, '#invoiceDuration': duration}[s] || element(''))};
    let next, tick;
    const vmContext = {URLSearchParams, clearTimeout() {}, setTimeout(cb) { tick = cb; },
        fetch: async () => ({ok: true, json: async () => next})};
    vm.runInNewContext(fs.readFileSync(path.join(root,'configuration.js'),'utf8'), vmContext);
    radios[1].checked = true;
    vmContext.initConfiguration(form, {locations: {6:0,4:109}, prices: {109:{monthly:32,tier:'',host:9,max_slots:24}}, preview:32});
    assert.equal(slotRange.max, '24');
    assert.equal(slotMax.textContent, '24');
    assert(radios[0].disabled && radios[0].parentElement.classList.grey);
    // every location says what it can take: the label is never hidden and states the max or that it is unavailable
    assert(!radios[1].span.hidden && /Max Players 24/.test(radios[1].span.textContent), 'available location shows Max Players 24');
    assert(!radios[0].span.hidden && /Unavailable/.test(radios[0].span.textContent), 'unavailable location says Unavailable');
    assert(!radios[1].disabled && !fields.add_to_cart.disabled);
    radios[0].checked = true;
    next = {locations:{6:109,4:109},prices:{109:{monthly:32,tier:'',host:9,max_slots:12}},preview:64};
    fields.slots.value = 32;
    fields.slots.events.input();
    await tick();
    assert.equal(slotRange.max, '12');
    assert.equal(fields.slots.value, '12');
    assert(/Max Players 12/.test(radios[0].span.textContent) && !radios[0].span.hidden, 'label follows the refreshed max');
    assert(radios[0].checked && !radios[0].disabled);
    radios[1].checked = true;
    radios[1].events.change();
    assert.equal(slotRange.max, '12');
    fields.slots.value = 10;
    fields.slots.events.input();
    assert(radios.some(r => r.checked && !r.disabled));
    fields.qty.value = 3;
    assert.match(total.textContent,/32\.00/);
    assert.match(fs.readFileSync(path.join(root,'order.php'),'utf8'), /Max Players/);
    assert.match(fs.readFileSync(path.join(root,'order.php'),'utf8'), /&mdash; Unavailable/);
    const card = fs.readFileSync(path.join(root,'serverlist.php'),'utf8');
    assert.match(card,/availableCfg === null.*Unavailable/);
    assert.match(card,/data-order-link/);
    console.log('Configuration view passed');
}
test().catch(e => { console.error(e); process.exitCode=1; });
