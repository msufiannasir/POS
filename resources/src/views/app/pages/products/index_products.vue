<template>
  <div class="main-content">
    <breadcumb :page="$t('productsList')" :folder="$t('Products')"/>
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>
    <div v-else>
      <vue-good-table
        mode="remote"
        :columns="columns"
        :totalRows="totalRows"
        :rows="products"
        @on-page-change="onPageChange"
        @on-per-page-change="onPerPageChange"
        @on-sort-change="onSortChange"
        @on-search="onSearch"
        :select-options="{ 
          enabled: true ,
          clearSelectionText: '',
        }"
        @on-selected-rows-change="selectionChanged"
        :search-options="{
          enabled: true,
          placeholder: $t('Search_this_table'),  
        }"
        :pagination-options="{
        enabled: true,
        mode: 'records',
        nextLabel: 'next',
        prevLabel: 'prev',
      }"
        styleClass="tableOne vgt-table"
      >
        <div slot="selected-row-actions">
          <button class="btn btn-danger" @click="delete_by_selected()">{{$t('Del')}}</button>
        </div>
        <div slot="table-actions" class="mt-2 mb-3">
          <b-button variant="outline-info m-1" size="sm" v-b-toggle.sidebar-right>
            <i class="i-Filter-2"></i>
            {{ $t("Filter") }}
          </b-button>
          <b-button @click="Product_PDF()" size="sm" variant="outline-success m-1">
            <i class="i-File-Copy"></i> PDF
          </b-button>
          <vue-excel-xlsx
              class="btn btn-sm btn-outline-danger ripple m-1"
              :data="products"
              :columns="columns"
              :file-name="'products'"
              :file-type="'xlsx'"
              :sheet-name="'products'"
              >
              <i class="i-File-Excel"></i> EXCEL
          </vue-excel-xlsx>
          <b-button
            @click="Show_import_products()"
            size="sm"
            variant="info m-1"
            v-if="currentUserPermissions && currentUserPermissions.includes('product_import')"
          >
            <i class="i-Download"></i>
            {{ $t("import_products") }}
          </b-button>
          <router-link
            class="btn-sm btn btn-outline-primary btn-icon m-1"
            v-if="currentUserPermissions && currentUserPermissions.includes('products_add')"
            to="/app/products/grid"
            title="Add many products in an Excel-like grid"
          >
            <span class="ul-btn__icon"><i class="i-File-Horizontal-Text"></i></span>
            <span class="ul-btn__text ml-1">Quick Products Entry</span>
          </router-link>
          <router-link
            class="btn-sm btn btn-outline-success btn-icon m-1"
            v-if="currentUserPermissions && currentUserPermissions.includes('products_edit')"
            to="/app/products/update-prices"
            title="Bulk-update prices from a file"
          >
            <span class="ul-btn__icon"><i class="i-Money-2"></i></span>
            <span class="ul-btn__text ml-1">Update prices</span>
          </router-link>
          <router-link
            class="btn-sm btn btn-primary btn-icon m-1"
            v-if="currentUserPermissions && currentUserPermissions.includes('products_add')"
            to="/app/products/store"
          >
            <span class="ul-btn__icon">
              <i class="i-Add"></i>
            </span>
            <span class="ul-btn__text ml-1">{{$t('Add')}}</span>
          </router-link>
        </div>

        <template slot="table-row" slot-scope="props">
          <span v-if="props.column.field == 'actions'">
            <router-link
              v-if="currentUserPermissions && currentUserPermissions.includes('products_view')"
              v-b-tooltip.hover
              title="View"
              :to="{ name:'detail_product', params: { id: props.row.id} }"
            >
              <i class="i-Eye text-25 text-info"></i>
            </router-link>
            <router-link
              v-if="currentUserPermissions && currentUserPermissions.includes('products_edit')"
              v-b-tooltip.hover
              title="Edit"
              :to="{ name:'edit_product', params: { id: props.row.id } }"
            >
              <i class="i-Edit text-25 text-success"></i>
            </router-link>
            <a
              v-if="currentUserPermissions && currentUserPermissions.includes('products_edit')"
              @click="openAddStock(props.row)"
              v-b-tooltip.hover
              title="Add Stock"
              class="cursor-pointer"
            >
              <i class="i-Add text-25 text-primary"></i>
            </a>
            <a
              v-if="currentUserPermissions && currentUserPermissions.includes('products_delete')"
              @click="Remove_Product(props.row.id)"
              v-b-tooltip.hover
              title="Delete"
              class="cursor-pointer"
            >
              <i class="i-Close-Window text-25 text-danger"></i>
            </a>
          </span>
          <span v-else-if="props.column.field == 'image'">
            <b-img
              thumbnail
              height="50"
              width="50"
              fluid
              :src="'/images/products/' + props.row.image"
              alt="image"
            ></b-img>
          </span>
        </template>
      </vue-good-table>

      <!-- Multiple filter -->
      <b-sidebar id="sidebar-right" :title="$t('Filter')" bg-variant="white" right shadow>
        <div class="px-3 py-2">
          <b-row>
            <!-- Code Product  -->
            <b-col md="12">
              <b-form-group :label="$t('CodeProduct')">
                <b-form-input
                  label="Code Product"
                  :placeholder="$t('SearchByCode')"
                  v-model="Filter_code"
                ></b-form-input>
              </b-form-group>
            </b-col>

            <!-- Name  -->
            <b-col md="12">
              <b-form-group :label="$t('ProductName')">
                <b-form-input
                  label="Name Product"
                  :placeholder="$t('SearchByName')"
                  v-model="Filter_name"
                ></b-form-input>
              </b-form-group>
            </b-col>

            <!-- Category  -->
            <b-col md="12">
              <b-form-group :label="$t('Categorie')">
                <v-select
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Category')"
                  v-model="Filter_category"
                  :options="categories.map(categories => ({label: categories.name, value: categories.id}))"
                />
              </b-form-group>
            </b-col>

            <!-- Brand  -->
            <b-col md="12">
              <b-form-group :label="$t('Brand')">
                <v-select
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Brand')"
                  v-model="Filter_brand"
                  :options="brands.map(brands => ({label: brands.name, value: brands.id}))"
                />
              </b-form-group>
            </b-col>

            <b-col md="6" sm="12">
              <b-button
                @click="Get_Products(serverParams.page)"
                variant="primary m-1"
                size="sm"
                block
              >
                <i class="i-Filter-2"></i>
                {{ $t("Filter") }}
              </b-button>
            </b-col>

            <b-col md="6" sm="12">
              <b-button @click="Reset_Filter()" variant="danger m-1" size="sm" block>
                <i class="i-Power-2"></i>
                {{ $t("Reset") }}
              </b-button>
            </b-col>
          </b-row>
        </div>
      </b-sidebar>

      <!-- Modal Show Import Products -->
      <b-modal
        ok-only
        ok-title="Cancel"
        size="md"
        id="importProducts"
        :title="$t('import_products')"
      >
        <b-form @submit.prevent="Submit_import" enctype="multipart/form-data">
          <b-row>
            <!-- File -->
            <b-col md="12" sm="12" class="mb-3">
              <b-form-group>
                <input type="file" @change="onFileSelected" label="Choose File">
                <b-form-invalid-feedback
                  id="File-feedback"
                  class="d-block"
                >{{$t('field_must_be_in_csv_format')}}</b-form-invalid-feedback>
              </b-form-group>
            </b-col>

             <b-col md="6" sm="12">
            <b-button type="submit" variant="primary" :disabled="ImportProcessing" size="sm" block>{{ $t("submit") }}</b-button>
              <div v-once class="typo__p" v-if="ImportProcessing">
                <div class="spinner sm spinner-primary mt-3"></div>
              </div>
          </b-col>

            <b-col md="6" sm="12">
              <a
                :href="'/import/exemples/import_products.csv'"
                class="btn btn-info btn-sm btn-block"
                
              >{{ $t("Download_exemple") }}</a>
            </b-col>

            <b-col md="12" sm="12">
              <table class="table table-bordered table-sm mt-4">
                <tbody>
                  <tr>
                    <td>{{$t('Name_product')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                    </th>
                  </tr>

                   <tr>
                    <td>{{$t('CodeProduct')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                      {{$t('code_must_be_not_exist_already')}}
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('Categorie')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('ProductCost')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('ProductPrice')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('UnitProduct')}}</td>
                    <th>
                      <span class="badge badge-outline-success">{{$t('Field_is_required')}}</span>
                      {{$t('must_be_exist')}} {{$t('Please_use_short_name_of_unit')}}
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('Brand')}}</td>
                    <th>
                      <span class="badge badge-outline-info">{{$t('Field_optional')}}</span>
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('StockAlert')}}</td>
                    <th>
                      <span class="badge badge-outline-info">{{$t('Field_optional')}}</span>
                    </th>
                  </tr>

                  <tr>
                    <td>{{$t('Note')}}</td>
                    <th>
                      <span class="badge badge-outline-info">{{$t('Field_optional')}}</span>
                    </th>
                  </tr>
                </tbody>
              </table>
            </b-col>
          </b-row>
        </b-form>
      </b-modal>

      <!-- Modal Add / Set Stock -->
      <b-modal hide-footer size="md" id="addStock" :title="addStockForm.mode === 'set' ? 'Set Stock' : 'Add Stock'">
        <b-form @submit.prevent="Submit_add_stock">
          <b-row>
            <b-col md="12" class="mb-3">
              <label>Product</label>
              <b-form-input :value="addStockForm.product_name" disabled/>
            </b-col>
            <b-col md="12" class="mb-3">
              <label>Action</label>
              <b-form-radio-group
                v-model="addStockForm.mode"
                :options="[{ text: 'Add quantity', value: 'add' }, { text: 'Set stock to', value: 'set' }]"/>
            </b-col>
            <b-col md="12" class="mb-3">
              <label>Warehouse *</label>
              <b-form-select v-model="addStockForm.warehouse_id" required>
                <option :value="null" disabled>-- Choose warehouse --</option>
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </b-form-select>
            </b-col>
            <b-col md="12" class="mb-3">
              <label>{{ addStockForm.mode === 'set' ? 'New stock quantity *' : 'Quantity to add *' }}</label>
              <b-form-input type="number" step="any" min="0" v-model.number="addStockForm.quantity"
                placeholder="e.g. 100 or 12.5" required/>
              <small v-if="addStockForm.mode === 'set'" class="text-muted">
                Sets the exact stock. It flows to the shop's device on the next sync (keeping any offline sales it made).
              </small>
            </b-col>
            <b-col md="12">
              <b-button type="submit" variant="primary" :disabled="addStockProcessing || !addStockForm.warehouse_id || !stockQtyValid">
                {{ addStockProcessing ? (addStockForm.mode === 'set' ? "Saving..." : "Adding...") : (addStockForm.mode === 'set' ? "Set Stock" : "Add Stock") }}
              </b-button>
            </b-col>
          </b-row>
        </b-form>
      </b-modal>
    </div>
  </div>
