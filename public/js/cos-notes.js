(() => {
    'use strict';
    const init = () => {
        const panel = document.querySelector('[data-cos-notes]');
        if (!panel) return;

        const content = panel.querySelector('[data-notes-content]');
        const feedback = panel.querySelector('[data-notes-feedback]');
        let loaded = false;
        let busy = false;

        const message = (text, danger = false) => {
            feedback.textContent = text;
            feedback.classList.remove('d-none', 'alert-success', 'alert-danger');
            feedback.classList.add(danger ? 'alert-danger' : 'alert-success');
        };
        const load = async (url = panel.dataset.notesUrl) => {
            const target = new URL(url, window.location.href);
            target.searchParams.set('embedded', '1');
            const response = await fetch(target, {
                headers: { Accept: 'text/html' }, cache: 'no-store', redirect: 'error',
            });
            if (!response.ok) throw new Error('No se pudieron cargar las notas. Actualiza tu sesión o vuelve a intentarlo.');
            content.innerHTML = await response.text();
            loaded = true;
        };
        const refresh = async (url) => {
            if (busy) return;
            busy = true;
            panel.setAttribute('aria-busy', 'true');
            try {
                await load(url);
                feedback.classList.add('d-none');
            } catch (error) {
                message('No se pudieron cargar las notas. Comprueba tu conexión y sesión, y vuelve a intentarlo.', true);
            } finally {
                busy = false;
                panel.removeAttribute('aria-busy');
            }
        };
        document.addEventListener('shown.bs.tab', (event) => {
            if (event.target.id === 'client-notes-tab' && !loaded) refresh();
        });
        panel.addEventListener('click', (event) => {
            const retry = event.target.closest('[data-notes-retry]');
            const page = event.target.closest('[data-notes-pagination] a');
            if (!retry && !page) return;
            event.preventDefault();
            refresh(page?.href);
        });
        panel.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-note-form]');
            if (!form) return;
            event.preventDefault();
            if (busy || (form.hasAttribute('data-note-delete') && !window.confirm('¿Eliminar esta nota del representado?'))) return;

            busy = true;
            panel.setAttribute('aria-busy', 'true');
            const submit = form.querySelector('[type="submit"]');
            submit.disabled = true;
            let saved = false;
            try {
                const response = await fetch(form.action, {
                    method: 'POST', body: new FormData(form),
                    headers: { Accept: 'application/json' }, redirect: 'error',
                });
                if ([401, 419].includes(response.status)) throw new Error('Tu sesión venció. Inicia sesión y vuelve a cargar las notas.');
                const result = await response.json().catch(() => null);
                if (!result) throw new Error('Comprueba tu sesión y actualiza las notas antes de continuar.');
                if (!response.ok) throw new Error(result.errors?.note?.[0] || result.message || 'No se pudo guardar el cambio.');
                saved = true;
                await load();
                message(result.message);
            } catch (error) {
                if (saved) {
                    loaded = false;
                    content.replaceChildren();
                    const retry = document.createElement('button');
                    retry.type = 'button';
                    retry.className = 'btn btn-outline-primary';
                    retry.dataset.notesRetry = '';
                    retry.textContent = 'Actualizar notas';
                    content.append(retry);
                    message('El cambio se guardó. Actualiza las notas para ver el resultado.', true);
                } else {
                    message('No se confirmó el cambio. ' + error.message, true);
                }
            } finally {
                busy = false;
                submit.disabled = false;
                panel.removeAttribute('aria-busy');
            }
        });
        if (panel.classList.contains('active')) refresh();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
