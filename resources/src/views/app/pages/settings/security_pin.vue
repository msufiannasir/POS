<template>
  <div class="main-content">
    <breadcumb :page="'Offline Unlock PIN'" :folder="'Settings'" />

    <b-card>
      <h5 class="mb-2">Offline Unlock PIN</h5>
      <p class="text-muted mb-1">
        Set a PIN so you can re-open this device's cached session and keep selling
        <strong>when the server is unreachable</strong> (no internet / server down), instead of
        being stuck on the login page.
      </p>
      <ul class="text-muted small mb-3" style="padding-left:18px">
        <li>This is <strong>not a new password</strong> — it only unlocks a session you already
          signed into online, on <strong>this browser/device</strong>. A new device still needs one
          online login first.</li>
        <li>The PIN is <strong>never stored</strong> and never leaves this device — only a scrambled
          check value is kept locally.</li>
        <li>It protects the <strong>offline</strong> case; while the server is reachable your normal
          session still opens without the PIN.</li>
        <li>{{ maxAttempts }} wrong tries blocks the PIN until you sign in online again — your
          saved offline sales are kept and upload after you sign in (nothing is wiped).</li>
      </ul>

      <!-- No tenant identity yet (not fully signed in) -->
      <b-alert :show="ready && !hasIdentity" variant="warning">
        Please sign in online first — a PIN can only be set for a signed-in account.
      </b-alert>

      <div v-if="ready && hasIdentity">
        <!-- ENROLLED: change / remove -->
        <template v-if="enrolled">
          <b-alert show variant="success" class="d-flex align-items-center">
            <i class="i-Lock-2 mr-2"></i>
            <span>An offline unlock PIN is <strong>set</strong> for this account on this device.</span>
          </b-alert>

          <b-card border-variant="light" class="mt-3">
            <h6 class="mb-3">Change PIN</h6>
            <b-form @submit.prevent="doChange">
              <b-form-group label="Current PIN" label-cols-sm="3" label-align-sm="right">
                <b-form-input type="password" v-model="changeOld" inputmode="numeric" autocomplete="off"
                  placeholder="Current PIN" />
              </b-form-group>
              <b-form-group label="New PIN" label-cols-sm="3" label-align-sm="right">
                <b-form-input type="password" v-model="changeNew" inputmode="numeric" autocomplete="off"
                  :placeholder="minPinLength + '+ digits'" />
              </b-form-group>
              <b-form-group label="Confirm new PIN" label-cols-sm="3" label-align-sm="right">
                <b-form-input type="password" v-model="changeConfirm" inputmode="numeric" autocomplete="off"
                  placeholder="Re-enter new PIN" />
              </b-form-group>
              <div class="text-right">
                <b-button type="submit" variant="primary" :disabled="busy">Change PIN</b-button>
              </div>
            </b-form>
          </b-card>

          <div class="mt-3 text-right">
            <b-button variant="outline-danger" size="sm" :disabled="busy" @click="doRemove">
              Remove offline PIN
            </b-button>
          </div>
        </template>

        <!-- NOT ENROLLED: set a PIN -->
        <template v-else>
          <b-card border-variant="light">
            <h6 class="mb-3">Set a PIN</h6>
            <b-form @submit.prevent="doEnrol">
              <b-form-group label="PIN" label-cols-sm="3" label-align-sm="right"
                :description="minPinLength + ' digits or more, numbers only'">
                <b-form-input type="password" v-model="newPin" inputmode="numeric" autocomplete="off"
                  :placeholder="minPinLength + '+ digits'" />
              </b-form-group>
              <b-form-group label="Confirm PIN" label-cols-sm="3" label-align-sm="right">
                <b-form-input type="password" v-model="confirmPin" inputmode="numeric" autocomplete="off"
                  placeholder="Re-enter PIN" />
              </b-form-group>
              <div class="text-right">
                <b-button type="submit" variant="primary" :disabled="busy">Set PIN</b-button>
              </div>
            </b-form>
          </b-card>
        </template>
      </div>
    </b-card>
  </div>
