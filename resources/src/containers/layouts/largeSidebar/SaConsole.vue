<template>
  <div class="sac" :class="{ 'sac--open': mobileOpen }">
    <!-- Dark left sidebar -->
    <aside class="sac-side">
      <div class="sac-brand">
        <img :src="logoSrc" class="sac-logo" alt="logo"/>
        <div class="sac-brand-txt">
          <div class="sac-brand-name">Techsols POS</div>
          <div class="sac-brand-sub">Super Admin</div>
        </div>
      </div>

      <nav class="sac-nav">
        <div class="sac-group">Platform</div>
        <router-link class="sac-link" to="/app/super-admin/overview"><i class="i-Bar-Chart"></i><span>Overview</span></router-link>
        <router-link class="sac-link" to="/app/super-admin/companies"><i class="i-Shop-2"></i><span>Customers</span></router-link>
        <router-link class="sac-link" to="/app/super-admin/subscriptions"><i class="i-Credit-Card"></i><span>Subscriptions</span></router-link>
        <router-link class="sac-link" to="/app/super-admin/admins"><i class="i-Administrator"></i><span>Admin Management</span></router-link>

        <div class="sac-group">Configuration</div>
        <router-link class="sac-link" to="/app/super-admin/feature-control"><i class="i-Gears"></i><span>Feature Control</span></router-link>
        <router-link class="sac-link" to="/app/super-admin/branding"><i class="i-Photo-2"></i><span>Branding</span></router-link>
        <router-link class="sac-link" to="/app/super-admin/software-updates"><i class="i-Download"></i><span>Software Updates</span></router-link>
      </nav>

      <div class="sac-foot">
        <b-dropdown dropup block variant="dark" class="sac-site" toggle-class="sac-site-toggle" menu-class="sac-site-menu" no-caret @show="loadSaCompanies">
          <template #button-content>
            <i class="i-Building mr-1"></i>
            <span class="sac-site-label">{{ viewingName || 'All Sites' }}</span>
          </template>
          <b-dropdown-header>View a site's data (you stay Super Admin)</b-dropdown-header>
          <b-dropdown-item @click="selectAllCompanies"><i class="i-Globe mr-1"></i> <strong>All Sites</strong></b-dropdown-item>
          <b-dropdown-divider></b-dropdown-divider>
          <b-dropdown-item v-for="c in saCompanies" :key="c.id" @click="selectCompany(c)">
            <strong>{{ c.name }}</strong>
            <span class="text-muted" style="font-size:11px"> — {{ c.products_count }}p · {{ c.sales_count }}s</span>
          </b-dropdown-item>
          <b-dropdown-item v-if="!saCompanies.length" disabled>No sites</b-dropdown-item>
        </b-dropdown>

        <div class="sac-user">
          <span class="sac-ava">{{ initials }}</span>
          <div class="sac-user-txt">
            <div class="sac-user-name">{{ userName }}</div>
            <div class="sac-user-role">Platform admin</div>
          </div>
        </div>
        <div class="sac-foot-links">
          <a href="/app/dashboard" class="sac-foot-link"><i class="i-Home1"></i> POS</a>
          <a href="#" class="sac-foot-link" @click.prevent="doLogout"><i class="i-Power-2"></i> Logout</a>
        </div>
      </div>
    </aside>

    <!-- Main area -->
    <div class="sac-main">
      <div class="sac-topbar">
        <button class="sac-burger" @click="mobileOpen = !mobileOpen"><i class="i-Menu"></i></button>
        <div class="sac-topbar-title">Customer Management</div>
        <div class="sac-topbar-right">
          <span v-if="viewingName" class="sac-viewing">Viewing: <strong>{{ viewingName }}</strong></span>
          <a href="/app/dashboard" class="sac-back"><i class="i-Arrow-Left"></i> Back to POS</a>
        </div>
      </div>
      <div class="sac-content">
        <slot/>
      </div>
    </div>

    <div class="sac-overlay" @click="mobileOpen = false"></div>
  </div>
</template>

<script>
import { mapGetters, mapActions } from "vuex";

export default {
  name: "SaConsole",
  data() { return { saCompanies: [], mobileOpen: false }; },
  computed: {
    ...mapGetters(["currentUser"]),
    userName() {
      const u = this.currentUser || {};
      return [u.firstname, u.lastname].filter(Boolean).join(" ") || u.username || "Super Admin";
    },
    initials() {
      const u = this.currentUser || {};
      const a = (u.firstname || u.username || "S")[0];
      const b = u.lastname ? u.lastname[0] : "";
      return (a + b).toUpperCase();
    },
    logoSrc() {
      const u = this.currentUser || {};
      return u.logo ? "/images/" + u.logo : "/images/logo-default.png";
    },
    viewingName() { return this.currentUser && this.currentUser.viewing_company_name; },
  },
  watch: {
    $route() { this.mobileOpen = false; },
  },
  methods: {
    ...mapActions(["logout"]),
    loadSaCompanies() {
      window.axios.get("super-admin/companies").then(({ data }) => { this.saCompanies = data.companies || []; }).catch(() => {});
    },
    selectCompany(c) {
      window.axios.post(`super-admin/select-company/${c.id}`).then(() => { window.location.href = "/app/dashboard"; })
        .catch((e) => this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || "Could not select site", { variant: "danger", solid: true, title: "View site" }));
    },
    selectAllCompanies() {
      window.axios.post("super-admin/select-company/0").then(() => { window.location.href = "/app/super-admin/companies"; })
        .catch(() => { window.location.href = "/app/super-admin/companies"; });
    },
    doLogout() { this.logout(); },
  },
};
</script>

