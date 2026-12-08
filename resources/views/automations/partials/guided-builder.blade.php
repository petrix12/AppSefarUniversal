<section class="border rounded p-3 mb-3" id="guided-automation-builder">
    <h3 class="h5">Acciones guiadas</h3>
    <p class="text-muted">Crea tareas o avisos internos. El constructor no cambia el JSON guardado hasta que pulses “Usar estas acciones”.</p>
    <div class="automation-action-list" aria-live="polite"></div>
    <button type="button" class="btn btn-outline-primary btn-sm" data-action="add"><i class="fas fa-plus mr-1"></i>Añadir acción</button>
    <button type="button" class="btn btn-primary btn-sm ml-2" data-action="apply">Usar estas acciones</button>
    <div class="small text-muted mt-2" data-status role="status"></div>
</section>

<details class="form-group" @if($errors->has('actions_json')) open @endif>
    <summary class="font-weight-bold mb-2">Acciones avanzadas (JSON)</summary>
    <label for="actions-json">Configuración JSON de las acciones *</label>
    <textarea id="actions-json" name="actions_json" class="form-control font-monospace @error('actions_json') is-invalid @enderror" rows="14" required>{{ old('actions_json', $actionsJson) }}</textarea>
    @error('actions_json')<div class="invalid-feedback">{{ $message }}</div>@enderror
    <small class="form-text text-muted">Tipos disponibles: <code>create_task</code>, <code>notify_user</code>, <code>set_custom_field</code> y <code>move_workflow</code>. Usa <code>@{{client.name}}</code> en textos. Conserva aquí configuraciones complejas.</small>
</details>

<script>
    (() => {
        const builder = document.getElementById('guided-automation-builder');
        if (!builder) return;

        const list = builder.querySelector('.automation-action-list');
        const status = builder.querySelector('[data-status]');
        const addButton = builder.querySelector('[data-action="add"]');
        const actionsField = document.getElementById('actions-json');

        function field(label, name, type = 'text', placeholder = '') {
            const wrapper = document.createElement('div');
            wrapper.className = 'form-group';
            const caption = document.createElement('label');
            caption.textContent = label;
            const input = document.createElement(type === 'textarea' ? 'textarea' : 'input');
            input.dataset.field = name;
            input.className = 'form-control';
            input.placeholder = placeholder;
            if (type !== 'textarea') input.type = type;
            if (type === 'number') { input.min = '0'; input.max = '525600'; input.value = '0'; }
            wrapper.append(caption, input);
            return wrapper;
        }

        function recipientSelect() {
            const wrapper = document.createElement('div');
            wrapper.className = 'form-group col-md-4';
            const label = document.createElement('label');
            label.textContent = 'Destinatario';
            const select = document.createElement('select');
            select.dataset.field = 'recipient';
            select.className = 'form-control';
            [['owner', 'Responsable del representado'], ['client', 'Representado'], ['user', 'Usuario de la app (ID)']].forEach(([value, title]) => {
                const option = document.createElement('option'); option.value = value; option.textContent = title; select.append(option);
            });
            wrapper.append(label, select);
            return wrapper;
        }

        function addAction() {
            const card = document.createElement('div');
            card.className = 'card card-outline card-secondary';
            card.dataset.actionRow = '';
            const body = document.createElement('div'); body.className = 'card-body';
            const header = document.createElement('div'); header.className = 'd-flex justify-content-between align-items-center mb-2';
            const heading = document.createElement('strong'); heading.textContent = 'Acción';
            const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'btn btn-outline-danger btn-sm'; remove.textContent = 'Quitar';
            remove.addEventListener('click', () => card.remove());
            header.append(heading, remove);
            const row = document.createElement('div'); row.className = 'row';
            const typeWrap = document.createElement('div'); typeWrap.className = 'form-group col-md-4';
            const typeLabel = document.createElement('label'); typeLabel.textContent = 'Tipo';
            const type = document.createElement('select'); type.className = 'form-control'; type.dataset.field = 'type';
            [['create_task', 'Crear tarea'], ['notify_user', 'Enviar aviso interno']].forEach(([value, title]) => { const option = document.createElement('option'); option.value = value; option.textContent = title; type.append(option); });
            typeWrap.append(typeLabel, type);
            const delayWrap = document.createElement('div'); delayWrap.className = 'form-group col-md-4';
            const delayLabel = document.createElement('label'); delayLabel.textContent = 'Esperar (minutos)';
            const delay = document.createElement('input'); delay.type = 'number'; delay.min = '0'; delay.max = '525600'; delay.value = '0'; delay.dataset.field = 'delay_minutes'; delay.className = 'form-control';
            delayWrap.append(delayLabel, delay);
            row.append(typeWrap, delayWrap);
            const titleField = field('Título', 'title', 'text', 'Título de la tarea o del aviso'); titleField.className += ' col-md-6';
            const descriptionField = field('Descripción de la tarea', 'description', 'textarea', 'Detalles opcionales'); descriptionField.className += ' col-md-6';
            const bodyField = field('Mensaje del aviso', 'body', 'textarea', 'Mensaje para el destinatario'); bodyField.className += ' col-md-6';
            const recipient = recipientSelect();
            const userWrap = document.createElement('div'); userWrap.className = 'form-group col-md-4';
            const userLabel = document.createElement('label'); userLabel.textContent = 'ID de usuario de la app';
            const userId = document.createElement('input'); userId.type = 'number'; userId.min = '1'; userId.step = '1'; userId.dataset.field = 'user_id'; userId.className = 'form-control'; userId.placeholder = 'ID numérico';
            userWrap.append(userLabel, userId);
            function updateRecipient() {
                const isSpecificUser = recipient.querySelector('select').value === 'user';
                userWrap.hidden = !isSpecificUser;
                userId.required = isSpecificUser;
            }
            function renderFields() {
                [titleField, descriptionField, bodyField, recipient, userWrap].forEach((node) => node.remove());
                const isTask = type.value === 'create_task';
                row.append(titleField, isTask ? descriptionField : bodyField, recipient, userWrap);
                recipient.querySelector('select').dataset.field = isTask ? 'assignee' : 'recipient';
                updateRecipient();
            }
            type.addEventListener('change', renderFields);
            recipient.querySelector('select').addEventListener('change', updateRecipient);
            body.append(header, row); card.append(body); list.append(card); renderFields();
        }

        function serialize() {
            return Array.from(list.querySelectorAll('[data-action-row]')).map((card) => {
                const value = (key) => card.querySelector(`[data-field="${key}"]`)?.value ?? '';
                const type = value('type');
                const config = { title: value('title') };
                if (type === 'create_task') config.description = value('description');
                else config.body = value('body');
                const recipient = value(type === 'create_task' ? 'assignee' : 'recipient');
                config[type === 'create_task' ? 'assignee' : 'recipient'] = recipient;
                if (recipient === 'user' && value('user_id')) config.user_id = Number(value('user_id'));
                return { type, config, delay_minutes: Math.min(525600, Math.max(0, Number(value('delay_minutes')) || 0)) };
            });
        }

        addButton.addEventListener('click', addAction);
        builder.querySelector('[data-action="apply"]').addEventListener('click', () => {
            const actions = serialize();
            if (!actions.length) { status.textContent = 'Añade al menos una acción antes de aplicarlas.'; return; }
            actionsField.value = JSON.stringify(actions, null, 2);
            status.textContent = 'Acciones copiadas a la configuración JSON. Revisa y guarda la regla.';
            actionsField.dispatchEvent(new Event('input', { bubbles: true }));
        });
    })();
</script>
