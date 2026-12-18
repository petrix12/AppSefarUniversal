(function () {
    "use strict";
    const C = window.SefarFlow,
        form = document.getElementById("flow-form");
    if (!form || !C) return;
    const catalog = JSON.parse(
            document.getElementById("flow-catalog").textContent,
        ),
        get = (n) => form.elements.namedItem(n),
        panel = document.getElementById("flow-panel"),
        world = document.getElementById("flow-world");
    let state = {},
        selected = "trigger",
        zoom = 1,
        parseErrors = [];
    const el = (tag, text, cls) => {
        const n = document.createElement(tag);
        if (text !== undefined) n.textContent = text;
        if (cls) n.className = cls;
        return n;
    };
    function load() {
        parseErrors = [];
        for (const [key, name] of Object.entries({
            config: "trigger_config_json",
            conditions: "conditions_json",
            actions: "actions_json",
        })) {
            const p = C.parse(get(name).value);
            state[key] = p.value;
            if (p.error) parseErrors.push(p.error);
        }
        if (!Array.isArray(state.actions)) {
            parseErrors.push("Las acciones deben ser una lista.");
            state.actions = [];
        }
        render();
    }
    function sync() {
        get("trigger_config_json").value = JSON.stringify(
            state.config,
            null,
            2,
        );
        get("conditions_json").value = JSON.stringify(
            state.conditions,
            null,
            2,
        );
        get("actions_json").value = JSON.stringify(state.actions, null, 2);
        render();
    }
    function button(text, fn, cls) {
        const b = el("button", text, cls);
        b.type = "button";
        b.addEventListener("click", fn);
        return b;
    }
    function field(label, value, change, type = "text") {
        const l = el("label", label),
            input = el(type === "textarea" ? "textarea" : "input");
        if (type !== "textarea") input.type = type;
        input.value = value ?? "";
        input.addEventListener("change", () => change(input.value));
        l.append(input);
        panel.append(l);
        return input;
    }
    function select(label, value, options, change) {
        const l = el("label", label),
            s = el("select");
        const entries = options.map((x) =>
            Array.isArray(x) ? x : [x.id ?? x.key, x.name ?? x.label],
        );
        if (
            value !== null &&
            value !== undefined &&
            value !== "" &&
            !entries.some(([v]) => String(v) === String(value))
        )
            entries.unshift([value, "Selección guardada"]);
        for (const [v, t] of entries) {
            const o = el("option", t);
            o.value = v;
            o.selected = String(v) === String(value ?? "");
            s.append(o);
        }
        s.addEventListener("change", () => change(s.value));
        l.append(s);
        panel.append(l);
        return s;
    }
    function check(label, value, change) {
        const l = el("label"),
            i = el("input");
        i.type = "checkbox";
        i.checked = !!value;
        i.addEventListener("change", () => change(i.checked));
        l.append(i, document.createTextNode(" " + label));
        panel.append(l);
    }
    function info(text) {
        panel.append(el("p", text));
    }
    function advanced() {
        panel.append(
            button("Abrir opciones avanzadas", () => {
                document.getElementById("flow-advanced").open = true;
                document
                    .getElementById("flow-advanced")
                    .scrollIntoView({ behavior: "smooth", block: "start" });
            }),
        );
    }
    const fields = catalog.fields || [],
        boards = catalog.boards || [],
        staff = catalog.staff || [];
    const events = [
        ["client.field_changed", "Cambia un dato del representado"],
        ["workflow.transitioned", "Cambia de etapa"],
        ["crm.form_submitted", "Se envía un formulario"],
        ["crm.cta_clicked", "Se ejecuta un CTA"],
        ...(catalog.sources || []).flatMap((s) =>
            s.events.map((e) => [
                e.value,
                e.label + (e.enabled ? "" : " · fuente pausada"),
            ]),
        ),
    ];
    function triggerText() {
        if (get("trigger_type").value === "date_field")
            return "Llega una fecha";
        if (get("trigger_type").value === "schedule") return "En un horario";
        return (
            events.find((e) => e[0] === get("trigger_event").value)?.[1] ||
            "Ocurre un evento personalizado"
        );
    }
    function render() {
        const t = document.getElementById("flow-trigger"),
            f = document.getElementById("flow-filter");
        t.replaceChildren(
            el("span", "ϟ", "flow-icon"),
            el("strong", triggerText()),
            el(
                "small",
                get("trigger_type").value === "schedule"
                    ? (C.schedule(get("cron_expression").value)?.time ||
                          "Horario personalizado") +
                          " · " +
                          get("timezone").value
                    : "El punto de inicio del flujo",
            ),
        );
        const conditions = C.conditionList(state.conditions);
        f.replaceChildren(
            el("span", "◇", "flow-icon"),
            el(
                "strong",
                conditions === null
                    ? "Filtro personalizado"
                    : conditions.length
                      ? `${conditions.length} ${conditions.length === 1 ? "condición" : "condiciones"}`
                      : "Sin restricciones",
            ),
            el(
                "small",
                conditions?.length
                    ? "Deben cumplirse todas"
                    : "Continúa al ocurrir el disparador",
            ),
        );
        t.classList.toggle("selected", selected === "trigger");
        f.classList.toggle("selected", selected === "filter");
        const list = document.getElementById("flow-actions");
        list.replaceChildren();
        state.actions.forEach((a, i) => {
            const b = button(
                "",
                () => {
                    selected = i;
                    render();
                },
                "flow-node",
            );
            b.classList.toggle("selected", selected === i);
            b.dataset.action = i;
            b.append(
                el(
                    "span",
                    a.type === "create_task"
                        ? "✓"
                        : a.type === "notify_user"
                          ? "✉"
                          : a.type === "move_workflow"
                            ? "↗"
                            : "✎",
                    "flow-icon",
                ),
                el("strong", C.types[a.type] || "Acción personalizada"),
                el(
                    "small",
                    a.config?.title ||
                        a.config?.reason ||
                        fields.find((f) => f.key === a.config?.field_key)
                            ?.label ||
                        "Selecciona para configurar",
                ),
                el("span", C.delayLabel(a.delay_minutes), "flow-delay"),
            );
            list.append(b);
        });
        renderPanel();
        requestAnimationFrame(lines);
    }
    function lines() {
        const svg = document.getElementById("flow-lines");
        svg.replaceChildren();
        const rect = (n) => ({
            x: n.offsetLeft + n.offsetParent.offsetLeft,
            y: n.offsetTop + n.offsetParent.offsetTop,
            w: n.offsetWidth,
            h: n.offsetHeight,
        });
        const t = rect(document.getElementById("flow-trigger")),
            f = rect(document.getElementById("flow-filter"));
        function connect(a, b) {
            const p = document.createElementNS(
                "http://www.w3.org/2000/svg",
                "path",
            );
            const x = a.x + a.w,
                y = a.y + a.h / 2,
                xx = b.x,
                yy = b.y + b.h / 2;
            p.setAttribute(
                "d",
                `M${x},${y} C${x + 30},${y} ${xx - 30},${yy} ${xx},${yy}`,
            );
            p.setAttribute("fill", "none");
            p.setAttribute("stroke", "#85a6b4");
            p.setAttribute("stroke-width", "2");
            svg.append(p);
        }
        connect(t, f);
        document.querySelectorAll("[data-action]").forEach((n) => {
            const r = n.getBoundingClientRect(),
                w = world.getBoundingClientRect();
            connect(f, {
                x: (r.left - w.left) / zoom,
                y: (r.top - w.top) / zoom,
                w: r.width / zoom,
                h: r.height / zoom,
            });
        });
    }
    function renderPanel() {
        panel.replaceChildren();
        if (parseErrors.length) {
            info(parseErrors.join(" "));
            advanced();
            return;
        }
        if (selected === "add") {
            panel.append(el("h2", "¿Qué debe pasar?"));
            info(
                "Añade una acción. Puedes combinar varias con esperas diferentes.",
            );
            for (const [type, label] of Object.entries(C.types))
                panel.append(
                    button(
                        label,
                        () => {
                            state.actions.push(C.newAction(type));
                            selected = state.actions.length - 1;
                            sync();
                        },
                        "flow-palette",
                    ),
                );
            return;
        }
        if (selected === "trigger") {
            triggerPanel();
            return;
        }
        if (selected === "filter") {
            filterPanel();
            return;
        }
        actionPanel(Number(selected));
    }
    function triggerPanel() {
        panel.append(el("h2", "Cuando ocurre…"));
        const kind = get("trigger_type").value;
        select(
            "Inicia con",
            kind === "event" ? get("trigger_event").value : kind,
            [
                ...events,
                ["date_field", "Llega una fecha"],
                ["schedule", "En un horario"],
            ],
            (v) => {
                get("trigger_type").value = ["date_field", "schedule"].includes(
                    v,
                )
                    ? v
                    : "event";
                if (get("trigger_type").value === "event")
                    get("trigger_event").value = v;
                else if (v === "date_field")
                    get("entity_type").value = "client";
                if (["crm.form_submitted","crm.cta_clicked"].includes(v)) get("entity_type").value="global";
                sync();
            },
        );
        if (kind === "event") {
            if (["crm.form_submitted","crm.cta_clicked"].includes(get("trigger_event").value)) {
                select('Aplicar a',get('entity_type').value,[['global','Leads y representados'],['client','Solo representados existentes']],value=>{get('entity_type').value=value;sync();});
                const list=C.conditionList(state.conditions),saved=list?.find(c=>c.path==='capture.id'&&c.operator==='equals');
                const type=get('trigger_event').value==='crm.form_submitted'?'form':'cta';
                if(list) select(type==='form'?'Formulario que inicia el flujo':'CTA que inicia el flujo',String(saved?.value||''),[['','Cualquiera'],...(catalog.captures||[]).filter(a=>a.type===type).map(a=>[String(a.id),a.name])],value=>{
                    const next=list.filter(c=>c!==saved);if(value)next.push({path:'capture.id',operator:'equals',value:Number(value)});state.conditions=C.withConditions(state.conditions,next);sync();
                });
                info('Los contactos nuevos se guardan como leads. Los avisos pueden ir al responsable del formulario o CTA. Las tareas y cambios de expediente requieren un representado existente.');
            }
            info(
                "Se inicia cuando la App recibe este evento. Los filtros permiten precisar en qué casos continúa.",
            );
            if (get("trigger_event").value === "client.field_changed") {
                const list = C.conditionList(state.conditions),
                    saved = list?.find(
                        (c) =>
                            c.path === "field.key" && c.operator === "equals",
                    );
                if (list)
                    select(
                        "Solo cuando cambia",
                        saved?.value || "",
                        [
                            ["", "Cualquier dato"],
                            ...fields.map((f) => [f.key, f.label]),
                        ],
                        (v) => {
                            let next = list.filter((c) => c !== saved);
                            if (v)
                                next.push({
                                    path: "field.key",
                                    operator: "equals",
                                    value: v,
                                });
                            state.conditions = C.withConditions(
                                state.conditions,
                                next,
                            );
                            sync();
                        },
                    );
            }
            if (get("trigger_event").value.startsWith("webhook."))
                info(
                    "La fuente debe estar conectada y habilitada para recibir eventos. Guardar el flujo no habilita la conexión.",
                );
        }
        if (kind === "date_field") {
            select(
                "Fecha del representado",
                state.config.field_key || "",
                [
                    ["", "Seleccionar fecha"],
                    ...fields
                        .filter((f) =>
                            ["date", "datetime"].includes(f.data_type),
                        )
                        .map((f) => [f.key, f.label]),
                ],
                (v) => {
                    state.config = { ...state.config, field_key: v };
                    sync();
                },
            );
            const offset = Number(state.config.offset_minutes) || 0,
                factor =
                    offset !== 0 && offset % 1440 === 0
                        ? 1440
                        : offset !== 0 && offset % 60 === 0
                          ? 60
                          : 1;
            const saveOffset = (v) => {
                state.config = { ...state.config, offset_minutes: v };
                sync();
            };
            select(
                "Momento",
                offset < 0 || state.dateBefore ? "before" : "after",
                [
                    ["before", "Antes de la fecha"],
                    ["after", "Después de la fecha"],
                ],
                (v) => {
                    state.dateBefore = v === "before";
                    saveOffset(Math.abs(offset) * (state.dateBefore ? -1 : 1));
                },
            );
            const amount = field(
                "Anticipación o demora",
                Math.abs(offset) / factor,
                (v) =>
                    saveOffset(
                        Number(v) *
                            factor *
                            (offset < 0 || state.dateBefore ? -1 : 1),
                    ),
                "number",
            );
            amount.min = "0";
            select(
                "Unidad",
                factor,
                [
                    [1, "Minutos"],
                    [60, "Horas"],
                    [1440, "Días"],
                ],
                (v) =>
                    saveOffset(
                        Number(amount.value) *
                            Number(v) *
                            (offset < 0 || state.dateBefore ? -1 : 1),
                    ),
            );
            check(
                "Incluir fechas vencidas pendientes",
                state.config.catch_up,
                (v) => {
                    state.config = { ...state.config, catch_up: v };
                    sync();
                },
            );
        }
        if (kind === "schedule") {
            const schedule = C.schedule(get("cron_expression").value);
            if (schedule || !get("cron_expression").value) {
                const s = schedule || {
                        frequency: "daily",
                        time: "09:00",
                        day: "1",
                    },
                    save = () => {
                        get("cron_expression").value = C.cron(
                            s.frequency,
                            s.time,
                            s.day,
                        );
                        sync();
                    };
                select(
                    "Repetir",
                    s.frequency,
                    [
                        ["daily", "Todos los días"],
                        ["weekdays", "Lunes a viernes"],
                        ["weekly", "Una vez por semana"],
                        ["monthly", "Una vez al mes"],
                        ["hourly", "Cada hora"],
                    ],
                    (v) => {
                        s.frequency = v;
                        s.day = "1";
                        save();
                    },
                );
                field(
                    "Hora",
                    s.time,
                    (v) => {
                        s.time = v;
                        save();
                    },
                    "time",
                );
                if (s.frequency === "weekly")
                    select(
                        "Día",
                        s.day,
                        [
                            ["1", "Lunes"],
                            ["2", "Martes"],
                            ["3", "Miércoles"],
                            ["4", "Jueves"],
                            ["5", "Viernes"],
                            ["6", "Sábado"],
                            ["0", "Domingo"],
                        ],
                        (v) => {
                            s.day = v;
                            save();
                        },
                    );
                if (s.frequency === "monthly")
                    select(
                        "Día del mes",
                        s.day,
                        Array.from({ length: 28 }, (_, i) => [
                            i + 1,
                            String(i + 1),
                        ]),
                        (v) => {
                            s.day = v;
                            save();
                        },
                    );
            } else {
                info(
                    "Este flujo tiene un horario personalizado que se conserva.",
                );
                advanced();
            }
            field("Zona horaria", get("timezone").value, (v) => {
                get("timezone").value = v;
                sync();
            });
            select(
                "Aplicar a",
                get("entity_type").value,
                [
                    ["client", "Un representado"],
                    ["global", "Sin representado"],
                ],
                (v) => {
                    get("entity_type").value = v;
                    sync();
                },
            );
            if (get("entity_type").value === "client") {
                info(
                    catalog.selectedClient &&
                        String(catalog.selectedClient.id) ===
                            String(state.config.client_id)
                        ? "Seleccionado: " + catalog.selectedClient.name
                        : state.config.client_id
                          ? "Representado guardado"
                          : "Busca y selecciona un representado.",
                );
                const search = field("Buscar representado", "", () => {});
                const results = el("div");
                panel.append(results);
                let seq = 0;
                search.addEventListener("input", async () => {
                    const id = ++seq;
                    results.replaceChildren();
                    if (search.value.length < 2) return;
                    try {
                        const response = await fetch(
                            form.dataset.clients +
                                "?q=" +
                                encodeURIComponent(search.value),
                            { headers: { Accept: "application/json" } },
                        );
                        if (!response.ok) throw Error();
                        const data = await response.json();
                        if (id !== seq) return;
                        for (const person of data.data || data)
                            results.append(
                                button(person.name, () => {
                                    state.config = {
                                        ...state.config,
                                        client_id: person.id,
                                    };
                                    catalog.selectedClient = person;
                                    sync();
                                }),
                            );
                    } catch (_) {
                        if (id === seq)
                            results.textContent =
                                "No se pudo buscar. Intenta de nuevo.";
                    }
                });
            }
        }
    }
    function filterPanel() {
        panel.append(el("h2", "Si se cumple…"));
        info(
            "Todas las condiciones deben cumplirse. Si alguna falla, el flujo termina.",
        );
        const list = C.conditionList(state.conditions);
        if (!list || list.some((c) => !C.object(c) || !c.path || !c.operator)) {
            info(
                "Este filtro personalizado se conserva en las opciones avanzadas.",
            );
            advanced();
            return;
        }
        const paths = [
            ['client.id','Representado existente (ID)'],
            ['capture.id','Formulario o CTA (ID)'],['capture.name','Nombre del formulario o CTA'],['capture.lead_id','Lead registrado (ID)'],
            ...(catalog.captures||[]).flatMap(a=>(a.fields||[]).map(f=>['capture.data.'+f.key,a.name+' · '+f.label])),
            ["client.name", "Nombre del representado"],
            ["client.email", "Correo del representado"],
            ["client.owner_id", "Responsable (ID)"],
            ["field.key", "Dato que cambió"],
            ["field.new_value", "Nuevo valor"],
            ["field.old_value", "Valor anterior"],
            ["workflow.to_board_id", "Tablero de destino (ID)"],
            ["workflow.to_stage_id", "Etapa de destino (ID)"],
            ...(catalog.sources || []).flatMap((s) =>
                s.events
                    .filter((e) => e.value === get("trigger_event").value)
                    .flatMap((e) =>
                        (e.fields || []).map((f) => ["webhook.data." + f, f]),
                    ),
            ),
        ];
        const ops = [
            ["equals", "Es igual a"],
            ["not_equals", "Es diferente de"],
            ["exists", "Tiene valor"],
            ["empty", "Está vacío"],
            ["in", "Está en la lista"],
            ["not_in", "No está en la lista"],
            ["greater_than", "Es mayor que"],
            ["less_than", "Es menor que"],
        ];
        const save = () => {
            state.conditions = C.withConditions(state.conditions, list);
            sync();
        };
        list.forEach((c, i) => {
            panel.append(el("div", "", "flow-condition"));
            select("Dato", c.path, paths, (v) => {
                c.path = v;
                save();
            });
            select("Comparación", c.operator, ops, (v) => {
                c.operator = v;
                save();
            });
            if (!["empty", "exists"].includes(c.operator))
                typedValue(
                    c.value,
                    (v) => {
                        c.value = v;
                        save();
                    },
                    ["in", "not_in"].includes(c.operator),
                );
            panel.append(
                button(
                    "Quitar condición",
                    () => {
                        list.splice(i, 1);
                        save();
                    },
                    "flow-remove",
                ),
            );
        });
        panel.append(
            button("＋ Añadir condición", () => {
                list.push({
                    path: "field.new_value",
                    operator: "equals",
                    value: "",
                });
                save();
            }),
        );
    }
    function typedValue(value, change, list = false) {
        if (
            value !== null &&
            typeof value === "object" &&
            !Array.isArray(value)
        ) {
            info(
                "Valor personalizado conservado. Edítalo en opciones avanzadas.",
            );
            advanced();
            return;
        }
        if (list || Array.isArray(value)) {
            if (!Array.isArray(value)) {
                info("Esta comparación necesita una lista de valores.");
                panel.append(
                    button("Definir lista de valores", () => change([])),
                );
                return;
            }
            if (
                value.some((item) => item !== null && typeof item === "object")
            ) {
                info("Lista personalizada conservada.");
                advanced();
                return;
            }
            value.forEach((item, i) => {
                panel.append(el("p", "Valor " + (i + 1), "flow-condition"));
                typedValue(item, (next) => {
                    const values = C.clone(value);
                    values[i] = next;
                    change(values);
                });
                panel.append(
                    button("Quitar valor", () =>
                        change(value.filter((_, index) => index !== i)),
                    ),
                );
            });
            panel.append(
                button("＋ Añadir valor", () => change([...value, ""])),
            );
            return;
        }
        const type = value === null ? "null" : typeof value;
        select(
            "Tipo de valor",
            type,
            [
                ["string", "Texto"],
                ["number", "Número"],
                ["boolean", "Sí / No"],
                ["null", "Sin valor"],
            ],
            (v) =>
                change(
                    v === "number"
                        ? 0
                        : v === "boolean"
                          ? true
                          : v === "null"
                            ? null
                            : "",
                ),
        );
        if (type === "boolean")
            select(
                "Valor",
                String(value),
                [
                    ["true", "Sí"],
                    ["false", "No"],
                ],
                (v) => change(v === "true"),
            );
        else if (type !== "null")
            field(
                "Valor",
                value,
                (v) => change(type === "number" ? Number(v) : v),
                type === "number" ? "number" : "text",
            );
    }
    function actionPanel(i) {
        const a = state.actions[i];
        if (!a) {
            selected = "trigger";
            renderPanel();
            return;
        }
        panel.append(el("h2", C.types[a.type] || "Acción personalizada"));
        info("Se programa desde el momento en que ocurre el disparador.");
        const patch = (p) => {
            state.actions[i] = C.updateAction(a, p);
            sync();
        };
        let unit =
            Number(a.delay_minutes) > 0 && a.delay_minutes % 1440 === 0
                ? 1440
                : Number(a.delay_minutes) > 0 && a.delay_minutes % 60 === 0
                  ? 60
                  : 1;
        const setDelay = (v) => {
            try {
                wait.setCustomValidity("");
                state.actions[i] = C.updateAction(a, {}, v);
                document.getElementById("flow-error").textContent = "";
                sync();
            } catch (e) {
                wait.setCustomValidity(e.message);
                document.getElementById("flow-error").textContent = e.message;
            }
        };
        const wait = field(
            "Esperar",
            Number(a.delay_minutes || 0) / unit,
            (v) => setDelay(Number(v) * unit),
            "number",
        );
        wait.min = "0";
        select(
            "Unidad de espera",
            unit,
            [
                [1, "Minutos"],
                [60, "Horas"],
                [1440, "Días"],
            ],
            (v) => setDelay(Number(wait.value) * Number(v)),
        );
        const c = a.config || {};
        if (!C.object(c) && (!Array.isArray(c) || c.length)) {
            info(
                "Esta acción usa una configuración personalizada que se conserva.",
            );
            advanced();
            return;
        }
        if (["create_task", "notify_user"].includes(a.type)) {
            field("Título", c.title, (v) => patch({ title: v }));
            field(
                a.type === "create_task" ? "Descripción" : "Mensaje",
                a.type === "create_task" ? c.description : c.body,
                (v) =>
                    patch({
                        [a.type === "create_task" ? "description" : "body"]: v,
                    }),
                "textarea",
            );
            info(
                "Puedes usar {{client.name}} para incluir el nombre del representado.",
            );
            const key = a.type === "create_task" ? "assignee" : "recipient";
            select(
                a.type === "create_task" ? "Asignar a" : "Enviar a",
                c[key] || "owner",
                [
                    ["owner", "Responsable del representado"],
                    ["client", "Representado"],
                    ["user", "Una persona del equipo"],
                ],
                (v) => patch({ [key]: v }),
            );
            if (c[key] === "user")
                select(
                    "Persona",
                    c.user_id || "",
                    [
                        ["", "Seleccionar persona"],
                        ...staff.map((u) => [u.id, u.name]),
                    ],
                    (v) => patch({ user_id: v ? Number(v) : null }),
                );
            if (a.type === "create_task") {
                if (c.due_date) {
                    info("Vencimiento fijo guardado: " + c.due_date);
                    advanced();
                } else
                    field(
                        "Vence en días",
                        c.due_in_days || 0,
                        (v) => patch({ due_in_days: Number(v) }),
                        "number",
                    );
            } else {
                check(
                    "Guardar aviso en la App",
                    c.store_in_app !== false,
                    (v) => patch({ store_in_app: v }),
                );
                check("También enviar por correo", c.send_email, (v) =>
                    patch({ send_email: v }),
                );
            }
        } else if (a.type === "set_custom_field") {
            select(
                "Dato que se actualizará",
                c.field_key || "",
                [
                    ["", "Seleccionar dato"],
                    ...fields.map((f) => [f.key, f.label]),
                ],
                (v) => patch({ field_key: v }),
            );
            typedValue(c.value, (v) => patch({ value: v }));
        } else if (a.type === "move_workflow") {
            select(
                "Tablero de destino",
                c.target_board_id || "",
                [
                    ["", "Seleccionar tablero"],
                    ...boards.map((b) => [b.id, b.name]),
                ],
                (v) =>
                    patch({
                        target_board_id: Number(v),
                        target_stage_id: null,
                    }),
            );
            select(
                "Etapa de destino",
                c.target_stage_id || "",
                [
                    ["", "Seleccionar etapa"],
                    ...(
                        boards.find(
                            (b) => String(b.id) === String(c.target_board_id),
                        )?.stages || []
                    ).map((s) => [s.id, s.name]),
                ],
                (v) => patch({ target_stage_id: Number(v) }),
            );
            field("Motivo", c.reason, (v) => patch({ reason: v }));
        } else advanced();
        panel.append(
            button("↑ Subir", () => {
                state.actions = C.move(state.actions, i, i - 1);
                selected = Math.max(0, i - 1);
                sync();
            }),
            button("↓ Bajar", () => {
                state.actions = C.move(state.actions, i, i + 1);
                selected = Math.min(state.actions.length - 1, i + 1);
                sync();
            }),
            button(
                "Quitar acción",
                () => {
                    state.actions.splice(i, 1);
                    selected = "add";
                    sync();
                },
                "flow-remove",
            ),
        );
    }
    document.getElementById("flow-trigger").onclick = () => {
        selected = "trigger";
        render();
    };
    document.getElementById("flow-filter").onclick = () => {
        selected = "filter";
        render();
    };
    document.getElementById("flow-add").onclick = () => {
        selected = "add";
        render();
    };
    const addType=type=>{if(!Object.hasOwn(C.types,type)||state.actions.length>=30)return;state.actions.push(C.newAction(type));selected=state.actions.length-1;sync();};
    document.querySelectorAll('[data-flow-type]').forEach(item=>{item.addEventListener('click',()=>addType(item.dataset.flowType));item.addEventListener('dragstart',event=>event.dataTransfer.setData('application/sefar-flow-action',item.dataset.flowType));});
    document.querySelector('.flow-canvas').addEventListener('dragover',event=>event.preventDefault());
    document.querySelector('.flow-canvas').addEventListener('drop',event=>{event.preventDefault();addType(event.dataTransfer.getData('application/sefar-flow-action'));});
    form.addEventListener('keydown',event=>{if((event.ctrlKey||event.metaKey)&&event.key==='s'){event.preventDefault();form.requestSubmit();}});
    function scale(value) {
        zoom = Math.max(0.5, Math.min(1.3, value));
        world.style.transform = `scale(${zoom})`;
        lines();
    }
    document.getElementById("flow-in").onclick = () => scale(zoom + 0.1);
    document.getElementById("flow-out").onclick = () => scale(zoom - 0.1);
    document.getElementById("flow-fit").onclick = () =>
        scale(
            Math.min(
                1,
                document.querySelector(".flow-scroll").clientWidth / 950,
            ),
        );
    document.getElementById("flow-advanced").addEventListener("change", load);
    window.addEventListener("resize", lines);
    form.addEventListener("submit", (e) => {
        load();
        const errors = [
            ...parseErrors,
            ...C.validate({
                actions: state.actions,
                trigger_type: get("trigger_type").value,
                trigger_event: get("trigger_event").value,
                cron_expression: get("cron_expression").value,
                entity_type: get("entity_type").value,
                trigger_config: state.config,
            }),
        ];
        if (errors.length) {
            e.preventDefault();
            document.getElementById("flow-error").textContent =
                errors.join(" ");
        }
    });
    load();
})();