<style>
.sac { min-height: 100vh; background: #f6f7f9; }

/* Sidebar */
.sac-side {
  position: fixed; top: 0; left: 0; bottom: 0; width: 248px; z-index: 1050;
  background: #0d1017; color: #cbd2e0; display: flex; flex-direction: column;
  border-right: 1px solid #171b24;
}
.sac-brand { display: flex; align-items: center; gap: 11px; padding: 20px 20px 16px; }
.sac-logo { width: 38px; height: 38px; border-radius: 9px; object-fit: contain; background: #fff; padding: 2px; }
.sac-brand-name { font-weight: 700; color: #fff; font-size: 15px; line-height: 1.1; }
.sac-brand-sub { font-size: 11px; color: #7b8498; letter-spacing: .04em; text-transform: uppercase; }

.sac-nav { flex: 1 1 auto; overflow-y: auto; padding: 6px 12px; }
.sac-group { font-size: 10px; text-transform: uppercase; letter-spacing: .08em; color: #5b6478; margin: 16px 10px 6px; font-weight: 700; }
.sac-link {
  display: flex; align-items: center; gap: 11px; padding: 9px 12px; border-radius: 9px;
  color: #aab2c5; text-decoration: none; font-size: 13.5px; font-weight: 600; margin-bottom: 2px;
  transition: background .15s, color .15s; position: relative;
}
.sac-link i { font-size: 17px; width: 20px; text-align: center; }
.sac-link:hover { background: #171c27; color: #fff; }
.sac-link.router-link-active { background: linear-gradient(90deg, rgba(47,107,255,.22), rgba(47,107,255,.08)); color: #fff; }
.sac-link.router-link-active::before {
  content: ""; position: absolute; left: -12px; top: 8px; bottom: 8px; width: 3px; border-radius: 0 3px 3px 0; background: #2f6bff;
}

/* Footer */
.sac-foot { padding: 12px; border-top: 1px solid #171b24; }
.sac-site-toggle { width: 100%; text-align: left; background: #171c27 !important; border: 1px solid #222838 !important; color: #cbd2e0 !important; border-radius: 9px !important; padding: 9px 12px !important; font-size: 13px !important; font-weight: 600 !important; }
.sac-site-toggle:hover { background: #1d2331 !important; }
.sac-site-label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sac-site-menu { min-width: 224px; border-radius: 12px; box-shadow: 0 10px 30px rgba(0,0,0,.4); }
.sac-user { display: flex; align-items: center; gap: 10px; padding: 12px 6px 8px; }
.sac-ava { width: 34px; height: 34px; border-radius: 50%; background: #2f6bff; color: #fff; font-weight: 700; font-size: 12px; display: flex; align-items: center; justify-content: center; flex: none; }
.sac-user-name { color: #fff; font-size: 13px; font-weight: 600; line-height: 1.1; }
.sac-user-role { color: #7b8498; font-size: 11px; }
.sac-foot-links { display: flex; gap: 8px; margin-top: 4px; }
.sac-foot-link { flex: 1; text-align: center; color: #aab2c5; font-size: 12px; font-weight: 600; padding: 7px; border-radius: 8px; background: #141821; text-decoration: none; transition: .15s; }
.sac-foot-link:hover { background: #1d2331; color: #fff; }

/* Main */
.sac-main { margin-left: 248px; min-height: 100vh; display: flex; flex-direction: column; }
.sac-topbar { height: 60px; background: #fff; border-bottom: 1px solid #eceef2; display: flex; align-items: center; gap: 14px; padding: 0 26px; position: sticky; top: 0; z-index: 40; }
.sac-topbar-title { font-size: 16px; font-weight: 700; color: #1f2733; }
.sac-topbar-right { margin-left: auto; display: flex; align-items: center; gap: 14px; }
.sac-viewing { font-size: 12px; color: #8a94a6; }
.sac-back { font-size: 13px; font-weight: 600; color: #2f6bff; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
.sac-back:hover { color: #1f52e0; }
.sac-burger { display: none; border: 0; background: transparent; font-size: 20px; color: #475467; }
.sac-content { padding: 26px; flex: 1 1 auto; }
/* The console provides the page chrome; hide the in-page breadcrumb to avoid duplication. */
.sac-content .breadcrumb, .sac-content .main-breadcrumb { display: none !important; }

.sac-overlay { display: none; }

@media (max-width: 992px) {
  .sac-side { transform: translateX(-100%); transition: transform .2s ease; }
  .sac--open .sac-side { transform: translateX(0); }
  .sac-main { margin-left: 0; }
  .sac-burger { display: inline-flex; }
  .sac--open .sac-overlay { display: block; position: fixed; inset: 0; background: rgba(0,0,0,.4); z-index: 1040; }
}
</style>
