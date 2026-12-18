(function (root, factory) {
    const core = factory();
    if (typeof module === "object" && module.exports) module.exports = core;
    else root.SefarFlow = core;
})(typeof window !== "undefined" ? window : globalThis, function () {
    "use strict";
    const clone = (value) => JSON.parse(JSON.stringify(value));
    const object = (value) =>
        value !== null && typeof value === "object" && !Array.isArray(value);
    const types = {
        create_task: "Crear tarea",
        notify_user: "Enviar aviso",
        set_custom_field: "Actualizar un dato",
        move_workflow: "Mover de etapa",
    };
    function parse(raw, fallback = []) {
        try {
            const value = JSON.parse(raw.trim() || JSON.stringify(fallback));
            return {
                value,
                error:
                    !Array.isArray(value) && !object(value)
                        ? "La configuración debe ser un objeto o una lista."
                        : null,
            };
        } catch (_) {
            return {
                value: clone(fallback),
                error: "La configuración avanzada contiene un JSON inválido.",
            };
        }
    }
    function conditionList(value) {
        if (Array.isArray(value)) return value;
        if (object(value) && Array.isArray(value.all)) return value.all;
        if (object(value) && Object.keys(value).length === 0) return [];
        return null;
    }
    function withConditions(original, list) {
        if (conditionList(original) === null)
            throw new Error(
                "El filtro personalizado se conserva en opciones avanzadas.",
            );
        return Array.isArray(original)
            ? clone(list)
            : { ...clone(original), all: clone(list) };
    }
    function updateAction(action, configPatch, delay) {
        const next = {
            ...clone(action),
            config: {
                ...(object(action.config) ? clone(action.config) : {}),
                ...clone(configPatch),
            },
        };
        if (delay !== undefined) {
            const value = Number(delay);
            if (!Number.isFinite(value) || value < 0 || value > 525600)
                throw new Error(
                    "La espera debe estar entre 0 minutos y 365 días.",
                );
            next.delay_minutes = Math.round(value);
        }
        return next;
    }
    function newAction(type) {
        const configs = {
            create_task: {
                title: "Dar seguimiento a {{client.name}}",
                description: "",
                assignee: "owner",
                due_in_days: 0,
            },
            notify_user: {
                title: "Hay una actualización",
                body: "Revisa la información de {{client.name}}.",
                recipient: "owner",
                send_email: false,
                store_in_app: true,
            },
            set_custom_field: { field_key: "", value: "" },
            move_workflow: {
                target_board_id: null,
                target_stage_id: null,
                reason: "Movimiento automático",
            },
        };
        if (!Object.hasOwn(configs, type))
            throw new Error("Acción no disponible.");
        return { type, delay_minutes: 0, config: clone(configs[type]) };
    }
    function move(actions, from, to) {
        if (
            !Number.isInteger(from) ||
            !Number.isInteger(to) ||
            from < 0 ||
            to < 0 ||
            from >= actions.length ||
            to >= actions.length
        )
            return clone(actions);
        const result = clone(actions);
        const [item] = result.splice(from, 1);
        result.splice(to, 0, item);
        return result;
    }
    function schedule(expression) {
        const parts = (expression || "").trim().split(/\s+/);
        if (parts.length !== 5) return null;
        const [m, h, d, month, week] = parts;
        if (!/^\d+$/.test(m) || Number(m) > 59 || month !== "*") return null;
        if (h === "*" && d === "*" && week === "*")
            return {
                frequency: "hourly",
                time: `00:${m.padStart(2, "0")}`,
                day: "1",
            };
        if (!/^\d+$/.test(h) || Number(h) > 23) return null;
        const base = {
            time: `${h.padStart(2, "0")}:${m.padStart(2, "0")}`,
            day: "1",
        };
        if (d === "*" && week === "*") return { ...base, frequency: "daily" };
        if (d === "*" && week === "1-5")
            return { ...base, frequency: "weekdays" };
        if (d === "*" && /^[0-6]$/.test(week))
            return { ...base, frequency: "weekly", day: week };
        if (
            week === "*" &&
            /^\d+$/.test(d) &&
            Number(d) >= 1 &&
            Number(d) <= 28
        )
            return { ...base, frequency: "monthly", day: d };
        return null;
    }
    function cron(frequency, time, day) {
        if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(time))
            throw new Error("Elige una hora válida.");
        const [h, m] = time.split(":").map(Number);
        if (frequency === "hourly") return `${m} * * * *`;
        if (frequency === "daily") return `${m} ${h} * * *`;
        if (frequency === "weekdays") return `${m} ${h} * * 1-5`;
        if (frequency === "weekly" && /^[0-6]$/.test(String(day)))
            return `${m} ${h} * * ${day}`;
        if (
            frequency === "monthly" &&
            Number.isInteger(Number(day)) &&
            Number(day) >= 1 &&
            Number(day) <= 28
        )
            return `${m} ${h} ${Number(day)} * *`;
        throw new Error("Elige un horario válido.");
    }
    function delayLabel(value) {
        const n = Number(value) || 0;
        if (!n) return "En el momento";
        if (n % 1440 === 0)
            return `Después de ${n / 1440} ${n === 1440 ? "día" : "días"}`;
        if (n % 60 === 0)
            return `Después de ${n / 60} ${n === 60 ? "hora" : "horas"}`;
        return `Después de ${n} min`;
    }
    function validate(payload) {
        const errors = [];
        if (!Array.isArray(payload.actions) || !payload.actions.length)
            errors.push("Añade al menos una acción al flujo.");
        if (payload.trigger_type === "event" && !payload.trigger_event)
            errors.push("Elige qué inicia el flujo.");
        if (payload.trigger_type === "schedule" && !payload.cron_expression)
            errors.push("Elige un horario.");
        if (
            payload.trigger_type === "schedule" &&
            payload.entity_type === "client" &&
            !payload.trigger_config?.client_id
        )
            errors.push("Elige el representado de esta programación.");
        if (
            payload.trigger_type === "date_field" &&
            !payload.trigger_config?.field_key
        )
            errors.push("Elige la fecha que inicia el flujo.");
        (Array.isArray(payload.actions) ? payload.actions : []).forEach(
            (action, i) => {
                const config = action.config || {};
                if (
                    payload.entity_type === "global" &&
                    action.type !== "notify_user"
                )
                    errors.push(`La acción ${i + 1} necesita un representado.`);
                if (action.type === "set_custom_field" && !config.field_key)
                    errors.push(`Elige qué dato actualiza la acción ${i + 1}.`);
                if (
                    action.type === "move_workflow" &&
                    (!config.target_board_id || !config.target_stage_id)
                )
                    errors.push(
                        `Elige el tablero y la etapa de la acción ${i + 1}.`,
                    );
                const recipient =
                    config[
                        action.type === "create_task" ? "assignee" : "recipient"
                    ];
                if (
                    action.type === "notify_user" &&
                    ((recipient === "user" && !config.user_id) ||
                        (payload.entity_type === "global" && !(recipient==='owner' && ['crm.form_submitted','crm.cta_clicked'].includes(payload.trigger_event)) &&
                            (recipient !== "user" || !config.user_id)))
                )
                    errors.push(`Elige quién recibe el aviso ${i + 1}.`);
                if (
                    recipient === "user" &&
                    action.type === "create_task" &&
                    !config.user_id
                )
                    errors.push(`Elige quién recibe la tarea ${i + 1}.`);
            },
        );
        return [...new Set(errors)];
    }
    return {
        clone,
        object,
        types,
        parse,
        conditionList,
        withConditions,
        updateAction,
        newAction,
        move,
        schedule,
        cron,
        delayLabel,
        validate,
    };
});
