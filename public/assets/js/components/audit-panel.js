import { phaseOneApi } from "../api/phase-one.js";
import {
  UiLoading,
  UiEmptyState,
  UiSheet,
  UiAccordion,
  UiBadge,
} from "./ui/index.js";
import { field, action, submit, message, pager } from "./commercial-ui.js";
import { facts, note, selectField, managementLabel } from "./management-ui.js";
const { ref, reactive, h, onMounted, onUnmounted, nextTick } = window.Vue;
const readable = (value) =>
  ({ "financial_movement.recorded": "Money record saved", "financial_movement": "Money record", FINANCIAL: "Money movements" })[value] || String(value || "")
    .replace(/[._]/g, " ")
    .toLowerCase();
export const AuditPanel = {
  props: {
    mode: { type: String, required: true },
    tenants: { type: Array, default: () => [] },
    canPlatform: { type: Boolean, default: true },
    canSupport: { type: Boolean, default: false },
  },
  setup(props) {
    const view = ref("normal"),
      events = ref([]),
      selected = ref(null),
      loading = ref(false),
      error = ref(""),
      nextCursor = ref(null);
    const filters = reactive({
      from: "",
      to: "",
      category: "",
      action: "",
      actor: "",
      resource_type: "",
      resource_public_id: "",
      correlation_id: "",
    });
    const supportTenants = ref(props.tenants),
      supportSearch = ref(""),
      supportSearchLoading = ref(false),
      supportPagination = ref({ page: 1, per_page: 25, total: 0, total_pages: 0 });
    const support = reactive({
      tenant_public_id: "",
      shop_public_id: "",
      reason: "",
      access_id: "",
      tenant_name: "",
      shop_name: "",
    });
    let generation = 0,
      supportSearchGeneration = 0,
      alive = true;
    const seconds = ref(0);
    let deadline = 0, timer, pendingExit = "";
    const resetFilters = () => Object.keys(filters).forEach(key => { filters[key] = ""; });

    function clearReview() {
      generation++;
      supportSearchGeneration++;
      clearInterval(timer);
      seconds.value = deadline = 0;
      events.value = [];
      selected.value = nextCursor.value = null;
      loading.value = supportSearchLoading.value = false;
      supportTenants.value = [];
      supportSearch.value = "";
      resetFilters();
      Object.keys(support).forEach(key => { support[key] = ""; });
    }

    function expire() {
      clearReview();
      error.value = "Support access ended. Choose a shop and confirm a new review if needed.";
    }

    function tick() {
      if (!deadline) return;
      seconds.value = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
      if (!seconds.value) expire();
    }

    // Subtract request time. A later response must never extend the original deadline.
    function bind(scope, started) {
      if (scope.tenant_public_id !== support.tenant_public_id || scope.shop_public_id !== support.shop_public_id ||
          (support.access_id && scope.access_id !== support.access_id) || scope.purpose !== "AUDIT_DIAGNOSTIC_READ" ||
          !scope.access_id || !Number.isFinite(scope.remaining_seconds) || scope.remaining_seconds <= 0) {
        expire();
        return false;
      }
      Object.assign(support, scope);
      deadline = Math.min(deadline || Infinity, started + scope.remaining_seconds * 1000);
      clearInterval(timer);
      timer = setInterval(tick, 1000);
      tick();
      return !!support.access_id;
    }

    async function exitSupport() {
      const id = pendingExit || support.access_id;
      clearReview();
      const request = generation;
      loading.value = true;
      error.value = "";
      try {
        if (id) await phaseOneApi.exitSupport(id);
        if (!alive || request !== generation) return;
        pendingExit = "";
        loading.value = false;
        changeView(!props.canPlatform);
      } catch {
        if (!alive || request !== generation) return;
        pendingExit = id;
        loading.value = false;
        error.value = "Records cleared. The server did not confirm exit. Retry exit or sign out.";
      }
    }

    function leavePage() {
      const id = pendingExit || support.access_id;
      if (id) {
        clearReview();
        phaseOneApi.exitSupport(id).catch(() => {});
      }
    }
    onUnmounted(() => {
      window.removeEventListener("pagehide", leavePage);
      document.removeEventListener("visibilitychange", tick);
      leavePage();
      clearInterval(timer);
      alive = false;
      generation++;
      supportSearchGeneration++;
      Object.keys(support).forEach((key) => {
        support[key] = "";
      });
    });
    async function searchSupportTenants(pageNumber = 1) {
      const request = ++supportSearchGeneration;
      supportSearchLoading.value = true;
      if (pageNumber === 1) {
        supportTenants.value = [];
        supportPagination.value = { page: 1, per_page: 25, total: 0, total_pages: 0 };
        support.tenant_public_id = "";
        support.shop_public_id = "";
      }
      error.value = "";
      try {
        const response = await phaseOneApi.platformOperations({
          q: supportSearch.value.trim(),
          page: pageNumber,
          per_page: 25,
        });
        if (!alive || request !== supportSearchGeneration) return;
        supportTenants.value = (response.data.items || [])
          .filter(item => item.shop && item.shop.public_id)
          .map(item => ({
            public_id: item.tenant_public_id,
            legal_or_business_name: item.business_name,
            shop_public_id: item.shop.public_id,
            shop_name: item.shop.name,
          }));
        supportPagination.value = response.data.pagination;
      } catch (failure) {
        if (alive && request === supportSearchGeneration) error.value = message(failure);
      } finally {
        if (alive && request === supportSearchGeneration) supportSearchLoading.value = false;
      }
    }
    onMounted(() => {
      window.addEventListener("pagehide", leavePage);
      document.addEventListener("visibilitychange", tick);
      if (props.mode === "platform" && !props.canPlatform) changeView(true);
      else load();
    });
    const authorized = () =>
      props.mode === "owner" || view.value === "normal" || !!support.access_id;
    async function load(reset = true) {
      if (loading.value || pendingExit) return;
      if (deadline && Date.now() >= deadline) return expire();
      if (
        props.mode === "platform" &&
        view.value === "support" &&
        !props.canSupport
      ) {
        error.value =
          "Your Admin access does not include shop support activity.";
        return;
      }
      tick();
      const started = Date.now();
      const request = ++generation;
      loading.value = true;
      error.value = "";
      try {
        let response;
        if (props.mode === "platform" && view.value === "support") {
          const payload = support.access_id
            ? {
                access_id: support.access_id,
                filters: {
                  ...filters,
                  cursor: reset ? null : nextCursor.value,
                },
              }
            : {
                tenant_public_id: support.tenant_public_id,
                shop_public_id: support.shop_public_id,
                reason: support.reason,
                filters: { ...filters },
              };
          response = await phaseOneApi.supportAudit(payload);
          if (!alive || request !== generation) {
            if (!payload.access_id && response.data.support?.access_id)
              phaseOneApi.exitSupport(response.data.support.access_id).catch(() => {});
            return;
          }
          if (!bind(response.data.support, started)) return;
        } else {
          const params = new URLSearchParams(
            Object.entries(filters).filter(([, value]) => value),
          );
          if (!reset && nextCursor.value)
            params.set("cursor", nextCursor.value);
          const query = params.size ? `?${params}` : "";
          response =
            props.mode === "owner"
              ? await phaseOneApi.auditOwner(query)
              : await phaseOneApi.platformAudit(query);
        }
        if (!alive || request !== generation) return;
        events.value = reset
          ? response.data.events
          : [...events.value, ...response.data.events];
        nextCursor.value = response.data.next_cursor;
        selected.value = null;
      } catch (failure) {
        if (alive && request === generation) {
          if (view.value === "support" && [401, 403].includes(failure.status)) clearReview();
          selected.value = null;
          error.value = message(failure);
        }
      } finally {
        if (alive && request === generation) loading.value = false;
      }
    }
    async function openDetail(event) {
      if (loading.value || !authorized()) return;
      if (deadline && Date.now() >= deadline) return expire();
      tick();
      const started = Date.now();
      const request = ++generation;
      loading.value = true;
      error.value = "";
      try {
        const response =
          props.mode === "owner"
            ? await phaseOneApi.auditOwnerDetail(event.public_id)
            : view.value === "support"
              ? await phaseOneApi.supportAuditDetail(event.public_id, {
                  access_id: support.access_id,
                })
              : await phaseOneApi.platformAuditDetail(event.public_id);
        if (!alive || request !== generation) return;
        if (view.value === "support" && !bind(response.data.support, started)) return;
        selected.value = response.data.event || response.data;
      } catch (failure) {
        if (alive && request === generation) {
          if (view.value === "support" && [401, 403].includes(failure.status)) clearReview();
          selected.value = null;
          error.value = message(failure);
        }
      } finally {
        if (alive && request === generation) loading.value = false;
      }
    }
    function changeView(supportMode) {
      if (loading.value || pendingExit || support.access_id || (supportMode ? !props.canSupport : !props.canPlatform)) return;
      clearReview();
      view.value = supportMode ? "support" : "normal";
      error.value = "";
      if (supportMode) {
        supportSearch.value = "";
        searchSupportTenants(1);
        nextTick(() => document.getElementById("support-shop-search")?.focus());
      } else load();
    }
    function drill(key, value) {
      if (!value || loading.value || !authorized()) return;
      selected.value = null;
      resetFilters();
      filters[key] = value;
      load();
    }

    function banner() {
      return h("aside", { class: "sticky-top bg-body border border-warning rounded p-2 text-break", "aria-label": "Support review" }, [
        h("strong", "Read-only support · " + support.tenant_name + " · " + support.shop_name),
        h("div", support.operator + " · Activity diagnosis · " + support.shop_public_id),
        h("div", "Ends " + support.expires_at + " · " + Math.floor(seconds.value / 60) + ":" +
          String(seconds.value % 60).padStart(2, "0") + " remaining"),
        action("Exit support", exitSupport, false, "btn-outline-danger"),
      ]);
    }

    function filterForm() {
      if (!authorized()) return null;
      return h(
        "form",
        {
          class: "commercial-filters audit-filters",
          onSubmit: (event) => {
            event.preventDefault();
            load();
          },
        },
        [
          ...[
            ["from", "From (UTC date)", "date"],
            ["to", "To (UTC date)", "date"],
            ["category", "Activity group"],
            ["action", "Action"],
            ["actor", "Person"],
            ["resource_type", "Record type"],
            ["resource_public_id", "Record reference"],
            ["correlation_id", "Support reference"],
          ].map(([key, label, type]) =>
            field(
              `activity-${key}`,
              label,
              filters[key],
              (value) => {
                nextCursor.value = null;
                filters[key] = key === "category" ? value.toUpperCase() : value;
              },
              { type: type || "text", disabled: loading.value },
            ),
          ),
          submit("Find activity", loading.value, {
            loading: loading.value,
            icon: "search",
          }),
          action(
            "Clear filters",
            () => {
              Object.keys(filters).forEach((key) => {
                filters[key] = "";
              });
              nextCursor.value = null;
              load();
            },
            loading.value,
          ),
        ],
      );
    }
    return () =>
      h(
        "section",
        {
          class: "management-screen trading-screen ui-scope",
          "aria-busy": loading.value,
        },
        [
          h("h2", props.mode === "owner" ? "Shop activity" : "Admin activity"),
          h("p", props.mode === "owner" ? "See who changed a record, when it happened and why." :
            view.value === "normal" ? "Platform records only. Select support to investigate one shop." :
            "Activity diagnosis only. You cannot change shop records here."),
          pendingExit && action("Retry exit", exitSupport, loading.value),
          props.mode === "platform" && !support.access_id && !pendingExit &&
            h("div", { class: "ui-actions" }, [
              props.canPlatform && action("Admin activity", () => changeView(false), loading.value),
              props.canSupport &&
                action(
                  "View a shop’s activity for support",
                  () => changeView(true),
                  loading.value,
                  "btn-outline-primary",
                  { icon: "activity" },
                ),
            ]),
          props.mode === "platform" &&
            view.value === "support" &&
            !support.access_id && !pendingExit &&
            props.canSupport &&
            h(
              "form",
              {
                class: "commercial-form",
                onSubmit: (event) => {
                  event.preventDefault();
                  load();
                },
              },
              [
                note(
                  "Choose one shop and explain why. Access lasts up to 15 minutes and ends when your verification expires. Leave out private details and passwords.",
                ),
                field(
                  "support-shop-search",
                  "Find a shop",
                  supportSearch.value,
                  (value) => {
                    supportSearch.value = value;
                    support.tenant_public_id = "";
                    support.shop_public_id = "";
                  },
                  { type: "search", disabled: loading.value || supportSearchLoading.value, onKeydown: event => {
            if (event.key === "Enter") {
              event.preventDefault();
              searchSupportTenants(1);
            }
          } },
                ),
                action(
                  "Search shops",
                  () => searchSupportTenants(1),
                  loading.value || supportSearchLoading.value,
                  "btn-outline-primary",
                ),
                supportSearchLoading.value && h(UiLoading, { label: "Searching shops…" }),
                selectField(
                  "support-shop",
                  "Shop to support",
                  support.tenant_public_id,
                  (value) => {
                    support.tenant_public_id = value;
                    support.shop_public_id =
                      supportTenants.value.find((item) => item.public_id === value)
                        ?.shop_public_id || "";
                  },
                  [
                    ["", "Choose a shop"],
                    ...supportTenants.value.map((item) => [
                      item.public_id,
                      item.legal_or_business_name + " · " + item.shop_name,
                    ]),
                  ],
                  { required: true, disabled: loading.value || supportSearchLoading.value },
                ),
                supportPagination.value.total_pages > 1 &&
                  pager(supportPagination.value, loading.value || supportSearchLoading.value, searchSupportTenants),
                !supportSearchLoading.value && !supportTenants.value.length &&
                  note("No matching Shops were found. Change the search and try again."),
                field(
                  "support-shop-reference",
                  "Shop reference",
                  support.shop_public_id,
                  () => {},
                  { readonly: true },
                ),
                field(
                  "support-reason",
                  "Why do you need support access?",
                  support.reason,
                  (value) => {
                    support.reason = value;
                  },
                  {
                    multiline: true,
                    maxlength: 500,
                    required: true,
                    disabled: loading.value,
                  },
                ),
                submit("Confirm support access", loading.value || supportSearchLoading.value || !support.reason.trim() || !support.shop_public_id, {
                  loading: loading.value,
                }),
              ],
            ),
          support.access_id && banner(),
          filterForm(),
          error.value && note(error.value, "error"),
          loading.value && h(UiLoading, { label: "Loading activity…" }),
          !loading.value &&
            !error.value &&
            !events.value.length &&
            authorized() &&
            h(UiEmptyState, {
              title: "No matching activity",
              message: "Try another date or clear the filters.",
            }),
          ...events.value.map((event) =>
            h("article", { class: "commercial-card", key: event.public_id }, [
              h("div", { class: "trading-task-header" }, [
                h("h3", readable(event.action_code)),
                h(UiBadge, { label: readable(event.category) }),
              ]),
              h(
                "p",
                `${event.actor?.name || readable(event.actor_type)} · ${event.occurred_at} UTC`,
              ),
              h(
                "p",
                `${readable(event.resource_type)} · ${event.resource_public_id || "No reference"}`,
              ),
              action(
                "View activity details",
                () => openDetail(event),
                loading.value,
                "btn-outline-primary",
                { icon: "activity" },
              ),
            ]),
          ),
          nextCursor.value &&
            action(
              "Load more activity",
              () => load(false),
              loading.value,
              "btn-outline-primary",
              { loading: loading.value },
            ),
          h(
            UiSheet,
            {
              open: !!selected.value,
              title: "Activity details",
              placement: "end",
              busy: loading.value,
              "onUpdate:open": (open) => {
                if (!open) selected.value = null;
              },
            },
            {
              default: () => {
                const event = selected.value;
                if (!event) return [];
                return [
                  support.access_id && banner(),
                  facts([
                    ...(event.scope ? [["Scope", managementLabel(event.scope)]] : []),
                    ["Action", readable(event.action_code)],
                    ["Group", readable(event.category)],
                    ["Person", event.actor?.name || "Not shown"],
                    [
                      "Account role",
                      event.actor?.authority
                        ? managementLabel(event.actor.authority)
                        : "Not shown",
                    ],
                    [
                      "Record",
                      `${readable(event.resource_type)} ${event.resource_public_id || ""}`,
                    ],
                    ["Happened at", event.occurred_at],
                    ["Saved at", event.created_at],
                    ...(props.mode === "owner" ? [["Reason", event.reason || "Not provided"]] : []),
                  ]),
                  h(
                    UiAccordion,
                    { title: "Support details" },
                    {
                      default: () => [
                        facts([
                          ["Exact action code", event.action_code],
                          ["Support reference", event.correlation_id],
                          ["Caused by record", event.caused_by_public_id],
                        ]),
                        event.change_metadata &&
                          h(
                            "pre",
                            { class: "audit-metadata" },
                            JSON.stringify(event.change_metadata, null, 2),
                          ),
                      ],
                    },
                  ),
                  props.mode === "platform" && h("div", { class: "ui-actions" }, [
                    event.correlation_id && action("Find this request", () => drill("correlation_id", event.correlation_id), loading.value),
                    event.resource_public_id && action("Find this record", () => drill("resource_public_id", event.resource_public_id), loading.value),
                    event.actor_type === "USER" && event.actor?.name && action("Find this person", () => drill("actor", event.actor.name), loading.value),
                  ]),
                  h("h3", "Related activity"),
                  event.related_events?.length
                    ? h(
                        "ul",
                        event.related_events.map((row) =>
                          h(
                            "li",
                            { key: row.public_id || row.occurred_at },
                            props.mode === "platform" ? [action(readable(row.action_code) + " · " + row.occurred_at,
                              () => openDetail(row), loading.value)] : readable(row.action_code) + " · " + row.occurred_at,
                          ),
                        ),
                      )
                    : h(
                        "p",
                        "No related activity is available with your current access.",
                      ),
                ];
              },
            },
          ),
        ].filter(Boolean),
      );
  },
};
