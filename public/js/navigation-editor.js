(function () {
    "use strict";
    const root = document.getElementById("navigation-editor");
    if (!root) return;
    const nodes = JSON.parse(
        document.getElementById("navigation-data").textContent,
    );
    const roles = JSON.parse(
        document.getElementById("navigation-roles").textContent,
    );
    const tree = document.getElementById("navigation-tree");
    const preview = document.getElementById("navigation-preview");
    const search = document.getElementById("navigation-search");
    const status = document.getElementById("navigation-message");
    const save = document.getElementById("navigation-save");
    const canHide = root.dataset.canHide === "true";
    let dragged = null,
        dirty = false,
        saving = false;
    const uncategorized = "group:uncategorized";
    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    }
    function children(parent) {
        return nodes
            .filter((n) => n.parent === parent)
            .sort(
                (a, b) => a.position - b.position || a.id.localeCompare(b.id),
            );
    }
    function descendant(id, parent) {
        const seen = new Set([id]);
        while (parent) {
            if (seen.has(parent)) return true;
            seen.add(parent);
            parent = nodes.find((n) => n.id === parent)?.parent;
        }
        return false;
    }
    function effectivelyHidden(node) {
        let current = node;
        const seen = new Set();
        while (current && !seen.has(current.id)) {
            if (current.hidden) return true;
            seen.add(current.id);
            current = nodes.find((n) => n.id === current.parent);
        }
        return false;
    }
    function changed() {
        dirty = true;
        status.textContent = "Tienes cambios sin guardar.";
        drawPreview();
    }
    function move(node, parent, position) {
        if (node.id === uncategorized && parent !== null) return;
        if (descendant(node.id, parent)) {
            status.textContent =
                "Una categoría no puede contenerse a sí misma.";
            return;
        }
        const old = children(node.parent).filter((n) => n !== node);
        old.forEach((n, i) => (n.position = i));
        node.parent = parent;
        const list = children(parent).filter((n) => n !== node);
        list.splice(Math.max(0, Math.min(position, list.length)), 0, node);
        list.forEach((n, i) => (n.position = i));
        changed();
        draw();
    }
    function makeButton(text, label, fn) {
        const b = element("button", text, "btn btn-sm btn-outline-secondary");
        b.type = "button";
        b.setAttribute("aria-label", label);
        b.onclick = fn;
        return b;
    }
    function matches(node, seen = new Set()) {
        if (seen.has(node.id)) return false;
        const term = search.value.toLocaleLowerCase().trim();
        return (
            !term ||
            (node.text + " " + (node.destination || ""))
                .toLocaleLowerCase()
                .includes(term) ||
            children(node.id).some((n) =>
                matches(n, new Set([...seen, node.id])),
            )
        );
    }
    function draw(parent = null, trail = new Set()) {
        const ul = element(
            "ul",
            undefined,
            "navigation-list" + (parent === null ? " root" : ""),
        );
        children(parent)
            .filter((n) => matches(n))
            .forEach((node) => {
                if (trail.has(node.id)) return;
                const li = element("li"),
                    row = element(
                        "div",
                        undefined,
                        "navigation-row" + (node.group ? " folder" : ""),
                    );
                row.draggable = true;
                row.append(element("span", "⠿", "navigation-grip"));
                const label = element("div", undefined, "navigation-label"),
                    input = element("input");
                input.value = node.text;
                input.maxLength = 90;
                input.required = true;
                input.readOnly = node.id === uncategorized;
                input.setAttribute("aria-label", "Nombre de " + node.text);
                input.oninput = () => {
                    node.text = input.value;
                    changed();
                };
                label.append(
                    input,
                    element(
                        "small",
                        (node.group ? "Categoría" : node.destination) +
                            (effectivelyHidden(node)
                                ? " · Oculto" +
                                  (node.hidden ? "" : " por categoría")
                                : ""),
                    ),
                );
                row.append(label);
                const visibility = element(
                        "details",
                        undefined,
                        "navigation-visibility",
                    ),
                    visibilitySummary = element("summary");
                const updateVisibilitySummary = () => {
                    const allowed = node.roles;
                    visibilitySummary.textContent =
                        "Visibilidad: " +
                        (allowed === null
                            ? "Todos los roles con permiso"
                            : allowed.length === 0
                              ? "Oculto para todos"
                              : roles
                                    .filter((role) => allowed.includes(role.id))
                                    .map((role) => role.name)
                                    .join(", ") || "Oculto para todos");
                };
                updateVisibilitySummary();
                visibility.append(visibilitySummary);
                const allRolesLabel = element(
                        "label",
                        undefined,
                        "small d-block",
                    ),
                    allRoles = element("input");
                allRoles.type = "checkbox";
                allRoles.checked = node.roles === null;
                allRolesLabel.append(
                    allRoles,
                    document.createTextNode(" Todos los roles con permiso"),
                );
                visibility.append(allRolesLabel);
                const selectedRoles = new Set(node.roles || []);
                roles.forEach((role) => {
                    const roleLabel = element(
                            "label",
                            undefined,
                            "small d-block",
                        ),
                        roleInput = element("input");
                    roleInput.type = "checkbox";
                    roleInput.value = role.id;
                    roleInput.checked = selectedRoles.has(role.id);
                    roleLabel.append(
                        roleInput,
                        document.createTextNode(" " + role.name),
                    );
                    visibility.append(roleLabel);
                    roleInput.onchange = () => {
                        if (roleInput.checked) selectedRoles.add(role.id);
                        else selectedRoles.delete(role.id);
                        allRoles.checked = false;
                        node.roles = [...selectedRoles];
                        updateVisibilitySummary();
                        changed();
                    };
                });
                allRoles.onchange = () => {
                    if (allRoles.checked) {
                        selectedRoles.clear();
                        visibility
                            .querySelectorAll("input")
                            .forEach((input) => {
                                if (input !== allRoles) input.checked = false;
                            });
                    }
                    node.roles = allRoles.checked ? null : [...selectedRoles];
                    updateVisibilitySummary();
                    changed();
                };
                if (canHide) {
                    const hideLabel = element("label", undefined, "small d-block"),
                        hideInput = element("input");
                    hideInput.type = "checkbox";
                    hideInput.checked = Boolean(node.hidden);
                    hideInput.setAttribute("aria-label", "Ocultar " + node.text);
                    hideLabel.append(
                        hideInput,
                        document.createTextNode(" Ocultar elemento y sus descendientes"),
                    );
                    hideInput.onchange = () => {
                        node.hidden = hideInput.checked;
                        changed();
                        draw();
                    };
                    visibility.append(hideLabel);
                }
                row.append(visibility);
                const select = element(
                    "select",
                    undefined,
                    "form-control form-control-sm",
                );
                select.setAttribute("aria-label", "Categoría de " + node.text);
                const choices = [
                    { id: "", text: "Nivel principal" },
                    ...nodes.filter(
                        (n) => n.group && !descendant(node.id, n.id),
                    ),
                ];
                choices.forEach((n) => {
                    const option = element("option", n.text);
                    option.value = n.id;
                    option.selected = (node.parent || "") === n.id;
                    select.append(option);
                });
                select.disabled = node.id === uncategorized;
                select.onchange = () =>
                    move(
                        node,
                        select.value || null,
                        children(select.value || null).length,
                    );
                row.append(select);
                const siblings = children(parent),
                    index = siblings.indexOf(node);
                const up = makeButton("↑", "Subir " + node.text, () =>
                        move(node, parent, index - 1),
                    ),
                    down = makeButton("↓", "Bajar " + node.text, () =>
                        move(node, parent, index + 1),
                    );
                up.disabled = index === 0;
                down.disabled = index === siblings.length - 1;
                row.append(up, down);
                row.ondragstart = (e) => {
                    if (
                        e.target.tagName === "INPUT" ||
                        e.target.tagName === "SELECT"
                    ) {
                        e.preventDefault();
                        return;
                    }
                    dragged = node.id;
                    e.dataTransfer.effectAllowed = "move";
                    e.dataTransfer.setData("text/plain", node.id);
                };
                row.ondragover = (e) => {
                    if (!dragged || dragged === node.id) return;
                    e.preventDefault();
                    row.classList.add("drag-over");
                };
                row.ondragleave = () => row.classList.remove("drag-over");
                row.ondragend = () => {
                    dragged = null;
                    row.classList.remove("drag-over");
                };
                row.ondrop = (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    row.classList.remove("drag-over");
                    const source = nodes.find((n) => n.id === dragged);
                    dragged = null;
                    if (source)
                        move(
                            source,
                            node.group ? node.id : node.parent,
                            node.group ? children(node.id).length : index,
                        );
                };
                li.append(row);
                if (node.group)
                    li.append(draw(node.id, new Set([...trail, node.id])));
                ul.append(li);
            });
        if (parent === null) tree.replaceChildren(ul);
        return ul;
    }
    function drawPreview() {
        const build = (parent = null, trail = new Set()) => {
            const ul = element("ul");
            children(parent).forEach((node) => {
                if (trail.has(node.id) || node.hidden) return;
                const li = element("li"),
                    text = element(
                        "span",
                        node.text,
                        node.group ? "folder-label" : "",
                    );
                li.append(text);
                if (node.group)
                    li.append(build(node.id, new Set([...trail, node.id])));
                ul.append(li);
            });
            return ul;
        };
        preview.replaceChildren(build());
    }
    search.addEventListener("input", () => draw());
    save.onclick = async () => {
        if (saving) return;
        const invalid = nodes.find(
            (n) => !n.text.trim() || /[<>\x00-\x1f]/.test(n.text),
        );
        if (invalid) {
            status.textContent =
                "Cada botón necesita un nombre de texto válido.";
            return;
        }
        saving = true;
        save.disabled = true;
        status.textContent = "Guardando…";
        const serialize = () => nodes.map(({ id, text, parent, position, roles, hidden }) => ({
                id,
                text,
                parent,
                position,
                roles,
                ...(canHide ? { hidden: Boolean(hidden) } : {}),
            }));
        const snapshot = JSON.stringify(serialize());
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]');
            if (!csrf) throw new Error('Falta el token de seguridad. Abre otra pestaña, inicia sesión y vuelve a intentarlo.');
            const form = new URLSearchParams({
                _method: 'PUT',
                revision: root.dataset.revision,
                items_json: snapshot,
            });
            const response = await fetch(root.dataset.save, {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrf.content,
                },
                body: form,
            });
            const content = await response.text();
            let result;
            try { result = content ? JSON.parse(content) : {}; }
            catch (_) {
                const messages = {
                    401: 'La sesión terminó. Inicia sesión en otra pestaña y vuelve a intentar.',
                    403: 'El servidor rechazó el guardado. Revisa permisos o la seguridad del alojamiento.',
                    413: 'El servidor rechazó el tamaño del menú. Solicita revisar el límite de la solicitud.',
                    419: 'La sesión o el token de seguridad venció. Inicia sesión en otra pestaña y vuelve a intentar.',
                };
                throw new Error(messages[response.status] || `El servidor no confirmó el guardado (HTTP ${response.status}). Conserva esta página y revisa la sesión o los registros del servidor.`);
            }
            if (response.status === 419 || response.status === 401)
                throw new Error('La sesión o el token de seguridad venció. Inicia sesión en otra pestaña y vuelve a intentar.');
            if (!response.ok)
                throw new Error(
                    Object.values(result.errors || {})
                        .flat()
                        .join(" ") ||
                        result.message ||
                        "No se pudo guardar.",
                );
            if (!Number.isInteger(result.revision)) throw new Error('El servidor no confirmó la revisión guardada. Comprueba el menú antes de reintentar.');
            root.dataset.revision = result.revision;
            dirty = JSON.stringify(serialize()) !== snapshot;
            status.textContent = dirty
                ? "Se guardó la organización anterior. Tienes cambios nuevos sin guardar."
                : "Menú guardado. Se aplicará al abrir la siguiente pantalla.";
        } catch (error) {
            status.textContent =
                error.message || "No se pudo guardar. Intenta de nuevo.";
        } finally {
            saving = false;
            save.disabled = false;
        }
    };
    window.addEventListener("beforeunload", (event) => {
        if (dirty) {
            event.preventDefault();
            event.returnValue = "";
        }
    });
    draw();
    drawPreview();
})();
