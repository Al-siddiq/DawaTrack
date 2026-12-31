import { phaseOneApi } from "../api/phase-one.js";
import { action, field, feedback, message, pager } from "../components/commercial-ui.js";
import { facts, managementLabel, note } from "../components/management-ui.js";

const { h, ref, onMounted, onUnmounted } = window.Vue;

const labels = {
  "tenant.suspend": "Pause business account",
  "tenant.reactivate": "Reopen business account",
  "tenant.close": "Close account permanently",
  "shop.deactivate": "Stop shop access",
  "shop.reactivate": "Reopen shop access",
  "device.revoke": "Revoke device",
};

export function availableActions(review) {
  if (!["ACTIVE", "SUSPENDED"].includes(review.tenant_status)) return [];
  return [
    review.tenant_status === "ACTIVE" ? "tenant.suspend" : "tenant.reactivate",
    review.shop_status === "ACTIVE" ? "shop.deactivate" : "shop.reactivate",
    "tenant.close",
  ];
}

export function impact(key, review) {
  if (key === "device.revoke") {
    return "This registration will stop working immediately. The device cannot confirm shop checks. Its history stays. Signing in still works. A new registration is required to use device features again.";
  }
  const effects = {
    "tenant.close": "Shop access ends permanently. You cannot reopen this account. Saved records stay.",
    "tenant.suspend": "Shop access stops until the business is reopened.",
    "shop.deactivate": "Shop access stops until this shop is reopened.",
    "tenant.reactivate": review.shop_status !== "ACTIVE" ? "The shop stays inactive." : "",
    "shop.reactivate": review.tenant_status !== "ACTIVE" ? "The business stays paused." : "",
  };
  return (effects[key] || "A current plan allows changes. Without one, users can only view records.") +
    " Existing users stay signed in. The next shop request checks access on every shop address.";
}

