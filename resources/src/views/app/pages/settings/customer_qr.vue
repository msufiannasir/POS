<template>
  <div class="main-content">
    <breadcumb :page_title="'Customer QR'" :folder="'Settings'" />

    <b-row>
      <b-col lg="7" md="10">
        <b-card class="mb-4">
          <h5 class="mb-1"><i class="i-QR-Code mr-2"></i>Customer price-check QR</h5>
          <p style="font-size:13px" class="text-muted mb-3">
            Print this QR and put it by the counter. A customer scans it with their phone camera to
            open a page where they can scan products and see each price plus a running total of their
            bill — all on their own phone. It only shows prices; nothing is saved and no one can buy
            through it.
          </p>

          <div v-if="loading" class="text-muted small py-4 text-center">Loading…</div>

          <template v-else-if="loaded">
            <div v-if="!enabled" class="alert alert-warning" style="font-size:13px">
              This feature is currently turned off for your shop. Ask the administrator to enable
              “Customer QR price-check”.
            </div>

            <!-- Printable card -->
            <div id="cqr-print" class="cqr-card">
              <div class="cqr-shop">{{ shopName }}</div>
              <qrcode-vue v-if="url" :value="url" :size="230" level="M" class="cqr-code" />
              <div class="cqr-tag">Scan to see prices &amp; your bill</div>
              <div class="cqr-sub">Point your phone camera at this code</div>
            </div>

            <div class="d-flex align-items-center mt-3 no-print">
              <b-form-input readonly :value="url" size="sm" class="text-monospace" />
              <b-button size="sm" variant="outline-primary" class="ml-2" @click="copy(url)">Copy</b-button>
            </div>

            <div class="mt-3 no-print">
              <b-button variant="primary" @click="print">
                <i class="i-Printer mr-1"></i> Print
              </b-button>

              <!-- Regenerate: SUPER-ADMIN ONLY. Rotating the code invalidates every printed copy. -->
              <b-button v-if="isSuperAdmin" variant="outline-danger" class="ml-2"
                :disabled="busy" @click="regenerate">
                <i class="i-Refresh mr-1"></i> Regenerate code
              </b-button>
              <span v-else class="text-muted ml-2" style="font-size:12px">
                Only the administrator can regenerate this code.
              </span>
            </div>

            <p v-if="isSuperAdmin" class="text-muted mt-2 no-print" style="font-size:12px">
              Regenerating makes a brand-new code — any QR you already printed will stop working.
            </p>
          </template>

          <div v-else class="alert alert-warning" style="font-size:13px">
            {{ error || 'Could not load the QR. Please try again.' }}
          </div>
        </b-card>
      </b-col>
    </b-row>
  </div>
</template>

<script>
export default {
  metaInfo: { title: "Customer QR" },
  data() {
    return { loading: true, loaded: false, busy: false, url: "", shopName: "", enabled: true, error: "" };
  },
  computed: {
    isSuperAdmin() {
      const u = this.$store.getters.currentUser;
      return !!(u && u.is_super_admin);
    },
  },
  mounted() { this.load(); },
  methods: {
    load() {
      this.loading = true;
      axios.get("my/shop-qr")
        .then(({ data }) => {
          this.url = data.url || "";
          this.shopName = data.shop_name || "";
          this.enabled = data.enabled !== false;
          this.loaded = true;
        })
        .catch((e) => {
          this.error = (e.response && e.response.data && e.response.data.message) || "";
          this.loaded = false;
        })
        .then(() => { this.loading = false; });
    },
    regenerate() {
      this.$bvModal.msgBoxConfirm(
        "Make a new code? Any QR you already printed will stop working and must be reprinted.",
        { title: "Regenerate customer QR", okTitle: "Regenerate", okVariant: "danger", cancelTitle: "Cancel", centered: true }
      ).then((ok) => {
        if (!ok) return;
        this.busy = true;
        axios.post("my/shop-qr/regenerate")
          .then(({ data }) => {
            this.url = data.url || this.url;
            this.$bvToast.toast("New QR generated. Reprint it for the counter.", { title: "Customer QR", variant: "success", solid: true });
          })
          .catch((e) => this.$bvToast.toast(
            (e.response && e.response.data && e.response.data.message) || "Could not regenerate the code.",
            { title: "Customer QR", variant: "warning", solid: true }))
          .then(() => { this.busy = false; });
      });
    },
    print() { window.print(); },
    copy(text) {
      if (!text) return;
      const done = () => this.$bvToast.toast(text, { title: "Link copied", variant: "success", solid: true, autoHideDelay: 2500 });
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done).catch(done);
      else done();
    },
  },
};
</script>

<style scoped>
.cqr-card {
  max-width: 340px; margin: 0 auto; text-align: center; padding: 24px 18px;
  border: 1px solid #e6e8ef; border-radius: 14px; background: #fff;
}
.cqr-shop { font-size: 20px; font-weight: 800; color: #2b3a4b; margin-bottom: 14px; }
.cqr-code { display: inline-block; padding: 10px; background: #fff; border-radius: 10px; }
.cqr-tag { font-size: 16px; font-weight: 700; color: #5b3df5; margin-top: 14px; }
.cqr-sub { font-size: 12px; color: #8a94a6; margin-top: 4px; }
</style>

<style>
/* Print: show ONLY the QR card, centered on the page. */
@media print {
  body * { visibility: hidden !important; }
  #cqr-print, #cqr-print * { visibility: visible !important; }
  #cqr-print {
    position: fixed; left: 50%; top: 40px; transform: translateX(-50%);
    border: none !important; box-shadow: none !important;
  }
  .no-print { display: none !important; }
}
</style>
