<template>
  <div class="main-header">
    <!-- PER-DEVICE LICENSE GATE (desktop only): full-screen block when this computer isn't licensed. -->
    <div v-if="licenseGate" class="license-gate-overlay">
      <div class="license-gate-card">
        <i :class="licenseGate.blocked ? 'i-Lock-2 text-danger' : 'i-Key text-primary'" class="license-gate-icon"></i>
        <h4 class="mb-2">{{ licenseGate.title }}</h4>
        <p class="text-muted mb-3">{{ licenseGate.reason }}</p>

        <div v-if="!licenseGate.blocked">
          <input v-model="licenseKeyInput" type="text" class="form-control text-center text-monospace mb-2"
            placeholder="ABCD-EFGH-JKLM-NPQR" autocomplete="off" spellcheck="false"
            @keydown.enter.prevent="submitActivation" :disabled="activating"
            style="letter-spacing:2px; text-transform:uppercase;">
          <div v-if="activateError" class="text-danger small mb-2">{{ activateError }}</div>
          <button class="btn btn-primary btn-block" :disabled="activating" @click="submitActivation">
            {{ activating ? "Activating…" : "Activate this computer" }}
          </button>
          <div class="text-muted small mt-2">Each computer needs its own key. Ask your administrator if you don't have one.</div>
        </div>
        <div v-else>
          <button class="btn btn-outline-secondary" :disabled="activating" @click="refreshSyncStatus">Re-check</button>
        </div>
      </div>
    </div>

    <div class="logo">
       <router-link to="/app/dashboard">
        <span class="tn-logo-tile">
          <img :src="(currentUser.logo && currentUser.logo !== 'logo-default.png') ? '/images/'+currentUser.logo : '/images/techsols-pos-logo-trans.png?v=2'" alt="logo">
        </span>
       </router-link>
    </div>

    <div @click="sideBarToggle" class="menu-toggle">
      <div></div>
      <div></div>
      <div></div>
    </div>

    <!-- Horizontal main navigation (replaces the left sidebar) -->
    <top-menu />

    <div class="hm-spacer"></div>

    <!-- Super-admin controls live in their own bar (SuperAdminBar.vue), not here. -->

    <div class="header-part-right">
      <!-- Offline mode (Phase 6): connectivity badge → Pending Sync page -->
      <router-link to="/app/offline/pending" class="net-badge" :class="netBadge.cls"
        title="Connection status — click to see offline / pending sales">
        <i :class="netBadge.icon"></i>
        <span class="net-badge-text">{{ netBadge.text }}</span>
        <span v-if="netPending" class="net-badge-count">{{ netPending }}</span>
      </router-link>

      <!-- DESKTOP install only: cloud-sync status. Click to sync now. Hidden on the
           browser/cloud app (role != desktop). -->
      <a v-if="syncStatus.role === 'desktop'" class="net-badge" :class="syncBadge.cls"
        :title="syncBadge.title" @click="syncNow(false)">
        <i :class="syncBusy ? 'i-Repeat-2' : syncBadge.icon"></i>
        <span class="net-badge-text">{{ syncBusy ? 'Syncing…' : syncBadge.text }}</span>
        <span v-if="syncStatus.pending" class="net-badge-count">{{ syncStatus.pending }}</span>
      </a>

      <!-- DESKTOP install only: a newer signed code version is available on the cloud -->
      <a v-if="syncStatus.role === 'desktop' && updateInfo.available" class="net-badge is-update"
        :title="'Update ' + updateInfo.version + ' available — click for details'" @click="showUpdate = true">
        <i class="i-Download"></i>
        <span class="net-badge-text">Update {{ updateInfo.version }}</span>
      </a>
      <b-modal v-model="showUpdate" hide-footer size="md" :title="'Update available — ' + updateInfo.version">
        <p style="font-size:13px" class="mb-2">
          A new version (<strong>{{ updateInfo.version }}</strong>) is available
          (you have {{ updateInfo.local }}). ~{{ updateInfo.size_mb }} MB.
        </p>
        <div v-if="updateInfo.changelog" class="border rounded p-2 mb-3" style="font-size:12px; white-space:pre-wrap; max-height:180px; overflow:auto">{{ updateInfo.changelog }}</div>
        <div v-if="updateDone" class="alert alert-success" style="font-size:13px">
          ✔ Update downloaded. <strong>Close and reopen the app</strong> to apply it (your data is kept).
        </div>
        <b-button v-else block variant="primary" :disabled="updateBusy" @click="doUpdate">
          <i :class="updateBusy ? 'i-Repeat-2' : 'i-Download'" class="mr-1"></i>
          {{ updateBusy ? 'Downloading…' : 'Download update now' }}
        </b-button>
        <p class="text-muted mt-2 mb-0" style="font-size:11px">
          Downloads now (app stays usable); applies on the next restart. Your sales/data are not touched.
        </p>
      </b-modal>

      <!-- POS button hidden on request (the Full POS is still reachable via Sales menu / Ctrl+Q).
           To restore, uncomment this block.
      <router-link
        v-if="currentUserPermissions && currentUserPermissions.includes('Pos_view')"
        class="btn btn-outline-primary tn-sm btn-rounded"
        to="/app/pos"
      >
      <span class="ul-btn__text ml-1">POS</span>
      </router-link>
      -->
      <!-- Manual backup: an admin downloads a .sql backup of this shop's data straight to their PC. -->
      <a
        v-if="currentUserPermissions && currentUserPermissions.includes('permissions_view')"
        href="#" class="btn btn-outline-primary tn-sm btn-rounded ml-1"
        :class="{ disabled: backupBusy }"
        title="Download a backup of your shop's data to this computer"
        @click.prevent="downloadBackup"
      >
        <!-- Keep the label fixed as "Backup" (only swap the icon to a spinner while working) so the
             button never changes width — a wider "Backing up…" was pushing the nav and overlapping
             the Online badge onto the Alerts menu. -->
        <i :class="backupBusy ? 'i-Loading' : 'i-Data-Backup'"></i>
        <span class="ul-btn__text ml-1">Backup</span>
      </a>
      <!-- Phone-scan nudge: items scanned from a paired phone while the till isn't open. Clicking
           opens Quick Sale, where each phone's scans appear in its own bill tab. -->
      <router-link
        v-if="scanPendingCount > 0 && $featureOn('phone_scanner')"
        class="scan-nudge-badge" to="/app/sales/sale"
        title="Items scanned from a phone — open the till">
        📱 {{ scanPendingCount }} scanned
      </router-link>
      <!-- Full screen toggle -->
      <i class="i-Full-Screen header-icon d-none d-sm-inline-block" @click="handleFullScreen"></i>
      <!-- Grid menu Dropdown -->

      <div class="dropdown"        
       v-if="show_language"
      >
        <b-dropdown
          id="dropdown"
          text="Dropdown Button"
          class="m-md-2 d-none  d-md-block"
          toggle-class="text-decoration-none"
          no-caret
          variant="link"
        >
          <template slot="button-content">
            <i
              class="i-Globe text-muted header-icon"
              role="button"
              id="dropdownMenuButton"
              data-toggle="dropdown"
              aria-haspopup="true"
              aria-expanded="false"
            ></i>
          </template>
          <vue-perfect-scrollbar
            :settings="{ suppressScrollX: true, wheelPropagation: false }"
            ref="myData"
            class="dropdown-menu-right rtl-ps-none notification-dropdown ps scroll"
          >
            <div class="menu-icon-grid">
              <a @click="SetLocal('en')">
                <i title="en" class="flag-icon flag-icon-squared flag-icon-gb"></i> English
              </a>
              <a @click="SetLocal('fr')">
                <i title="fr" class="flag-icon flag-icon-squared flag-icon-fr"></i>
                <span class="title-lang">French</span>
              </a>
              <a @click="SetLocal('ar')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-sa"></i>
                <span class="title-lang">Arabic</span>
              </a>
              <a @click="SetLocal('tur')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-tr"></i>
                <span class="title-lang">Turkish</span>
              </a>

              <a @click="SetLocal('sm_ch')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-cn"></i>
                <span class="title-lang">Simplified Chinese</span>
              </a>

              <a @click="SetLocal('thai')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-th"></i>
                <span class="title-lang">Thaï</span>
              </a>

              <a @click="SetLocal('hn')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-in"></i>
                <span class="title-lang">Hindi</span>
              </a>

              <a @click="SetLocal('de')">
                <i title="de" class="flag-icon flag-icon-squared flag-icon-de"></i>
                <span class="title-lang">German</span>
              </a>
              <a @click="SetLocal('es')">
                <i title="es" class="flag-icon flag-icon-squared flag-icon-es"></i>
                <span class="title-lang">Spanish</span>
              </a>
              <a @click="SetLocal('it')">
                <i title="it" class="flag-icon flag-icon-squared flag-icon-it"></i>
                <span class="title-lang">Italien</span>
              </a>
              <a @click="SetLocal('Ind')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-id"></i>
                <span class="title-lang">Indonesian</span>
              </a>

              <a @click="SetLocal('tr_ch')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-cn"></i>
                <span class="title-lang">Traditional Chinese</span>
              </a>

              <a @click="SetLocal('ru')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-ru"></i>
                <span class="title-lang">Russian</span>
              </a>

              <a @click="SetLocal('vn')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-vn"></i>
                <span class="title-lang">Vietnamese</span>
              </a>

              <a @click="SetLocal('kr')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-kr"></i>
                <span class="title-lang">Korean</span>
              </a>
             
              <a @click="SetLocal('ba')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-bd"></i>
                <span class="title-lang">Bangla</span>
              </a>

              <a @click="SetLocal('br')">
                <i title="pt" class="flag-icon flag-icon-squared flag-icon-pt"></i>
                <span class="title-lang">Portuguese</span>
              </a>

               <a @click="SetLocal('da')">
                <i title="sa" class="flag-icon flag-icon-squared flag-icon-dk"></i>
                <span class="title-lang">Danish</span>
              </a>

            </div>
          </vue-perfect-scrollbar>
        </b-dropdown>
      </div>
      <!-- Notificaiton -->
      <div class="dropdown">
        <b-dropdown
          id="dropdown-1" 
          text="Dropdown Button"
          class="m-md-2 badge-top-container d-none  d-sm-inline-block"
          toggle-class="text-decoration-none"
          no-caret
          variant="link"
        >
          <template slot="button-content" >
            <span class="badge badge-primary" v-if="bellCount > 0">{{ bellCount }}</span>
            <i class="i-Bell text-muted header-icon"></i>
          </template>
          <!-- Notification dropdown -->
          <vue-perfect-scrollbar
            :settings="{ suppressScrollX: true, wheelPropagation: false }"
            :class="{ open: getSideBarToggleProperties.isSideNavOpen }"
            ref="myData"
            class="dropdown-menu-right rtl-ps-none notification-dropdown ps scroll"
          >
            <div class="dropdown-item d-flex" v-if="notifs_alert > 0">
              <div class="notification-icon">
                <i class="i-Bell text-primary mr-1"></i>
              </div>
              <div class="notification-details flex-grow-1"
              v-if="currentUserPermissions && currentUserPermissions.includes('Reports_quantity_alerts')">
               <router-link  tag="a" to="/app/reports/quantity_alerts" >
                <p class="text-small text-muted m-0">
                  {{notifs_alert}} {{$t('ProductQuantityAlerts')}}
                  </p>
               </router-link>
              </div>
            </div>

            <!-- Stock edited by staff (last 24h) → nudge the admin to review it on the Alerts page. -->
            <div class="dropdown-item d-flex" v-if="stockChangeCount > 0">
              <div class="notification-icon">
                <i class="i-Pen-5 text-warning mr-1"></i>
              </div>
              <div class="notification-details flex-grow-1">
                <router-link tag="a" to="/app/daily_alerts">
                  <p class="text-small m-0">{{ stockChangeCount }} stock change{{ stockChangeCount === 1 ? '' : 's' }} by staff</p>
                  <p class="text-small text-muted m-0">In the last 24 hours — tap to review</p>
                </router-link>
              </div>
            </div>

            <!-- Desktop CODE self-updater: surface an available update as a notification too, not
                 just the top-bar badge. Clicking it opens the same download/changelog modal. -->
            <div class="dropdown-item d-flex" v-if="updateAvailable" @click="showUpdate = true" style="cursor:pointer">
              <div class="notification-icon">
                <i class="i-Download text-primary mr-1"></i>
              </div>
              <div class="notification-details flex-grow-1">
                <p class="text-small m-0">Update {{ updateInfo.version }} available</p>
                <p class="text-small text-muted m-0">Click to download &amp; install</p>
              </div>
            </div>

            <div class="dropdown-item text-muted text-small" v-if="bellCount === 0">
              No new notifications
            </div>

          </vue-perfect-scrollbar>
        </b-dropdown>
      </div>
      <!-- Notificaiton End -->

      <!-- User avatar dropdown -->
      <div class="dropdown">
        <b-dropdown
          id="dropdown-1"
          text="Dropdown Button"
          class="m-md-2 user col align-self-end d-md-block"
          toggle-class="text-decoration-none"
          no-caret
          variant="link"
        >
          <template slot="button-content" >
            <img
              :src="(currentUser.logo && currentUser.logo !== 'logo-default.png') ? '/images/'+currentUser.logo : '/images/avatar/'+currentUser.avatar"
              id="userDropdown"
              alt
              data-toggle="dropdown"
              aria-haspopup="true"
              aria-expanded="false"
            >
          </template>

          <div class="dropdown-menu-right" aria-labelledby="userDropdown">
            <div class="dropdown-header">
              <i class="i-Lock-User mr-1"></i> <span >{{currentUser.username}}</span>
            </div>
            <router-link to="/app/profile" class="dropdown-item">{{$t('profil')}}</router-link>
            <router-link
              v-if="currentUserPermissions && currentUserPermissions.includes('setting_system')"
              to="/app/settings/System_settings"
              class="dropdown-item"
            >{{$t('Settings')}}</router-link>
            <a v-if="pinEnrolled && !netOnline" class="dropdown-item" href="#" @click.prevent="lockApp">Lock (offline PIN)</a>
            <a class="dropdown-item" href="#" @click.prevent="logoutUser">{{$t('logout')}}</a>
          </div>
        </b-dropdown>
      </div>
    </div>
  </div>

  <!-- header top menu end -->
