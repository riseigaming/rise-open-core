const demoForm = document.querySelector('[data-sportsbook-demo-form]');
if (demoForm) {
    const stake = demoForm.elements.stake_amount;
    const output = demoForm.querySelector('[data-demo-return]');
    const updateReturn = () => {
        const price = demoForm.querySelector('[name="fixture_selection"]:checked')?.dataset.demoPrice;
        if (!price || !stake.validity.valid || !stake.value) {
            output.textContent = '—';
            return;
        }
        const cents = Math.round(Number(stake.value) * 100);
        const hundredths = Math.round(Number(price) * 100);
        output.textContent = (Math.round(cents * hundredths / 100) / 100).toFixed(2) + ' ' + demoForm.elements.currency.value;
    };
    demoForm.addEventListener('input', updateReturn);
    updateReturn();
}
