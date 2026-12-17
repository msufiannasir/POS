<template>
  <!-- Super-admin immersive console (dark left sidebar) -->
  <sa-console v-if="isSaConsole">
    <transition name="page" mode="out-in">
      <router-view />
    </transition>
  </sa-console>

  <!-- Normal POS app layout -->
  <div v-else class="app-admin-wrap layout-sidebar-large clearfix" :class="{ 'has-sa-bar': isSuperAdmin, 'has-sub-bar': !!subBanner, 'has-imp-bar': !!impersonatingCompany }">
    <!-- Subscription / trial expiry bar: a FULL-WIDTH strip ABOVE the header (normal document
         flow → it pushes the header down and can never overlap or hide the menu). Shows only
         inside the warning window (last `warn_days`) or once expired. -->
    <div v-if="subBanner" class="sub-expiry-bar" :class="'sub-expiry-' + subBanner.level">
      <span class="sub-expiry-msg">{{ subBanner.icon }} {{ subBanner.text }}</span>
      <button type="button" class="sub-expiry-btn" @click="renewSubscription">{{ subBanner.cta }}</button>
    </div>

    <top-nav />

    <!-- Dedicated super-admin navbar (second row), platform super-admin only -->
    <super-admin-bar v-if="isSuperAdmin" />

    <!-- Impersonation banner: shows a Return-to-super-admin button while impersonating -->
    <div v-if="impersonatingCompany"
         style="position:fixed;top:0;left:0;right:0;z-index:1100;background:#ffb300;color:#212529;
                padding:6px 16px;text-align:center;font-size:13px;font-weight:600;box-shadow:0 2px 6px rgba(0,0,0,.2);">
      👤 You are impersonating <b>{{ impersonatingCompany }}</b>
      <button @click="returnToSuperAdmin"
              style="margin-left:14px;background:#212529;color:#fff;border:none;border-radius:14px;
                     padding:4px 14px;font-size:12px;font-weight:600;cursor:pointer;">
        ← Return to Super Admin
      </button>
    </div>

    <!-- Session-expired banner (Phase 5): shown on reconnect when the token expired while offline
         sales are still queued. The queued sales are safe and upload after re-login. -->
    <div v-if="sessionExpired"
         style="position:fixed;top:0;left:0;right:0;z-index:1100;background:#d9534f;color:#fff;
                padding:8px 16px;text-align:center;font-size:13px;font-weight:600;box-shadow:0 2px 6px rgba(0,0,0,.2);">
      🔒 Your session has expired.
      <template v-if="sessionExpiredPending">
        <b>{{ sessionExpiredPending }}</b> offline sale(s) are saved and will upload after you sign in.
      </template>
      <template v-else>Please sign in again to continue.</template>
      <button @click="goSignIn"
              style="margin-left:14px;background:#fff;color:#d9534f;border:none;border-radius:14px;
                     padding:4px 14px;font-size:12px;font-weight:700;cursor:pointer;">
        Sign in
      </button>
    </div>

    <sidebar />

    <main>
      <div
        :class="{ 'sidenav-open': getSideBarToggleProperties.isSideNavOpen }"
        class="main-content-wrap d-flex flex-column flex-grow-1"
      >
        <!-- Storage "almost full / full" banner (shop only; shows from 85% up). In normal content
             flow so it never fights the fixed header. Never blocks selling — informational. -->
        <div v-if="storageBanner" class="storage-bar" :class="'storage-' + storageBanner.level">
          <span>{{ storageBanner.icon }} {{ storageBanner.text }}</span>
        </div>

        <transition name="page" mode="out-in">
          <router-view />
        </transition>

        <div class="flex-grow-1"></div>
        <appFooter />
      </div>
    </main>

    <!-- AI Voice Assistant (Phase 1, read-only). Self-gates on feature + products_view. -->
    <voice-assistant />
  </div>
</template>

<script>
import Sidebar from "./Sidebar";
import TopNav from "./TopNav";
import SuperAdminBar from "./SuperAdminBar";
import SaConsole from "./SaConsole";
import appFooter from "../common/footer";
import VoiceAssistant from "../../../components/VoiceAssistant.vue";
import axios from "axios";
import { mapGetters, mapActions } from "vuex";

