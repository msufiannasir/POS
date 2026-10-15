<template>
  <div>
    <!-- Offline PIN-unlock (Phase 3): show the full-screen unlock screen ONLY when locked AND
         offline. The PIN is offline-only — online always uses the real password login, so the
         overlay must never appear while online (see the offlineIsOnline watcher below). -->
    <offline-unlock v-if="showLockScreen" />

    <template v-else>
    <component :is="getThemeMode.layout"></component>

    <!-- Sub-menu chord popup: shown after `g <section>` for sections with children.
         Pausing lands on the section; pressing an item key opens that item. -->
    <div v-if="navStage === 'section' && navSection" class="nav-sub-pop">
      <div class="nav-sub-title">
        <kbd>{{ secChord(navSection) }}</kbd> {{ navSection.label }} — pick an item:
      </div>
      <div class="nav-sub-grid">
        <div v-for="c in navSection.children" :key="c.key" class="nav-sub-item">
          <kbd>{{ c.key }}</kbd> <span>{{ c.label }}</span>
        </div>
      </div>
      <div class="nav-sub-foot"><kbd>Enter</kbd> or pause → open {{ navSection.label }} · <kbd>Esc</kbd> cancel</div>
    </div>

    <!-- Help overlay (press `?`) -->
    <div v-if="showNavHelp" class="nav-help-overlay" @click="showNavHelp = false">
      <div class="nav-help-box" @click.stop>
        <div class="nav-help-head">
          <strong>Keyboard shortcuts</strong>
          <span class="nav-help-close" @click="showNavHelp = false">&times;</span>
        </div>
        <p class="nav-help-hint">
          <template v-if="navPerKeyCtrl">
            Press <kbd>Ctrl</kbd> + a section key. Sections marked ▸ have items:
            press a plain item key, or pause to open the section.
          </template>
          <template v-else>
            Press <kbd>{{ navLeaderLabel }}</kbd> then a section key. Sections marked ▸ have items:
            press a third key, or pause to open the section.
          </template>
        </p>
        <div class="nav-help-list">
          <div v-for="s in navShortcuts" :key="s.key" class="nav-help-block">
            <div class="nav-help-item">
              <span><kbd>{{ secChord(s) }}</kbd></span>
              <span>{{ s.label }}<template v-if="s.children && s.children.length"> ▸</template></span>
            </div>
            <div v-if="s.children && s.children.length" class="nav-help-children">
              <div v-for="c in s.children" :key="c.key" class="nav-help-child">
                <span><kbd>{{ subChord(s, c) }}</kbd></span>
                <span>{{ c.label }}</span>
              </div>
            </div>
          </div>
        </div>
        <div class="nav-help-foot"><kbd>?</kbd> toggle help · <kbd>Esc</kbd> close</div>
      </div>
    </div>
    </template>
  </div>
</template>

<script>
import { mapGetters, mapActions } from "vuex";
import navConfig from "../../config/nav_shortcuts";
import OfflineUnlock from "./pages/offline/unlock";

