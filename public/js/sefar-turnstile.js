(() => {
    function renderWidgets() {
        if (!window.turnstile) return;
        document.querySelectorAll('[data-sefar-turnstile]:not([data-rendered])').forEach(element => {
            // Compact fits narrow phones and embedded forms without shrinking the challenge.
            const size = element.getBoundingClientRect().width < 300 ? 'compact' : 'flexible';
            window.turnstile.render(element, {
                sitekey: element.dataset.sitekey,
                action: element.dataset.action,
                size,
                theme: 'auto',
            });
            element.dataset.rendered = 'true';
        });
    }
    window.sefarTurnstileReady = renderWidgets;
    document.addEventListener('DOMContentLoaded', renderWidgets);
})();
