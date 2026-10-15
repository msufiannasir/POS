<template>
  <div class="pin-unlock">
    <div class="pin-unlock-card">
      <div class="pin-unlock-icon"><i class="i-Lock-2"></i></div>
      <h4 class="mb-1">Locked</h4>
      <p class="text-muted mb-3">
        <template v-if="userName">Welcome back, <strong>{{ userName }}</strong>.</template>
        Enter your PIN to keep working offline.
      </p>

      <b-form @submit.prevent="submit">
        <b-form-input
          ref="pin"
          type="password"
          v-model="pin"
          inputmode="numeric"
          autocomplete="off"
          class="text-center pin-unlock-input"
          placeholder="••••••"
          :disabled="busy || lockedOut"
        />
        <b-alert :show="!!error" variant="danger" class="mt-3 mb-0 py-2">{{ error }}</b-alert>
        <b-button type="submit" variant="primary" block class="mt-3" :disabled="busy || !pin || lockedOut">
          Unlock
        </b-button>
      </b-form>

      <div class="mt-3">
        <a href="/login" class="text-muted small">Sign in online instead</a>
      </div>
      <p class="text-muted small mt-3 mb-0">
        Offline mode — your device can't reach the server right now.
      </p>
    </div>
  </div>
</template>

<script>
export default {
  data() {
    return { pin: "", error: "", busy: false, userName: "", lockedOut: false };
  },
  methods: {
    loadName() {
      try {
        const c = JSON.parse(localStorage.getItem("elite_auth_cache") || "null");
        if (c && c.user) this.userName = c.user.name || c.user.username || "";
      } catch (e) {
        this.userName = "";
      }
    },
    async submit() {
      if (!this.pin || this.busy) return;
      this.busy = true;
      this.error = "";
      try {
        const res = await this.$store.dispatch("unlockOffline", this.pin);
        if (res && res.ok) {
          this.pin = "";
          // Land on the offline-capable POS (the app shell mounts now that lock is cleared).
          if (this.$route.path.indexOf("/app/sales/sale") !== 0) {
            this.$router.replace("/app/sales/sale").catch(() => {});
          }
          return;
        }
        if (res && res.reason === "bad_pin") {
          this.error = "Wrong PIN. " + res.remaining + " attempt(s) left before you'll need to sign in online.";
        } else if (res && res.reason === "locked_out") {
          // SAFE lock-out (P0): do NOT wipe. Block further PIN entry and require an ONLINE
          // sign-in to continue. The queued offline sales stay on the device and upload after
          // sign-in. When the connection returns, index.vue's watcher routes to /login; the
          // wrong-attempt counter is cleared once the online sign-in succeeds (auth store).
          this.lockedOut = true;
          this.error = "Too many wrong tries. Reconnect to the internet and sign in to continue — your saved offline sales are kept and will upload automatically.";
        } else if (res && res.reason === "not_enrolled") {
          // No PIN after all — nothing to unlock; fall back to the online login.
          window.location.href = "/login";
        } else {
          this.error = "Could not unlock. Please sign in online.";
        }
        this.pin = "";
      } finally {
        this.busy = false;
        if (!this.lockedOut) this.$nextTick(() => { if (this.$refs.pin) this.$refs.pin.focus(); });
      }
    },
  },
  mounted() {
    this.loadName();
    this.$nextTick(() => { if (this.$refs.pin) this.$refs.pin.focus(); });
  },
};
</script>

<style scoped>
.pin-unlock {
  position: fixed;
  inset: 0;
  z-index: 20000;
  display: flex;
  align-items: center;
  justify-content: center;
  background: #f5f6fa;
  padding: 16px;
}
.pin-unlock-card {
  width: 100%;
  max-width: 360px;
  background: #fff;
  border-radius: 10px;
  box-shadow: 0 10px 40px rgba(0, 0, 0, 0.12);
  padding: 32px 28px;
  text-align: center;
}
.pin-unlock-icon {
  font-size: 40px;
  color: #663259;
  margin-bottom: 8px;
}
.pin-unlock-input {
  font-size: 22px;
  letter-spacing: 6px;
}
</style>
