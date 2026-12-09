<template>
  <!-- AI Voice Assistant (Phase 1 — read-only: search products / stock). A floating mic button;
       the browser transcribes speech, the server turns it into a safe read action, and we show +
       speak the answer. Only renders when the shop has the feature on and the user can view products. -->
  <div v-if="enabled" class="va-wrap">
    <!-- Result / status panel -->
    <div v-if="panelOpen" class="va-panel">
      <div class="va-panel-head">
        <span><i class="i-Microphone"></i> Voice assistant</span>
        <button type="button" class="va-x" @click="closePanel" aria-label="Close">&times;</button>
      </div>
      <div class="va-body">
        <p v-if="listening" class="va-status"><span class="va-dot"></span> Listening…</p>
        <p v-else-if="busy" class="va-status"><b-spinner small></b-spinner> Thinking…</p>
        <template v-else>
          <p v-if="heard" class="va-heard">“{{ heard }}”</p>
          <p v-if="reply" class="va-reply">{{ reply }}</p>
          <p v-if="errorMsg" class="va-error">{{ errorMsg }}</p>
          <div v-if="items.length" class="va-table-wrap">
            <table class="table table-sm va-table">
              <thead><tr><th>Product</th><th>Code</th><th class="text-right">Price</th><th class="text-right">Stock</th></tr></thead>
              <tbody>
                <tr v-for="it in items" :key="it.id">
                  <td>{{ it.name }}</td>
                  <td class="va-code">{{ it.code }}</td>
                  <td class="text-right">{{ money(it.price) }}</td>
                  <td class="text-right" :class="{ 'va-zero': it.stock <= 0, 'va-low': it.stock > 0 && it.stock <= 5 }">{{ fmtQty(it.stock) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <p class="va-hint">Try: “search Samsung A56”, “show out of stock”, “low stock”, “stock of engine oil”.</p>
      </div>
    </div>

    <!-- Mic button -->
    <button type="button" class="va-fab" :class="{ 'is-listening': listening, 'is-busy': busy }"
      :title="supported ? 'Ask by voice' : 'Voice not supported in this browser'" @click="toggle">
      <i class="i-Microphone"></i>
    </button>
  </div>
</template>

<script>
import axios from "axios";
import { mapGetters } from "vuex";

export default {
  name: "VoiceAssistant",
  props: {
    // When embedded in the phone companion, the host decides visibility (it has its own feature
    // flag + pairing state), so skip the site-only permission/feature gate.
    embed: { type: Boolean, default: false },
  },
  data() {
    return {
      recog: null,
      supported: false,
      listening: false,
      busy: false,
      panelOpen: false,
      heard: "",
      reply: "",
      errorMsg: "",
      items: [],
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions"]),
    hasPerm() {
      const p = this.currentUserPermissions || [];
      return p.includes && p.includes("products_view");
    },
    featureOn() {
      return !this.$featureOn || this.$featureOn("voice_assistant");
    },
    enabled() {
      return this.embed ? true : (this.featureOn && this.hasPerm);
    },
  },
  mounted() {
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    this.supported = !!SR;
    if (SR) {
      const r = new SR();
      r.lang = "en-US";              // English (works for English + mixed product names)
      r.interimResults = false;
      r.maxAlternatives = 1;
      r.onresult = (e) => {
        const t = (e.results && e.results[0] && e.results[0][0] && e.results[0][0].transcript) || "";
        this.heard = t;
        if (t) this.send(t);
      };
      r.onerror = (e) => {
        this.listening = false;
        if (e && e.error === "not-allowed") this.errorMsg = "Microphone blocked. Allow mic access in the browser.";
        else if (e && e.error === "no-speech") this.errorMsg = "I didn't hear anything. Tap the mic and try again.";
      };
      r.onend = () => { this.listening = false; };
      this.recog = r;
    }
  },
  beforeDestroy() {
    try { if (this.recog && this.listening) this.recog.stop(); } catch (e) {}
    try { window.speechSynthesis && window.speechSynthesis.cancel(); } catch (e) {}
  },
  methods: {
    toggle() {
      if (!this.supported) { this.panelOpen = true; this.errorMsg = "Voice input isn't supported in this browser. Use Chrome."; return; }
      if (this.listening) { try { this.recog.stop(); } catch (e) {} return; }
      // Fresh turn.
      this.errorMsg = ""; this.reply = ""; this.items = []; this.heard = "";
      this.panelOpen = true;
      try { window.speechSynthesis && window.speechSynthesis.cancel(); } catch (e) {}
      try { this.recog.start(); this.listening = true; }
      catch (e) { this.listening = false; this.errorMsg = "Could not start the microphone. Try again."; }
    },
    send(text) {
      this.busy = true; this.errorMsg = "";
      axios.post("ai_assistant/command", { text })
        .then(({ data }) => {
          if (!data || data.success === false) { this.errorMsg = (data && data.message) || "Sorry, something went wrong."; return; }
          this.reply = data.say || "";
          this.items = data.items || [];
          this.speak(this.reply);
        })
        .catch((err) => {
          this.errorMsg = (err.response && err.response.data && err.response.data.message)
            || "Could not reach the assistant. Check the connection.";
        })
        .finally(() => { this.busy = false; });
    },
    speak(text) {
      if (!text) return;
      try {
        if (!window.speechSynthesis) return;
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        u.rate = 1; u.pitch = 1;
        window.speechSynthesis.speak(u);
      } catch (e) {}
    },
    closePanel() {
      this.panelOpen = false;
      try { window.speechSynthesis && window.speechSynthesis.cancel(); } catch (e) {}
    },
    money(v) { return Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 }); },
    fmtQty(v) { const n = Number(v || 0); return Number.isInteger(n) ? n : n.toFixed(2); },
  },
};
</script>

<style scoped>
.va-wrap { position: fixed; right: 20px; bottom: 20px; z-index: 1050; }
.va-fab {
  width: 56px; height: 56px; border-radius: 50%; border: none; cursor: pointer;
  background: #7a5cff; color: #fff; font-size: 24px; box-shadow: 0 6px 18px rgba(122,92,255,.45);
  display: flex; align-items: center; justify-content: center; transition: transform .1s, background .2s;
}
.va-fab:hover { transform: scale(1.05); }
.va-fab.is-listening { background: #e0245e; animation: va-pulse 1.1s infinite; }
.va-fab.is-busy { background: #5a4db3; }
@keyframes va-pulse { 0% { box-shadow: 0 0 0 0 rgba(224,36,94,.45); } 70% { box-shadow: 0 0 0 16px rgba(224,36,94,0); } 100% { box-shadow: 0 0 0 0 rgba(224,36,94,0); } }

.va-panel {
  position: absolute; right: 0; bottom: 70px; width: 360px; max-width: 86vw;
  background: #fff; border-radius: 14px; box-shadow: 0 10px 40px rgba(20,20,43,.22);
  overflow: hidden; border: 1px solid #eceaf6;
}
.va-panel-head { display: flex; align-items: center; justify-content: space-between; padding: 11px 14px; background: #f6f5ff; color: #4b2fd6; font-weight: 700; }
.va-x { background: none; border: none; font-size: 22px; line-height: 1; color: #9aa0c7; cursor: pointer; }
.va-body { padding: 12px 14px; max-height: 60vh; overflow: auto; }
.va-status { display: flex; align-items: center; gap: 8px; color: #6c6f80; margin: 4px 0; }
.va-dot { width: 10px; height: 10px; border-radius: 50%; background: #e0245e; animation: va-pulse 1.1s infinite; }
.va-heard { color: #8a8fa3; font-style: italic; margin: 0 0 4px; }
.va-reply { font-weight: 600; color: #2b3a4b; margin: 0 0 8px; }
.va-error { color: #dc3545; margin: 4px 0; }
.va-table { margin-top: 6px; }
.va-table th { font-size: 11px; text-transform: uppercase; color: #8a94a6; border-top: none; }
.va-table td { font-size: 13px; vertical-align: middle; }
.va-code { color: #8a8fa3; }
.va-zero { color: #dc3545; font-weight: 700; }
.va-low { color: #d39e00; font-weight: 700; }
.va-hint { font-size: 11px; color: #adb5bd; margin: 8px 0 0; }
.text-right { text-align: right; }
</style>