</template>
<script>
import Util from "./../../../utils";
// import Sidebar from "./Sidebar";
import { isMobile } from "mobile-device-detect";
import { mapGetters, mapActions } from "vuex";
import { mixin as clickaway } from "vue-clickaway";
import pinLock from "../../../offline/pinLock";
// import { setTimeout } from 'timers';
import FlagIcon from "vue-flag-icon";
import TopMenu from "./TopMenu";

export default {
  mixins: [clickaway],
  components: {
    FlagIcon,
    TopMenu
  },

  data() {

    return {
      backupBusy: false,     // manual "Backup" button in-progress flag
      scanPendingCount: 0,   // phone scans waiting to be pulled (shows the "N scanned" nudge)
      stockChangeCount: 0,   // stock edits by OTHER staff in the last 24h (bell notification for the admin)
      langs: [
        "en",
        "fr",
        "ar",
        "de",
        "es",
        "it",
        "Ind",
        "thai",
        "tr_ch",
        "sm_ch",
        "tur",
        "ru",
        "hn",
        "vn",
        "kr",
        "ba",
        "br",
        "da",
      ],
      
      isDisplay: true,
      isStyle: true,
      isSearchOpen: false,
      isMouseOnMegaMenu: true,
      isMegaMenuOpen: false,
      is_Load:false,
      saCompanies: [],   // super-admin company switcher list

      // Desktop cloud-sync status (role=cloud on the browser app => widget hidden).
      syncStatus: { role: "cloud", online: true, pending: 0, failed: 0, skipped: 0, synced: 0, last_synced_at: null, last_skipped: null, last_error: null, license_ok: true, license_status: "active", license_reason: null },
      // Per-device license gate overlay (desktop only)
      licenseKeyInput: "",
      activating: false,
      activateError: null,
      syncBusy: false,
      syncStatusTimer: null,
      syncPushTimer: null,

      // Desktop CODE self-updater: "Update available" badge + changelog modal.
      updateInfo: { available: false, version: null, local: null, changelog: "", size_mb: 0, staged: false },
      showUpdate: false,
      updateBusy: false,
      updateDone: false,
      updateTimer: null,

    };
  },

  mounted() {
    // preload companies for the super-admin switcher button
    if (this.currentUser && this.currentUser.is_super_admin) {
      this.loadSaCompanies();
    }

    // Desktop cloud-sync: show status + keep draining the outbox while the app is open.
    this.refreshSyncStatus();
    this.syncStatusTimer = setInterval(() => this.refreshSyncStatus(), 20000);     // poll status
    this.syncPushTimer   = setInterval(() => this.syncNow(true), 45000);           // push+pull every 45s (safe: skips while offline)

    // Instant sync on reconnect: the browser fires 'online' the moment the network returns — re-probe
    // cloud reachability right away so the status flips and the reconnect sync (above) fires with no lag.
    this._onlineHandler = () => this.refreshSyncStatus();
    window.addEventListener("online", this._onlineHandler);

    // Desktop code updater: check for a newer signed version now + every 5 min.
    this.checkUpdate();
    this.updateTimer = setInterval(() => this.checkUpdate(), 300000);

    // Phone-scan nudge: how many phone scans are waiting (so a badge invites opening the till).
    // Skipped on the Quick Sale page itself (it drains them directly) — see checkScanPending.
    this.checkScanPending();
    this.scanPendingTimer = setInterval(() => this.checkScanPending(), 15000);

    // Admin notification: stock edits by staff in the last 24h (bell badge).
    this.loadStockChangeCount();
    this.stockChangeTimer = setInterval(() => this.loadStockChangeCount(), 60000);
  },

  beforeDestroy() {
    if (this.syncStatusTimer) clearInterval(this.syncStatusTimer);
    if (this.syncPushTimer) clearInterval(this.syncPushTimer);
    if (this.updateTimer) clearInterval(this.updateTimer);
    if (this.scanPendingTimer) clearInterval(this.scanPendingTimer);
    if (this.stockChangeTimer) clearInterval(this.stockChangeTimer);
    if (this._onlineHandler) window.removeEventListener("online", this._onlineHandler);
  },
 
   computed: {
     
     ...mapGetters([
       "currentUser",
      "getSideBarToggleProperties",
      "currentUserPermissions",
      "show_language",
      "notifs_alert",
    ]),

    // Offline mode (Phase 6): the always-visible connectivity badge.
    netOnline() { return this.$store.getters["offline/isOnline"]; },
    netSyncing() { return this.$store.getters["offline/offlineSyncing"]; },
    netPending() { return this.$store.getters["offline/offlinePendingCount"]; },
    netBadge() {
      // DESKTOP app: the LOCAL server is always reachable, so a local connectivity badge can
      // never show "Offline". Show INTERNET/cloud reachability instead (syncStatus.online), so
      // the shopkeeper sees "Offline" when they lose internet. This is DISPLAY ONLY — the app
      // keeps working locally (netOnline, which drives the sale path, is unchanged), and sales
      // just queue in the outbox until the connection returns.
      if (this.syncStatus.role === "desktop") {
        if (!this.syncStatus.online) return { cls: "is-offline", icon: "i-Wifi", text: "Offline" };
        return { cls: "is-online", icon: "i-Wifi", text: "Online" };
      }
      if (!this.netOnline) return { cls: "is-offline", icon: "i-Wifi", text: "Offline" };
      if (this.netSyncing) return { cls: "is-syncing", icon: "i-Data-Upload", text: "Syncing…" };
      if (this.netPending) return { cls: "is-syncing", icon: "i-Data-Upload", text: "Pending" };
      return { cls: "is-online", icon: "i-Wifi", text: "Online" };
    },

    // Offline PIN-unlock: only show "Lock" when the user has enrolled a PIN for this device.
    pinEnrolled() { return pinLock.pinEnrolledSync(); },

    // Desktop code self-updater surfaced in the bell: true when a newer signed version is ready.
    updateAvailable() {
      return this.syncStatus && this.syncStatus.role === "desktop"
        && this.updateInfo && this.updateInfo.available;
    },
    // Bell badge count = product-quantity alerts + staff stock edits + (1 if a code update is available).
    bellCount() {
      return (Number(this.notifs_alert) || 0) + (Number(this.stockChangeCount) || 0) + (this.updateAvailable ? 1 : 0);
    },

    // Desktop cloud-sync badge appearance.
    syncBadge() {
      const s = this.syncStatus;
      // A wrong/stranded sync token (crossed-token) means NOTHING can ever sync until it is
      // corrected — show a distinct, actionable badge rather than a generic "Sync error" that
      // only appears after items have already burned their retries.
      if (s.token_ok === false) {
        return { cls: "is-offline", icon: "i-Close", text: "Setup needed",
          title: (s.token_reason || "This install's sync token is invalid.") + " Re-download this site's Data pack or contact your administrator." };
      }
      if (s.failed) {
        return { cls: "is-offline", icon: "i-Close", text: "Sync error",
          title: "Some items could not sync: " + (s.last_error || "unknown error") + ". Click to retry." };
      }
      if (s.pending) {
        return { cls: "is-syncing", icon: "i-Data-Upload", text: "Pending",
          title: s.pending + " item(s) waiting to sync to the cloud. Click to sync now." };
      }
      // Some ops were permanently skipped (e.g. a duplicate the cloud already has). That is NOT a
      // sync error — the sync is healthy — so show the calm "Synced" badge with a small note, never
      // the red "Sync error".
      if (s.skipped) {
        return { cls: "is-online", icon: "i-Cloud", text: "Synced",
          title: s.skipped + " change(s) couldn't be applied and were skipped" + (s.last_skipped ? (": " + s.last_skipped) : "") + ". Everything else is synced." };
      }
      return { cls: "is-online", icon: "i-Cloud", text: "Synced",
        title: (s.last_synced_at ? ("Last synced " + s.last_synced_at) : "All data is synced to the cloud") + ". Click to sync now." };
    },

    // Per-device license gate. Shows a full-screen overlay on a desktop install when this computer
    // is not licensed — either it needs an activation key, or its key was blocked by the admin.
    licenseGate() {
      const s = this.syncStatus;
      if (s.role !== "desktop" || s.license_ok !== false) return null;
      const blocked = s.license_status === "blocked";
      return {
        blocked,
        title: blocked ? "This POS has been deactivated" : "Activate this computer",
        reason: s.license_reason || (blocked
          ? "Your administrator has blocked this computer. Contact them to restore access."
          : "Enter the activation key your administrator gave you for THIS computer."),
      };
    },

  },

  watch: {
    // The switcher is a persistent layout component that loads companies once on mount. If the app
    // first booted while offline / the DB was down, that fetch failed and the list showed "No sites"
    // until a full reload. Reload it the moment connectivity returns so it self-heals (opening the
    // dropdown also reloads via @show).
    netOnline(isOnline) {
      if (isOnline && this.currentUser && this.currentUser.is_super_admin) {
        this.loadSaCompanies();
      }
    },
  },

  methods: {
    // Manual backup: download a .sql backup of this shop's data straight to the admin's computer.
    downloadBackup() {
      if (this.backupBusy) return;
      this.backupBusy = true;
      window.axios.get("shop-backup/download", { responseType: "blob" })
        .then((resp) => {
          const url = URL.createObjectURL(new Blob([resp.data], { type: "application/sql" }));
          const a = document.createElement("a");
          a.href = url;
          a.download = "backup-" + new Date().toISOString().slice(0, 10) + ".sql";
          document.body.appendChild(a); a.click(); a.remove();
          URL.revokeObjectURL(url);
          if (this.$bvToast) this.$bvToast.toast("Backup downloaded to this computer.", { variant: "success", solid: true, title: "Backup" });
        })
        .catch(() => {
          if (this.$bvToast) this.$bvToast.toast("Could not create the backup.", { variant: "danger", solid: true, title: "Backup" });
        })
        .then(() => { this.backupBusy = false; });
    },
    // Poll how many phone scans are waiting. The badge invites opening the till. We skip while the
    // user is ON Quick Sale (it drains scans itself, so a count there would be misleading) and when
    // offline. Fails silent (feature off → 403 → count stays 0 → no badge).
    checkScanPending() {
      try {
        if (!navigator.onLine) { this.scanPendingCount = 0; return; }
        if (this.$route && /\/app\/sales\/sale/.test(this.$route.path)) { this.scanPendingCount = 0; return; }
        window.axios.get("scan/pending-count")
          .then(({ data }) => { this.scanPendingCount = (data && data.count) ? data.count : 0; })
          .catch(() => { this.scanPendingCount = 0; });
      } catch (e) { this.scanPendingCount = 0; }
    },
    // Admin notification: count of stock quantity edits by OTHER staff in the last 24h.
    // The endpoint is permission-gated, so a cashier simply gets 0 (403 → ignored).
    loadStockChangeCount() {
      try {
        if (!navigator.onLine) return;
        window.axios.get("alerts/stock-changes-count")
          .then(({ data }) => { this.stockChangeCount = (data && data.count) ? data.count : 0; })
          .catch(() => { this.stockChangeCount = 0; });
      } catch (e) { this.stockChangeCount = 0; }
    },

    ...mapActions([
      "changeSecondarySidebarProperties",
      "changeSidebarProperties",
      "changeThemeMode",
      "logout",
      "lock",
    ]),

    logoutUser() {
      this.$store.dispatch("logout");
    },

    // Offline PIN-unlock: hide the session behind the unlock screen (keeps the cache + PIN).
    lockApp() {
      this.lock();
    },

    // ----- Super-admin company switcher -----
    loadSaCompanies() {
      window.axios.get("super-admin/companies").then(({ data }) => {
        this.saCompanies = data.companies || [];
      }).catch(() => {});
    },
    selectCompany(c) {
      // "View as company": sets the elite_view_company cookie (NO login/impersonation).
      // Super-admin stays super-admin; data views filter to this company after reload.
      window.axios.post(`super-admin/select-company/${c.id}`).then(() => {
        window.location.href = "/app/dashboard";
      }).catch((e) => {
        this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || "Could not select site", { variant: "danger", solid: true, title: "View site" });
      });
    },
    selectAllCompanies() {
      // clear the filter -> super-admin sees all companies again
      window.axios.post("super-admin/select-company/0").then(() => {
        window.location.href = "/app/super-admin/companies";
      }).catch(() => {
        window.location.href = "/app/super-admin/companies";
      });
    },

    // ----- Per-device license activation (desktop) -----
    submitActivation() {
      const key = (this.licenseKeyInput || "").trim();
      if (!key) { this.activateError = "Enter your activation key."; return; }
      this.activating = true;
      this.activateError = null;
      window.axios.post("license/desktop-activate", { key }).then(({ data }) => {
        this.activating = false;
        if (data && data.ok) {
          this.licenseKeyInput = "";
          this.refreshSyncStatus(); // clears the overlay
        } else {
          this.activateError = (data && data.message) || "Activation failed.";
        }
      }).catch((e) => {
        this.activating = false;
        this.activateError = (e.response && e.response.data && e.response.data.message) || "Could not reach the activation server.";
      });
    },

    // ----- Desktop cloud-sync -----
    refreshSyncStatus() {
      const wasOnline = this.syncStatus.online;
      window.axios.get("sync/status").then(({ data }) => {
        if (data) {
          this.syncStatus = data;
          // Instant sync on reconnect: the moment cloud reachability flips offline -> online,
          // drain the outbox + pull right away instead of waiting for the next push timer.
          if (data.role === "desktop" && data.online && wasOnline === false) {
            this.syncNow(true);
          }
        }
      }).catch(() => {});
    },
    // Desktop code updater: ask the LOCAL server whether a newer SIGNED version is on the cloud.
    checkUpdate() {
      window.axios.get("code/update-status").then(({ data }) => {
        if (data) this.updateInfo = Object.assign({}, this.updateInfo, data);
      }).catch(() => {});
    },
    // Download + stage the update (applies on next restart). Idempotent.
    doUpdate() {
      if (this.updateBusy) return;
      this.updateBusy = true;
      window.axios.post("code/update-download").then(({ data }) => {
        if (data && data.staged) {
          this.updateDone = true;
          this.updateInfo.staged = true;
        } else {
          this.$bvToast.toast((data && data.message) || "Could not download the update — please try again.",
            { title: "Update", variant: "warning", solid: true });
        }
      }).catch(() => {
        this.$bvToast.toast("Could not reach the cloud to download the update.",
          { title: "Update", variant: "warning", solid: true });
      }).then(() => { this.updateBusy = false; });
    },
    // silent=true for the background timer (no toast); false for the user's click.
    syncNow(silent) {
      if (this.syncStatus.role !== "desktop" || this.syncBusy) return;
      // Don't attempt a push/pull while the cloud is unreachable — it would just fail. The data is
      // already safe in the outbox and will drain the moment we reconnect (instant-sync above).
      if (!this.syncStatus.online) {
        if (!silent) {
          this.$bvToast.toast("You're offline — your data is safe and will sync automatically when the connection returns.",
            { title: "Cloud sync", variant: "warning", solid: true });
        }
        return;
      }
      this.syncBusy = true;
      window.axios.post("sync/push_now").then(({ data }) => {
        if (data) this.syncStatus = Object.assign({}, this.syncStatus, data);
        if (!silent) {
          const pending = (data && data.pending) || 0;
          const skipped = (data && data.skipped) || 0;
          let msg, variant;
          if (pending) { msg = pending + " item(s) still pending — will keep retrying."; variant = "warning"; }
          else if (data && data.failed) { msg = "Some items could not sync — will keep retrying."; variant = "warning"; }
          else if (skipped) { msg = skipped + " change(s) couldn't be applied and were skipped (e.g. a duplicate). Everything else is synced."; variant = "info"; }
          else { msg = "All data is synced to the cloud."; variant = "success"; }
          this.$bvToast.toast(msg, { title: "Cloud sync", variant: variant, solid: true });
        }
      }).catch(() => {
        if (!silent) {
          this.$bvToast.toast("Could not reach the cloud right now — your data is safe and will sync automatically.",
            { title: "Cloud sync", variant: "warning", solid: true });
        }
      }).then(() => { this.syncBusy = false; });
    },

    SetLocal(locale) {
      this.$i18n.locale = locale;
      this.$store.dispatch("language/setLanguage", locale);
      Fire.$emit("ChangeLanguage");
    },

    handleFullScreen() {
      Util.toggleFullScreen();
    },
    logoutUser() {
      this.logout();
    },

    closeMegaMenu() {
      this.isMegaMenuOpen = false;
    },
    toggleMegaMenu() {
      this.isMegaMenuOpen = !this.isMegaMenuOpen;
    },
    toggleSearch() {
      this.isSearchOpen = !this.isSearchOpen;
    },

    sideBarToggle(el) {
      if (
        this.getSideBarToggleProperties.isSideNavOpen &&
        this.getSideBarToggleProperties.isSecondarySideNavOpen &&
        isMobile
      ) {
        this.changeSidebarProperties();
        this.changeSecondarySidebarProperties();
      } else if (
        this.getSideBarToggleProperties.isSideNavOpen &&
        this.getSideBarToggleProperties.isSecondarySideNavOpen
      ) {
        this.changeSecondarySidebarProperties();
      } else if (this.getSideBarToggleProperties.isSideNavOpen) {
        this.changeSidebarProperties();
      } else if (
        !this.getSideBarToggleProperties.isSideNavOpen &&
        !this.getSideBarToggleProperties.isSecondarySideNavOpen &&
        !this.getSideBarToggleProperties.isActiveSecondarySideNav
      ) {
        this.changeSidebarProperties();
      } else if (
        !this.getSideBarToggleProperties.isSideNavOpen &&
        !this.getSideBarToggleProperties.isSecondarySideNavOpen
      ) {

        this.changeSidebarProperties();
        this.changeSecondarySidebarProperties();
      }
    }
  }
};
</script>




