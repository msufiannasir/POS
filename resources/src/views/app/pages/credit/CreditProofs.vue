<template>
  <div class="cp-wrap" :class="{ 'cp-compact': compact }">
    <div v-if="items.length" class="cp-grid">
      <div v-for="a in items" :key="a.id" class="cp-thumb">
        <a :href="a.url" target="_blank" rel="noopener" :title="a.name || 'proof'">
          <img v-if="!isPdf(a)" :src="a.url" :alt="a.name || 'proof'" />
          <span v-else class="cp-pdf"><i class="i-Receipt"></i><em>{{ pdfLabel(a) }}</em></span>
        </a>
        <!-- Download the proof so it can be forwarded to the customer (e.g. attach in WhatsApp). -->
        <a class="cp-dl" :href="a.url" :download="downloadName(a)" title="Download" @click.stop><i class="i-Download"></i></a>
        <button type="button" class="cp-del" @click="remove(a)" title="Delete">&times;</button>
        <div class="cp-cap" :title="a.at">{{ fmt(a.at) }}</div>
      </div>
    </div>
    <div v-else class="cp-empty">No proof yet.</div>

    <div class="cp-actions">
      <button type="button" class="btn btn-sm btn-outline-primary cp-add mb-0" :disabled="uploading" @click="openCamera">
        <i class="i-Camera"></i> {{ compact ? 'Photo' : 'Take photo' }}
      </button>
      <label class="btn btn-sm btn-outline-primary cp-add mb-0">
        <i class="i-Add"></i> {{ uploading ? 'Uploading…' : (compact ? 'Add' : 'Add proof image') }}
        <input type="file" accept="image/*" multiple hidden :disabled="uploading" @change="onPick" />
      </label>
      <camera-capture ref="cam" :modal-id="'cc_' + type + '_' + refId" @captured="onCameraCapture" />
      <button v-if="showInvoice" type="button" class="btn btn-sm btn-outline-secondary mb-0" :disabled="generating" @click="genInvoice">
        <i class="i-Receipt"></i> {{ generating ? 'Generating…' : 'Generate invoice' }}
      </button>
      <button v-if="showReceipt" type="button" class="btn btn-sm btn-outline-success mb-0" :disabled="generatingReceipt" @click="genReceipt">
        <i class="i-Receipt"></i> {{ generatingReceipt ? '…' : 'Receipt' }}
      </button>
    </div>
  </div>
</template>

<script>
// Reusable proof-image strip for a single credit sale/purchase: shows thumbnails,
// lets you upload more (multiple) and delete. Emits "changed" with the new list.
import CameraCapture from "./CameraCapture.vue";

