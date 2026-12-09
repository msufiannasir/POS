<template>
  <div class="main-content">
    <breadcumb :page="$t('pos_settings')" :folder="$t('Settings')"/>
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <!-- ===== AI Bill Scanner credentials (SUPER-ADMIN ONLY) ===== -->
    <b-row v-if="currentUser && currentUser.is_super_admin" class="mt-3">
      <b-col lg="12">
        <b-card no-body header="AI Bill Scanner (Super-admin)">
          <b-card-body>
            <p class="text-muted" style="font-size:13px;">
              Pick the AI provider and set its API key for the Bill Scanner. This is a
              <b>platform-wide</b> credential (all shops share it). Choose <b>which shops</b> can
              use the scanner in <b>Feature Control → AI Bill Scanner</b>.
              Claude is most accurate on messy/handwritten bills; OpenAI &amp; Gemini are fine for clean printed ones.
            </p>

            <b-row>
              <b-col md="4" class="mb-2">
                <label>Provider</label>
                <b-form-select v-model="ai.provider" @change="ai.newKey = ''" :options="[
                  { value:'claude', text:'Claude (Anthropic)' },
                  { value:'openai', text:'OpenAI (ChatGPT)' },
                  { value:'gemini', text:'Gemini (Google)' },
                ]"></b-form-select>
              </b-col>
              <b-col md="8" class="mb-2 d-flex align-items-end">
                <div>
                  <span v-if="activeAi.configured" class="badge badge-success">Configured</span>
                  <span v-else class="badge badge-secondary">Not configured</span>
                  <span v-if="activeAi.configured" class="text-muted ml-2">Key: {{ activeAi.masked }}</span>
                  <span class="text-muted ml-2">· Active provider: <b>{{ ai.provider }}</b></span>
                </div>
              </b-col>
            </b-row>

            <b-row>
              <b-col md="6" class="mb-2">
                <label>API key</label>
                <b-form-input type="password" autocomplete="off"
                  v-model="ai.newKey" :placeholder="keyPlaceholder"></b-form-input>
                <small class="text-muted">Leave blank to keep the current key. Saving also makes this the active provider.</small>
              </b-col>
              <b-col md="4" class="mb-2">
                <label>Model</label>
                <b-form-input v-model="activeAi.model" :placeholder="modelHint"></b-form-input>
                <small class="text-muted">{{ modelHint }}</small>
              </b-col>
              <b-col md="2" class="mb-2 d-flex align-items-end">
                <b-button variant="primary" :disabled="ai.saving" @click="saveAiKey()">
                  <i class="i-Yes"></i> Save
                </b-button>
              </b-col>
            </b-row>
            <div class="mt-1">
              <a href="#" v-if="activeAi.configured" class="text-danger" style="font-size:12px;"
                 @click.prevent="clearAiKey()">Remove this provider's key</a>
            </div>
          </b-card-body>
        </b-card>
      </b-col>
    </b-row>

     <!-- Reciept Pos Settings -->
    <validation-observer ref="Submit_Pos_Settings" v-if="!isLoading">
      <b-form @submit.prevent="Submit_Pos_Settings">
        <b-row class="mt-5">
          <b-col lg="12" md="12" sm="12">
            <b-card no-body :header="$t('Pos_Settings')">
              <b-card-body>
                <b-row>

                   <!-- Note to customer  -->
                  <b-col lg="12" md="12" sm="12">
                    <validation-provider
                      name="note"
                      :rules="{ required: true}"
                      v-slot="validationContext"
                    >
                      <b-form-group :label="$t('Note_to_customer') + ' ' + '*'">
                        <b-form-input
                          :state="getValidationState(validationContext)"
                          aria-describedby="note-feedback"
                          label="Note to customer"
                          :placeholder="$t('Note_to_customer')"
                          v-model="pos_settings.note_customer"
                        ></b-form-input>
                        <b-form-invalid-feedback
                          id="note-feedback"
                        >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                      </b-form-group>
                    </validation-provider>
                  </b-col>

                 

                   <!-- Show Phone-->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Phone')}}
                          <input  type="checkbox" v-model="pos_settings.show_phone">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                    <!-- Allow Negative Stock / Sales: sell past available stock (stock may go negative) -->
                    <b-col md="12" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         Allow Negative Stock / Sales
                          <input type="checkbox" v-model="pos_settings.allow_negative_stock">
                          <span class="slider"></span>
                        </label>
                        <small class="d-block text-muted">When ON, products can be sold even if they're out of stock — the stock can go negative. Default OFF.</small>
                    </b-col>

                     <!-- Show Address -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Address')}}
                          <input  type="checkbox" v-model="pos_settings.show_address">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                      <!-- Show Email  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Email')}}
                          <input  type="checkbox" v-model="pos_settings.show_email">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                    <!-- Show Customer  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Customer')}}
                          <input  type="checkbox" v-model="pos_settings.show_customer">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                     <!-- Show_Warehouse  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Warehouse')}}
                          <input  type="checkbox" v-model="pos_settings.show_Warehouse">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                     <!-- Show Tax & Discount  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Tax_and_Discount')}}
                          <input  type="checkbox" v-model="pos_settings.show_discount">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                     <!-- Show barcode  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_barcode')}}
                          <input  type="checkbox" v-model="pos_settings.show_barcode">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                      <!-- Show Note_to_customer  -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Show_Note_to_customer')}}
                          <input  type="checkbox" v-model="pos_settings.show_note">
                          <span class="slider"></span>
                        </label>
                    </b-col>

                      <!-- Enable_Print_Invoice -->
                    <b-col md="4" class="mt-3 mb-3">
                       <label class="switch switch-primary mr-3">
                         {{$t('Enable_Print_Invoice')}}
                          <input  type="checkbox" v-model="pos_settings.is_printable">
                          <span class="slider"></span>
                        </label>
                    </b-col>


                  <!-- products_per_page  -->
                  <b-col lg="4" md="4" sm="12">
                    <validation-provider
                      name="products_per_page"
                      :rules="{ required: true}"
                      v-slot="validationContext"
                    >
                      <b-form-group label="How many items do you want to display *">
                        <b-form-input
                          :state="getValidationState(validationContext)"
                          aria-describedby="products_per_page-feedback"
                          label="How many items do you want to display."
                          placeholder="How many items do you want to display."
                          v-model="pos_settings.products_per_page"
                          type="number"
                        ></b-form-input>
                        <b-form-invalid-feedback
                          id="products_per_page-feedback"
                        >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                      </b-form-group>
                    </validation-provider>
                  </b-col>

                  <!-- Invoice Paper Size (A4 full invoice, or 80mm / 58mm thermal receipt) -->
                  <b-col lg="4" md="4" sm="12">
                    <b-form-group :label="($t('InvoicePaperSize') || 'Invoice Paper Size') + ' *'">
                      <b-form-select v-model="pos_settings.invoice_paper_size" :options="[
                        { value: 'A4', text: 'A4 / Letter (full invoice)' },
                        { value: '80mm', text: '80mm thermal receipt' },
                        { value: '58mm', text: '58mm thermal receipt' }
                      ]"></b-form-select>
                      <small class="text-muted">80mm is the common POS receipt printer.</small>
                    </b-form-group>
                  </b-col>

                  <!-- Receipt Font Size (thermal legibility) -->
                  <b-col lg="4" md="4" sm="12">
                    <b-form-group :label="$t('ReceiptFontSize') || 'Receipt Font Size'">
                      <b-form-select v-model="pos_settings.print_font_size" :options="[
                        { value: 'small', text: 'Small' },
                        { value: 'normal', text: 'Normal' },
                        { value: 'large', text: 'Large' }
                      ]"></b-form-select>
                    </b-form-group>
                  </b-col>

                  <!-- ===== FBR Digital Invoicing — REAL-TIME (Stage 1: config only) ===== -->
                  <b-col md="12"><hr class="mt-2 mb-3"></b-col>
                  <b-col md="12">
                    <h6 class="mb-1">FBR Digital Invoicing — Real-time (FBR / PRAL)</h6>
                    <p class="text-muted small mb-1">
                      Connection settings for the <strong>real</strong> FBR digital invoice — the one that gets a
                      genuine, verifiable FBR invoice number &amp; QR from FBR's live system.
                    </p>
                    <p class="small mb-3" style="color:#b8860b;">
                      Config only for now. The live submission is built &amp; certified in FBR's sandbox once you add
                      your token. Needs FBR/IRIS registration + a PRAL Bearer token (your tax consultant arranges this).
                    </p>
                  </b-col>

                  <b-col md="4" class="mt-1 mb-3">
                    <label class="switch switch-primary mr-3">
                      Enable Digital Invoicing
                      <input type="checkbox" v-model="pos_settings.fbr_di_enabled">
                      <span class="slider"></span>
                    </label>
                  </b-col>

                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="Environment">
                      <b-form-select v-model="pos_settings.fbr_di_environment" :disabled="!pos_settings.fbr_di_enabled" :options="[
                        { value: 'sandbox', text: 'Sandbox (testing)' },
                        { value: 'production', text: 'Production (live)' }
                      ]"></b-form-select>
                    </b-form-group>
                  </b-col>

                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="Default sales tax rate (%)">
                      <input type="number" step="0.01" class="form-control" v-model="pos_settings.fbr_di_default_tax_rate"
                             :disabled="!pos_settings.fbr_di_enabled" placeholder="e.g. 18">
                    </b-form-group>
                  </b-col>

                  <b-col md="12">
                    <b-form-group label="FBR / PRAL API token (Bearer)">
                      <textarea class="form-control" rows="2" v-model="pos_settings.fbr_di_token"
                                :disabled="!pos_settings.fbr_di_enabled"
                                placeholder="Paste your PRAL / IRIS token (sandbox or production)"></textarea>
                      <small class="text-muted">You get this from IRIS/PRAL after registration. Stored for this shop only.</small>
                    </b-form-group>
                  </b-col>

                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="Seller NTN">
                      <input type="text" class="form-control" v-model="pos_settings.fbr_di_seller_ntn" :disabled="!pos_settings.fbr_di_enabled">
                    </b-form-group>
                  </b-col>
                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="Seller STRN">
                      <input type="text" class="form-control" v-model="pos_settings.fbr_di_seller_strn" :disabled="!pos_settings.fbr_di_enabled">
                    </b-form-group>
                  </b-col>
                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="POS registration ID">
                      <input type="text" class="form-control" v-model="pos_settings.fbr_di_pos_id" :disabled="!pos_settings.fbr_di_enabled">
                    </b-form-group>
                  </b-col>

                  <!-- ========================= Pay by QR (manual confirm) ========================= -->
                  <b-col md="12"><hr class="mt-2 mb-3"></b-col>
                  <b-col md="12">
                    <h6 class="mb-1">Pay by QR (manual confirm)</h6>
                    <p class="text-muted small mb-3">
                      Show a QR + your payment number at checkout so customers can scan &amp; pay from their
                      own app. The cashier confirms the payment by hand (there is no automatic detection).
                    </p>
                  </b-col>

                  <!-- Enable Pay by QR -->
                  <b-col md="4" class="mt-1 mb-3">
                    <label class="switch switch-primary mr-3">
                      Enable Pay by QR
                      <input type="checkbox" v-model="pos_settings.payqr_enabled">
                      <span class="slider"></span>
                    </label>
                  </b-col>

                  <!-- Default method shown first -->
                  <b-col lg="4" md="4" sm="12">
                    <b-form-group label="QR shows first">
                      <b-form-select v-model="pos_settings.payqr_default_method" :options="[
                        { value: 'easypaisa', text: 'Easypaisa' },
                        { value: 'jazzcash', text: 'JazzCash' },
                        { value: 'bank', text: 'Bank account' },
                        { value: 'raast', text: 'Raast ID' }
                      ]"></b-form-select>
                    </b-form-group>
                  </b-col>

                  <b-col md="12">
                    <p class="text-muted small mb-2">
                      Upload the QR image from your own wallet app (Easypaisa / JazzCash / bank / Raast)
                      for each method you use. At checkout the cashier picks a method and your uploaded
                      QR is shown for the customer to scan. The number below is shown as text under the QR.
                    </p>
                  </b-col>

                  <b-col v-for="m in payqrMethods" :key="m.key" lg="3" md="6" sm="12">
                    <b-form-group :label="m.label">
                      <b-form-input v-model="pos_settings[m.field]" :placeholder="m.ph"></b-form-input>
                    </b-form-group>

                    <!-- Upload / preview / remove this method's QR image -->
                    <div class="payqr-upload">
                      <div v-if="qrPreviewSrc(m.key)" class="payqr-thumb-wrap">
                        <img :src="qrPreviewSrc(m.key)" class="payqr-thumb" alt="QR preview"/>
                        <button type="button" class="payqr-remove" @click="removeQr(m.key)" title="Remove this QR image">
                          <i class="i-Close"></i> Remove
                        </button>
                      </div>
                      <label class="payqr-pick">
                        <i class="i-Upload"></i> {{ qrPreviewSrc(m.key) ? 'Change QR image' : 'Upload QR image' }}
                        <input type="file" accept="image/*" hidden @change="onQrPick(m.key, $event)"/>
                      </label>
                    </div>
                  </b-col>

                  <b-col md="12"><hr class="mt-1 mb-3"></b-col>

                  <b-col md="12">
                    <b-form-group>
                      <b-button variant="primary" type="submit"><i class="i-Yes me-2 font-weight-bold"></i> {{$t('submit')}}</b-button>
                    </b-form-group>
                  </b-col>
                </b-row>
              </b-card-body>
            </b-card>
          </b-col>
        </b-row>
      </b-form>
    </validation-observer>

  </div>
