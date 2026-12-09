<template>
  <div v-if="Loading">
    <router-view></router-view>


    <customizer v-if="show_language && !isPosPage"></customizer>
  </div>
</template>


<script>
import { mapActions, mapGetters } from "vuex";

export default {
  data() {
    return {
      Loading:false,
    };
  },
  computed: {
    
    ...mapGetters(["getThemeMode","isAuthenticated","show_language"]),
    themeName() {
      return this.getThemeMode.dark ? "dark-theme" : " ";
    },
    rtl() {
      return this.getThemeMode.rtl ? "rtl" : " ";
    },

    isPosPage() {
      return this.$route.path === '/app/pos';
    },
    // Live connectivity (offline store). Used to bounce off server-only pages when offline.
    netOnline() {
      return this.$store.getters["offline/isOnline"];
    },
  },

  watch: {
    // Net dropped WHILE the user is working → DON'T yank them away. They stay on whatever page
    // they're on (offline reads serve the cached copy; the page shows its own "offline" state).
    // (We only bounce to the offline POS on a FRESH load that STARTS offline — see mounted().)
    netOnline(v) {
      // intentionally no redirect on going offline mid-session
    },
  },

  metaInfo() {
    // Per-tenant browser-tab title from the logged-in company's name (falls back to a
    // neutral "POS" before the user context loads / when not set).
    const cu = this.$store.getters.currentUser;
    const appName = (cu && cu.company_name) ? cu.company_name : "POS";
    return {
      // if no subcomponents specify a metaInfo.title, this title will be used
      title: appName,
      // all titles will be injected into this template
      titleTemplate: "%s | " + appName,
      bodyAttrs: {
        class: [this.themeName, "text-left"]
      },
      htmlAttrs: {
        dir: this.rtl
      },
      
    };
  },
methods:{
    ...mapActions([
      "refreshUserPermissions",
    ]),
    // If we're offline and on a page that needs the server, send the user to Quick Sale
    // (the offline-capable POS). Offline-OK pages: Quick Sale, POS, Pending Sync, Purchase.
    redirectIfOfflineUnsupported() {
      var p = (this.$route && this.$route.path) || "";
      var ok = /^\/app\/(sales\/sale|pos|offline\/pending|purchases\/create)\b/.test(p);
      if (p.indexOf("/app") === 0 && !ok) {
        this.$router.push("/app/sales/sale").catch(function () {});
      }
    },
},

 beforeMount() {
        // The slim phone scanner (/m) authenticates itself with its own confined pairing token and
        // must NOT trigger the app-wide permission load — that token deliberately 403s on
        // get_user_auth (it's limited to the mobile endpoints). The scan page handles its own auth.
        // The customer price-check page (/cp) is fully public (no account at all) — same skip.
        if (!/^\/(m|cp)(\/|$)/.test(window.location.pathname)) this.refreshUserPermissions();
        setTimeout(() => this.Loading= true, 300);
  },

 mounted() {
        // Already offline at load? Bounce to the POS once the app is up.
        var self = this;
        this.$nextTick(function () {
          if (self.netOnline === false) self.redirectIfOfflineUnsupported();
        });
  }

};
</script>