export default {
  name: "CreditProofs",
  components: { CameraCapture },
  props: {
    type: { type: String, required: true },          // 'sale' | 'purchase' | 'sale_payment' | 'purchase_payment'
    refId: { type: [Number, String], required: true },
    attachments: { type: Array, default: () => [] },
    showInvoice: { type: Boolean, default: true },    // show the sale/purchase-level "Generate invoice" button
    showReceipt: { type: Boolean, default: false },   // show the per-payment "Receipt" button
    compact: { type: Boolean, default: false },       // smaller thumbnails (per-payment timeline cells)
  },
  data() {
    return { items: (this.attachments || []).slice(), uploading: false, generating: false, generatingReceipt: false };
  },
  watch: {
    attachments(v) { this.items = (v || []).slice(); },
  },
  methods: {
    makeToast(variant, msg, title) { this.$root.$bvToast.toast(msg, { title, variant, solid: true }); },
    fmt(t) { return t ? String(t).substring(0, 16).replace("T", " ") : ""; },
    isPdf(a) { return String(a.url || a.name || "").toLowerCase().indexOf(".pdf") !== -1; },
    // Filename used when downloading a proof (keeps the original name, else a sensible default).
    downloadName(a) {
      if (a.name) return a.name;
      const url = String(a.url || "");
      const base = url.substring(url.lastIndexOf("/") + 1).split("?")[0];
      return base || ("proof_" + a.id + (this.isPdf(a) ? ".pdf" : ".jpg"));
    },
    pdfLabel(a) {
      const s = String(a.name || "") + " " + String(a.url || "");
      return (s.indexOf("Receipt") !== -1 || s.indexOf("_rcpt") !== -1) ? "Receipt" : "Invoice";
    },
    genReceipt() {
      this.generatingReceipt = true;
      axios.post("credit/generate_receipt", { type: this.type, ref_id: this.refId })
        .then(r => {
          const a = r.data && r.data.attachment;
          if (a) { this.items = [a].concat(this.items); this.$emit("changed", this.items); }
          this.makeToast("success", "Receipt saved.", "Receipt");
        })
        .catch(err => this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not generate the receipt.", "Failed"))
        .finally(() => { this.generatingReceipt = false; });
    },
    genInvoice() {
      this.generating = true;
      axios.post("credit/generate_invoice", { type: this.type, ref_id: this.refId })
        .then(r => {
          const a = r.data && r.data.attachment;
          if (a) { this.items = [a].concat(this.items); this.$emit("changed", this.items); }
          this.makeToast("success", "Invoice saved as proof.", "Invoice");
        })
        .catch(err => this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Could not generate the invoice.", "Failed"))
        .finally(() => { this.generating = false; });
    },
    onPick(e) {
      const files = Array.from(e.target.files || []);
      e.target.value = "";
      this.uploadFiles(files);
    },
    // Open the live camera modal to snap a proof photo.
    openCamera() {
      if (this.$refs.cam) this.$refs.cam.open();
    },
    // A photo was taken (or picked via the camera modal fallback): upload it like any proof.
    onCameraCapture(file) {
      if (file) this.uploadFiles([file]);
    },
    // Shared upload path for both the file picker and the live camera.
    uploadFiles(files) {
      if (!files || !files.length) return;
      const fd = new FormData();
      fd.append("type", this.type);
      fd.append("ref_id", this.refId);
      files.forEach(f => fd.append("images[]", f));
      this.uploading = true;
      axios.post("credit/attachments", fd, { headers: { "Content-Type": "multipart/form-data" } })
        .then(r => {
          const added = (r.data && r.data.attachments) || [];
          this.items = added.concat(this.items);
          this.$emit("changed", this.items);
          this.makeToast("success", added.length + " image(s) attached.", "Proof added");
        })
        .catch(err => {
          this.makeToast("danger", (err.response && err.response.data && err.response.data.message) || "Upload failed.", "Failed");
        })
        .finally(() => { this.uploading = false; });
    },
    remove(a) {
      this.$bvModal.msgBoxConfirm("Delete this proof image?", { okVariant: "danger", okTitle: "Delete", cancelTitle: "Cancel", centered: true })
        .then(ok => {
          if (!ok) return;
          axios.delete("credit/attachments/" + a.id).then(() => {
            this.items = this.items.filter(x => x.id !== a.id);
            this.$emit("changed", this.items);
            this.makeToast("success", "Image deleted.", "Deleted");
          }).catch(() => this.makeToast("danger", "Could not delete the image.", "Failed"));
        });
    },
  },
};
</script>

<style scoped>
.cp-wrap { display: flex; flex-direction: column; gap: 8px; }
.cp-grid { display: flex; flex-wrap: wrap; gap: 8px; }
.cp-thumb { position: relative; width: 90px; }
.cp-thumb img { width: 90px; height: 90px; object-fit: cover; border-radius: 8px; border: 1px solid #e7e3f5; }
.cp-del { position: absolute; top: -6px; right: -6px; width: 20px; height: 20px; border-radius: 50%; border: none;
  background: #e5484d; color: #fff; font-size: 13px; line-height: 1; cursor: pointer; box-shadow: 0 1px 4px rgba(0,0,0,.25); }
.cp-dl { position: absolute; bottom: 2px; right: 2px; width: 22px; height: 22px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; background: rgba(124,77,255,.92); color: #fff;
  font-size: 12px; text-decoration: none; box-shadow: 0 1px 4px rgba(0,0,0,.25); }
.cp-dl:hover { background: #7c4dff; color: #fff; }
.cp-cap { font-size: 10px; color: #8a8fa3; text-align: center; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cp-pdf { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px;
  width:90px; height:90px; border-radius:8px; border:1px solid #e7e3f5; background:#f6f4ff; color:#7c4dff; }
.cp-pdf i { font-size:30px; }
.cp-pdf em { font-style:normal; font-size:11px; font-weight:600; }
.cp-empty { font-size: 12px; color: #a0a6b4; font-style: italic; }
.cp-actions { display:flex; gap:8px; flex-wrap:wrap; }
.cp-add { align-self: flex-start; }
/* compact (per-payment) */
.cp-compact .cp-thumb, .cp-compact .cp-thumb img, .cp-compact .cp-pdf { width:46px; }
.cp-compact .cp-thumb img, .cp-compact .cp-pdf { height:46px; }
.cp-compact .cp-pdf i { font-size:18px; }
.cp-compact .cp-pdf em { font-size:9px; }
.cp-compact .cp-cap { display:none; }
.cp-compact .cp-empty { display:none; }
.cp-compact .btn { padding:2px 8px; font-size:11px; }
</style>
