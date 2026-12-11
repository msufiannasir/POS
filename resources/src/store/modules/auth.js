import Vue from 'vue'
import Vuex from 'vuex'
import axios from 'axios'
import router from "./../../router";
import store from '../../store/index.js'
import { i18n } from "../../plugins/i18n";
import offlineDb from "../../offline/offlineDb";
import pinLock from "../../offline/pinLock";
import * as syncEngine from "../../offline/syncEngine";
import * as opSyncEngine from "../../offline/opSyncEngine";
import * as purchaseOffline from "../../offline/purchaseOffline";


Vue.use(Vuex)

// Offline PIN-unlock (Phase 3): true once the session has been authenticated ONLINE or unlocked
// with the PIN this page-load. Resets on every reload (module re-init), so a cold offline boot
// with a PIN enrolled always re-locks. Guards the offline hydrate path below.
let unlockedThisSession = false;


const state = {
    isAuthenticated:false,
    Permissions: null,
    allmodules: null,
    user: {},
    loading: false,
    error: null,
    notifs:0,
    Default_Language:'en',
    show_language:1,
};


const getters = {
    getallmodules: state => state.allmodules,
    isAuthenticated: state => state.isAuthenticated,
    currentUser: state => state.user,
    currentUserPermissions: state => state.Permissions,
    enabledFeatures: state => (state.user && state.user.enabled_features) || null,
    loading: state => state.loading,
    notifs_alert: state => state.notifs,
    DefaultLanguage: state => state.Default_Language,
    show_language: state => state.show_language,
    error: state => state.error
};

const mutations = {
    setLoading(state, data) {
        state.loading = data;
        state.error = null;
    },
    setError(state, data) {
        state.error = data;
        state.loggedInUser = null;
        state.loading = false;
    },
    clearError(state) {
        state.error = null;
    },
   
    setPermissions(state, Permissions) {
        state.Permissions = Permissions;
    },

    setallmodules(state, allmodules) {
        state.allmodules = allmodules;
    },

   
    setUser(state, user) {
        state.user = user;
    },


    SetDefaultLanguage(state, Language) {
        i18n.locale = Language;
        store.dispatch("language/setLanguage", Language);
        state.Default_Language = Language;
    },

    Notifs_alert(state, notifs) {
        state.notifs = notifs;
    },

    
    show_language(state, show_language) {
        state.show_language = show_language;
    },


    logout(state) {
        state.user = null;
        state.Permissions = null;
        state.allmodules = null;
        state.loggedInUser = null;
        state.loading = false;
        state.error = null;
    },
};

// SECURITY (cross-tenant): the offline cache is a SINGLE per-browser store, so the identity
// (company + user) it was built for must be tracked and enforced on every boundary.
export function identityOf(user) {
    if (!user) return "";
    const co = user.company_id != null ? user.company_id : "";
    const uid = user.id != null ? user.id : (user.username || "");
    return co + ":" + uid;
}

// Local keys that hold tenant-scoped cached data / drafts and must never survive a logout
// or a different user logging in on this shared browser. EXPORTED so main.js's boot guard
// uses the exact same list — a new tenant key added here can never be forgotten there.
export const TENANT_CACHE_KEY_RE = /^(quick_sale_bills_v1|edit_sale_draft_|quotation_create_draft|create_sale_draft|elite_config|elite_offline_ticket|elite_warmup_at|elite_auth_cache|elite_cache_identity|elite_pin_identity|impersonating_company)/;

// Clear EVERY offline store (IndexedDB reads/snapshots/queues) + the tenant-scoped local
// keys. Returns the IndexedDB wipe promise so callers can await durability before navigating.
function wipeOfflineCaches() {
    let done = Promise.resolve();
    try { done = offlineDb.wipeAll().catch(function () {}); } catch (e) {}
    // Phase 4: also drop the in-memory PIN-derived key so it can never encrypt a different
    // identity's cache after a wipe/identity-change. (The pinLock IndexedDB store + marker are
    // cleared by wipeAll + the TENANT_CACHE_KEY_RE sweep below.)
    try { pinLock.clearSessionKey(); } catch (e) {}
    try {
        Object.keys(localStorage).forEach(function (k) {
            if (TENANT_CACHE_KEY_RE.test(k)) localStorage.removeItem(k);
        });
    } catch (e) {}
    return done;
}