</template>


<script>
import { mapActions, mapGetters } from "vuex";
import NProgress from "nprogress";
import offlineDb from "../../../../offline/offlineDb";
import offlineOps from "../../../../offline/offlineOps";
import { netState } from "../../../../offline/connectivity";
import jsPDF from "jspdf";
import "jspdf-autotable";

export default {
  metaInfo: {
    title: "Products"
  },

  data() {
    return {
      serverParams: {
        sort: {
          field: "id",
          type: "desc"
        },
        page: 1,
        perPage: 10
      },
      selectedIds: [],
      ImportProcessing:false,
      data: new FormData(),
      import_products: "",
      search: "",
      totalRows: "",
      isLoading: true,
      spinner: false,
      limit: "10",
      Filter_brand: "",
      Filter_code: "",
      Filter_name: "",
      Filter_category: "",
      categories: [],
      brands: [],
      products: {},
      warehouses: [],
      addStockProcessing: false,
      addStockForm: { product_id: null, product_name: "", warehouse_id: null, quantity: null, mode: "add" }
    };
  },

  computed: {
    ...mapGetters(["currentUserPermissions"]),
    // Add mode needs qty > 0; Set mode allows 0 (set to empty stock) but not blank.
    stockQtyValid() {
      const q = this.addStockForm.quantity;
      if (q === null || q === "" || isNaN(Number(q))) return false;
      return this.addStockForm.mode === "set" ? Number(q) >= 0 : Number(q) > 0;
    },
    columns() {
      return [
        {
          label: this.$t("image"),
          field: "image",
          type: "image",
          html: true,
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("type"),
          field: "type",
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Name_product"),
          field: "name",
          html: true,
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Code"),
          field: "code",
          tdClass: "text-left",
          thClass: "text-left"
        },

        {
          label: this.$t("Brand"),
          field: "brand",
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Categorie"),
          field: "category",
          tdClass: "text-left",
          thClass: "text-left"
        },
       
        {
          label: this.$t("Cost"),
          field: "cost",
          html: true,
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Price"),
          field: "price",
          html: true,
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Unit"),
          field: "unit",
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Quantity"),
          field: "quantity",
          tdClass: "text-left",
          thClass: "text-left"
        },
        {
          label: this.$t("Action"),
          field: "actions",
          html: true,
          tdClass: "text-right",
          thClass: "text-right",
          sortable: false
        }
      ];
    }
  },
  methods: {
   

    //-------------------------------------- Products PDF ------------------------------\\
    Product_PDF() {
    var self = this;

        let pdf = new jsPDF("p", "pt");
        let columns = [
          { title: "type", dataKey: "type" },
          { title: "name", dataKey: "name" },
          { title: "code", dataKey: "code" },
          { title: "category", dataKey: "category" },
          { title: "cost", dataKey: "cost" },
          { title: "price", dataKey: "price" },
          { title: "unit", dataKey: "unit" },
          { title: "quantity", dataKey: "quantity" }
        ];

       // Create a copy of self.reports for PDF generation
       let products_pdf = JSON.parse(JSON.stringify(self.products));

      // Replace <br /> with newline character '\n' in the 'name' property of each item
      products_pdf.forEach(item => {
        item.name = item.name.replace(/<br\s*\/?>/gi, '\n');
        item.cost = item.cost.replace(/<br\s*\/?>/gi, '\n');
        item.price = item.price.replace(/<br\s*\/?>/gi, '\n');
      });

      pdf.autoTable(columns, products_pdf);
      pdf.text("Product List", 40, 25);
      pdf.save("Product_List.pdf");
    },

    //----------------------------------- Show import products -------------------------------\\
    Show_import_products() {
      this.$bvModal.show("importProducts");
    },

    //------------------------------ Event Import products -------------------------------\\
    onFileSelected(e) {
      this.import_products = "";
      let file = e.target.files[0];
      let errorFilesize;

      if (file["size"] < 1048576) {
        // 1 mega = 1,048,576 Bytes
        errorFilesize = false;
      } else {
        this.makeToast(
          "danger",
          this.$t("file_size_must_be_less_than_1_mega"),
          this.$t("Failed")
        );
      }

      if (errorFilesize === false) {
        this.import_products = file;
      }
    },

    //----------------------------------------Submit  import products-----------------\\
    Submit_import() {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      var self = this;
      self.ImportProcessing = true;
      self.data.append("products", self.import_products);
      axios
        .post("products/import/csv", self.data)
        .then(response => {
          self.ImportProcessing = false;
          if (response.data.status === true) {
            this.makeToast(
              "success",
              this.$t("Successfully_Imported"),
              this.$t("Success")
            );
            Fire.$emit("Event_import");
          } else if (response.data.status === false) {
            this.makeToast(
              "danger",
              this.$t("field_must_be_in_csv_format"),
              this.$t("Failed")
            );
          }
          // Complete the animation of theprogress bar.
          NProgress.done();
        })
        .catch(error => {
          self.ImportProcessing = false;
          // Complete the animation of theprogress bar.
          NProgress.done();
          if (error.response && error.response.status === 422) {
              var errors = error.response.data.errors;

               this.makeToast(
                "danger",
                errors,
                this.$t("Failed")
              );

              // Display validation errors to user
            } else {
               this.makeToast(
              "danger",
              this.$t("Please_follow_the_import_instructions"),
              this.$t("Failed")
            );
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

    //---- Quick Add Stock
    openAddStock(row) {
      this.addStockForm = {
        product_id: row.id,
        product_name: row.name + (row.code ? " (" + row.code + ")" : ""),
        warehouse_id: this.warehouses.length === 1 ? this.warehouses[0].id : null,
        quantity: null,
        mode: "add"
      };
      this.$bvModal.show("addStock");
    },
    Submit_add_stock() {
      if (!this.stockQtyValid || !this.addStockForm.warehouse_id) return;
      const isSet = this.addStockForm.mode === "set";
      this.addStockProcessing = true;
      const payload = {
        product_id: this.addStockForm.product_id,
        warehouse_id: this.addStockForm.warehouse_id,
        quantity: this.addStockForm.quantity
      };
      // "Set to N" posts to set_stock (absolute); "Add" posts to add_stock (increment). Both
      // have an offline entity so a shop can do them offline and they replay on reconnect.
      const url = isSet ? "products/set_stock" : "products/add_stock";
      const entity = isSet ? "set_stock" : "add_stock";

      // OFFLINE: queue the op so it replays on reconnect, and optimistically update the row.
      if (!netState.online) {
        offlineOps.queue(entity, "create", payload)
          .then(() => {
            this.addStockProcessing = false;
            this.$bvModal.hide("addStock");
            isSet
              ? this.setLocalStock(payload.product_id, payload.quantity)
              : this.bumpLocalStock(payload.product_id, payload.quantity);
            this.makeToast("success", "Stock queued — will sync when back online.", "Saved offline");
          })
          .catch(() => {
            this.addStockProcessing = false;
            this.makeToast("danger", "Could not save on this device.", "Failed");
          });
        return;
      }

      axios
        .post(url, payload)
        .then(() => {
          this.addStockProcessing = false;
          this.$bvModal.hide("addStock");
          this.makeToast("success", isSet ? "Stock updated" : "Stock added", "Success");
          this.Get_Products(this.serverParams.page);
        })
        .catch(error => {
          this.addStockProcessing = false;
          this.makeToast("danger", (error.response && error.response.data && error.response.data.message) || (isSet ? "Failed to update stock" : "Failed to add stock"), "Failed");
        });
    },

    // Optimistic display: bump the matching product row's quantity so an offline stock add
    // shows at once. The authoritative value refreshes from the server on the next online sync.
    bumpLocalStock(productId, qty) {
      try {
        const row = (this.products || []).find((p) => p && p.id === productId);
        if (row && !isNaN(Number(row.quantity))) {
          row.quantity = Number(row.quantity) + Number(qty);
        }
      } catch (e) { /* display-only */ }
    },

    // Optimistic display for "Set to N": set the row's quantity to the exact value entered.
    setLocalStock(productId, qty) {
      try {
        const row = (this.products || []).find((p) => p && p.id === productId);
        if (row) row.quantity = Number(qty);
      } catch (e) { /* display-only */ }
    },

    //----Update Params Table
    updateParams(newProps) {
      this.serverParams = Object.assign({}, this.serverParams, newProps);
    },

    //---- Event Page Change
    onPageChange({ currentPage }) {
      if (this.serverParams.page !== currentPage) {
        this.updateParams({ page: currentPage });
        this.Get_Products(currentPage);
      }
    },

    //---- Event Per Page Change
    onPerPageChange({ currentPerPage }) {
      if (this.limit !== currentPerPage) {
        this.limit = currentPerPage;
        this.updateParams({ page: 1, perPage: currentPerPage });
        this.Get_Products(1);
      }
    },

    //---- Event Select Rows
    selectionChanged({ selectedRows }) {
      this.selectedIds = [];
      selectedRows.forEach((row, index) => {
        this.selectedIds.push(row.id);
      });
    },

    //---- Event Sort Change
    onSortChange(params) {
      let field = "";
      if (params[0].field == "brand") {
        field = "brand_id";
      } else if (params[0].field == "category") {
        field = "category_id";
      } else {
        field = params[0].field;
      }
      this.updateParams({
        sort: {
          type: params[0].type,
          field: field
        }
      });
      this.Get_Products(this.serverParams.page);
    },

    //---- Event Search
    onSearch(value) {
      this.search = value.searchTerm;
      this.Get_Products(this.serverParams.page);
    },

    //------ Reset Filter
    Reset_Filter() {
      this.search = "";
      this.Filter_brand = "";
      this.Filter_code = "";
      this.Filter_name = "";
      this.Filter_category = "";
      this.Get_Products(this.serverParams.page);
    },

    // Simply replaces null values with strings=''
    setToStrings() {
      if (this.Filter_category === null) {
        this.Filter_category = "";
      } else if (this.Filter_brand === null) {
        this.Filter_brand = "";
      }
    },

    //----------------------------------- Get All Products ------------------------------\\
    Get_Products(page) {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      this.setToStrings();
      axios
        .get(
          "products?page=" +
            page +
            "&code=" +
            this.Filter_code +
            "&name=" +
            this.Filter_name +
            "&category_id=" +
            this.Filter_category +
            "&brand_id=" +
            this.Filter_brand +
            "&SortField=" +
            this.serverParams.sort.field +
            "&SortType=" +
            this.serverParams.sort.type +
            "&search=" +
            this.search +
            "&limit=" +
            this.limit
        )
        .then(response => {
          offlineDb.put("refdata", { key: "products_index", data: response.data }).catch(() => {});
          this.applyProductsIndex(response.data);
          NProgress.done();
        })
        .catch(() => {
          // Offline / server down → show the last cached products list.
          NProgress.done();
          offlineDb.get("refdata", "products_index").then(r => {
            if (r && r.data) this.applyProductsIndex(r.data);
            this.isLoading = false;
          }).catch(() => { this.isLoading = false; });
        });
    },

    applyProductsIndex(data) {
      this.products = data.products;
      this.warehouses = data.warehouses;
      this.categories = data.categories;
      this.brands = data.brands;
      this.totalRows = data.totalRows;
      this.isLoading = false;
    },

    //----------------------------------- Remove Product ------------------------------\\
    Remove_Product(id) {
      this.$swal({
        title: this.$t("Delete.Title"),
        text: this.$t("Delete.Text"),
        type: "warning",
        showCancelButton: true,
        confirmButtonColor: "#3085d6",
        cancelButtonColor: "#d33",
        cancelButtonText: this.$t("Delete.cancelButtonText"),
        confirmButtonText: this.$t("Delete.confirmButtonText")
      }).then(result => {
        if (result.value) {
          // OFFLINE: queue the delete; it syncs on reconnect.
          if (!netState.online) {
            offlineOps.queue("product", "delete", { id: id })
              .then(() => {
                this.$swal(this.$t("Delete.Deleted"), this.$t("Saved offline — will sync when back online."), "success");
                Fire.$emit("Delete_Product");
              })
              .catch(() => {
                this.$swal(this.$t("Delete.Failed"), this.$t("Could not delete on this device."), "warning");
              });
            return;
          }
          // Start the progress bar.
          NProgress.start();
          NProgress.set(0.1);
          axios
            .delete("products/" + id)
            .then(() => {
              this.$swal(
                this.$t("Delete.Deleted"),
                this.$t("Delete.ProductDeleted"),
                "success"
              );

              Fire.$emit("Delete_Product");
            })
            .catch(() => {
              // Complete the animation of theprogress bar.
              setTimeout(() => NProgress.done(), 500);
              this.$swal(
                this.$t("Delete.Failed"),
                this.$t("Delete.AlreadyLinked"),
                "warning"
              );
            });
        }
      });
    },

    //---- Delete products by selection
    delete_by_selected() {
      this.$swal({
        title: this.$t("Delete.Title"),
        text: this.$t("Delete.Text"),
        type: "warning",
        showCancelButton: true,
        confirmButtonColor: "#3085d6",
        cancelButtonColor: "#d33",
        cancelButtonText: this.$t("Delete.cancelButtonText"),
        confirmButtonText: this.$t("Delete.confirmButtonText")
      }).then(result => {
        if (result.value) {
          // OFFLINE: queue a delete for each selected row; they sync on reconnect
          // (parity with single-delete — otherwise bulk-delete would just fail offline).
          if (!netState.online) {
            Promise.all(
              this.selectedIds.map(id => offlineOps.queue("product", "delete", { id: id }))
            )
              .then(() => {
                this.$swal(this.$t("Delete.Deleted"), this.$t("Saved offline — will sync when back online."), "success");
                Fire.$emit("Delete_Product");
              })
              .catch(() => {
                this.$swal(this.$t("Delete.Failed"), this.$t("Could not delete on this device."), "warning");
              });
            return;
          }
          // Start the progress bar.
          NProgress.start();
          NProgress.set(0.1);
          axios
            .post("products/delete/by_selection", {
              selectedIds: this.selectedIds
            })
            .then(() => {
              this.$swal(
                this.$t("Delete.Deleted"),
                this.$t("Delete.ProductDeleted"),
                "success"
              );

              Fire.$emit("Delete_Product");
            })
            .catch(() => {
              // Complete the animation of theprogress bar.
              setTimeout(() => NProgress.done(), 500);
              this.$swal(
                this.$t("Delete.Failed"),
                this.$t("Delete.Therewassomethingwronge"),
                "warning"
              );
            });
        }
      });
    }
  }, //end Methods

  //-----------------------------Created function-------------------

  created: function() {
    this.Get_Products(1);

    Fire.$on("Delete_Product", () => {
      this.Get_Products(this.serverParams.page);
      // Complete the animation of theprogress bar.
      setTimeout(() => NProgress.done(), 500);
    });

    Fire.$on("Event_import", () => {
      setTimeout(() => {
        this.Get_Products(this.serverParams.page);
        this.$bvModal.hide("importProducts");
      }, 500);
    });
  }
};
</script>