export default {
  components: { OfflineUnlock },
  data() {
    return {
      // ---- global "go to section" leader-chord shortcuts (static config) ----
      navShortcuts: navConfig.enabled ? navConfig.shortcuts : [],
      navPerKeyCtrl: !!navConfig.perKeyCtrl,                       // Ctrl+<key> direct (no leader)
      navCtrlLabel: navConfig.ctrlLabel || "Ctrl+",               // per-key chip/overlay prefix
      navLeader: navConfig.leader || "g",
      navLeaderCtrl: !!navConfig.leaderCtrl,                       // leader requires Ctrl
      navLeaderLabel: navConfig.leaderLabel || (navConfig.leader || "g"),
      navStage: null,     // null | 'leader' | 'section'
      navSection: null,   // the section object while awaiting a sub-item key
      navTimer: null,
      showNavHelp: false,
    };
  },
  computed: {
    ...mapGetters(["getThemeMode", "currentUser"]),
    ...mapGetters("offline", ["offlineLocked"]),
    offlineIsOnline() { return this.$store.getters["offline/isOnline"]; },
    // The PIN unlock screen shows ONLY when locked AND offline.
    showLockScreen() { return this.offlineLocked && this.offlineIsOnline === false; },
  },
  watch: {
    // Product rule: online → real login, never the PIN. If the connection returns while locked,
    // leave to the real password login page (queued offline sales still sync after re-login).
    offlineIsOnline(isOnline) {
      if (isOnline && this.offlineLocked) window.location.href = "/login";
    },
  },
  methods: {
    isTypingTarget(el) {
      if (!el) return false;
      const t = el.tagName;
      return t === "INPUT" || t === "TEXTAREA" || t === "SELECT" || el.isContentEditable;
    },
    goPath(path) { if (path && this.$route.path !== path) this.$router.push(path); },
    resetChord() { clearTimeout(this.navTimer); this.navTimer = null; this.navStage = null; this.navSection = null; },
    // Chord label shown in the popup / help overlay.
    // per-key mode: "Ctrl+D" (section) / "Ctrl+P C" (sub-item);
    // leader mode:  "Ctrl+G D"          / "Ctrl+G P C".
    keyCap(k) { return (k || "").toUpperCase(); },   // "d" -> "D", "," -> ","
    secMod(s) {
      const m = (s && (s.mod || navConfig.defaultMod || "ctrl")).toLowerCase();
      if (m === "alt") return "Alt+";
      if (m === "ctrlalt") return "Ctrl+Alt+";
      return this.navCtrlLabel;
    },
    secChord(s) {
      return this.navPerKeyCtrl
        ? (this.secMod(s) + this.keyCap(s.key))
        : (this.navLeaderLabel + " " + this.keyCap(s.key));
    },
    subChord(s, c) {
      return this.navPerKeyCtrl
        ? (this.secMod(s) + this.keyCap(s.key) + " " + this.keyCap(c.key))
        : (this.navLeaderLabel + " " + this.keyCap(s.key) + " " + this.keyCap(c.key));
    },
    // Leader-chord navigation: g -> section [-> item].
    // A section WITH children opens a sub-menu popup: a sub-key opens that item,
    // while pausing (timeout) lands on the section itself. A section WITHOUT
    // children navigates immediately.
    onNavChordKey(e) {
      if (!navConfig.enabled) return;
      if (e.metaKey) return;                          // Meta never used; Ctrl (leader) AND Alt (per-section mod, e.g. Alt+P) allowed

      const key = (e.key || "").toLowerCase();
      const typing = this.isTypingTarget(e.target);

      // per-key mode: <mod>+<section key> navigates directly (no leader chord). This is given
      // PRIORITY over any in-page shortcut (e.g. Quick Sale's Alt+A focus-address) and works
      // even while typing in a field — the top-nav menu bar always wins for its combos
      // (Alt+D Dashboard, Alt+A Alerts, …). Menu sections (Alt+S/P/U/R/G/Q) defer to TopMenu.vue.
      if (this.navPerKeyCtrl && (e.ctrlKey || e.altKey)) {
        // Find the section whose key matches AND whose modifier matches what's pressed.
        // (A key can exist in two tiers: Ctrl+P = Purchases, Ctrl+Alt+P = All Purchases.)
        const section = this.navShortcuts.find(s => {
          if ((s.key || "").toLowerCase() !== key) return false;
          const mod = (s.mod || navConfig.defaultMod || "ctrl").toLowerCase();
          const needCtrl = mod === "ctrl" || mod === "ctrlalt";
          const needAlt  = mod === "alt"  || mod === "ctrlalt";
          return e.ctrlKey === needCtrl && e.altKey === needAlt;
        });
        if (section) {
          // A `menu` section is OPENED (with ↑/↓ keyboard nav) by TopMenu.vue, not navigated here.
          if (section.menu) return;
          e.preventDefault();                                       // swallow the combo's browser default
          e.stopImmediatePropagation();                             // and keep the page handler from also firing
          if (typing && e.target && e.target.blur) e.target.blur(); // leave the field we were typing in
          if (section.children && section.children.length) {
            this.navStage = "section";
            this.navSection = section;
            // pause -> open the section itself; press a PLAIN item key to open a child
            this.navTimer = setTimeout(() => { this.goPath(section.path); this.resetChord(); }, navConfig.sectionPauseMs || 3000);
          } else {
            this.goPath(section.path);
            this.resetChord();
          }
          return;
        }
      }

      // Everything below is plain-key / leader-chord behaviour — never hijack while typing.
      if (typing) return;

      // help overlay toggle / close
      if (e.key === (navConfig.helpKey || "?")) { e.preventDefault(); this.showNavHelp = !this.showNavHelp; return; }
      if (key === "escape") {
        if (this.showNavHelp) { this.showNavHelp = false; return; }
        if (this.navStage) { this.resetChord(); return; }
      }

      // stage 2: waiting for a sub-item key
      if (this.navStage === "section" && this.navSection) {
        if (key === "enter") { e.preventDefault(); this.goPath(this.navSection.path); this.resetChord(); return; }
        const child = (this.navSection.children || []).find(c => (c.key || "").toLowerCase() === key);
        if (child) { e.preventDefault(); this.goPath(child.path); }
        this.resetChord();  // child key opens the item; Enter/pause open the section; other keys cancel
        return;
      }

      // stage 1: waiting for a section key
      if (this.navStage === "leader") {
        clearTimeout(this.navTimer);
        const section = this.navShortcuts.find(s => (s.key || "").toLowerCase() === key);
        if (!section) { this.resetChord(); return; }
        e.preventDefault();
        if (section.children && section.children.length) {
          this.navStage = "section";
          this.navSection = section;
          // pause -> open the section itself
          this.navTimer = setTimeout(() => { this.goPath(section.path); this.resetChord(); }, navConfig.sectionPauseMs || 3000);
        } else {
          this.goPath(section.path);
          this.resetChord();
        }
        return;
      }

      // idle: leader arms the chord (Ctrl+leader when leaderCtrl, else plain leader)
      if (key === (this.navLeader || "g").toLowerCase()
          && (this.navLeaderCtrl ? e.ctrlKey : !e.ctrlKey)) {
        e.preventDefault();   // swallow the leader combo (e.g. Ctrl+G -> browser "find next")
        this.navStage = "leader";
        this.navTimer = setTimeout(() => { this.resetChord(); }, navConfig.timeoutMs || 1200);
      }
    },
    // Turn a keydown into the canonical token used by config/shortcuts.php
    // (e.g. Ctrl+Q -> "CTRL+Q"), matching ShortcutService::normalize on the server.
    shortcutToken(e) {
      let k = e.key;
      if (!k || ["Control", "Alt", "Shift", "Meta"].includes(k)) return "";
      k = k.toUpperCase();
      if (k === "ESCAPE") k = "ESC";
      if (k === "RETURN") k = "ENTER";
      if (k === " ") k = "SPACE";
      const parts = [];
      if (e.ctrlKey) parts.push("CTRL");
      if (e.altKey) parts.push("ALT");
      parts.push(k);
      return parts.join("+");
    },
    // App-wide navigation shortcut: open the Quick Sale page from anywhere.
    // The key is the user's RESOLVED `open_quick_sale` binding (config -> company
    // -> user), delivered on login via GetUserAuth.
    onGlobalNavKey(e) {
      const map = this.currentUser && this.currentUser.quick_sale_shortcuts;
      const bind = map && map.open_quick_sale;
      if (!bind) return;
      if (this.shortcutToken(e) !== String(bind).toUpperCase()) return;
      e.preventDefault();
      if (this.$route.path !== "/app/sales/sale") this.$router.push("/app/sales/sale");
    }
  },
  mounted() {
    window.addEventListener("keydown", this.onGlobalNavKey);
    // CAPTURE phase so a top-nav section combo (e.g. Alt+D / Alt+A) wins over any in-page
    // shortcut (e.g. Quick Sale's Alt+A focus-address): the menu bar gets priority.
    window.addEventListener("keydown", this.onNavChordKey, true);
  },
  beforeDestroy() {
    window.removeEventListener("keydown", this.onGlobalNavKey);
    window.removeEventListener("keydown", this.onNavChordKey, true);
  }
};
</script>

