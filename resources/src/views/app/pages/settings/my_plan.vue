<template>
  <div class="main-content mp-wrap">
    <breadcumb :page="'My Plan'" :folder="'Settings'" />

    <div v-if="loading" class="loading_page spinner spinner-primary mr-3"></div>

    <div v-else>
      <!-- Header -->
      <div class="mp-head">
        <div>
          <h1 class="mp-title">Your Plan</h1>
          <p class="mp-sub">
            You're on the <strong>{{ currentPlanName }}</strong> plan.
            <span v-if="endsAt"> Renews on {{ endsAt }}.</span>
            Compare plans below and request a change anytime.
          </p>
        </div>
        <a :href="mailtoGeneral" class="mp-contact-btn"><i class="i-Email"></i> Contact Techsols</a>
      </div>

      <!-- Plan cards -->
      <div class="mp-grid">
        <div v-for="p in plans" :key="p.key" class="mp-card" :class="{ 'is-current': p.is_current, 'is-featured': p.key === 'max' }">
          <div v-if="p.is_current" class="mp-flag mp-flag--current">Current plan</div>
          <div v-else-if="p.key === 'max'" class="mp-flag mp-flag--pop">Popular</div>

          <div class="mp-card-name">{{ p.name }}</div>
          <div class="mp-price">
            <template v-if="p.price_monthly > 0">
              <span class="mp-price-amt">{{ p.currency }} {{ p.price_monthly.toLocaleString() }}</span>
              <span class="mp-price-per">/ month</span>
            </template>
            <span v-else class="mp-price-amt">Free</span>
          </div>
          <div class="mp-tagline">{{ p.tagline }}</div>

          <div class="mp-meta">
            <span v-if="p.storage_gb"><i class="i-Data-Storage"></i> {{ p.storage_gb }} GB storage</span>
            <span v-if="p.seat_limit"><i class="i-Business-ManWoman"></i> {{ p.seat_limit }} user{{ p.seat_limit > 1 ? 's' : '' }}</span>
          </div>

          <ul class="mp-feats">
            <li v-for="(f, i) in p.included" :key="'i'+i" class="mp-feat ok"><i class="i-Yes"></i> {{ f }}</li>
            <li v-for="(f, i) in p.excluded" :key="'e'+i" class="mp-feat no"><i class="i-Close"></i> {{ f }}</li>
          </ul>

          <button v-if="p.is_current" class="mp-btn mp-btn--current" disabled>Your current plan</button>
          <button v-else class="mp-btn mp-btn--req" @click="openRequest(p)">Request this plan</button>
        </div>
      </div>

      <!-- Footer contact -->
      <div class="mp-foot">
        Prefer to reach us directly? Email
        <a :href="mailtoGeneral">{{ contactEmail }}</a> and our team will help you switch plans.
      </div>
    </div>

    <!-- Request modal -->
    <b-modal id="mp_request" hide-footer centered :title="reqDone ? 'Request sent' : ('Request ' + (reqPlan ? reqPlan.name : '') + ' plan')" @hidden="resetRequest">
      <template v-if="!reqDone">
        <p class="mp-modal-lead">
          Switch from <strong>{{ currentPlanName }}</strong> to <strong>{{ reqPlan ? reqPlan.name : '' }}</strong>?
          We'll receive your request and contact you to arrange it.
        </p>
        <div class="form-group">
          <label class="mp-modal-lbl">Message (optional)</label>
          <textarea v-model="reqMessage" rows="3" class="form-control" placeholder="Anything you'd like to tell us (e.g. preferred start date)…"></textarea>
        </div>
        <div class="mp-modal-actions">
          <button class="mp-btn mp-btn--ghost" @click="$bvModal.hide('mp_request')" :disabled="sending">Cancel</button>
          <button class="mp-btn mp-btn--req" @click="sendRequest" :disabled="sending">
            <i v-if="sending" class="i-Loading"></i> {{ sending ? 'Sending…' : 'Send request' }}
          </button>
        </div>
      </template>
      <template v-else>
        <div class="mp-done">
          <div class="mp-done-ico"><i class="i-Yes"></i></div>
          <p class="mp-done-msg">{{ reqResultMsg }}</p>
          <p class="mp-done-sub">
            You can also email us at <a :href="mailtoSelected">{{ contactEmail }}</a>.
          </p>
          <button class="mp-btn mp-btn--req" @click="$bvModal.hide('mp_request')">Done</button>
        </div>
      </template>
    </b-modal>
  </div>
