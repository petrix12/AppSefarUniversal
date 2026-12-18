const { test } = require("node:test");
const assert = require("node:assert/strict");
const C = require("../../public/js/automation-flow-core");
test("editing an action preserves legacy nested options and does not mutate original", () => {
    const original = {
        type: "notify_user",
        delay_minutes: 120,
        config: {
            send_email: true,
            store_in_app: false,
            extra: { keep: [false, 0, "0"] },
        },
    };
    const next = C.updateAction(original, { title: "New" }, 60);
    assert.deepEqual(next.config.extra, original.config.extra);
    assert.equal(next.config.send_email, true);
    assert.equal(next.config.store_in_app, false);
    assert.equal(original.delay_minutes, 120);
    assert.throws(() => C.updateAction(original, {}, -1));
    assert.throws(() => C.updateAction(original, {}, "invalid"));
});
test("filters retain wrappers and typed lists", () => {
    const input = {
        all: [
            { path: "field.new_value", operator: "in", value: [false, 0, "0"] },
        ],
        extra: { keep: true },
    };
    assert.deepEqual(C.withConditions(input, C.conditionList(input)), input);
    assert.equal(C.conditionList({ any: [] }), null);
    assert.throws(() => C.withConditions({ any: [] }, []));
    assert.ok(C.parse("{").error);
});
test("supported schedules roundtrip and custom schedules stay custom", () => {
    for (const cron of [
        "0 9 * * *",
        "30 8 * * 1-5",
        "0 9 * * 0",
        "0 9 28 * *",
        "15 * * * *",
    ]) {
        const s = C.schedule(cron);
        assert.equal(C.cron(s.frequency, s.time, s.day), cron);
    }
    assert.equal(C.schedule("0 9 31 * *"), null);
    assert.throws(() => C.cron("monthly", "09:00", 31));
});
test("reordering preserves independent timing and new drafts avoid email activation", () => {
    const a = C.newAction("create_task"),
        b = C.newAction("notify_user");
    b.delay_minutes = 90;
    assert.deepEqual(C.move([a, b], 0, 1), [b, a]);
    assert.equal(b.config.send_email, false);
    assert.equal(C.delayLabel(1440), "Después de 1 día");
});
test("global notifications require an explicitly selected user", () => {
    const payload = {
        entity_type: "global",
        trigger_type: "event",
        trigger_event: "event",
        actions: [
            { type: "notify_user", config: { recipient: "owner", user_id: 3 } },
        ],
    };
    assert.ok(C.validate(payload).length);
    payload.actions[0].config.recipient = "user";
    assert.deepEqual(C.validate(payload), []);
});
test("form and CTA flows can notify their configured owner without weakening other global rules", () => {
    for (const trigger_event of ["crm.form_submitted", "crm.cta_clicked"]) {
        assert.deepEqual(C.validate({entity_type:"global",trigger_type:"event",trigger_event,
            actions:[{type:"notify_user",config:{recipient:"owner"}}]}),[]);
    }
});
