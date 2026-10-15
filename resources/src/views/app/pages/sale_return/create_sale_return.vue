<template>
  <div class="main-content">
    <breadcumb :page="$t('CreateSaleReturn')" :folder="$t('ListReturns')"/>
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <validation-observer ref="create_sale_return" v-if="!isLoading">
      <b-form @submit.prevent="Submit_sale_return">
        <b-row>
          <b-col lg="12" md="12" sm="12">
            <b-card>
              <b-row>
                 <!-- date  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider
                    name="date"
                    :rules="{ required: true}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('date') + ' ' + '*'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="date-feedback"
                        type="date"
                        v-model="sale_return.date"
                      ></b-form-input>
                      <b-form-invalid-feedback
                        id="OrderTax-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                  <!-- Sale (hidden in scan/ad-hoc mode — no original sale) -->
               <b-col v-if="!adhoc" lg="4" md="4" sm="12" class="mb-3">
                  <b-form-group :label="$t('Sale')">
                    <b-form-input
                      label="Sale"
                      v-model="sale_return.sale_ref"
                      disabled="disabled"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

                 <!-- Status  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Status" :rules="{ required: true}">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Status') + ' ' + '*'">
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="sale_return.statut"
                        :reduce="label => label.value"
                        :placeholder="$t('Choose_Status')"
                        :options="
                                [
                                  {label: 'Received', value: 'received'},
                                  {label: 'Pending', value: 'pending'}
                                ]"
                      ></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- ===== Scan / ad-hoc mode: pick customer + warehouse, then scan a bill ===== -->
                <template v-if="adhoc">
                  <b-col lg="4" md="4" sm="12" class="mb-3">
                    <validation-provider name="Customer" :rules="{ required: true }">
                      <b-form-group slot-scope="{ valid, errors }" :label="$t('Customer') + ' *'">
                        <v-select
                          :class="{ 'is-invalid': !!errors.length }"
                          v-model="sale_return.client_id"
                          :reduce="label => label.value"
                          :placeholder="$t('Choose_Customer')"
                          :options="clients.map(c => ({ label: c.name, value: c.id }))"
                        ></v-select>
                        <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                      </b-form-group>
                    </validation-provider>
                  </b-col>
                  <b-col lg="4" md="4" sm="12" class="mb-3">
                    <validation-provider name="Warehouse" :rules="{ required: true }">
                      <b-form-group slot-scope="{ valid, errors }" :label="$t('warehouse') + ' *'">
                        <v-select
                          :class="{ 'is-invalid': !!errors.length }"
                          v-model="sale_return.warehouse_id"
                          @input="Selected_Warehouse"
                          :reduce="label => label.value"
                          :placeholder="$t('Choose_Warehouse')"
                          :options="warehouses.map(w => ({ label: w.name, value: w.id }))"
                        ></v-select>
                        <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                      </b-form-group>
                    </validation-provider>
                  </b-col>
                  <b-col md="12" class="mb-3">
                    <button v-if="$featureOn('bill_scanner')" type="button" class="btn btn-outline-primary btn-sm" @click="openBillScanner()">
                      <i class="i-Receipt-4"></i> Scan Bill
                    </button>
                    <bill-scanner ref="billScanner" :products="products" mode="sale"
                      :currency-sym="currentUser.currency" @confirm="onBillScanned" />
                  </b-col>
                </template>

                <!-- details product  -->
                <b-col md="12">
                  <h5>{{$t('list_product_returns')}} *</h5>
                  <div class="alert alert-danger">{{$t('products_refunded_alert')}}</div>

                  <div class="table-responsive">
                    <table class="table table-hover">
                      <thead class="bg-gray-300">
                        <tr>
                          <th scope="col">#</th>
                          <th scope="col">{{$t('ProductName')}}</th>
                          <th scope="col">{{$t('Net_Unit_Price')}}</th>
                          <th scope="col">{{$t('Quantity_sold')}}</th>
                          <th scope="col">{{$t('Qty_return')}}</th>
                          <th scope="col">{{$t('Discount')}}</th>
                          <th scope="col">{{$t('Tax')}}</th>
                          <th scope="col">{{$t('SubTotal')}}</th>
                          <!-- <th scope="col" class="text-center">
                            <i class="fa fa-trash"></i>
                          </th> -->
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-if="details.length <=0">
                          <td colspan="9">{{$t('NodataAvailable')}}</td>
                        </tr>
                        <tr v-for="detail  in details">
                          <td>{{detail.detail_id}}</td>
                          <td>
                            <span>{{detail.code}}</span>
                            <br>
                            <span class="badge badge-success">{{detail.name}}</span>
                            
                          </td>
                          <td>{{currentUser.currency}} {{formatNumber(detail.Net_price, 3)}}</td>
                          <td>
                            <span
                              class="badge badge-outline-warning"
                            >{{detail.sale_quantity}} {{detail.unitSale}}</span>
                          </td>
                          <td>
                            <div class="quantity">
                              <b-input-group>
                                <b-input-group-prepend>
                                  <span
                                    class="btn btn-primary btn-sm"
                                    @click="decrement(detail ,detail.detail_id)"
                                  >-</span>
                                </b-input-group-prepend>
                                <input
                                  class="form-control"
                                  @keyup="Verified_Qty(detail,detail.detail_id)"
                                  :min="0.00"
                                  v-model.number="detail.quantity"
                                >
                                <b-input-group-append>
                                  <span
                                    class="btn btn-primary btn-sm"
                                    @click="increment(detail ,detail.detail_id)"
                                  >+</span>
                                </b-input-group-append>
                              </b-input-group>
                            </div>
                          </td>
                          <td>{{currentUser.currency}} {{formatNumber(detail.DiscountNet * detail.quantity, 2)}}</td>
                          <td>{{currentUser.currency}} {{formatNumber(detail.taxe * detail.quantity, 2)}}</td>
                          <td>{{currentUser.currency}} {{detail.subtotal.toFixed(2)}}</td>
                           <!-- <td>
                            <i @click="delete_Product_Detail(detail.detail_id)" class="i-Close-Window text-25 text-danger"></i>
                          </td> -->
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </b-col>

                <div class="offset-md-9 col-md-3 mt-4">
                  <table class="table table-striped table-sm">
                    <tbody>
                      <tr>
                        <td class="bold">{{$t('OrderTax')}}</td>
                        <td>
                          <span>{{currentUser.currency}} {{sale_return.TaxNet.toFixed(2)}} ({{formatNumber(sale_return.tax_rate ,2)}} %)</span>
                        </td>
                      </tr>
                      <tr>
                        <td class="bold">{{$t('Discount')}}</td>
                        <td>{{currentUser.currency}} {{sale_return.discount.toFixed(2)}}</td>
                      </tr>
                      <tr>
                        <td class="bold">{{$t('Shipping')}}</td>
                        <td>{{currentUser.currency}} {{sale_return.shipping.toFixed(2)}}</td>
                      </tr>
                      <tr>
                        <td>
                          <span class="font-weight-bold">{{$t('Total')}}</span>
                        </td>
                        <td>
                          <span
                            class="font-weight-bold"
                          >{{currentUser.currency}} {{GrandTotal.toFixed(2)}}</span>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>

                 <!-- Order Tax  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider
                    name="Order Tax"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('OrderTax')">
                      <b-input-group append="%">
                        <b-form-input
                          :state="getValidationState(validationContext)"
                          aria-describedby="OrderTax-feedback"
                          label="Order Tax"
                          v-model.number="sale_return.tax_rate"
                          @keyup="keyup_OrderTax()"
                        ></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback
                        id="OrderTax-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Discount -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider
                    name="Discount"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('Discount')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input
                          :state="getValidationState(validationContext)"
                          aria-describedby="Discount-feedback"
                          label="Discount"
                          v-model.number="sale_return.discount"
                          @keyup="keyup_Discount()"
                        ></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback
                        id="Discount-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Shipping  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider
                    name="Shipping"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('Shipping')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input
                          :state="getValidationState(validationContext)"
                          aria-describedby="Shipping-feedback"
                          label="Shipping"
                          v-model.number="sale_return.shipping"
                          @keyup="keyup_Shipping()"
                        ></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback
                        id="Shipping-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>
                
                <b-col md="12">
                  <b-form-group :label="$t('Please_provide_any_details')">
                    <textarea
                      v-model="sale_return.notes"
                      rows="4"
                      class="form-control"
                      :placeholder="$t('Afewwords')"
                    ></textarea>
                  </b-form-group>
                </b-col>
                <b-col md="12">
                  <b-form-group>
                    <b-button variant="primary" @click="Submit_sale_return" :disabled="SubmitProcessing"><i class="i-Yes me-2 font-weight-bold"></i> {{$t('submit')}}</b-button>
                     <div v-once class="typo__p" v-if="SubmitProcessing">
                      <div class="spinner sm spinner-primary mt-3"></div>
                    </div>
                  </b-form-group>
                </b-col>
              </b-row>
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
import offlineOps from "../../../../offline/offlineOps";
import offlineDb from "../../../../offline/offlineDb";
import { netState } from "../../../../offline/connectivity";
import BillScanner from "../../../../components/BillScanner.vue";