</template>

<script>
import pinLock from "../../../../offline/pinLock";

export default {
  metaInfo: { title: "Offline Unlock PIN" },
  data() {
    return {
      ready: false,
      hasIdentity: false,
      enrolled: false,
      busy: false,
      minPinLength: pinLock.MIN_PIN_LENGTH,
      maxAttempts: pinLock.MAX_ATTEMPTS,
      // enrol form
      newPin: "",
      confirmPin: "",
      // change form
      changeOld: "",
      changeNew: "",
      changeConfirm: "",
    };
  },
  methods: {
    toast(variant, msg) {
      this.$bvToast.toast(msg, { variant, solid: true, title: "Offline PIN" });
    },
    identityPresent() {
      try {
        const id = localStorage.getItem("elite_cache_identity");
        return !!(id && id !== "anon");
      } catch (e) {
        return false;
      }
    },
    async refresh() {
      this.hasIdentity = this.identityPresent();
      this.enrolled = this.hasIdentity ? await pinLock.isEnrolled() : false;
      this.ready = true;
    },
    async doEnrol() {
      const fmt = pinLock.validatePinFormat(this.newPin);
      if (!fmt.ok) return this.toast("danger", fmt.error);
      if (this.newPin !== this.confirmPin) return this.toast("danger", "The two PINs do not match.");
      this.busy = true;
      try {
        const r = await pinLock.enrol(this.newPin);
        if (!r.ok) {
          this.toast("danger", r.error || "Could not set the PIN.");
          return;
        }
        await this.$store.dispatch("secureAuthCache"); // encrypt the offline cache at rest
        this.newPin = this.confirmPin = "";
        this.toast("success", "Offline unlock PIN set.");
        await this.refresh();
      } finally {
        this.busy = false;
      }
    },
    async doChange() {
      const fmt = pinLock.validatePinFormat(this.changeNew);
      if (!fmt.ok) return this.toast("danger", fmt.error);
      if (this.changeNew !== this.changeConfirm) return this.toast("danger", "The two new PINs do not match.");
      this.busy = true;
      try {
        const r = await pinLock.changePin(this.changeOld, this.changeNew);
        if (!r.ok) {
          if (r.reason === "bad_pin") this.toast("danger", "Current PIN is wrong. " + r.remaining + " tries left.");
          else if (r.reason === "locked_out") this.toast("danger", "Too many wrong tries — offline PIN locked.");
          else this.toast("danger", r.error || "Could not change the PIN.");
          return;
        }
        await this.$store.dispatch("secureAuthCache"); // re-encrypt with the new key
        this.changeOld = this.changeNew = this.changeConfirm = "";
        this.toast("success", "Offline unlock PIN changed.");
        await this.refresh();
      } finally {
        this.busy = false;
      }
    },
    async doRemove() {
      const ok = await this.$bvModal.msgBoxConfirm(
        "Remove the offline unlock PIN? You will not be able to unlock this device while offline until you set a new one.",
        { title: "Remove offline PIN", okVariant: "danger", okTitle: "Remove", cancelTitle: "Keep" }
      );
      if (!ok) return;
      this.busy = true;
      try {
        await this.$store.dispatch("disablePin"); // decrypt cache back to plaintext, then wipe PIN
        // If the PIN was removed without having unlocked this session, the cache couldn't be
        // decrypted → refresh it now (we're online in Settings) so a valid PLAINTEXT cache exists
        // for offline use instead of an orphaned encrypted blob.
        await this.$store.dispatch("refreshUserPermissions");
        this.toast("success", "Offline unlock PIN removed.");
        await this.refresh();
      } finally {
        this.busy = false;
      }
    },
  },
  mounted() {
    this.refresh();
  },
};
</script>