export default {
  components: {
    Sidebar,
    TopNav,
    SuperAdminBar,
    SaConsole,
    appFooter,
    VoiceAssistant,
  },
  data() {
    return {
      // Authoritative impersonation status from the web session (loaded in mounted()).
      serverImpersonation: null,
    };
  },
  computed: {
    ...mapGetters(["getSideBarToggleProperties", "currentUser"]),
    isSuperAdmin() { return !!(this.currentUser && this.currentUser.is_super_admin); },
    // Impersonation banner source. Once the server status has loaded it is authoritative (reliable,
    // not dependent on localStorage). Before it loads we use the localStorage hint set at impersonate
    // time so the banner appears instantly.
    impersonatingCompany() {
      if (this.serverImpersonation) {
        return this.serverImpersonation.impersonating ? (this.serverImpersonation.company || "this shop") : null;
      }
      return localStorage.getItem("impersonating_company") || null;
    },
    // get_user_auth hasn't resolved on first paint, so currentUser is empty for ~2-3s. We use
    // this to tell "user not loaded yet" apart from "loaded and not a super-admin".
    userLoaded() { return !!(this.currentUser && this.currentUser.username); },
    onSuperAdminRoute() { return !!(this.$route && this.$route.meta && this.$route.meta.superAdmin); },
    // Super-admin pages render in a dedicated dark-sidebar console (immersive "Customer
    // Management" dashboard), replacing the POS top bar + purple super-admin bar.
    //
    // Render the console shell whenever we're on a super-admin route AND the user is EITHER a
    // confirmed super-admin OR not loaded yet. The "not loaded yet" case is what kills the
    // 2-3s POS-shell flash on first paint: a super-admin route is only reachable by a
    // super-admin (router guard + backend both enforce it), so optimistically showing the
    // console frame while auth resolves is correct — a non-super-admin is bounced away by the
    // guard the moment auth loads.
    isSaConsole() { return this.onSuperAdminRoute && (this.isSuperAdmin || !this.userLoaded); },
    sessionExpired() { return this.$store.getters["offline/offlineSessionExpired"]; },
    sessionExpiredPending() { return this.$store.getters["offline/offlineSessionExpiredPending"]; },
    // Subscription / trial expiry bar. Returns null unless the shop's plan/trial ends within
    // `warn_days` days (or has already expired). Super-admin + status 'none' => no bar.
    subBanner() {
      const s = this.currentUser && this.currentUser.subscription;
      if (!s || !s.status || s.status === "none") return null;
      const warn = Number(s.warn_days) || 30;
      const days = Number(s.days_left);
      const isTrial = s.status === "trial";
      const kind = isTrial ? "free trial" : "subscription";
      const cta = (s.support_whatsapp || "").replace(/[^0-9]/g, "") ? "Renew / Contact us" : "Contact us to renew";
      if (s.status === "expired") {
        return { level: "danger", icon: "⛔", cta,
          text: "Your " + kind + " has expired. Please renew now to avoid your account being suspended." };
      }
      // A TRIAL always shows its countdown the whole time (so the shop always sees time remaining).
      // A paid subscription only warns inside the last `warn_days` window.
      if (!isFinite(days) || (!isTrial && days > warn)) return null;
      const left = days <= 0 ? "ends today" : (days === 1 ? "ends in 1 day" : "ends in " + days + " days");
      return { level: days <= 3 ? "danger" : "warn", icon: days <= 3 ? "⛔" : "⏳", cta,
        text: "Your " + kind + " " + left + " — please renew to avoid your account being suspended." };
    },
    // Storage "almost full / full" banner. Shows only from 85% up (amber), red at 95%+/over.
    // Reads the snapshot from get_user_auth; null for super-admins (no storage block there).
    storageBanner() {
      const s = this.currentUser && this.currentUser.storage;
      if (!s) return null;
      const pct  = Number(s.percent) || 0;
      const over = !!s.over_limit;
      if (!over && pct < 85) return null;   // plenty of room → no bar
      const used = s.used_human || (s.used_mb + " MB");
      const limit = s.limit_human || (s.limit_mb + " MB");
      if (over) {
        return { level: "danger", icon: "⛔",
          text: "Storage full — " + used + " of " + limit + " used. New photo/file uploads are blocked. Free up space or ask to increase storage." };
      }
      return { level: pct >= 95 ? "danger" : "warn", icon: "⚠️",
        text: "Storage almost full — " + used + " of " + limit + " used (" + pct + "%). Consider freeing space before it fills up." };
    },
  },
  mounted() {
    // Ask the server (web session) whether we are impersonating, so the "Return to Super Admin"
    // banner is reliable regardless of the localStorage hint. Silent on failure.
    axios.get("/super-admin/impersonation-status", { baseURL: "" })
      .then(({ data }) => { this.serverImpersonation = data || { impersonating: false }; })
      .catch(() => { /* keep the localStorage fallback */ });
  },
  methods: {
    goSignIn() { window.location.href = "/login"; },
    // Renew: open WhatsApp to the support number if one is configured, else a "contact support" toast.
    renewSubscription() {
      const s = (this.currentUser && this.currentUser.subscription) || {};
      const phone = (s.support_whatsapp || "").replace(/[^0-9]/g, "");
      const site = (this.currentUser && this.currentUser.username) || "my shop";
      const msg = "Hello, I would like to renew my Techsols POS subscription for " + site + ".";
      if (phone) {
        window.open("https://wa.me/" + phone + "?text=" + encodeURIComponent(msg), "_blank");
      } else {
        this.$bvToast.toast("Please contact Techsols POS support to renew your subscription.",
          { title: "Renew subscription", variant: "info", solid: true });
      }
    },
    returnToSuperAdmin() {
      axios.post("/super-admin/stop-impersonate", {}, { baseURL: '' }).then(({ data }) => {
        localStorage.removeItem("impersonating_company");
        window.location.href = (data && data.redirect) || "/app/super-admin/companies";
      }).catch(() => {
        // even if the session already expired, clear the flag and go back
        localStorage.removeItem("impersonating_company");
        window.location.href = "/app/super-admin/companies";
      });
    },
  },
};
</script>
<style>
/* ---- Subscription / trial expiry bar ----
   A FULL-WIDTH strip pinned to the very top of the viewport (position:fixed), ABOVE the
   fixed header. The header itself is `position:fixed` in this theme and the content is
   cleared by `.main-content-wrap { margin-top:80px }`. So when the bar is present we push
   the fixed header DOWN by the bar height and add that height to the content offset — this
   way the bar never overlaps or hides the header, and nothing floats while scrolling.
   These offsets apply ONLY under `.has-sub-bar`, so users/super-admins without the bar are
   completely unaffected. */
