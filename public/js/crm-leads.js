(() => {
    function applyTimezone(timezone) {
        document.querySelectorAll('[data-activity-instant]').forEach((input) => {
            if (!input.dataset.activityInstant || input.dataset.edited) return;

            const date = new Date(input.dataset.activityInstant);
            if (!Number.isFinite(date.getTime())) return;

            const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
                timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
            }).formatToParts(date).map((part) => [part.type, part.value]));
            input.value = `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
        });

        const form = document.querySelector('[data-lead-filters]');
        if (!form || form.dataset.timezone === timezone) return;

        const url = new URL(window.location.href);
        if (url.searchParams.get('seguimiento') !== 'today') return;

        url.searchParams.set('timezone', timezone);
        url.searchParams.delete('page');
        window.location.replace(url);
    }

    document.addEventListener('sefar:meeting-timezone', (event) => applyTimezone(event.detail.timezone));
    document.addEventListener('input', (event) => {
        if (event.target.matches('[data-activity-instant]')) event.target.dataset.edited = 'true';
    });
    if (window.SefarMeetingTimezone) applyTimezone(window.SefarMeetingTimezone);
})();