export default {
  components: { BillScanner },
  metaInfo: {
    title: "Create Sale Return"
  },
  data() {
    return {
      isLoading: true,
      SubmitProcessing:false,
      // Ad-hoc (scan) mode: a standalone return NOT tied to an original sale.
      adhoc: false,
      clients: [],
      warehouses: [],
      products: [],
      details: [],
      detail: {},
      sales: [],
      sale_return: {
        id: "",
        date: new Date().toISOString().slice(0, 10),
        statut: "received",
        notes: "",
        client_id: "",
        warehouse_id: "",
        sale_id:"",
        tax_rate: 0,
        TaxNet: 0,
        shipping: 0,
        discount: 0
      },
      total: 0,
      GrandTotal: 0,
    };
  },

  computed: {
    ...mapGetters(["currentUser"])
  },

  methods: {


    //--- Submit Validate Create Sale Return
    Submit_sale_return() {
      this.$refs.create_sale_return.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {
          this.create_sale_return();
        }
      });
    },
  
    //---Validate State Fields
    getValidationState({ dirty, validated, valid = null }) {
      return dirty || validated ? valid : null;
    },

    //------ Toast
    makeToast(variant, msg, title) {
      this.$root.$bvToast.toast(msg, {
        title: title,
        variant: variant,
        solid: true
      });
    },
 
    //---------------------- Event Select sale ------------------------------\\
    // Selected_Sale_Ref(value) {
    //   this.Get_Products_By_Sale(value);
    // },

    //------------------------------------ Get Products By Sale -------------------------\\

    // Get_Products_By_Sale(id) {
    //   // Start the progress bar.
    //     NProgress.start();
    //     NProgress.set(0.1);
    //   axios
    //     .get("get_Products_by_sale/" + id)
    //      .then(response => {
    //         this.details = response.data.details;
    //         this.sale_return = response.data.sale_return;
    //         this.sale_return.date = new Date().toISOString().slice(0, 10);
    //         this.Calcul_Total();
    //         NProgress.done();

    //         })
    //       .catch(error => {
    //       });
    // },

    //-----------------------------------Verified QTY ------------------------------\\
    Verified_Qty(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          if (isNaN(detail.quantity)) {
            this.details[i].quantity = 1;
          }

          if (detail.quantity > detail.sale_quantity) {
            this.makeToast("warning", this.$t("qty_return_is_greater_than_qty_sold"), this.$t("Warning"));
            this.details[i].quantity = detail.sale_quantity;
          } else {
            this.details[i].quantity = detail.quantity;
          }

          this.Calcul_Total();
          this.$forceUpdate();
        }
      }
    },

    //-----------------------------------increment QTY ------------------------------\\

    increment(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          if (detail.quantity + 1 > detail.sale_quantity) {
            this.makeToast("warning", this.$t("qty_return_is_greater_than_qty_sold"), this.$t("Warning"));
          } else {
            this.formatNumber(this.details[i].quantity++, 2);
          }
        }
      }
      this.$forceUpdate();
      this.Calcul_Total();
    },

    //-----------------------------------decrement QTY ------------------------------\\

    decrement(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          if (detail.quantity - 1 > 0) {
            if (detail.quantity - 1 > detail.sale_quantity) {
              this.makeToast(
                "warning",
                this.$t("qty_return_is_greater_than_qty_sold"),
                this.$t("Warning")
              );
            } else {
              this.formatNumber(this.details[i].quantity--, 2);
            }
          }
        }
      }
      this.$forceUpdate();
      this.Calcul_Total();
    },

    //------------------------------Formetted Numbers -------------------------\\
    formatNumber(number, dec) {
      const value = (typeof number === "string"
        ? number
        : number.toString()
      ).split(".");
      if (dec <= 0) return value[0];
      let formated = value[1] || "";
      if (formated.length > dec)
        return `${value[0]}.${formated.substr(0, dec)}`;
      while (formated.length < dec) formated += "0";
      return `${value[0]}.${formated}`;
    },

    //-----------------------------------------Calcul Total ------------------------------\\
    Calcul_Total() {
      this.total = 0;
      for (var i = 0; i < this.details.length; i++) {
        var tax = this.details[i].taxe * this.details[i].quantity;
        this.details[i].subtotal = parseFloat(
          this.details[i].quantity * this.details[i].Net_price + tax
        );
        this.total = parseFloat(this.total + this.details[i].subtotal);
      }

      const total_without_discount = parseFloat(
        this.total - this.sale_return.discount
      );
      this.sale_return.TaxNet = parseFloat(
        (total_without_discount * this.sale_return.tax_rate) / 100
      );
      this.GrandTotal = parseFloat(
        total_without_discount +
          this.sale_return.TaxNet +
          this.sale_return.shipping
      );

      var grand_total =  this.GrandTotal.toFixed(2);
      this.GrandTotal = parseFloat(grand_total);
    },

    //---------- keyup OrderTax
    keyup_OrderTax() {
      if (isNaN(this.sale_return.tax_rate)) {
        this.sale_return.tax_rate = 0;
      } else if(this.sale_return.tax_rate == ''){
         this.sale_return.tax_rate = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Discount

    keyup_Discount() {
      if (isNaN(this.sale_return.discount)) {
        this.sale_return.discount = 0;
      } else if(this.sale_return.discount == ''){
         this.sale_return.discount = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Shipping

    keyup_Shipping() {
      if (isNaN(this.sale_return.shipping)) {
        this.sale_return.shipping = 0;
      } else if(this.sale_return.shipping == ''){
         this.sale_return.shipping = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //-----------------------------------Delete Detail Product ------------------------------\\
    delete_Product_Detail(id) {
      for (var i = 0; i < this.details.length; i++) {
        if (id === this.details[i].detail_id) {
          this.details.splice(i, 1);
          this.Calcul_Total();
        }
      }
    },

    //-----------------------------------verified Qty If Null || 0 ------------------------------\\

    verifiedForm() {
      if (this.details.length <= 0) {
        this.makeToast(
          "warning",
          this.$t("AddProductToList"),
          this.$t("Warning")
        );
        return false;
      } else {
        var count = 0;
        for (var i = 0; i < this.details.length; i++) {
          if (
            this.details[i].quantity != "" ||
            this.details[i].quantity !== 0
          ) {
            count += 1;
          }
         
        }

        if (count === 0) {
          this.makeToast("warning", this.$t("Please_add_return_quantity"), this.$t("Warning"));

          return false;
        } else {
          return true;
        }
      }
    },

    //--------------------------------- Create Sale Return -------------------------\\
    create_sale_return() {
      if (this.verifiedForm()) {
        // Exactly the body the online endpoint expects — reused verbatim for the offline
        // queue so the server can replay it through the same store() controller.
        const payload = {
          date: this.sale_return.date,
          client_id: this.sale_return.client_id,
          sale_id: this.sale_return.sale_id,
          warehouse_id: this.sale_return.warehouse_id,
          statut: this.sale_return.statut,
          notes: this.sale_return.notes,
          tax_rate: this.sale_return.tax_rate?this.sale_return.tax_rate:0,
          TaxNet: this.sale_return.TaxNet?this.sale_return.TaxNet:0,
          discount: this.sale_return.discount?this.sale_return.discount:0,
          shipping: this.sale_return.shipping?this.sale_return.shipping:0,
          GrandTotal: this.GrandTotal,
          details: this.details
        };

        // OFFLINE: queue the return so it is never lost; opSyncEngine syncs it on reconnect.
        if (!netState.online) {
          this.SubmitProcessing = true;
          offlineOps.queue("sale_return", "create", payload)
            .then(() => {
              this.SubmitProcessing = false;
              this.makeToast("success", this.$t("Saved offline — will sync when back online."), this.$t("Saved offline"));
              this.$router.push({ name: "index_sale_return" });
            })
            .catch(() => {
              this.SubmitProcessing = false;
              this.makeToast("danger", this.$t("Could not save the return on this device."), this.$t("Failed"));
            });
          return;
        }

        this.SubmitProcessing = true;
        NProgress.start();
        NProgress.set(0.1);
        axios
          .post("returns/sale", payload)
          .then(response => {
            NProgress.done();
            this.makeToast(
              "success",
              this.$t("Create.TitleReturn"),
              this.$t("Success")
            );

             this.SubmitProcessing = false;
            this.$router.push({ name: "index_sale_return" });
          })
          .catch(error => {
            NProgress.done();
            this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
             this.SubmitProcessing = false;
          });
      }
    },

   

    //--------------------------------------- Get Elements ------------------------------\\
    GetElements() {
      let id = this.$route.params.id;
      const cacheKey = "sale_return_form_" + id;
      axios
        .get(`returns/sale/create_sell_return/${id}`)
        .then(response => {
          // Cache this return form so it can be opened again with no server/DB (offline).
          offlineDb.put("refdata", { key: cacheKey, data: response.data }).catch(() => {});
          this.applyReturnForm(response.data);
        })
        .catch(() => {
          // Server/DB unreachable → load the cached copy if we have one (warmed online or
          // opened before). Otherwise tell the user it wasn't cached yet.
          offlineDb
            .get("refdata", cacheKey)
            .then(row => {
              if (row && row.data) {
                this.applyReturnForm(row.data);
              } else {
                this.makeToast(
                  "warning",
                  this.$t("This return isn't available offline yet — open it once while online."),
                  this.$t("Offline")
                );
                setTimeout(() => { this.isLoading = false; }, 300);
              }
            })
            .catch(() => { this.isLoading = false; });
        });
    },

    // Apply the return-form data (from the server or the offline cache) to the screen.
    applyReturnForm(data) {
      this.details = data.details;
      this.sale_return = data.sale_return;
      this.sale_return.date = new Date().toISOString().slice(0, 10);
      this.Calcul_Total();
      this.isLoading = false;
    },

    // ================= Scan / ad-hoc standalone return =================
    initAdhoc() {
      this.adhoc = true;
      this.sale_return.sale_id = null;     // not linked to any original sale
      this.sale_return.sale_ref = "";
      this.sale_return.client_id = "";
      this.sale_return.warehouse_id = "";
      // Load customers + warehouses (same endpoints the POS uses).
      axios.get("get_clients_without_paginate").then(r => { this.clients = r.data || []; }).catch(() => {});
      axios.get("pos/data_create_pos").then(r => {
        this.warehouses = (r.data && r.data.warehouses) || [];
        const def = r.data && r.data.defaultWarehouse;
        if (def) { this.sale_return.warehouse_id = def; this.Get_Products_By_Warehouse(def); }
        if (r.data && r.data.defaultClient) this.sale_return.client_id = r.data.defaultClient;
      }).catch(() => {});
      this.isLoading = false;
    },
    Selected_Warehouse(value) {
      this.products = [];
      if (value) this.Get_Products_By_Warehouse(value);
    },
    Get_Products_By_Warehouse(id) {
      if (!id) return;
      axios.get("get_Products_by_warehouse/" + id + "?all_stock=1&is_sale=1&product_service=1&product_combo=1")
        .then(r => {
          this.products = r.data || [];
          this.$nextTick(this.maybeAutoScan);
        })
        .catch(() => {
          offlineDb.get("refdata", "pos_products_" + id).then(row => {
            if (row && row.data) this.products = row.data;
          }).catch(() => {});
        });
    },
    openBillScanner() {
      if (!this.sale_return.warehouse_id) { this.makeToast("warning", "Select a warehouse first.", "Scan bill"); return; }
      if (this.$refs.billScanner) this.$refs.billScanner.open();
    },
    // Auto-open the scanner once warehouse + products are ready (arrived via the menu link).
    maybeAutoScan() {
      if (!this.adhoc || this._scanOpened) return;
      if (!this.sale_return.warehouse_id || !(this.products && this.products.length)) return;
      this._scanOpened = true;
      this.openBillScanner();
    },
    // Build return lines directly from the scanned + matched products (the warehouse list
    // already carries Net_price / Unit_price / tax fields, so no extra fetch is needed).
    onBillScanned(payload) {
      const rows = (payload && payload.rows) || [];
      if (!rows.length) return;
      let added = 0;
      for (const row of rows) {
        const p = row && row.product;
        if (!p) continue;
        const qty = Math.round((parseFloat(row.qty) > 0 ? parseFloat(row.qty) : 1) * 1000) / 1000;
        const existing = this.details.find(
          d => d.code === p.code && String(d.product_variant_id) === String(p.product_variant_id)
        );
        if (existing) {
          existing.quantity = Math.round((parseFloat(existing.quantity || 0) + qty) * 1000) / 1000;
          existing.sale_quantity = existing.quantity;
          added++;
          continue;
        }
        this.details.push(this.buildReturnLine(p, qty));
        added++;
      }
      this.Calcul_Total();
      this.makeToast(added ? "success" : "warning", added + " item(s) added from the bill.", "Scan bill");
    },
    buildReturnLine(p, qty) {
      const ids = this.details.map(d => d.detail_id);
      const nextId = ids.length ? Math.max.apply(null, ids) + 1 : 1;
      return {
        detail_id: nextId,
        product_id: p.id,
        product_variant_id: p.product_variant_id,
        code: p.code,
        name: p.name,
        Net_price: parseFloat(p.Net_price) || 0,
        Unit_price: parseFloat(p.Unit_price) || 0,
        taxe: parseFloat(p.tax_price) || 0,
        tax_percent: p.tax_percent || 0,
        tax_method: p.tax_method || "1",
        sale_unit_id: p.sale_unit_id,
        unitSale: p.unitSale,
        discount: 0,
        discount_Method: "2",
        DiscountNet: 0,
        imei_number: "",
        quantity: qty,
        sale_quantity: qty,   // ad-hoc: the scanned qty is the "returnable" cap
        subtotal: 0,
      };
    }
  },

  //----------------------------- Created function-------------------
  created() {
    // Route `/app/sale_return/scan` (non-numeric id) → standalone scan mode (no original sale).
    const id = this.$route.params.id;
    if (id === undefined || id === null || isNaN(Number(id))) {
      this.initAdhoc();
    } else {
      this.GetElements();
    }
  }
};
</script>