.sub-expiry-bar {
  position: fixed; top: 0; left: 0; right: 0; z-index: 1101;
  height: 44px; display: flex; align-items: center; justify-content: center; gap: 16px;
  padding: 0 20px; font-size: 13.5px; font-weight: 700; text-align: center;
  box-shadow: 0 2px 6px rgba(0,0,0,.12);
}
.sub-expiry-warn   { background: #fff3cd; color: #8a5a00; border-bottom: 1px solid #ffe08a; }
.sub-expiry-danger { background: #fdecec; color: #b42318; border-bottom: 1px solid #f3b4ae; }
.sub-expiry-msg { line-height: 1.2; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sub-expiry-btn {
  background: #b42318; color: #fff; border: none; border-radius: 16px; padding: 5px 16px;
  font-size: 12.5px; font-weight: 800; cursor: pointer; white-space: nowrap; flex: 0 0 auto;
}
.sub-expiry-warn .sub-expiry-btn { background: #8a5a00; }
.sub-expiry-btn:hover { opacity: .92; }
/* Make room for the 44px bar: the fixed header drops below it, content clears both. */
.has-sub-bar .main-header { top: 44px !important; }
.has-sub-bar .main-content-wrap { margin-top: 124px !important; }
/* Super-admin second bar (SuperAdminBar) is fixed too in some themes — keep it below the strip. */
.has-sub-bar.has-sa-bar .main-content-wrap { margin-top: 124px !important; }

/* ---- Storage "almost full / full" banner ----
   In NORMAL document flow at the top of the content area (not fixed), so it never fights the
   fixed header/expiry-bar layout. Shop-only, informational — never blocks selling. */
.storage-bar { padding: 10px 16px; margin: 0 0 14px; border-radius: 8px;
  font-size: 13px; font-weight: 600; text-align: center; }
.storage-warn   { background: #fff3cd; color: #8a5a00; border: 1px solid #ffe08a; }
.storage-danger { background: #fdecec; color: #b42318; border: 1px solid #f3b4ae; }

/* Impersonation banner (fixed, ~34px) — drop the fixed header + content below it so it never
   covers the menu. */
.has-imp-bar .main-header { top: 34px !important; }
.has-imp-bar .main-content-wrap { margin-top: 114px !important; }
/* On small screens the banner wraps to two lines (~58px), so drop the header further. */
@media (max-width: 700px) {
  .has-imp-bar .main-header { top: 60px !important; }
  .has-imp-bar .main-content-wrap { margin-top: 140px !important; }
}

/* ---- Horizontal top menu mode ----
   The main navigation now lives in the top header (TopMenu.vue). Hide the old
   left sidebar entirely and let the content use the full width. */
.layout-sidebar-large .sidebar-left,
.layout-sidebar-large .sidebar-left-secondary,
.layout-sidebar-large .sidebar-overlay {
  display: none !important;
}
/* Hamburger toggled the sidebar — no sidebar now, so remove it. */
.layout-sidebar-large .main-header .menu-toggle {
  display: none !important;
}
/* Content is always full width; the sidenav-open shrink no longer applies. */
.layout-sidebar-large .main-content-wrap,
.layout-sidebar-large .main-content-wrap.sidenav-open {
  width: 100% !important;
}
/* Modest fixed gap between the menu and the right-side group (not a growing
   spacer — that's what pushed the cluster to the far edge and left a big hole). */
.layout-sidebar-large .main-header .hm-spacer {
  flex: 0 0 28px;
}
/* Keep the brand logo compact so the menu has room. */
.layout-sidebar-large .main-header .logo { width: auto; padding: 0 8px; flex: 0 0 auto; }
.layout-sidebar-large .main-header .logo img { width: 46px; height: 46px; }

/* Keep the whole header on ONE row and pack items LEFT (the theme's default
   justify-content:space-between is what sprayed big gaps between the logo, the
   menu and the utilities). Logo + menu sit tight on the left; the utility
   cluster is pinned to the right. */
.layout-sidebar-large .main-header { flex-wrap: nowrap; justify-content: flex-start; }
.layout-sidebar-large .main-header .header-part-right {
  margin-left: auto;        /* pin the utility cluster (Online/POS/bell/avatar) to the far right */
  flex: 0 0 auto;           /* never shrink or wrap it */
}
.layout-sidebar-large .main-header .sa-company-switcher,
.layout-sidebar-large .main-header .sa-admin-menu { flex: 0 0 auto; }
/* Compact the super-admin "Super Admin" pill to match "Select Site". */
.main-header .sa-admin-menu > .btn.dropdown-toggle,
.main-header .sa-admin-menu > button.dropdown-toggle {
  padding: 8px 16px !important;
  border-radius: 40px !important;
  font-size: 13px !important;
  font-weight: 600 !important;
  height: auto !important;
  display: inline-flex !important;
  align-items: center !important;
}
.main-header .sa-admin-menu .dropdown-menu {
  border-radius: 12px; padding: 6px 0; min-width: 210px;
  box-shadow: 0 6px 20px rgba(0,0,0,.12);
}
.main-header .sa-admin-menu .dropdown-item { padding: 8px 16px; }
/* Compact the super-admin "Select Site" pill so it fits alongside the menu. */
.main-header .sa-company-switcher > .btn.dropdown-toggle,
.main-header .sa-company-switcher > button.dropdown-toggle {
  padding: 8px 16px !important;
  font-size: 13px !important;
}
</style>