// Phase 4 (encrypt-at-rest): write the offline session cache. Policy:
//   • session key available (enrolled/unlocked this load) → store ENCRYPTED { v:1, enc:1, blob }.
//   • PIN enrolled but no key this load (e.g. a plain online reload) → DON'T overwrite; keep the
//     existing encrypted copy. Never downgrade to plaintext once a PIN exists.
//   • no PIN → plaintext, exactly as before (opt-in feature).
async function persistAuthCache(obj) {
    try {
        if (pinLock.hasSessionKey()) {
            const blob = await pinLock.encryptCache(JSON.stringify(obj));
            localStorage.setItem('elite_auth_cache', JSON.stringify({ v: 1, enc: 1, blob: blob }));
        } else if (pinLock.pinEnrolledSync()) {
            /* keep the existing encrypted cache; do not write plaintext */
        } else {
            localStorage.setItem('elite_auth_cache', JSON.stringify(obj));
        }
    } catch (e) { /* storage full / disabled / crypto unavailable */ }
}

// Read + decrypt the offline session cache. Returns the plain object, or null if it's encrypted
// and we have no key (locked), or on any error.
async function readAuthCache() {
    let raw = null;
    try { raw = JSON.parse(localStorage.getItem('elite_auth_cache') || 'null'); } catch (e) { return null; }
    if (!raw) return null;
    if (raw.enc) {
        if (!pinLock.hasSessionKey()) return null;
        try { return JSON.parse(await pinLock.decryptCache(raw.blob)); } catch (e) { return null; }
    }
    return raw; // plaintext (no PIN)
}