<style>
/* Phone-scan nudge badge in the top bar. */
.scan-nudge-badge {
  display: inline-flex; align-items: center; gap: 4px;
  background: #6a2c91; color: #fff; border-radius: 16px;
  padding: 4px 12px; font-size: 12.5px; font-weight: 700; margin: 0 6px;
  text-decoration: none; animation: scanNudgePulse 1.6s ease-in-out infinite;
}
.scan-nudge-badge:hover { color: #fff; background: #58206f; }
@keyframes scanNudgePulse { 0%,100% { box-shadow: 0 0 0 0 rgba(106,44,145,.5); } 50% { box-shadow: 0 0 0 6px rgba(106,44,145,0); } }

/* Per-device license gate overlay — covers the whole app until this computer is activated. */
.license-gate-overlay {
  position: fixed;
  inset: 0;
  z-index: 20000;
  background: rgba(244, 245, 247, 0.97);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}
.license-gate-card {
  background: #fff;
  border-radius: 12px;
  box-shadow: 0 10px 40px rgba(0, 0, 0, 0.18);
  padding: 32px 28px;
  max-width: 420px;
  width: 100%;
  text-align: center;
}
.license-gate-icon { font-size: 54px; display: block; margin-bottom: 10px; }

/* Make the super-admin "Select Company" header button match the "Add Company" pill.
   High specificity (.main-header) + !important to beat the theme's header button rules. */
.main-header .sa-company-switcher > .btn.dropdown-toggle,
.main-header .sa-company-switcher > button.dropdown-toggle {
  padding: 12px 26px !important;
  border-radius: 40px !important;
  font-size: 15px !important;
  font-weight: 600 !important;
  height: auto !important;
  min-height: 0 !important;
  line-height: 1.3 !important;
  display: inline-flex !important;
  align-items: center !important;
  box-shadow: 0 4px 10px rgba(102,63,227,.25) !important;
}
.main-header .sa-company-switcher > .btn.dropdown-toggle i {
  font-size: 17px !important;
  margin-right: 6px !important;
}
.main-header .sa-company-switcher .dropdown-menu {
  border-radius: 12px;
  padding: 6px 0;
  min-width: 250px;
  box-shadow: 0 6px 20px rgba(0,0,0,.12);
}
.main-header .sa-company-switcher .dropdown-item { padding: 8px 16px; }

/* Offline mode (Phase 6): connectivity badge in the top bar */
.net-badge { display:inline-flex; align-items:center; gap:6px; height:32px; padding:0 12px;
  border-radius:40px; font-size:13px; font-weight:700; margin-right:12px; text-decoration:none;
  border:1px solid transparent; white-space:nowrap; }
.net-badge i { font-size:15px; }
.net-badge .net-badge-count { background:rgba(0,0,0,.15); border-radius:20px; padding:0 7px; font-size:11px; }
.net-badge.is-online  { background:#e7f8ee; color:#1e9e57; border-color:#bfe9d0; }
.net-badge.is-offline { background:#fff4e5; color:#b25a00; border-color:#ffd8a8; }
.net-badge.is-syncing { background:#eaf1ff; color:#2f6bff; border-color:#c9dbff; }

/* ===== Responsive top bar: tighten the right-side cluster as the viewport
   narrows so the nav + status badges + POS button share one row without the
   connectivity badge overlapping the last menu item (e.g. Quotation). ===== */
@media (max-width: 1500px){
  .main-header .header-part-right .user { margin-right: .75rem; }
  .net-badge { margin-right: 8px; padding: 0 10px; }
}
@media (max-width: 1150px){
  /* icon-only connectivity badge on small screens */
  .net-badge .net-badge-text { display: none; }
  .net-badge { padding: 0 9px; margin-right: 6px; }
}
/* In-between band (1401–1550px): the full horizontal menu is still shown but the
   row is cramped, so shrink the status cluster (Online/Sync badges + Backup label)
   to icons-only so it can never overlap the last menu item. Below 1400px the menu
   itself collapses to a hamburger (see TopMenu.vue), which frees the whole row, so
   the badge text + "Backup" label return there. */
@media (min-width: 1400.01px) and (max-width: 1550px){
  .net-badge .net-badge-text { display: none; }
  .main-header .header-part-right .ul-btn__text { display: none; }
  .net-badge { padding: 0 9px; margin-right: 6px; }
}

/* Header logo on a clean white tile (fits the shop logo or the Techsols default). Overrides the
   theme's forced 60x60 square so the wide logo isn't squished. */
.main-header .logo { width: auto !important; }
.main-header .logo .tn-logo-tile {
  display: inline-flex; align-items: center; justify-content: center;
  background: #fff; border-radius: 10px; padding: 5px 10px; box-shadow: 0 1px 3px rgba(16,24,40,.08);
}
.main-header .logo .tn-logo-tile img {
  width: auto !important; height: auto !important; max-height: 40px; max-width: 150px; display: block;
}
/* Mobile: much smaller logo tile so the cramped header row (logo + menu + icons + POS + avatar)
   fits without overflowing/overlapping. */
@media (max-width: 700px) {
  .main-header .logo { width: auto !important; margin-right: 2px; padding: 0 !important; }
  .main-header .logo .tn-logo-tile { padding: 3px 5px; box-shadow: none; }
  .main-header .logo .tn-logo-tile img { max-height: 24px; max-width: 72px; }
}
@media (max-width: 420px) {
  .main-header .logo .tn-logo-tile img { max-height: 22px; max-width: 62px; }
}
</style>