</template>

<script>
import axios from "axios";

export default {
  metaInfo: { title: "My Plan" },
  data() {
    return {
      loading: true,
      plans: [],
      current: "basic",
      endsAt: null,
      contactEmail: "techsolsint@gmail.com",
      companyName: "",
      // request modal
      reqPlan: null,
      reqMessage: "",
      sending: false,
      reqDone: false,
      reqResultMsg: "",
    };
  },
  computed: {
    currentPlanName() {
      const p = this.plans.find(x => x.is_current);
      return p ? p.name : (this.current ? this.current.charAt(0).toUpperCase() + this.current.slice(1) : "Basic");
    },
    mailtoGeneral() {
      const subj = "Plan enquiry — " + (this.companyName || "my shop");
      const body = "Hi Techsols,\n\nMy shop: " + (this.companyName || "") +
        "\nCurrent plan: " + this.currentPlanName + "\n\nI'd like to ask about changing my plan.\n";
      return "mailto:" + this.contactEmail + "?subject=" + encodeURIComponent(subj) + "&body=" + encodeURIComponent(body);
    },
    mailtoSelected() {
      const name = this.reqPlan ? this.reqPlan.name : "";
      const subj = "Plan change request — " + (this.companyName || "my shop");
      const body = "Hi Techsols,\n\nMy shop: " + (this.companyName || "") +
        "\nCurrent plan: " + this.currentPlanName + "\nRequested plan: " + name +
        (this.reqMessage ? "\nMessage: " + this.reqMessage : "") + "\n";
      return "mailto:" + this.contactEmail + "?subject=" + encodeURIComponent(subj) + "&body=" + encodeURIComponent(body);
    },
  },
  mounted() { this.load(); },
  methods: {
    load() {
      this.loading = true;
      axios.get("subscription/plans").then(({ data }) => {
        this.plans = data.plans || [];
        this.current = data.current || "basic";
        this.endsAt = data.ends_at ? String(data.ends_at).slice(0, 10) : null;
        this.contactEmail = data.contact_email || this.contactEmail;
        this.companyName = data.company || "";
        this.loading = false;
      }).catch(() => { this.loading = false; this.makeToast("danger", "Could not load plans."); });
    },
    openRequest(p) {
      this.reqPlan = p;
      this.reqMessage = "";
      this.reqDone = false;
      this.reqResultMsg = "";
      this.$bvModal.show("mp_request");
    },
    sendRequest() {
      if (!this.reqPlan || this.sending) return;
      this.sending = true;
      axios.post("subscription/request", { plan: this.reqPlan.key, message: this.reqMessage })
        .then(({ data }) => {
          this.reqDone = true;
          this.reqResultMsg = data.message || "Your request has been sent to Techsols.";
          this.makeToast("success", "Request sent to Techsols.");
        })
        .catch(() => this.makeToast("danger", "Could not send the request. Please email us instead."))
        .then(() => { this.sending = false; });
    },
    resetRequest() { this.reqPlan = null; this.reqMessage = ""; this.reqDone = false; this.sending = false; },
    makeToast(variant, msg) { this.$bvToast.toast(msg, { variant, solid: true, title: "My Plan" }); },
  },
};
</script>