</template>

<script>
import { mapActions, mapGetters } from "vuex";
import NProgress from "nprogress";

export default {
  metaInfo: {
    title: "POS Settings"
  },
  data() {
    return {
      
      isLoading: true,
     
      pos_settings:{
        note_customer:"",
        show_note:"",
        show_barcode:"",
        show_discount:"",
        show_phone:"",
        show_email:"",
        show_address:"",
        show_customer:"",
        show_Warehouse:"",
        is_printable:'',
        products_per_page:'',
        invoice_paper_size:'A4',
        print_font_size:'normal',
        payqr_enabled:false,
        payqr_easypaisa:'',
        payqr_jazzcash:'',
        payqr_bank:'',
        payqr_raast:'',
        payqr_default_method:'easypaisa',
        payqr_easypaisa_img:'',
        payqr_jazzcash_img:'',
        payqr_bank_img:'',
        payqr_raast_img:'',
        fbr_enabled:false,
        fbr_reg_number:'',
        fbr_verify_text:'Verify this invoice through FBR TaxAsaan MobileApp or SMS at 9966 and win exciting prizes in draw',
        fbr_show_qr:true,
        fbr_show_barcode:true,
        fbr_di_enabled:false,
        fbr_di_environment:'sandbox',
        fbr_di_token:'',
        fbr_di_seller_ntn:'',
        fbr_di_seller_strn:'',
        fbr_di_pos_id:'',
        fbr_di_default_tax_rate:0,
      },

      // The four Pay-by-QR methods rendered as number + QR-image uploader columns.
      payqrMethods: [
        { key:'easypaisa', label:'Easypaisa number',    ph:'03xx-xxxxxxx',             field:'payqr_easypaisa' },
        { key:'jazzcash',  label:'JazzCash number',      ph:'03xx-xxxxxxx',             field:'payqr_jazzcash' },
        { key:'bank',      label:'Bank account / IBAN',  ph:'Title • IBAN / Account #', field:'payqr_bank' },
        { key:'raast',     label:'Raast ID',             ph:'Raast ID / linked number',field:'payqr_raast' },
      ],
      // Per-method upload state: a freshly-picked image (base64 data URL) and/or a clear flag.
      qrImg: {
        easypaisa: { data:null, clear:false },
        jazzcash:  { data:null, clear:false },
        bank:      { data:null, clear:false },
        raast:     { data:null, clear:false },
      },

      // AI Bill Scanner credentials (super-admin only) — one active provider.
      ai: {
        provider: 'claude',
        providers: {
          claude: { configured:false, masked:'', model:'claude-opus-4-8' },
          openai: { configured:false, masked:'', model:'gpt-4o' },
          gemini: { configured:false, masked:'', model:'gemini-2.0-flash' },
        },
        newKey: '',
        saving: false,
      },

    };
  },

  computed: {
    ...mapGetters(["currentUser"]),
    activeAi() {
      return this.ai.providers[this.ai.provider] || { configured:false, masked:'', model:'' };
    },
    keyPlaceholder() {
      return { claude:'sk-ant-…', openai:'sk-…', gemini:'AIza…' }[this.ai.provider] || 'API key';
    },
    modelHint() {
      return {
        claude: 'e.g. claude-opus-4-8, claude-sonnet-4-6, claude-haiku-4-5',
        openai: 'e.g. gpt-4o, gpt-4o-mini, gpt-4.1',
        gemini: 'e.g. gemini-2.0-flash, gemini-1.5-pro, gemini-2.5-flash',
      }[this.ai.provider] || '';
    },
  },

  methods: {
    ...mapActions(["refreshUserPermissions"]),

     //------------- Submit Validation Pos Setting
    Submit_Pos_Settings() {
      this.$refs.Submit_Pos_Settings.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {
          this.Update_Pos_Settings();
        }
      });
    },

    //------ Toast
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, {
        title: title,
        variant: variant,
        solid: true
      });
    },

    getValidationState({ dirty, validated, valid = null }) {
      return dirty || validated ? valid : null;
    },

    // ---------- Pay-by-QR image upload ----------
    // What to show in the preview: the freshly-picked image if any, else the saved one
    // (unless the shop just removed it), else nothing.
    qrPreviewSrc(key) {
      const st = this.qrImg[key] || {};
      if (st.data) return st.data;
      if (st.clear) return "";
      const saved = this.pos_settings["payqr_" + key + "_img"];
      return saved ? "/images/" + saved : "";
    },
    // Read the chosen file, downscale it in-browser (longest side ≤ 800px) and keep the
    // resulting small PNG data URL in component state until save. Downscaling keeps the
    // payload tiny so several QR images can be saved in one request without hitting PHP's
    // upload/post size limits.
    onQrPick(key, event) {
      const file = event.target.files && event.target.files[0];
      event.target.value = ""; // allow re-picking the same file
      if (!file) return;
      if (!/^image\//.test(file.type)) {
        this.makeToast("danger", "Please choose an image file.", this.$t("Failed"));
        return;
      }
      if (file.size > 10 * 1024 * 1024) {
        this.makeToast("danger", "QR image must be under 10 MB.", this.$t("Failed"));
        return;
      }
      const reader = new FileReader();
      reader.onload = (e) => {
        const img = new Image();
        img.onload = () => {
          const max = 800;
          let { width, height } = img;
          if (width > max || height > max) {
            const s = Math.min(max / width, max / height);
            width = Math.round(width * s); height = Math.round(height * s);
          }
          const canvas = document.createElement("canvas");
          canvas.width = width; canvas.height = height;
          const ctx = canvas.getContext("2d");
          ctx.fillStyle = "#fff"; ctx.fillRect(0, 0, width, height); // white bg for transparent PNGs
          ctx.drawImage(img, 0, 0, width, height);
          this.qrImg[key].data = canvas.toDataURL("image/png");
          this.qrImg[key].clear = false;
        };
        img.onerror = () => { this.makeToast("danger", "That image could not be read.", this.$t("Failed")); };
        img.src = e.target.result;
      };
      reader.readAsDataURL(file);
    },
    // Drop a picked-but-unsaved image, or mark a saved one for removal on the next save.
    removeQr(key) {
      if (this.qrImg[key].data) { this.qrImg[key].data = null; return; }
      this.qrImg[key].data = null;
      this.qrImg[key].clear = true;
    },


      //---------------------------------- Update_Pos_Settings ----------------\\
    Update_Pos_Settings() {
      NProgress.start();
      NProgress.set(0.1);
      axios
        .put("pos_settings/" + this.pos_settings.id, {
          note_customer: this.pos_settings.note_customer,
          show_note: this.pos_settings.show_note,
          show_barcode: this.pos_settings.show_barcode,
          show_discount: this.pos_settings.show_discount,
          show_phone: this.pos_settings.show_phone,
          show_email: this.pos_settings.show_email,
          show_address: this.pos_settings.show_address,
          show_customer: this.pos_settings.show_customer,  
          show_Warehouse: this.pos_settings.show_Warehouse,  
          is_printable: this.pos_settings.is_printable,
          products_per_page: this.pos_settings.products_per_page,
          allow_negative_stock: this.pos_settings.allow_negative_stock,
          invoice_paper_size: this.pos_settings.invoice_paper_size,
          print_font_size: this.pos_settings.print_font_size,
          payqr_enabled: this.pos_settings.payqr_enabled,
          payqr_easypaisa: this.pos_settings.payqr_easypaisa,
          payqr_jazzcash: this.pos_settings.payqr_jazzcash,
          payqr_bank: this.pos_settings.payqr_bank,
          payqr_raast: this.pos_settings.payqr_raast,
          payqr_default_method: this.pos_settings.payqr_default_method,
          // Pay-by-QR images: send a new base64 image and/or a clear flag per method.
          payqr_easypaisa_img_data: this.qrImg.easypaisa.data || '',
          payqr_easypaisa_img_clear: this.qrImg.easypaisa.clear ? '1' : '',
          payqr_jazzcash_img_data: this.qrImg.jazzcash.data || '',
          payqr_jazzcash_img_clear: this.qrImg.jazzcash.clear ? '1' : '',
          payqr_bank_img_data: this.qrImg.bank.data || '',
          payqr_bank_img_clear: this.qrImg.bank.clear ? '1' : '',
          payqr_raast_img_data: this.qrImg.raast.data || '',
          payqr_raast_img_clear: this.qrImg.raast.clear ? '1' : '',
          // FBR Invoice section (display-only)
          fbr_enabled: this.pos_settings.fbr_enabled,
          fbr_reg_number: this.pos_settings.fbr_reg_number,
          fbr_verify_text: this.pos_settings.fbr_verify_text,
          fbr_show_qr: this.pos_settings.fbr_show_qr,
          fbr_show_barcode: this.pos_settings.fbr_show_barcode,
          // FBR Digital Invoicing (real-time) connection settings
          fbr_di_enabled: this.pos_settings.fbr_di_enabled,
          fbr_di_environment: this.pos_settings.fbr_di_environment,
          fbr_di_token: this.pos_settings.fbr_di_token,
          fbr_di_seller_ntn: this.pos_settings.fbr_di_seller_ntn,
          fbr_di_seller_strn: this.pos_settings.fbr_di_seller_strn,
          fbr_di_pos_id: this.pos_settings.fbr_di_pos_id,
          fbr_di_default_tax_rate: this.pos_settings.fbr_di_default_tax_rate,
        })
        .then(response => {
          Fire.$emit("Event_Pos_Settings");
          this.makeToast(
            "success",
            this.$t("Successfully_Updated"),
            this.$t("Success")
          );
          NProgress.done();
        })
        .catch(error => {
          NProgress.done();
          this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
        });
    },


 //---------------------------------- Get_pos_Settings ----------------\\ 
    // ---------- AI Bill Scanner credentials (super-admin) ----------
    applyAiStatus(d) {
      if (!d) return;
      if (d.provider) this.ai.provider = d.provider;
      const p = d.providers || {};
      ["claude", "openai", "gemini"].forEach(k => {
        if (p[k]) {
          this.ai.providers[k].configured = !!p[k].configured;
          this.ai.providers[k].masked = p[k].masked || "";
          if (p[k].model) this.ai.providers[k].model = p[k].model;
        }
      });
    },
    loadAiSettings() {
      if (!(this.currentUser && this.currentUser.is_super_admin)) return;
      axios.get("super-admin/ai-settings").then(r => this.applyAiStatus(r.data)).catch(() => {});
    },
    saveAiKey() {
      this.ai.saving = true;
      axios.put("super-admin/ai-settings", {
        provider: this.ai.provider,
        api_key: this.ai.newKey || "",
        model: this.activeAi.model,
      }).then(r => {
        this.applyAiStatus(r.data);
        this.ai.newKey = "";
        this.ai.saving = false;
        this.makeToast("success", "Saved. " + this.ai.provider + " is now the active provider.", "AI settings");
      }).catch(err => {
        this.ai.saving = false;
        const msg = (err.response && err.response.data && err.response.data.message) || "Could not save.";
        this.makeToast("danger", msg, "AI settings");
      });
    },
    clearAiKey() {
      this.ai.saving = true;
      axios.put("super-admin/ai-settings", {
        provider: this.ai.provider, clear: true, model: this.activeAi.model,
      }).then(r => {
        this.applyAiStatus(r.data);
        this.ai.newKey = "";
        this.ai.saving = false;
        this.makeToast("info", "Key removed for " + this.ai.provider + ".", "AI settings");
      }).catch(() => {
        this.ai.saving = false;
        this.makeToast("danger", "Could not remove the key.", "AI settings");
      });
    },

    get_pos_Settings() {
      axios
        .get("get_pos_Settings")
        .then(response => {
          this.pos_settings = response.data.pos_settings;
          // Clear any pending upload/clear state — previews now reflect the saved images.
          this.qrImg = {
            easypaisa: { data:null, clear:false },
            jazzcash:  { data:null, clear:false },
            bank:      { data:null, clear:false },
            raast:     { data:null, clear:false },
          };
          this.isLoading = false;
        })
        .catch(error => {
          this.isLoading = false;
        });
    },

   
  }, //end Methods

  //----------------------------- Created function-------------------

  created: function() {
    this.get_pos_Settings();
    this.loadAiSettings();

     Fire.$on("Event_Pos_Settings", () => {
      this.get_pos_Settings();
    });

  }
};
</script>

<style scoped>
/* Pay-by-QR per-method image uploader */
.payqr-upload { margin-top: -6px; margin-bottom: 10px; }
.payqr-thumb-wrap {
  display: inline-flex; flex-direction: column; align-items: flex-start; gap: 4px; margin-bottom: 6px;
}
.payqr-thumb {
  width: 92px; height: 92px; object-fit: contain;
  border: 1px solid #e2e4ee; border-radius: 10px; background: #fff; padding: 4px;
}
.payqr-remove {
  border: none; background: none; color: #e04b4b; font-size: 12px; font-weight: 600;
  cursor: pointer; padding: 0; display: inline-flex; align-items: center; gap: 4px;
}
.payqr-remove:hover { text-decoration: underline; }
.payqr-pick {
  display: inline-flex; align-items: center; gap: 6px; cursor: pointer;
  font-size: 12px; font-weight: 600; color: #7c4dff;
  background: rgba(124,77,255,.08); border: 1px dashed #b9a6ff; border-radius: 8px;
  padding: 6px 12px; margin: 0;
}
.payqr-pick:hover { background: rgba(124,77,255,.16); }
</style>