const actions = {

    async refreshUserPermissions(context) {

        await axios.get("get_user_auth").then(async (userAuth) => {
            // Authenticated online → this session is unlocked; a later offline refresh must NOT
            // re-lock a user who already proved themselves online this page-load.
            unlockedThisSession = true;
            // A successful ONLINE sign-in proves identity → clear any offline PIN brute-force
            // lockout (wrong-attempt counter) so the PIN works again on the next offline boot.
            // Fire-and-forget; never blocks auth and never wipes data.
            try { if (pinLock.pinEnrolledSync()) pinLock.resetAttempts(); } catch (e) {}
            let Permissions = userAuth.data.permissions
            let allmodules = userAuth.data.ModulesEnabled
            let user = userAuth.data.user
            let notifs = userAuth.data.notifs
            let default_language = userAuth.data.user.default_language
            let show_language = userAuth.data.user.show_language

            // SECURITY: the offline cache (IndexedDB reads/snapshots/queues + local drafts)
            // is a SINGLE per-browser store. If a DIFFERENT user/company logs in than the
            // one it was built for, wipe it BEFORE committing the new user or serving any
            // cached read, so no previous tenant's data is ever shown offline on a shared
            // browser. Awaited so the wipe completes before the new tenant's screens (and
            // warmup) start re-populating the cache — closes the boot race.
            try {
                const identity = identityOf(user);
                const prev = localStorage.getItem("elite_cache_identity");
                if (prev && prev !== identity) {
                    await wipeOfflineCaches();
                }
                localStorage.setItem("elite_cache_identity", identity);
            } catch (e) { /* storage disabled — skip */ }

            context.commit('setPermissions', Permissions)
            context.commit('setallmodules', allmodules)
            context.commit('setUser', user)
            context.commit('Notifs_alert', notifs)
            context.commit('show_language', show_language)

            // Post-login landing: a platform super-admin should arrive at the super-admin
            // command center (Overview), NOT the POS till. We only do this on a FRESH sign-in
            // (the one-shot sessionStorage marker set by the login page) and clear the marker
            // right away, so the super-admin can still open the POS via "Back to POS"/"POS"
            // without being bounced back here on every navigation.
            try {
                if (sessionStorage.getItem('pos_just_logged_in')) {
                    // Consume the one-shot marker for EVERY fresh login (never leave it stale
                    // for a regular user), but only bounce a super-admin to the console — and
                    // only if the login page didn't already land them there directly.
                    sessionStorage.removeItem('pos_just_logged_in');
                    if (user && (user.is_super_admin == 1 || user.is_super_admin === true)
                        && router.currentRoute.path !== '/app/super-admin/overview') {
                        router.replace('/app/super-admin/overview').catch(function () {});
                    }
                }
            } catch (e) { /* never let the landing redirect break auth hydration */ }

            context.commit('SetDefaultLanguage', default_language)

            // Offline-first: cache the session so the app can still authenticate when the
            // server is completely unreachable (e.g. XAMPP/internet down). Keeps the user
            // "logged in" on a cold offline boot.
            await persistAuthCache({
                Permissions, allmodules, user, notifs, show_language, default_language,
            });
        }).catch(async (err) => {
            // Offline PIN-unlock (Phase 3): if a PIN is enrolled and this page-load hasn't been
            // unlocked/authenticated yet, LOCK instead of silently hydrating the cached session.
            // We lock whenever get_user_auth failed for a reason OTHER than a 401 — i.e. the server
            // is unreachable/offline, or the DB is down (a network error has no `response`). A real
            // 401 while ONLINE means the token expired → NOT a lock; the 401 interceptor handles it
            // (session-expired banner / login).
            // IMPORTANT: this must NOT depend on the persisted `offline/isOnline` flag — on a COLD
            // offline boot that flag can still read "online" (from the last online session) until
            // the heartbeat flips it a second later, which previously let the offline dashboard
            // render instead of the PIN screen. The failure of get_user_auth itself is the reliable
            // "we're offline" signal.
            const isAuthFail = !!(err && err.response && err.response.status === 401);
            if (!unlockedThisSession && pinLock.pinEnrolledSync() && !isAuthFail) {
                // get_user_auth failed for a non-401 reason ⇒ the server is unreachable ⇒ mark
                // offline (so the "PIN screen only when offline" guard shows it immediately, without
                // waiting for the heartbeat to flip a possibly-stale online flag), then lock.
                context.commit('offline/SET_ONLINE', false, { root: true });
                context.commit('offline/SET_LOCKED', true, { root: true });
                return;
            }
            // Server unreachable → DON'T log the user out. Hydrate from the cached session
            // if we have one (offline). readAuthCache() transparently decrypts when a PIN is set
            // and we've unlocked this session (has the key); returns null if encrypted-but-locked.
            const cached = await readAuthCache();
            if (cached && cached.user) {
                // SECURITY: only restore the cached session if it belongs to the identity the
                // offline cache was built for. If they diverge (stale/foreign state), wipe and
                // fall through to the logged-out defaults rather than exposing another tenant's
                // cached data offline. (The main.js boot guard also catches this before render.)
                let prevId = null;
                try { prevId = localStorage.getItem("elite_cache_identity"); } catch (e) {}
                if (prevId && identityOf(cached.user) !== prevId) {
                    await wipeOfflineCaches();
                    context.commit('setPermissions', [])
                    context.commit('setUser', {})
                    context.commit('SetDefaultLanguage', 'en')
                    return;
                }
                context.commit('setPermissions', cached.Permissions)
                context.commit('setallmodules', cached.allmodules)
                context.commit('setUser', cached.user)
                context.commit('Notifs_alert', cached.notifs)
                context.commit('show_language', cached.show_language)
                context.commit('SetDefaultLanguage', cached.default_language || 'en')
            } else {
                // No cached session (never logged in on this device). Leave the store at
                // its safe defaults (user = {}) so components don't crash on a null user;
                // do NOT null everything out.
                context.commit('setPermissions', [])
                context.commit('setUser', {})
                context.commit('SetDefaultLanguage', 'en')
            }
        });
    },

    async logout({ rootGetters }) {
        // SECURITY: wipe ALL offline tenant data (IndexedDB reads/snapshots/queues + local
        // drafts/config/auth/identity) BEFORE leaving, so nothing survives for the next user
        // of a shared browser. Awaited (with the /logout POST) so the IndexedDB clear commits
        // before the page navigates away.
        const go = function () { window.location.href = '/login'; };
        // DATA SAFETY: don't lose unsynced offline sales/purchases/ops on logout. Upload the
        // queued write-queues FIRST (best-effort) so they aren't destroyed by the privacy wipe
        // below. Only meaningful while ONLINE; guarded by a timeout so logout can never hang,
        // and every failure falls through to the wipe exactly as before (no regression).
        if (rootGetters['offline/isOnline'] !== false) {
            try {
                const drains = Promise.all([
                    Promise.resolve(syncEngine.drainOutbox()).catch(function () {}),
                    Promise.resolve(purchaseOffline.drainPurchaseOutbox()).catch(function () {}),
                    Promise.resolve(opSyncEngine.drainOps()).catch(function () {}),
                ]);
                const timeout = new Promise(function (r) { setTimeout(r, 8000); });
                await Promise.race([drains, timeout]);
            } catch (e) { /* never let a drain failure block logout */ }
        }
        const wiped = wipeOfflineCaches();
        const out = axios({ method: 'post', url: '/logout', baseURL: '' }).catch(function () {});
        Promise.all([wiped, out]).then(go, go);
    },

    // Offline PIN-unlock (Phase 3): LOCK the app — hide the session behind the unlock screen while
    // KEEPING the cached data + PIN so it can be unlocked (unlike logout, which wipes). A Vuex
    // state change only. NOTE (§1a): while ONLINE a later page-reload re-hydrates via the cookie
    // without the PIN — this is the documented v1 limitation; Lock is authoritative offline.
    lock(context) {
        // Product rule: the PIN is for OFFLINE only. If we're ONLINE, "Lock" must send the user to
        // the REAL password login page — never the offline PIN screen. Only while offline does Lock
        // show the PIN unlock screen (keeping the cached session for re-entry).
        if (context.rootGetters['offline/isOnline'] !== false) {
            return context.dispatch('logout'); // wipes + → /login (the real login page)
        }
        unlockedThisSession = false;
        context.commit('setPermissions', []);
        context.commit('setallmodules', null);
        context.commit('setUser', {});
        context.commit('offline/SET_LOCKED', true, { root: true });
    },

    // Verify the PIN and, on success, hydrate the cached session and clear the lock. No API call
    // is made here (verification + hydration are purely local), so the 401 interceptor can never
    // bounce us to /login mid-unlock while offline. Returns the pinLock result:
    //   { ok:true } | { ok:false, reason:"bad_pin", remaining } | { ok:false, reason:"locked_out"|... }
    // On "locked_out" the caller wipes everything and forces an online login.
    async unlockOffline(context, pin) {
        const res = await pinLock.verify(pin);
        if (!res.ok) return res;

        // Correct PIN → verify() set the session key, so readAuthCache() can now DECRYPT the cache.
        const cached = await readAuthCache();
        if (cached && cached.user) {
            context.commit('setPermissions', cached.Permissions);
            context.commit('setallmodules', cached.allmodules);
            context.commit('setUser', cached.user);
            context.commit('Notifs_alert', cached.notifs);
            context.commit('show_language', cached.show_language);
            context.commit('SetDefaultLanguage', cached.default_language || 'en');
        }
        unlockedThisSession = true;
        context.commit('offline/SET_LOCKED', false, { root: true });
        return { ok: true };
    },

    // After enrolling / changing the PIN (online): re-persist the current cache ENCRYPTED now that
    // a session key exists. readAuthCache() returns the pre-enrol plaintext (or the decrypted copy);
    // persistAuthCache() then writes it encrypted because hasSessionKey() is now true.
    async secureAuthCache() {
        const cur = await readAuthCache();
        if (cur) await persistAuthCache(cur);
    },

    // Remove the PIN (online): decrypt the cache back to plaintext (while the key is still in memory)
    // so the no-PIN offline auto-restore keeps working, THEN wipe the PIN record + session key.
    async disablePin() {
        const cur = await readAuthCache();
        await pinLock.wipe();
        if (cur) { try { localStorage.setItem('elite_auth_cache', JSON.stringify(cur)); } catch (e) {} }
    },
};

export default {
    state,
    getters,
    actions,
    mutations
};