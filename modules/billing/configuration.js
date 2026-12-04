// Pricing is informational. An offer becomes selectable only after the current
// configuration receives a fresh answer from the Panel.
function initConfiguration(form, initial, discounts) {
    const slots = form.elements.slots;
    const months = form.elements.qty;
    const slotRange = form.querySelector('#slotRange');
    const slotValue = form.querySelector('#slotValue');
    const monthButtons = Array.from(form.querySelectorAll('#monthToggle button'));
    const radios = Array.from(form.querySelectorAll('[data-city]'));
    const checkout = form.elements.add_to_cart;
    const tier = form.elements.tier_key;
    let quote = initial;
    let generation = 0;
    let timer;

    function render() {
        const selected = radios.find(r => r.checked);
        const selectedOffer = selected ? Number(quote.locations[selected.dataset.city] || 0) : 0;
        const selectedPrice = selectedOffer ? quote.prices[selectedOffer] : null;
        if (selectedPrice && slotRange) {
            slotRange.max = String(selectedPrice.max_slots);
            form.querySelector('#slotMax').textContent = String(selectedPrice.max_slots);
            if (Number(slots.value) > selectedPrice.max_slots) slots.value = String(selectedPrice.max_slots);
            syncSlotRange();
        }
        let offer = null;
        for (const radio of radios) {
            const id = quote.locations[radio.dataset.city] || 0;
            radio.disabled = !id;
            radio.value = String(id);
            radio.parentElement.classList.toggle('location-unavailable', !id);
            // The label always says what the location can take: its max players, or why it cannot take an order.
            const label = radio.parentElement.querySelector('span');
            if (label) {
                const reason = (quote.location_reasons || {})[radio.dataset.city] || '';
                const price = id ? quote.prices[id] : null;
                label.hidden = false;
                label.textContent = id && price ? '\u2014 Max Players ' + Number(price.max_slots)
                    : '\u2014 Unavailable' + (reason ? ' (' + reason + ')' : '');
            }
            if (radio.checked) offer = quote.prices[id];
        }
        const monthly = offer ? offer.monthly : quote.preview;
        const extras = Array.from(form.querySelectorAll('.order-option-input:checked'))
            .reduce((total, input) => total + Number(input.dataset.price), 0);
        // Same rule as the server: the biggest discount tier the months reach, taken off the slot price only.
        let discount = 0;
        for (const tier of [3, 6, 12]) if (Number(months.value) >= tier) discount = Number(discounts[tier] || 0);
        form.querySelector('#totalPrice').textContent = monthly == null ? 'No price for this configuration.'
            : 'Estimated total: $' + (monthly * Number(months.value) * (100 - discount) / 100 + extras).toFixed(2);
        form.querySelector('#invoiceDuration').textContent = months.value + (Number(months.value) === 1 ? ' month' : ' months');
        tier.value = offer ? offer.tier : '';
        if (checkout) checkout.disabled = !offer;
        const domains = form.elements.sd_domain;
        if (domains) {
            for (const option of domains.options) {
                const node = Number(option.dataset.node);
                option.hidden = option.disabled = !!node && node !== (offer && offer.host);
            }
            if (domains.selectedOptions[0]?.disabled) {
                domains.selectedIndex = Array.from(domains.options).findIndex(option => !option.disabled);
                domains.dispatchEvent(new Event('change'));
            }
        }
    }

    function refresh() {
        const current = ++generation;
        clearTimeout(timer);
        if (checkout) checkout.disabled = true;
        timer = setTimeout(async () => {
            try {
                const params = new URLSearchParams({game: form.elements.home_cfg_id.value, slots: slots.value});
                const res = await fetch('api/configuration_quote.php?' + params, {cache: 'no-store'});
                if (!res.ok) throw Error();
                const next = await res.json();
                if (current !== generation) return;
                quote = next;
            } catch {
                if (current !== generation) return;
                quote = {locations: {}, prices: {}, preview: null};
            }
            render();
        }, 100);
    }

    radios.forEach(r => r.addEventListener('change', render));
    function syncSlotRange() { if (slotValue) slotValue.value = slots.value; }
    slotRange.addEventListener('input', () => { syncSlotRange(); refresh(); });
    monthButtons.forEach(button => button.addEventListener('click', () => {
        months.value = button.dataset.months;
        monthButtons.forEach(other => other.classList.toggle('active', other === button));
        refresh();
    }));
    syncSlotRange();
    form.querySelectorAll('.order-option-input').forEach(el => el.addEventListener('change', refresh));
    render();
}
