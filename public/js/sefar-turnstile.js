(() => {
    const widgets = new Map();

    function containers(root = document) {
        const result = Array.from(root.querySelectorAll('[data-sefar-turnstile]'));
        if (root.matches?.('[data-sefar-turnstile]')) result.unshift(root);
        return result;
    }

    function renderWidgets(root = document) {
        if (!window.turnstile) return;
        containers(root).forEach(element => {
            if (widgets.has(element)) return;
            // Compact fits narrow phones and embedded forms without shrinking the challenge.
            const size = element.getBoundingClientRect().width < 300 ? 'compact' : 'flexible';
            const id = window.turnstile.render(element, {
                sitekey: element.dataset.sitekey,
                action: element.dataset.action,
                size,
                theme: 'auto',
            });
            widgets.set(element, id);
            element.dataset.rendered = 'true';
        });
    }

    function resetWidgets(root = document) {
        containers(root).forEach(element => {
            if (widgets.has(element)) window.turnstile?.reset(widgets.get(element));
        });
    }

    function removeWidgets(root = document) {
        containers(root).forEach(element => {
            if (!widgets.has(element)) return;
            window.turnstile?.remove(widgets.get(element));
            widgets.delete(element);
            delete element.dataset.rendered;
        });
    }

    window.SefarTurnstile = { render: renderWidgets, reset: resetWidgets, remove: removeWidgets };
    window.sefarTurnstileReady = () => renderWidgets();
    document.addEventListener('DOMContentLoaded', () => renderWidgets());
})();
