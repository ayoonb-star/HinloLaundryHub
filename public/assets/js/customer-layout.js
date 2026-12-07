document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.querySelector('.customer-nav-toggle');
    const panel = document.getElementById('customer-navigation');

    if (toggle && panel) {
        const closeMenu = () => {
            panel.classList.remove('is-open');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.setAttribute('aria-label', 'Open customer menu');
        };

        toggle.addEventListener('click', () => {
            const isOpen = panel.classList.toggle('is-open');
            toggle.setAttribute('aria-expanded', String(isOpen));
            toggle.setAttribute('aria-label', isOpen ? 'Close customer menu' : 'Open customer menu');
        });

        document.addEventListener('click', event => {
            if (!(event.target instanceof Node)) {
                return;
            }
            if (!panel.contains(event.target) && !toggle.contains(event.target)) {
                closeMenu();
            }
        });

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                closeMenu();
            }
        });

        window.addEventListener('resize', () => {
            if (window.matchMedia('(min-width: 1200px)').matches) {
                closeMenu();
            }
        });
    }

    const serviceSelect = document.getElementById('service_id');
    const measureLabel = document.getElementById('measure-label');
    const measureInput = document.getElementById('measure');
    const quoteService = document.getElementById('live-quote-service');
    const quoteCalculation = document.getElementById('live-quote-calculation');
    const quoteLineTotal = document.getElementById('live-quote-line-total');
    const quoteTotal = document.getElementById('live-quote-total');
    const quoteFragrance = document.getElementById('live-quote-fragrance');
    const fragranceSelect = document.getElementById('fragrance_id');

    if (serviceSelect && measureLabel && measureInput && quoteService && quoteCalculation && quoteLineTotal && quoteTotal) {
        const formatMoney = cents => {
            const whole = (cents / 100n).toString();
            const fraction = (cents % 100n).toString().padStart(2, '0');
            return `₱${whole}.${fraction}`;
        };

        const updateEstimate = () => {
            const selectedService = serviceSelect.options[serviceSelect.selectedIndex];
            const pricingMode = selectedService ? selectedService.dataset.pricingMode : '';
            const serviceName = selectedService ? selectedService.dataset.serviceName : '';
            const rate = selectedService ? selectedService.dataset.unitPrice : '';
            let unit = '';

            if (pricingMode === 'PerKilogram') {
                measureLabel.textContent = 'Estimated weight (kg)';
                measureInput.inputMode = 'decimal';
                unit = 'kg';
            } else if (pricingMode === 'PerPiece') {
                measureLabel.textContent = 'Estimated quantity (items)';
                measureInput.inputMode = 'numeric';
                unit = 'item';
            } else {
                measureLabel.textContent = 'Estimated weight or item quantity';
                measureInput.inputMode = 'decimal';
            }

            if (!serviceName || !rate || !unit) {
                quoteService.textContent = 'Choose a priced service to see its estimate.';
                quoteCalculation.textContent = 'Enter a valid weight or quantity.';
                quoteLineTotal.textContent = '—';
                quoteTotal.textContent = '—';
                if (quoteFragrance) {
                    quoteFragrance.textContent = '';
                }
                return;
            }

            quoteService.textContent = serviceName;
            if (quoteFragrance && fragranceSelect) {
                const fragrance = fragranceSelect.options[fragranceSelect.selectedIndex];
                quoteFragrance.textContent = fragrance && fragrance.value
                    ? `Fragrance: ${fragrance.textContent.trim()}`
                    : '';
            }

            const rateParts = /^([0-9]+)\.([0-9]{2})$/.exec(rate);
            const measure = measureInput.value.trim();
            if (!rateParts || measure === '') {
                quoteCalculation.textContent = `Enter an estimated ${unit === 'kg' ? 'weight' : 'whole item quantity'}.`;
                quoteLineTotal.textContent = '—';
                quoteTotal.textContent = '—';
                return;
            }

            const rateCents = BigInt(rateParts[1]) * 100n + BigInt(rateParts[2]);
            let measureUnits;
            let calculationLabel;
            if (pricingMode === 'PerKilogram') {
                const weightParts = /^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/.exec(measure);
                if (!weightParts) {
                    quoteCalculation.textContent = 'Enter a positive weight with up to two decimal places.';
                    quoteLineTotal.textContent = '—';
                    quoteTotal.textContent = '—';
                    return;
                }
                measureUnits = BigInt(weightParts[1]) * 100n + BigInt((weightParts[2] || '').padEnd(2, '0'));
                if (measureUnits === 0n) {
                    quoteCalculation.textContent = 'Estimated weight must be greater than zero.';
                    quoteLineTotal.textContent = '—';
                    quoteTotal.textContent = '—';
                    return;
                }
                calculationLabel = `${measure} kg × ${formatMoney(rateCents)} / kg`;
            } else {
                if (!/^[0-9]{1,10}$/.test(measure)) {
                    quoteCalculation.textContent = 'Enter a positive whole item quantity.';
                    quoteLineTotal.textContent = '—';
                    quoteTotal.textContent = '—';
                    return;
                }
                measureUnits = BigInt(measure);
                if (measureUnits === 0n || measureUnits > 4294967295n) {
                    quoteCalculation.textContent = 'Enter an item quantity supported by the booking form.';
                    quoteLineTotal.textContent = '—';
                    quoteTotal.textContent = '—';
                    return;
                }
                calculationLabel = `${measure} item(s) × ${formatMoney(rateCents)} / item`;
            }

            const totalCents = pricingMode === 'PerKilogram'
                ? (rateCents * measureUnits + 50n) / 100n
                : rateCents * measureUnits;
            if (totalCents === 0n || totalCents > 9999999999n) {
                quoteCalculation.textContent = 'The estimated total is outside the supported amount range.';
                quoteLineTotal.textContent = '—';
                quoteTotal.textContent = '—';
                return;
            }

            quoteCalculation.textContent = calculationLabel;
            quoteLineTotal.textContent = formatMoney(totalCents);
            quoteTotal.textContent = formatMoney(totalCents);
        };

        serviceSelect.addEventListener('change', updateEstimate);
        measureInput.addEventListener('input', updateEstimate);
        if (fragranceSelect) {
            fragranceSelect.addEventListener('change', updateEstimate);
        }
        updateEstimate();
    }

    const slotSelect = document.getElementById('slot_id');
    const pickupDateInput = document.getElementById('pickup_date');
    if (slotSelect && pickupDateInput) {
        const updatePickupDateMinimum = () => {
            const selectedSlot = slotSelect.options[slotSelect.selectedIndex];
            const dropoffDate = selectedSlot ? selectedSlot.dataset.slotDate : '';
            if (!dropoffDate) {
                pickupDateInput.removeAttribute('min');
                pickupDateInput.setCustomValidity('');
                return;
            }

            const parts = dropoffDate.split('-').map(Number);
            const minimum = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + 1));
            const minimumDate = [
                minimum.getUTCFullYear(),
                String(minimum.getUTCMonth() + 1).padStart(2, '0'),
                String(minimum.getUTCDate()).padStart(2, '0'),
            ].join('-');
            pickupDateInput.min = minimumDate;
            pickupDateInput.setCustomValidity(
                pickupDateInput.value && pickupDateInput.value <= dropoffDate
                    ? 'Preferred pick-up date must be after the selected drop-off date.'
                    : ''
            );
        };

        slotSelect.addEventListener('change', updatePickupDateMinimum);
        pickupDateInput.addEventListener('change', updatePickupDateMinimum);
        updatePickupDateMinimum();
    }
});
