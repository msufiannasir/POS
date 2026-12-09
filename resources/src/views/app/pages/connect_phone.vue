<template>
  <div class="main-content">
    <breadcumb :page_title="'Connect a phone'" :folder="'Scanner'" />

    <b-row>
      <b-col md="6">
        <b-card class="mb-4" title="Connect a phone scanner">
          <p style="font-size:13px" class="text-muted">
            Turn a phone into a wireless scanner for this shop. On the phone's camera, scan the QR
            below to log it in — then it can scan products straight into the bill open on this till,
            or ring up a quick cash sale on its own.
          </p>

          <div v-if="!pairing.url" class="my-3">
            <b-form-group label="Name this phone / person" class="mb-2">
              <b-form-input v-model="pairing.label" placeholder="e.g. Ali, Counter 2, Shelf staff" maxlength="120"
                @keydown.enter.prevent="generate" />
              <small class="text-muted">This name tags every bill &amp; sale this phone creates — so you know who did the sale.</small>
            </b-form-group>
            <div class="text-center">
              <b-button variant="primary" :disabled="pairing.busy" @click="generate">
                <i :class="pairing.busy ? 'i-Loading' : 'i-QR-Code'" class="mr-1"></i> Generate pairing QR
              </b-button>
            </div>
          </div>

          <div v-else class="text-center my-3">
            <div v-if="pairing.label" class="mb-2" style="font-weight:700; font-size:15px;">📱 {{ pairing.label }}</div>
            <qrcode-vue :value="pairing.url" :size="200" level="M"
              class="d-inline-block p-2 bg-white rounded border" />
            <div class="text-muted mt-1" style="font-size:12px">
              Scan with the phone's camera to log it in.
            </div>
            <div class="d-flex align-items-center mt-3">
              <b-form-input readonly :value="pairing.url" size="sm" class="text-monospace" />
              <b-button size="sm" variant="outline-primary" class="ml-2" @click="copy(pairing.url)">Copy</b-button>
            </div>
            <b-button variant="outline-primary" class="mt-3" :disabled="pairing.busy" @click="newCode">
              <i class="i-Refresh mr-1"></i> Generate a new code
            </b-button>
          </div>
        </b-card>
      </b-col>

      <b-col md="6">
        <b-card title="Paired phones">
          <div v-if="devices.busy && !devices.list.length" class="text-muted small">Loading…</div>
          <div v-else-if="!devices.list.length" class="text-muted small">No phones paired yet.</div>
          <b-table v-else :items="devices.list" :fields="deviceFields" small responsive class="mb-0">
            <template #cell(device_label)="row">
              {{ row.item.device_label || 'Phone' }}
              <b-badge v-if="row.item.status !== 'active'" variant="secondary">revoked</b-badge>
            </template>
            <template #cell(last_seen_at)="row">
              <span class="text-muted">{{ fmt(row.item.last_seen_at) }}</span>
            </template>
            <template #cell(actions)="row">
              <b-button v-if="row.item.status === 'active'" size="sm" variant="outline-danger"
                :disabled="devices.busy" @click="revoke(row.item.id)">Revoke</b-button>
              <b-button size="sm" variant="danger" class="ml-1"
                :disabled="devices.busy" @click="removeDevice(row.item.id)">Delete</b-button>
            </template>
          </b-table>
        </b-card>
      </b-col>
    </b-row>
  </div>
</template>

<script>
export default {
  data() {
    return {
      pairing: { url: "", ttl: 0, busy: false, label: "" },
      devices: { list: [], busy: false },
      deviceFields: [
        { key: "device_label", label: "Device" },
        { key: "last_seen_at", label: "Last seen" },
        { key: "actions", label: "" },
      ],
    };
  },
  mounted() {
    this.loadDevices();
  },
  methods: {
    fmt(ts) { if (!ts) return "—"; try { return new Date(ts).toLocaleString(); } catch (e) { return ts; } },
    // "Generate a new code" → go back to the name field so the next phone is named fresh.
    newCode() {
      this.pairing.url = "";
      this.pairing.ttl = 0;
      this.pairing.label = "";
      this.$nextTick(() => { const el = this.$el.querySelector('input[placeholder^="e.g."]'); if (el) el.focus(); });
    },
    generate() {
      const label = (this.pairing.label || "").trim();
      if (!label) {
        this.$bvToast.toast("Enter a name for this phone first (so its sales are tagged with it).", { title: "Name required", variant: "warning", solid: true });
        return;
      }
      this.pairing.busy = true;
      axios.post("my/pairing-token", { label })
        .then(({ data }) => { this.pairing.url = data.url; this.pairing.ttl = data.ttl_minutes || 10; })
        .catch((e) => this.$bvToast.toast(
          (e.response && e.response.data && e.response.data.message) || "Could not create a pairing code. Please try again.",
          { title: "Connect a phone", variant: "warning", solid: true }))
        .then(() => { this.pairing.busy = false; });
    },
    loadDevices() {
      this.devices.busy = true;
      axios.get("my/mobile-devices")
        .then(({ data }) => { this.devices.list = (data && data.devices) || []; })
        .catch(() => { this.devices.list = []; })
        .then(() => { this.devices.busy = false; });
    },
    revoke(id) {
      this.devices.busy = true;
      axios.post("my/mobile-devices/" + id + "/revoke")
        .then(() => {
          this.$bvToast.toast("Phone unpaired.", { title: "Paired phones", variant: "success", solid: true });
          this.loadDevices();
        })
        .catch(() => {
          this.$bvToast.toast("Could not revoke this phone.", { title: "Paired phones", variant: "warning", solid: true });
          this.devices.busy = false;
        });
    },
    // Delete the paired-phone row entirely (also revokes its token server-side).
    removeDevice(id) {
      this.devices.busy = true;
      axios.post("my/mobile-devices/" + id + "/delete")
        .then(() => {
          this.$bvToast.toast("Phone removed.", { title: "Paired phones", variant: "success", solid: true });
          this.loadDevices();
        })
        .catch(() => {
          this.$bvToast.toast("Could not remove this phone.", { title: "Paired phones", variant: "warning", solid: true });
          this.devices.busy = false;
        });
    },
    copy(text) {
      if (!text) return;
      const done = () => this.$bvToast.toast(text, { title: "Link copied", variant: "success", solid: true, autoHideDelay: 2500 });
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done).catch(done);
      else done();
    },
  },
};
</script>