<style scoped>
/* ---- Help overlay ---- */
.nav-help-overlay {
  position: fixed; inset: 0; background: rgba(20,20,43,.45);
  display: flex; align-items: center; justify-content: center; z-index: 20000;
}
.nav-help-box {
  background: #fff; border-radius: 14px; padding: 18px 20px; width: 560px; max-width: 92vw;
  max-height: 82vh; overflow: auto; box-shadow: 0 20px 60px rgba(0,0,0,.3);
}
.nav-help-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
.nav-help-close { cursor: pointer; font-size: 22px; line-height: 1; color: #8a8fa3; }
.nav-help-hint { font-size: 13px; color: #6b7280; margin-bottom: 12px; }
.nav-help-block { margin-bottom: 6px; }
.nav-help-item { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; }
.nav-help-children { margin: 2px 0 6px 14px; display: grid; grid-template-columns: 1fr 1fr; gap: 2px 16px; }
.nav-help-child { display: flex; align-items: center; gap: 8px; font-size: 12px; color: #4b5563; }
.nav-help-foot { margin-top: 12px; font-size: 12px; color: #8a8fa3; }

/* ---- Sub-menu chord popup ---- */
.nav-sub-pop {
  position: fixed; left: 50%; bottom: 40px; transform: translateX(-50%);
  background: #fff; border-radius: 12px; padding: 12px 16px; z-index: 20000;
  box-shadow: 0 16px 44px rgba(0,0,0,.28); max-width: 92vw; border: 1px solid #eee;
}
.nav-sub-title { font-size: 13px; font-weight: 700; color: #333; margin-bottom: 8px; }
.nav-sub-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 18px; }
.nav-sub-item { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.nav-sub-foot { margin-top: 8px; font-size: 11px; color: #8a8fa3; }

kbd {
  display: inline-block; min-width: 18px; text-align: center; padding: 1px 6px; border-radius: 6px;
  border: 1px solid #d7d9e3; border-bottom-width: 2px; background: #f6f7fb; color: #4b5563;
  font-size: 11px; font-weight: 700; font-family: inherit;
}
</style>