<style scoped>
.mp-wrap { color: #1f2733; }
.mp-head { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 22px; }
.mp-title { font-size: 28px; font-weight: 700; margin: 0; letter-spacing: -.02em; }
.mp-sub { color: #8a94a6; margin: 6px 0 0; font-size: 14px; max-width: 620px; }
.mp-contact-btn { display: inline-flex; align-items: center; gap: 7px; background: #fff; border: 1px solid #e4e7ee; border-radius: 10px; padding: 9px 15px; font-size: 13px; font-weight: 600; color: #2f6bff; text-decoration: none; transition: .15s; white-space: nowrap; }
.mp-contact-btn:hover { background: #f4f7ff; border-color: #c7d2fe; }

.mp-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
.mp-card { position: relative; background: #fff; border: 1px solid #eceef2; border-radius: 16px; padding: 24px 22px; display: flex; flex-direction: column; box-shadow: 0 1px 2px rgba(16,24,40,.04); transition: .15s; }
.mp-card:hover { box-shadow: 0 8px 28px rgba(16,24,40,.08); }
.mp-card.is-featured { border-color: #c7d2fe; }
.mp-card.is-current { border-color: #17a673; box-shadow: 0 0 0 1px #17a673 inset; }
.mp-flag { position: absolute; top: -11px; left: 22px; font-size: 11px; font-weight: 700; padding: 3px 11px; border-radius: 20px; text-transform: uppercase; letter-spacing: .04em; }
.mp-flag--current { background: #17a673; color: #fff; }
.mp-flag--pop { background: #2f6bff; color: #fff; }

.mp-card-name { font-size: 18px; font-weight: 700; }
.mp-price { margin: 10px 0 4px; }
.mp-price-amt { font-size: 28px; font-weight: 800; letter-spacing: -.02em; }
.mp-price-per { color: #9aa3b2; font-size: 13px; font-weight: 600; margin-left: 4px; }
.mp-tagline { color: #64748b; font-size: 13px; min-height: 38px; }
.mp-meta { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 14px; padding: 10px 0; border-top: 1px solid #f2f4f7; border-bottom: 1px solid #f2f4f7; font-size: 12.5px; color: #475467; font-weight: 600; }
.mp-meta i { color: #2f6bff; margin-right: 4px; }

.mp-feats { list-style: none; padding: 0; margin: 0 0 18px; flex: 1 1 auto; }
.mp-feat { display: flex; align-items: flex-start; gap: 8px; font-size: 13px; padding: 4px 0; }
.mp-feat.ok { color: #334155; }
.mp-feat.ok i { color: #17a673; }
.mp-feat.no { color: #aab2c0; }
.mp-feat.no i { color: #cbd2de; }

.mp-btn { width: 100%; border: 0; border-radius: 10px; padding: 11px; font-size: 14px; font-weight: 700; cursor: pointer; transition: .15s; }
.mp-btn--req { background: #2f6bff; color: #fff; }
.mp-btn--req:hover { background: #1f52e0; }
.mp-btn--req:disabled { opacity: .6; cursor: default; }
.mp-btn--current { background: #e7f7f0; color: #17a673; cursor: default; }
.mp-btn--ghost { background: #f1f3f7; color: #475467; }
.mp-btn--ghost:hover { background: #e6e9f0; }

.mp-foot { margin-top: 22px; text-align: center; color: #8a94a6; font-size: 13px; }
.mp-foot a { color: #2f6bff; font-weight: 600; text-decoration: none; }

.mp-modal-lead { font-size: 14px; color: #475467; }
.mp-modal-lbl { font-size: 12px; font-weight: 600; color: #64748b; }
.mp-modal-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 10px; }
.mp-modal-actions .mp-btn { width: auto; padding: 9px 18px; }

.mp-done { text-align: center; padding: 8px 4px; }
.mp-done-ico { width: 54px; height: 54px; border-radius: 50%; background: #e7f7f0; color: #17a673; font-size: 28px; display: flex; align-items: center; justify-content: center; margin: 0 auto 14px; }
.mp-done-msg { font-size: 15px; color: #1f2733; font-weight: 600; }
.mp-done-sub { font-size: 13px; color: #8a94a6; margin-bottom: 16px; }
.mp-done-sub a { color: #2f6bff; font-weight: 600; text-decoration: none; }
.mp-done .mp-btn { width: auto; padding: 9px 26px; }

@media (max-width: 992px) { .mp-grid { grid-template-columns: 1fr; max-width: 460px; margin: 0 auto; } }
</style>
