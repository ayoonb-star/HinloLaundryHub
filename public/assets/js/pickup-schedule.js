document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-pickup-schedule]').forEach(form => {
        const dateInput = form.querySelector('[data-pickup-date]');
        const windowSelect = form.querySelector('[data-pickup-window]');
        if (!(dateInput instanceof HTMLInputElement) || !(windowSelect instanceof HTMLSelectElement)) {
            return;
        }

        const dropoffSelectId = form.dataset.dropoffSelect || '';
        const dropoffSelect = dropoffSelectId ? document.getElementById(dropoffSelectId) : null;
        const fixedDropoffDate = form.dataset.dropoffDate || '';
        const fixedMorningDropoff = form.dataset.morningDropoff === 'true';

        const addOneDay = date => {
            const [year, month, day] = date.split('-').map(Number);
            const nextDay = new Date(Date.UTC(year, month - 1, day + 1));
            return [
                nextDay.getUTCFullYear(),
                String(nextDay.getUTCMonth() + 1).padStart(2, '0'),
                String(nextDay.getUTCDate()).padStart(2, '0'),
            ].join('-');
        };

        const schedule = () => {
            if (dropoffSelect instanceof HTMLSelectElement) {
                const selectedDropoff = dropoffSelect.options[dropoffSelect.selectedIndex];
                const date = selectedDropoff ? selectedDropoff.dataset.slotDate || '' : '';
                const startTime = selectedDropoff ? selectedDropoff.dataset.startTime || '' : '';
                return date && startTime
                    ? { date, isMorning: startTime < '13:00:00' }
                    : null;
            }

            return fixedDropoffDate
                ? { date: fixedDropoffDate, isMorning: fixedMorningDropoff }
                : null;
        };

        const update = () => {
            const selectedSchedule = schedule();
            if (!selectedSchedule) {
                dateInput.removeAttribute('min');
                dateInput.setCustomValidity('');
                windowSelect.setCustomValidity('');
                Array.from(windowSelect.options).forEach(option => {
                    option.disabled = false;
                });
                return;
            }

            const minimumDate = selectedSchedule.isMorning
                ? selectedSchedule.date
                : addOneDay(selectedSchedule.date);
            dateInput.min = minimumDate;
            dateInput.setCustomValidity(
                dateInput.value && dateInput.value < minimumDate
                    ? 'Choose a pick-up date allowed by the selected drop-off schedule.'
                    : ''
            );

            const sameDay = dateInput.value === selectedSchedule.date;
            Array.from(windowSelect.options).forEach(option => {
                const startTime = option.dataset.startTime || '';
                option.disabled = sameDay
                    && selectedSchedule.isMorning
                    && startTime !== ''
                    && startTime < '13:00:00';
            });

            const selectedWindow = windowSelect.options[windowSelect.selectedIndex];
            const invalidSameDayWindow = sameDay
                && selectedSchedule.isMorning
                && selectedWindow
                && selectedWindow.dataset.startTime
                && selectedWindow.dataset.startTime < '13:00:00';
            if (invalidSameDayWindow) {
                windowSelect.value = '';
            }
            windowSelect.setCustomValidity('');
        };

        if (dropoffSelect instanceof HTMLSelectElement) {
            dropoffSelect.addEventListener('change', update);
        }
        dateInput.addEventListener('input', update);
        dateInput.addEventListener('change', update);
        windowSelect.addEventListener('change', update);
        update();
    });
});
