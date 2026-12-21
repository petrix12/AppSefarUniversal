(() => {
    const mounted = new WeakSet();
    const normalize = value => String(value || '').trim().toLowerCase();

    function mount(scope = document) {
        const nodes = Array.from(scope.querySelectorAll('[data-registration-email]'));
        if (scope.matches?.('[data-registration-email]')) nodes.unshift(scope);
        nodes.forEach(root => {
            if (mounted.has(root)) return;
            const form = root.closest('form');
            const email = form?.querySelector('[name="email"]');
            if (!form || !email) return;
            mounted.add(root);
            const button = root.querySelector('[data-email-send]');
            const sendLabel = button.textContent;
            const message = root.querySelector('[data-email-message]');
            const autoSubmit = root.dataset.autoSubmit === 'true';
            const waiting = root.querySelector('[data-email-wait]');
            const countdown = root.querySelector('[data-email-countdown]');
            const state = { busy: false, readyEmail: '', pendingEmail: '', resume: false, submitter: null, timer: null, countdownTimer: null, expires: 0, delay: 3000 };
            const say = (text, status = 'pending') => { root.dataset.state = status; message.textContent = text; };
            const stop = () => { if (state.timer) clearTimeout(state.timer); state.timer = null; };
            const stopCountdown = () => {
                if (state.countdownTimer) clearTimeout(state.countdownTimer);
                state.countdownTimer = null;
                if (waiting) waiting.hidden = true;
            };
            function updateCountdown() {
                state.countdownTimer = null;
                if (!root.isConnected || !state.pendingEmail || normalize(email.value) !== state.pendingEmail) { stopCountdown(); return; }
                const seconds = Math.max(0, Math.ceil(state.expires - Date.now() / 1000));
                countdown.textContent = `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
                if (!seconds) { poll(); return; }
                state.countdownTimer = setTimeout(updateCountdown, 1000);
            }
            function startCountdown() {
                stopCountdown();
                if (!waiting || !countdown) return;
                waiting.hidden = false;
                updateCountdown();
            }
            function expired() {
                stop(); stopCountdown(); state.pendingEmail = '';
                say('El enlace ha vencido. Solicita uno nuevo.', 'error');
            }
            function ready(address, confirmed = true) {
                stop(); stopCountdown(); state.readyEmail = address; state.pendingEmail = '';
                say(autoSubmit ? 'Correo verificado. Entrando a la app…' : (confirmed ? 'Correo confirmado. Puedes continuar.' : 'Puedes continuar con tu registro.'), 'ready');
                if (!state.resume || normalize(email.value) !== address) return;
                const captcha = form.querySelector('[data-sefar-turnstile][data-action="register"], [data-sefar-turnstile][data-action="bank_checkout"]');
                if (captcha && !window.SefarTurnstile?.response(captcha)) {
                    say('Puedes continuar. Completa la verificación de seguridad del formulario.', 'ready');
                    if (autoSubmit) window.SefarTurnstile?.reset(captcha);
                    return;
                }
                state.resume = false;
                form.requestSubmit(state.submitter?.isConnected ? state.submitter : undefined);
            }
            async function poll() {
                stop();
                if (!root.isConnected || !state.pendingEmail || normalize(email.value) !== state.pendingEmail) return;
                try {
                    const response = await fetch(root.dataset.statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                    if (response.ok) {
                        const data = await response.json();
                        if (data.status === 'ready' && normalize(data.email) === state.pendingEmail) { ready(state.pendingEmail); return; }
                        if (data.status === 'expired') { expired(); return; }
                    }
                } catch (_) { /* A temporary connection failure does not discard the form. */ }
                if (Date.now() / 1000 >= state.expires) { expired(); return; }
                state.delay = Math.min(15000, Math.round(state.delay * 1.5));
                state.timer = setTimeout(poll, state.delay);
            }
            async function send(resend = false) {
                if (state.busy || !email.reportValidity()) return;
                const address = normalize(email.value);
                const captcha = root.querySelector('[data-sefar-turnstile]');
                const token = window.SefarTurnstile?.response(root) || '';
                if (captcha && !token) { say('Completa la verificación de seguridad para enviar el enlace.', 'error'); return; }
                state.busy = true; button.disabled = true;
                say('Comprobando tu correo…');
                const payload = { email: email.value, resend, 'cf-turnstile-response': token };
                ['name', 'nombres', 'apellidos', 'registration_website'].forEach(name => { const field = form.querySelector(`[name="${name}"]`); if (field) payload[name] = field.value; });
                try {
                    const response = await fetch(root.dataset.sendUrl, { method: 'POST', credentials: 'same-origin', headers: {
                        Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name="_token"]')?.value || '',
                    }, body: JSON.stringify(payload) });
                    const data = await response.json();
                    if (normalize(email.value) !== address) return;
                    if (!response.ok) {
                        const errors = Object.values(data.errors || {}).flat();
                        throw new Error(response.status === 429 ? 'Espera antes de solicitar otro enlace.' : errors[0] || data.message || 'No pudimos enviar el enlace. Intenta de nuevo.');
                    }
                    if (data.status === 'ready') ready(address, false);
                    else {
                        state.pendingEmail = address; state.expires = data.expires_at; state.delay = 3000;
                        say(autoSubmit
                            ? 'Enviamos el enlace de verificación. Si no lo encuentras, revisa la carpeta de spam.'
                            : 'Te enviamos un enlace de confirmación. Revisa tu correo y la carpeta de spam; al confirmarlo podrás continuar aquí.');
                        button.textContent = 'Reenviar enlace'; stop(); state.timer = setTimeout(poll, state.delay);
                        startCountdown();
                    }
                } catch (error) { say(error.message || 'No pudimos enviar el enlace. Intenta de nuevo.', 'error'); }
                finally { state.busy = false; button.disabled = false; window.SefarTurnstile?.reset(root); }
            }
            if (!autoSubmit) button.addEventListener('click', () => send(Boolean(state.pendingEmail)));
            form.addEventListener('submit', event => {
                if (state.readyEmail === normalize(email.value)) return;
                event.preventDefault(); event.stopImmediatePropagation();
                state.resume = true; state.submitter = event.submitter;
                if (state.pendingEmail === normalize(email.value)) {
                    if (autoSubmit) send(true); else poll();
                } else send();
            }, true);
            if (autoSubmit) form.addEventListener('sefar:captcha-verified', () => {
                if (state.resume && state.readyEmail === normalize(email.value)) ready(state.readyEmail);
            });
            email.addEventListener('input', () => { stop(); stopCountdown(); state.readyEmail = ''; state.pendingEmail = ''; state.resume = false; button.textContent = sendLabel; say(autoSubmit ? '' : 'Confirma esta dirección antes de completar el registro.'); });
            window.addEventListener('storage', event => { if (event.key === 'sefar.registration-email-confirmed' && state.pendingEmail) poll(); });
            window.addEventListener('focus', () => { if (state.pendingEmail) poll(); });
        });
    }
    window.SefarRegistrationEmail = { mount };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => mount()); else mount();
    new MutationObserver(changes => changes.forEach(change => change.addedNodes.forEach(node => { if (node.nodeType === 1) mount(node); })))
        .observe(document.documentElement, { childList: true, subtree: true });
})();
