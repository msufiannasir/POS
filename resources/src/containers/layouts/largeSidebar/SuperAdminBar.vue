<template>
  <!-- Dedicated super-admin navbar — a separate bar below the main header, shown
       ONLY to the platform super-admin. Keeps all super-admin controls (platform
       pages + the site switcher) off the business navbar. -->
  <div class="sa-navbar">
    <div class="sa-navbar-inner">
      <span class="sa-navbar-title"><i class="i-Administrator"></i> Super Admin</span>

      <router-link class="sa-link" to="/app/super-admin/overview"><i class="i-Bar-Chart"></i> Overview</router-link>
      <router-link class="sa-link" to="/app/super-admin/companies"><i class="i-Administrator"></i> Sites</router-link>
      <router-link class="sa-link" to="/app/super-admin/subscriptions"><i class="i-Credit-Card"></i> Subscriptions</router-link>
      <router-link class="sa-link" to="/app/super-admin/admins"><i class="i-Lock-User"></i> Admin Management</router-link>
      <router-link class="sa-link" to="/app/super-admin/feature-control"><i class="i-Gears"></i> Feature Control</router-link>
      <router-link class="sa-link" to="/app/super-admin/branding"><i class="i-Photo-2"></i> Branding</router-link>
      <router-link class="sa-link" to="/app/super-admin/software-updates"><i class="i-Download"></i> Software Updates</router-link>

      <div class="sa-spacer"></div>

      <!-- Site switcher ("view as a site's data"; super-admin stays super-admin) -->
      <b-dropdown @show="loadSaCompanies" variant="light" class="sa-site-switcher" toggle-class="btn-rounded" no-caret right>
        <template #button-content>
          <i class="i-Building mr-1"></i>
          <span v-if="currentUser.viewing_company_name">Viewing: {{ currentUser.viewing_company_name }}</span>
          <span v-else>Select Site</span>
        </template>
        <b-dropdown-header>View a site's data (you stay Super Admin)</b-dropdown-header>
        <b-dropdown-item @click="selectAllCompanies" :active="!currentUser.viewing_company_id">
          <i class="i-Globe mr-1"></i> <strong>All Sites</strong>
        </b-dropdown-item>
        <b-dropdown-divider></b-dropdown-divider>
        <b-dropdown-item v-for="c in saCompanies" :key="c.id" @click="selectCompany(c)"
          :active="currentUser.viewing_company_id === c.id">
          <strong>{{ c.name }}</strong>
          <span class="text-muted" style="font-size:11px;"> — {{ c.products_count }} products · {{ c.sales_count }} sales</span>
        </b-dropdown-item>
        <b-dropdown-item v-if="!saCompanies.length" disabled>No sites</b-dropdown-item>
      </b-dropdown>
    </div>
  </div>
</template>

<script>
import { mapGetters } from "vuex";

export default {
  name: "SuperAdminBar",
  data() {
    return { saCompanies: [] };
  },
  computed: {
    ...mapGetters(["currentUser"]),
    netOnline() { return this.$store.getters["offline/isOnline"]; },
  },
  watch: {
    // Self-heal the list if it first loaded while offline.
    netOnline(isOnline) { if (isOnline) this.loadSaCompanies(); },
  },
  mounted() {
    this.loadSaCompanies();
  },
  methods: {
    loadSaCompanies() {
      window.axios.get("super-admin/companies").then(({ data }) => {
        this.saCompanies = data.companies || [];
      }).catch(() => {});
    },
    selectCompany(c) {
      window.axios.post(`super-admin/select-company/${c.id}`).then(() => {
        window.location.href = "/app/dashboard";
      }).catch((e) => {
        this.$bvToast.toast((e.response && e.response.data && e.response.data.message) || "Could not select site",
          { variant: "danger", solid: true, title: "View site" });
      });
    },
    selectAllCompanies() {
      window.axios.post("super-admin/select-company/0").then(() => {
        window.location.href = "/app/super-admin/companies";
      }).catch(() => {
        window.location.href = "/app/super-admin/companies";
      });
    },
  },
};
</script>

<style>
/* Fixed super-admin bar, sitting directly under the 80px main header. */
.sa-navbar {
  position: fixed;
  top: 80px; left: 0; right: 0;
  height: 46px;
  z-index: 99;
  background: linear-gradient(90deg, #0b1c3f 0%, #1b1b52 55%, #6a2c91 100%);
  color: #fff;
  box-shadow: 0 2px 10px rgba(0, 0, 0, 0.14);
}
.sa-navbar-inner { display: flex; align-items: center; height: 100%; padding: 0 20px; gap: 2px; }
.sa-navbar-title {
  font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px;
  opacity: .8; margin-right: 14px; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap;
}
.sa-link {
  display: inline-flex; align-items: center; gap: 6px; color: #fff; text-decoration: none;
  padding: 6px 12px; border-radius: 7px; font-size: 13px; font-weight: 600; white-space: nowrap;
}
.sa-link i { font-size: 15px; }
.sa-link:hover { background: rgba(255, 255, 255, .16); color: #fff; }
.sa-link.router-link-active { background: rgba(255, 255, 255, .22); color: #fff; }
.sa-spacer { flex: 1 1 auto; }
.sa-navbar .sa-site-switcher > .btn.dropdown-toggle,
.sa-navbar .sa-site-switcher > button.dropdown-toggle {
  padding: 5px 16px !important; border-radius: 40px !important;
  font-size: 13px !important; font-weight: 600 !important; height: auto !important;
  background: rgba(255, 255, 255, .95) !important; color: #3b2a66 !important; border: none !important;
  display: inline-flex !important; align-items: center !important;
}
.sa-navbar .sa-site-switcher .dropdown-menu {
  border-radius: 12px; padding: 6px 0; min-width: 260px; box-shadow: 0 8px 24px rgba(0, 0, 0, .22);
}
.sa-navbar .sa-site-switcher .dropdown-item { padding: 8px 16px; }

/* Push the page content down so the sa-bar doesn't cover it. */
.app-admin-wrap.has-sa-bar .main-content-wrap { margin-top: 126px !important; }
@media (max-width: 576px) {
  .sa-navbar { top: 70px; }
  .app-admin-wrap.has-sa-bar .main-content-wrap { margin-top: 116px !important; }
}

/* ---- Mobile / tablet: links + switcher no longer fit on one row, so the bar
   scrolls horizontally (nothing gets clipped) and the title collapses to its
   icon to reclaim space. ---- */
@media (max-width: 992px) {
  .sa-navbar-inner {
    padding: 0 10px; gap: 2px;
    overflow-x: auto; overflow-y: hidden;
    -webkit-overflow-scrolling: touch; scrollbar-width: none;
  }
  .sa-navbar-inner::-webkit-scrollbar { display: none; }
  .sa-navbar-title { font-size: 0; margin-right: 8px; flex: 0 0 auto; }
  .sa-navbar-title i { font-size: 17px; }
  .sa-link { flex: 0 0 auto; padding: 6px 10px; font-size: 12px; }
  .sa-link i { font-size: 14px; }
  .sa-spacer { display: none; }          /* keep the switcher inline in the scroll flow */
  .sa-navbar .sa-site-switcher { flex: 0 0 auto; margin-left: 6px; }
  .sa-navbar .sa-site-switcher > .btn.dropdown-toggle,
  .sa-navbar .sa-site-switcher > button.dropdown-toggle {
    padding: 5px 12px !important; font-size: 12px !important; white-space: nowrap;
  }
}
</style>
