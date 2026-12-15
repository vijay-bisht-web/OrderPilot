const pincode = document.querySelector('[name="pincode"]');
const city = document.querySelector('[name="city"]');
const state = document.querySelector('[name="state"]');

// Once you type in a field yourself, stop auto-filling over it
[city, state].forEach(field => {
    field.addEventListener('input', () => field.dataset.manual = field.value ? '1' : '');
});

function fill(field, value) {
    if (!field.dataset.manual) {
        field.value = value;
    }
}

pincode.addEventListener('input', async () => {
    const pin = pincode.value.trim();

    // Clear the previous automatic values
    fill(city, '');
    fill(state, '');

    if (!/^[1-9][0-9]{5}$/.test(pin)) {
        return;
    }

    try {
        const response = await fetch('/customers/pincode?pin=' + pin, { credentials: 'same-origin' });
        const result = await response.json();

        // Ignore the reply if the pincode changed while we waited
        if (pin !== pincode.value.trim() || !result.ok) {
            return;
        }

        fill(city, result.city);
        fill(state, result.state);
    } catch (error) {
        console.log('Pincode lookup failed. Enter city and state manually.');
    }
});