export const PlatformAccessPanel = {
  props: ["tenant", "shop", "disabled", "confirmAction", "refreshDetail"],
  setup(props) {
    const review = ref(null), loading = ref(false), error = ref(""), notice = ref("");
    const choice = ref(null), reason = ref("");
    let mounted = true;
    onUnmounted(() => { mounted = false; });
    const blocked = () => loading.value || props.disabled;

    async function load(page = 1, historyPage = 1, refresh = false) {
      if (loading.value || !mounted) return;
      loading.value = true;
      choice.value = null;
      reason.value = error.value = "";
      review.value = null;
      try {
        if (refresh) await props.refreshDetail();
        const { data } = await phaseOneApi.accessReview(props.tenant.public_id, page, historyPage);
        if (data.tenant_public_id !== props.tenant.public_id || data.shop_public_id !== props.shop.public_id ||
            data.tenant_status !== props.tenant.status || data.shop_status !== props.shop.status) {
          error.value = "Account details changed. Reload the account before continuing.";
          return;
        }
        review.value = data;
      } catch (failure) {
        error.value = message(failure);
      } finally {
        loading.value = false;
      }
    }
    onMounted(() => load());

    function choose(key, device = null) {
      choice.value = { key, device };
      reason.value = error.value = notice.value = "";
    }

    async function save() {
      if (blocked() || !choice.value || !reason.value.trim()) return;
      const { key, device } = choice.value;
      const row = review.value;
      const [type, command] = key.split(".");
      const body = { tenant_public_id: row.tenant_public_id, version: row.version, confirmed: true, reason: reason.value.trim() };
      const title = labels[key] + " for " + props.shop.name + "?";
      const target = device ? device.display_name + " (" + device.public_id + "). " : "";
      if (!await props.confirmAction({ title, message: target + impact(key, row) + " Reason: " + body.reason,
        confirm: labels[key], danger: command !== "reactivate" })) return;
      if (!mounted || blocked() || review.value !== row) return;
      loading.value = true;
      try {
        if (device) await phaseOneApi.revokeDevice(row.tenant_public_id, device.public_id,
          { ...body, expected_updated_at: device.updated_at });
        else if (type === "tenant") await phaseOneApi.tenantAction(row.tenant_public_id, command, body);
        else await phaseOneApi.shopAction(row.shop_public_id, command, body);
        notice.value = device ? "Device revoked. Its history is still available." : "Access change saved.";
      } catch (failure) {
        error.value = (!failure.status || failure.status >= 500)
          ? "The reply was lost or incomplete. Reload and check the saved status before trying again."
          : message(failure);
        review.value = choice.value = null;
        return;
      } finally {
        loading.value = false;
      }
      await load(device ? row.inventory.pagination.page : 1, 1, true);
    }

    function editor() {
      const { key, device } = choice.value;
      return h("div", { class: "trading-stack border rounded p-3" }, [
        h("h4", labels[key] + (device ? " · " + device.display_name : "")),
        note(impact(key, review.value)),
        field("access-reason", "Why is this change needed?", reason.value, value => { reason.value = value; },
          { required: true, maxlength: 500, disabled: blocked(), help: "Leave out passwords, codes and other secrets." }),
        h("div", { class: "ui-actions" }, [
          action("Review change", save, blocked() || !reason.value.trim(), "btn-primary"),
          action("Cancel", () => { choice.value = null; }, blocked()),
        ]),
      ]);
    }

    function content(row) {
      const inventory = row.inventory, page = inventory?.pagination.page || 1;
      return [
        note(row.access + " Checked " + row.as_of + " UTC."),
        h("div", { class: "ui-actions" }, availableActions(row).map(key =>
          action(labels[key], () => choose(key), blocked(), key.endsWith("reactivate") ? "btn-outline-primary" : "btn-outline-danger"))),
        choice.value && !choice.value.device && editor(),
        h("h4", "Access history"),
        !row.history.length && note("No access changes recorded."),
        ...row.history.map(event => h("p", [h("strong", labels[event.action_code]), " · " + event.occurred_at + " UTC · " + event.reason])),
        h("div", { class: "ui-actions" }, [
          row.history_page > 1 && action("Newer changes", () => load(page, row.history_page - 1), blocked()),
          row.has_more && action("Older changes", () => load(page, row.history_page + 1), blocked()),
        ]),
        h("h4", "Registered devices"),
        !inventory && note("Device setup is incomplete. The device list is unavailable."),
        inventory && !inventory.devices.length && note("No devices on this page."),
        ...(inventory?.devices || []).map(device => h("article", { class: "commercial-card text-break", key: device.public_id }, [
          h("h5", device.display_name),
          facts([["Reference", device.public_id], ["Status", managementLabel(device.status)],
            ["Registered (UTC)", device.registered_at], ["Last seen (UTC)", device.last_seen_at || "No record"],
            ["Last checked (UTC)", device.last_validated_at || "No record"],
            ["Last progress report (UTC)", device.progress?.reported_at || "Unknown"],
            ["Last reported waiting count", device.progress?.pending ?? "Unknown"],
            ["Last download confirmation (UTC)", device.progress?.acknowledged_at || "Unknown"],
            ...(device.status === "REVOKED" ? [["Revoked (UTC)", device.revoked_at], ["Reason", device.revocation_reason]] : [])]),
          device.status === "ACTIVE" && (choice.value?.device?.public_id === device.public_id ? editor() :
            action(labels["device.revoke"], () => choose("device.revoke", device), blocked(), "btn-outline-danger")),
        ])),
        inventory && inventory.pagination.total_pages > 1 && pager(inventory.pagination, blocked(), n => load(n, row.history_page)),
        h("h4", "Server records"),
        facts([["Active generation", row.generation || "No unique active generation"],
          ["Started (UTC)", row.generation_started_at || "Unavailable"],
          ["Latest change for this business (UTC)", row.changes_available ? row.last_change_at || "None recorded" : "Unavailable"],
          ["Past device confirmations", row.check_decisions?.ACKNOWLEDGED ?? "Unavailable"],
          ["Past device exclusions", row.check_decisions?.EXCLUDED ?? "Unavailable"]]),
        note("Device reports are historical. A missing report means current progress is unknown."),
      ];
    }

    return () => h("section", { class: "trading-stack text-break", "aria-busy": loading.value }, [
      h("h3", "Access and devices"),
      ...feedback(error.value, notice.value),
      action("Reload account and devices", () => load(1, 1, true), blocked()),
      loading.value && note("Checking current records…"),
      ...(review.value ? content(review.value) : []),
    ]);
  },
};
