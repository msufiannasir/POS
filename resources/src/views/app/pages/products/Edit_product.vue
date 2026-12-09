<template>
  <div class="main-content">
    <breadcumb :page="'Update Product'" :folder="$t('Products')"/>
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <validation-observer ref="Edit_Product" v-if="!isLoading">
      <b-form @submit.prevent="Submit_Product" enctype="multipart/form-data">
         <b-row>
          <b-col md="10" offset-md="1" class="mb-2">
            <b-card class="mt-3">
              <b-row>

                <b-modal hide-footer id="open_scan" size="md" title="Barcode Scanner">
                  <qrcode-scanner
                    :qrbox="250"
                    :fps="10"
                    style="width: 100%; height: calc(100vh - 56px);"
                    @result="onScan"
                  />
                </b-modal>

                <!-- Inline quick-add: create a Category / Brand / Unit without leaving this page.
                     Reuses the same store endpoints as the dedicated pages (safe + synced). -->
                <b-modal hide-footer id="product_quick_add" size="md" :title="quickAddTitle" @hidden="quickAddReset">
                  <b-form-group label="Name *">
                    <b-form-input v-model="quickAdd.name" placeholder="Name" @keydown.enter.prevent="saveQuickAdd"/>
                  </b-form-group>
                  <b-form-group v-if="quickAdd.type === 'category'" label="Code *">
                    <b-form-input v-model="quickAdd.code" placeholder="Code (e.g. CAT-01)" @keydown.enter.prevent="saveQuickAdd"/>
                  </b-form-group>
                  <b-form-group v-if="quickAdd.type === 'brand'" label="Description">
                    <b-form-input v-model="quickAdd.description" placeholder="Optional"/>
                  </b-form-group>
                  <b-form-group v-if="quickAdd.type === 'unit_base' || quickAdd.type === 'unit_sub'" label="Short Name *">
                    <b-form-input v-model="quickAdd.shortname" placeholder="e.g. pcs, kg, box" @keydown.enter.prevent="saveQuickAdd"/>
                  </b-form-group>
                  <div v-if="quickAdd.type === 'unit_sub'">
                    <b-row>
                      <b-col md="6"><b-form-group label="Relation to base unit">
                        <b-form-select v-model="quickAdd.operator" :options="[{value:'*',text:'Bigger (×)'},{value:'/',text:'Smaller (÷)'}]"/>
                      </b-form-group></b-col>
                      <b-col md="6"><b-form-group label="Value">
                        <b-form-input type="number" min="1" v-model.number="quickAdd.operator_value"/>
                      </b-form-group></b-col>
                    </b-row>
                    <small class="text-muted">Example: base = Piece, this = Dozen → Bigger (×) 12.</small>
                  </div>
                  <div class="text-right mt-3">
                    <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('product_quick_add')">Cancel</b-button>
                    <b-button variant="primary" :disabled="quickAdd.saving" @click="saveQuickAdd">{{ quickAdd.saving ? 'Saving…' : 'Save' }}</b-button>
                  </div>
                </b-modal>

                <!-- Name -->
                <b-col md="6" class="mb-2">
                  <validation-provider
                    name="Name"
                    :rules="{required:true , min:3 , max:255}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('Name_product') + ' ' + '*'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="Name-feedback"
                        label="Name"
                        :placeholder="$t('Enter_Name_Product')"
                        v-model="product.name"
                      ></b-form-input>
                      <b-form-invalid-feedback id="Name-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Salt / Formula (generic active ingredient) — optional; pharmacy staff search by it -->
                <b-col md="6" class="mb-2">
                  <b-form-group label="Salt / Formula">
                    <b-form-input
                      v-model="product.salt"
                      placeholder="e.g. Paracetamol (searchable)"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

                <!-- Default (price) discount — auto-applied as the line discount when this product is sold -->
                <b-col md="6" class="mb-2">
                  <b-form-group label="Default / Price Discount (auto-applied on sale)">
                    <div class="input-group">
                      <input type="number" min="0" step="0.01" class="form-control" v-model.number="product.default_discount" placeholder="0" />
                      <div class="input-group-append">
                        <button type="button" class="btn btn-outline-secondary" style="min-width:56px;"
                          @click="product.default_discount_type = product.default_discount_type === 'percent' ? 'amount' : 'percent'">
                          {{ product.default_discount_type === 'percent' ? '%' : 'PKR' }}
                        </button>
                      </div>
                    </div>
                    <small class="text-muted">Pre-fills the line discount in Quick Sale / POS. Leave 0 for none.</small>
                  </b-form-group>
                </b-col>

                <!-- Cost discount — used to compute the read-only Final Cost -->
                <b-col md="6" class="mb-2">
                  <b-form-group label="Cost Discount">
                    <div class="input-group">
                      <input type="number" min="0" step="0.01" class="form-control" v-model.number="product.cost_discount" placeholder="0" />
                      <div class="input-group-append">
                        <button type="button" class="btn btn-outline-secondary" style="min-width:56px;"
                          @click="product.cost_discount_type = product.cost_discount_type === 'percent' ? 'amount' : 'percent'">
                          {{ product.cost_discount_type === 'percent' ? '%' : 'PKR' }}
                        </button>
                      </div>
                    </div>
                  </b-form-group>
                </b-col>

                <!-- Live read-only finals -->
                <b-col md="6" class="mb-2">
                  <b-form-group label="Final Cost (after cost discount)">
                    <input type="text" class="form-control" :value="finalCost.toFixed(2)" readonly style="background:#f3f0ff; font-weight:600;" />
                  </b-form-group>
                </b-col>
                <b-col md="6" class="mb-2">
                  <b-form-group label="Final Price (after price discount)">
                    <input type="text" class="form-control" :value="finalPrice.toFixed(2)" readonly style="background:#f3f0ff; font-weight:600;" />
                  </b-form-group>
                </b-col>

              <!-- -Product Image -->
              <b-col md="6" class="mb-2">
                <validation-provider name="Image" ref="Image" rules="mimes:image/*">
                  <b-form-group slot-scope="{validate, valid, errors }" label="Product Image">
                    <input
                      :state="errors[0] ? false : (valid ? true : null)"
                      :class="{'is-invalid': !!errors.length}"
                      @change="onFileSelected"
                      label="Choose Image"
                      type="file"
                    >
                    <b-form-invalid-feedback id="Image-feedback">{{ errors[0] }}</b-form-invalid-feedback>
                  </b-form-group>
                </validation-provider>
              </b-col>


                <!-- Barcode Symbology  -->
                <b-col md="6" class="mb-2">
                  <validation-provider name="Barcode Symbology" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('BarcodeSymbology') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="product.Type_barcode"
                        :reduce="label => label.value"
                        :placeholder="$t('Choose_Symbology')"
                        :options="
                            [
                              {label: 'Code 128', value: 'CODE128'},
                              {label: 'Code 39', value: 'CODE39'},
                              {label: 'EAN8', value: 'EAN8'},
                              {label: 'EAN13', value: 'EAN13'},
                              {label: 'UPC', value: 'UPC'},
                            ]"
                      ></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Code Product"-->
                <b-col md="6" class="mb-2">
                  <validation-provider name="Code Product" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('CodeProduct') + ' ' + '*'"
                    >
                      <div class="input-group">
                         <!-- Input group prepend -->
                         <div class="input-group-prepend">
                          <img src="/assets_setup/scan.png" alt="Scan" class="scan-icon" @click="showModal">
                        </div>
                        <b-form-input
                          :class="{'is-invalid': !!errors.length}"
                          :state="errors[0] ? false : (valid ? true : null)"
                          aria-describedby="CodeProduct-feedback"
                          type="text"
                          v-model="product.code"
                        ></b-form-input>
                        <div class="input-group-append">
                          <span class="input-group-text">
                            <a @click="generateNumber()">
                              <i class="i-Bar-Code cursor-pointer"></i>
                            </a>
                          </span>
                        </div>
                        <b-form-invalid-feedback id="CodeProduct-feedback">{{ errors[0] }}</b-form-invalid-feedback>
                      </div>
                      <span>{{$t('Scan_your_barcode_and_select_the_correct_symbology_below')}}</span>
                      <b-alert
                        show
                        variant="danger"
                        class="error mt-1"
                        v-if="code_exist !=''"
                      >{{code_exist}}</b-alert>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Category -->
                <b-col md="6" class="mb-2">
                  <validation-provider name="category" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('Categorie') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        :reduce="label => label.value"
                        :placeholder="$t('Choose_Category')"
                        v-model="product.category_id"
                        :options="categories.map(categories => ({label: categories.name, value: categories.id}))"
                      />
                      <a href="#" class="qa-add-link" @click.prevent="openQuickAdd('category','category_id')"><i class="i-Add"></i> Add new category</a>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Brand  -->
                <b-col md="6" class="mb-2">
                  <b-form-group :label="$t('Brand')">
                    <v-select
                      :placeholder="product.category_id && filteredBrands.length === 0 ? 'No brands available for this category' : $t('Choose_Brand')"
                      :reduce="label => label.value"
                      v-model="product.brand_id"
                      :options="filteredBrands.map(brands => ({label: brands.name, value: brands.id}))"
                    />
                    <a href="#" class="qa-add-link" @click.prevent="openQuickAdd('brand','brand_id')"><i class="i-Add"></i> Add new brand</a>
                  </b-form-group>
                </b-col>

                <!-- Order Tax -->
                <b-col md="6" class="mb-2">
                  <validation-provider
                    name="Order Tax"
                    :rules="{regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('OrderTax')">
                      <div class="input-group">
                        <input
                          :state="getValidationState(validationContext)"
                          aria-describedby="OrderTax-feedback"
                          v-model.number="product.TaxNet"
                          type="text"
                          class="form-control"
                        >
                        <div class="input-group-append">
                          <span class="input-group-text">%</span>
                        </div>
                      </div>
                      <b-form-invalid-feedback
                        id="OrderTax-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Tax Method -->
                <b-col lg="6" md="6" sm="12" class="mb-2">
                  <validation-provider name="Tax Method" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('TaxMethod') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="product.tax_method"
                        :reduce="label => label.value"
                        :placeholder="$t('Choose_Method')"
                        :options="
                           [
                            {label: 'Exclusive', value: '1'},
                            {label: 'Inclusive', value: '2'}
                           ]"
                      ></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <b-col md="12" class="mb-2">
                  <b-form-group :label="$t('Description')">
                    <textarea
                      rows="4"
                      class="form-control"
                      :placeholder="$t('Afewwords')"
                      v-model="product.note"
                    ></textarea>
                  </b-form-group>
                </b-col>

                <!-- Custom spec attributes — opened via a button; added in a popup, saved with the product -->
                <b-col md="12">
                  <div class="d-flex align-items-center justify-content-between flex-wrap" style="gap:10px;">
                    <div>
                      <h6 class="mb-0">Custom Attributes</h6>
                      <small v-if="!attrPairs.length" class="text-muted">Spec fields like Warranty, Material…</small>
                    </div>
                    <b-button variant="outline-primary" @click="openAttrModal">
                      <i class="i-Add"></i> {{ attrPairs.length ? 'Add / Edit' : 'Custom Attributes' }}
                    </b-button>
                  </div>
                  <!-- Show what's already added; click any chip to edit in the popup. -->
                  <div v-if="attrPairs.length" class="pa-chips mt-2">
                    <span v-for="(p, i) in attrPairs" :key="'pc_' + i" class="pa-chip" @click="openAttrModal" title="Click to edit">
                      <strong>{{ p.name }}:</strong> {{ p.value }}
                      <i class="i-Close pa-chip-x" @click.stop="removeAttr(p.name)" title="Remove this attribute"></i>
                    </span>
                  </div>
                </b-col>
              </b-row>
            </b-card>

            <b-card class="mt-3" v-if="product.type == 'is_combo'">
              <b-row>

                <div class="col-md-12 mb-5 mt-3">
                    <div id="autocomplete" class="autocomplete">
                        <input  :placeholder="$t('Scan_Search_Product_by_Code_Name')"
                        @input='e => search_input = e.target.value' @keyup="search(search_input)" @focus="handleFocus"
                        @blur="handleBlur" ref="product_autocomplete" class="autocomplete-input" />
                        <ul class="autocomplete-result-list" v-show="focused">
                        <li class="autocomplete-result" v-for="product_fil in product_filter"
                            @mousedown="SearchProduct(product_fil)">{{getResultValue(product_fil)}}</li>
                        </ul>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-sm">
                        <thead class="bg-gray-300">
                            <tr>
                                <th scope="col">Product Name</th>
                                <th scope="col">Quantity</th>
                                <th scope="col" class="text-right">Cost</th>
                                <th scope="col" class="text-right">SubTotal</th>
                                <th scope="col" class="text-right"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="materiels.length <=0">
                                <td colspan="4">No data Available</td>
                            </tr>
                            <tr v-for="materiel in materiels">
                                <td>
                                  <span class="badge badge-success">{{materiel.name}}</span>
                                  <br>
                                  <span>{{materiel.code}}</span>
                                </td>

                                <td>
                                    <div class="input-group">
                                        <input class="form-control" v-model.number="materiel.quantity"  style=" width: 30px; ">
                                        <div class="input-group-append">
                                            <span class="input-group-text">{{materiel.unit_name}}</span>
                                        </div>
                                    </div>
                                </td>

                                <td class="text-right">{{currentUser.currency}} {{materiel.cost}}</td>
                                <td class="text-right">{{currentUser.currency}} {{formatNumber(materiel.cost * materiel.quantity, 2)}}</td>

                                <td class="text-right">
                                  
                                    <a
                                      style="color: #ffff;"
                                      @click="delete_materiel(materiel.product_id)"
                                      class="btn btn-sm btn-danger"
                                      title="Delete"
                                    >
                                      <i class="i-Close-Window"></i>
                                    </a>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="offset-md-9 col-md-3 mt-4">
                  <table class="table table-striped table-sm">
                    <tbody>
                      <tr>
                        <td>Total Cost</td>
                        <td>
                          <span>{{currentUser.currency}} {{ formatNumber(totalCost, 2) }}</span>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>

              </b-row>
            </b-card>

            <b-card class="mt-3">
              <b-row>
              
                 <!-- type -->

                <b-col md="6" class="mb-2" v-if="product.type == 'is_single'">
                  <b-form-group :label="$t('type')">
                    <b-form-input
                      label="Product Type"
                      value="Standard Product"
                      disabled="disabled"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

                <b-col md="6" class="mb-2" v-if="product.type == 'is_combo'">
                  <b-form-group :label="$t('type')">
                    <b-form-input
                      label="Product Type"
                      value="Combo Product"
                      disabled="disabled"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

               <b-col md="6" class="mb-2" v-else-if="product.type == 'is_service'">
                  <b-form-group :label="$t('type')">
                    <b-form-input
                      label="Product Type"
                      value="Service Product"
                      disabled="disabled"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

                <b-col md="6" class="mb-2" v-else-if="product.type == 'is_variant'">
                  <b-form-group :label="$t('type')">
                    <b-form-input
                      label="Product Type"
                      value="Variable Product"
                      disabled="disabled"
                    ></b-form-input>
                  </b-form-group>
                </b-col>

                <!-- Product Cost -->
                <b-col md="6" class="mb-2" v-if="product.type == 'is_single' || product.type == 'is_combo'">
                  <validation-provider
                    name="Product Cost"
                    :rules="{ required: true , regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('ProductCost') + ' ' + '*'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="ProductCost-feedback"
                        label="Cost"
                        :placeholder="$t('Enter_Product_Cost')"
                        v-model="product.cost"
                      ></b-form-input>
                      <b-form-invalid-feedback
                        id="ProductCost-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Product Price -->
                <b-col
                  md="6"
                  class="mb-2"
                  v-if="product.type == 'is_single' || product.type == 'is_service' || product.type == 'is_combo'"
                >
                  <validation-provider
                    name="Product Price"
                    :rules="{ required: true , regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('ProductPrice') + ' ' + '*'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="ProductPrice-feedback"
                        label="Price"
                        :placeholder="$t('Enter_Product_Price')"
                        v-model="product.price"
                      ></b-form-input>

                      <b-form-invalid-feedback
                        id="ProductPrice-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Wholesale Price (optional thok rate; blank = use retail price) -->
                <b-col
                  md="6"
                  class="mb-2"
                  v-if="product.type == 'is_single' || product.type == 'is_service' || product.type == 'is_combo'"
                >
                  <validation-provider
                    name="Wholesale Price"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('WholesalePrice') || 'Wholesale Price'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="WholesalePrice-feedback"
                        label="Wholesale Price"
                        placeholder="Leave blank to use retail price"
                        v-model="product.wholesale_price"
                      ></b-form-input>

                      <b-form-invalid-feedback
                        id="WholesalePrice-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Wholesale Min Qty (buy this much → wholesale price applies for anyone) -->
                <b-col
                  md="6"
                  class="mb-2"
                  v-if="product.type == 'is_single' || product.type == 'is_service' || product.type == 'is_combo'"
                >
                  <validation-provider
                    name="Wholesale Min Qty"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('WholesaleMinQty') || 'Wholesale Min Qty'">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="WholesaleMinQty-feedback"
                        label="Wholesale Min Qty"
                        placeholder="Qty needed to get the wholesale price (blank = none)"
                        v-model="product.wholesale_qty"
                      ></b-form-input>

                      <b-form-invalid-feedback
                        id="WholesaleMinQty-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Unit Product -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service'">
                  <validation-provider name="Unit Product" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('UnitProduct') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="product.unit_id"
                        class="required"
                        required
                        @input="Selected_Unit"
                        :placeholder="$t('Choose_Unit_Product')"
                        :reduce="label => label.value"
                        :options="units.map(units => ({label: units.name, value: units.id}))"
                      />
                      <a href="#" class="qa-add-link" @click.prevent="openQuickAdd('unit_base')"><i class="i-Add"></i> Add new unit</a>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Unit Sale -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service'">
                  <validation-provider name="Unit Sale" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('UnitSale') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="product.unit_sale_id"
                        :placeholder="$t('Choose_Unit_Sale')"
                        :reduce="label => label.value"
                        :options="units_sub.map(units_sub => ({label: units_sub.name, value: units_sub.id}))"
                      />
                      <a href="#" class="qa-add-link" @click.prevent="openQuickAdd('unit_sub','unit_sale_id')"><i class="i-Add"></i> Add new unit</a>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Unit Purchase -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service'">
                  <validation-provider name="Unit Purchase" :rules="{ required: true}">
                    <b-form-group
                      slot-scope="{ valid, errors }"
                      :label="$t('UnitPurchase') + ' ' + '*'"
                    >
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="product.unit_purchase_id"
                        :placeholder="$t('Choose_Unit_Purchase')"
                        :reduce="label => label.value"
                        :options="units_sub.map(units_sub => ({label: units_sub.name, value: units_sub.id}))"
                      />
                      <a href="#" class="qa-add-link" @click.prevent="openQuickAdd('unit_sub','unit_purchase_id')"><i class="i-Add"></i> Add new unit</a>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Stock Alert -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service'">
                  <validation-provider
                    name="Stock Alert"
                    :rules="{ regex: /^\d*\.?\d*$/}"
                    v-slot="validationContext"
                  >
                    <b-form-group :label="$t('StockAlert')">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        aria-describedby="StockAlert-feedback"
                        label="Stock alert"
                        :placeholder="$t('Enter_Stock_alert')"
                        v-model="product.stock_alert"
                      ></b-form-input>
                      <b-form-invalid-feedback
                        id="StockAlert-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Stock in a warehouse (non-variant, stock-managed) — edit the current quantity,
                     the same way the Create form sets opening stock. Changing it sets the stock. -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service' && product.type != 'is_variant'">
                  <validation-provider name="Stock" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group label="Stock">
                      <b-form-input
                        :state="getValidationState(validationContext)"
                        type="number" min="0" step="any"
                        placeholder="Current quantity in stock"
                        v-model.number="product.opening_stock"
                      ></b-form-input>
                      <small class="text-muted d-block mt-1">Current stock in the selected warehouse. Change it to set a new quantity.</small>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Stock warehouse (only when more than one warehouse exists) -->
                <b-col md="6" class="mb-2" v-if="product.type != 'is_service' && product.type != 'is_variant' && warehouses.length > 1">
                  <b-form-group label="Stock Warehouse">
                    <b-form-select v-model="product.opening_warehouse_id" :options="warehouseOptions" @change="applyWhStock(product.opening_warehouse_id)"></b-form-select>
                  </b-form-group>
                </b-col>

                <div class="col-md-9 mb-3 mt-3" v-if="product.type == 'is_variant'">
                  <div class="d-flex">
                    <input
                      style="height: 40px;"
                      placeholder="Enter the Variant"
                      type="text"
                      name="variant"
                      v-model="tag"
                      class="form-control"
                    >
                    <a
                      style="color: #ffff;margin-left: 10px;"
                      @click="add_variant(tag)"
                      class="ms-3 btn btn-md btn-primary"
                    >{{$t('Add')}}</a>
                  </div>
                </div>

                <div class="col-md-9 mb-2" v-if="product.type == 'is_variant'">
                  <div class="table-responsive">
                    <table class="table table-hover table-sm">
                      <thead class="bg-gray-300">
                        <tr>
                          <th scope="col">{{$t('Variant_code')}}</th>
                          <th scope="col">{{$t('Variant_Name')}}</th>
                          <th scope="col">{{$t('Variant_cost')}}</th>
                          <th scope="col">{{$t('Variant_price')}}</th>
                          <th scope="col"></th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-if="variants.length <=0">
                          <td colspan="3">{{$t('NodataAvailable')}}</td>
                        </tr>
                        <tr v-for="variant in variants">
                          <td>
                            <input required class="form-control" v-model="variant.code">
                          </td>
                          <td>
                            <input  required class="form-control" v-model="variant.text">
                          </td>
                          <td>
                            <input required class="form-control" v-model="variant.cost">
                          </td>
                          <td>
                            <input required class="form-control" v-model="variant.price">
                          </td>
                          <td>
                            <a
                              style="color: #ffff;"
                              @click="delete_variant(variant.var_id)"
                              class="btn btn-sm btn-danger"
                              title="Delete"
                            >
                              <i class="i-Close-Window"></i>
                            </a>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </b-row>
            </b-card>
           
            <b-card class="mt-3">
              <b-row>
                <!-- Product_Has_Imei_Serial_number -->
                <b-col md="12 mb-2">
                  <ValidationProvider rules vid="product" v-slot="x">
                    <div class="form-check">
                      <label class="checkbox checkbox-outline-primary">
                        <input type="checkbox" v-model="product.is_imei">
                        <h5>{{$t('Product_Has_Imei_Serial_number')}}</h5>
                        <span class="checkmark"></span>
                      </label>
                    </div>
                  </ValidationProvider>
                </b-col>

                <!-- This_Product_Not_For_Selling -->
                <b-col md="12 mb-2">
                  <ValidationProvider rules vid="product" v-slot="x">
                    <div class="form-check">
                      <label class="checkbox checkbox-outline-primary">
                        <input type="checkbox" v-model="product.not_selling">
                        <h5>{{$t('This_Product_Not_For_Selling')}}</h5>
                        <span class="checkmark"></span>
                      </label>
                    </div>
                  </ValidationProvider>
                </b-col>
              </b-row>
            </b-card>
          </b-col>

          <b-col md="10" offset-md="1" class="mt-3">
            <b-button variant="primary" type="submit" :disabled="SubmitProcessing"><i class="i-Yes me-2 font-weight-bold"></i> {{$t('submit')}}</b-button>
            <div v-once class="typo__p" v-if="SubmitProcessing">
              <div class="spinner sm spinner-primary mt-3"></div>
            </div>
          </b-col>
        </b-row>
      </b-form>
    </validation-observer>

    <!-- Custom Attributes popup — add name/value spec fields, saved with the product on Submit. -->
    <b-modal id="product_attrs" title="Custom Attributes" centered ok-title="Save" @ok="saveAttrModal">
      <p class="text-muted small">Add spec fields for this product (e.g. <em>Warranty</em> = <em>2 years</em>). These save with the product and show on its detail page.</p>
      <div v-for="(row, i) in attrRows" :key="'ar_' + i" class="pa-attr-row">
        <input class="form-control form-control-sm" v-model="row.name" placeholder="Attribute (e.g. Warranty)" maxlength="60" list="pa_attr_names" />
        <input class="form-control form-control-sm" v-model="row.value" placeholder="Value (e.g. 2 years)" />
        <button type="button" class="btn btn-xs btn-outline-danger" @click="attrRows.splice(i, 1)" title="Remove"><i class="i-Close"></i></button>
      </div>
      <datalist id="pa_attr_names"><option v-for="a in attrDefs" :key="'pn_' + a" :value="a" /></datalist>
      <button type="button" class="btn btn-sm btn-outline-secondary mt-2" @click="attrRows.push({ name: '', value: '' })"><i class="i-Add"></i> Add attribute</button>
    </b-modal>
  </div>
</template>

<script>
import VueTagsInput from "@johmun/vue-tags-input";
import NProgress from "nprogress";
import { mapActions, mapGetters } from "vuex";
import offlineOps from "../../../../offline/offlineOps";
import { netState } from "../../../../offline/connectivity";

export default {
  metaInfo: {
    title: "Edit Product"
  },
  data() {
    return {
      focused: false,
      timer:null,
      search_input:'',
      product_filter:[],
      materiels: [],
      products_ing: [],
      tag: "",
      len: 8,
      change: false,
      isLoading: true,
      SubmitProcessing:false,
      data: new FormData(),
      categories: [],
      Subcategories: [],
      units: [],
      units_sub: [],
      brands: [],
      warehouses: [],          // for the Stock-in-warehouse picker (edit opening/current stock)
      warehouseStock: {},      // { warehouse_id: current_qty } for this product
      origStock: null,         // the stock loaded for the selected warehouse (to detect a change on save)
      // Inline quick-add (Category / Brand / Unit) state for the on-page popup.
      quickAdd: { type: null, field: null, name: '', code: '', shortname: '', description: '', operator: '*', operator_value: 1, saving: false },
      roles: {},
      variants: [],
      product: {
        type: "",
        name: "",
        code: "",
        Type_barcode: "",
        cost: "",
        price: "",
        wholesale_price: "",
        wholesale_qty: "",
        brand_id: "",
        category_id: "",
        TaxNet: "",
        tax_method: "1",
        unit_id: "",
        unit_sale_id: "",
        unit_purchase_id: "",
        stock_alert: "",
        image: "",
        note: "",
        salt: "",
        default_discount: 0,
        default_discount_type: "percent",
        cost_discount: 0,
        cost_discount_type: "percent",
        is_variant: false,
        is_imei: false,
        not_selling: false,
        opening_stock: "",            // editable current stock for the chosen warehouse
        opening_warehouse_id: "",
      },
      code_exist: "",
      attrDefs: [],        // shop-defined custom attribute names (used to suggest in the popup)
      attrValues: {},      // final { name: value } saved with the product
      attrRows: [],        // working name/value rows while the popup is open
    };
  },

  components: {
    VueTagsInput
  },

  computed: {
    ...mapGetters(["currentUserPermissions","currentUser"]),

    // How many custom attributes have a value → shown on the Custom Attributes button.
    attrFilledCount() {
      return Object.values(this.attrValues || {}).filter(v => String(v == null ? "" : v).trim()).length;
    },
    // Options for the Stock-in-warehouse picker.
    warehouseOptions() {
      return (this.warehouses || []).map(w => ({ value: w.id, text: w.name }));
    },
    // Read-only finals (update live): Final Cost = cost − cost discount, Final Price = price − default discount.
    finalCost() {
      const c = parseFloat(this.product.cost) || 0, d = parseFloat(this.product.cost_discount) || 0;
      const off = this.product.cost_discount_type === "amount" ? d : (c * d / 100);
      return Math.max(0, c - off);
    },
    finalPrice() {
      const p = parseFloat(this.product.price) || 0, d = parseFloat(this.product.default_discount) || 0;
      const off = this.product.default_discount_type === "amount" ? d : (p * d / 100);
      return Math.max(0, p - off);
    },
    // The filled attributes as { name, value } pairs → shown as chips on the form.
    attrPairs() {
      return Object.keys(this.attrValues || {})
        .filter(k => String(this.attrValues[k] == null ? "" : this.attrValues[k]).trim())
        .map(k => ({ name: k, value: String(this.attrValues[k]) }));
    },

    // Title for the inline quick-add popup, based on what's being created.
    quickAddTitle() {
      const t = this.quickAdd.type;
      if (t === 'category') return 'Add new category';
      if (t === 'brand') return 'Add new brand';
      if (t === 'unit_base') return 'Add new unit';
      if (t === 'unit_sub') return 'Add new purchase/sale unit';
      return 'Add new';
    },

    // Filter brands based on selected category
    filteredBrands() {
      if (!this.product.category_id) {
        return this.brands; // Show all brands if no category selected
      }
      
      return this.brands.filter(brand => {
        // Always include the currently selected brand (for editing)
        if (this.product.brand_id && brand.id == this.product.brand_id) {
          return true;
        }
        
        // Check if brand has multiple categories (new relationship)
        if (brand.categories && brand.categories.length > 0) {
          return brand.categories.some(cat => cat.id == this.product.category_id);
        }
        // Fallback to single category_id (backward compatibility)
        return brand.category_id == this.product.category_id;
      });
    },
    totalCost() {
      return this.materiels.reduce((total, materiel) => {
        return total + (materiel.cost * materiel.quantity);
      }, 0);
    }
  },

  watch: {
    // Reset brand selection when category changes (but not on initial load)
    'product.category_id'(newCategoryId, oldCategoryId) {
      // Only clear brand if category actually changed (not on initial load)
      // Check for both undefined and empty string for initial load
      if (oldCategoryId !== undefined && oldCategoryId !== '' && newCategoryId !== oldCategoryId) {
        this.product.brand_id = ""; // Clear brand selection
      }
    },
    // Keep discounts valid as cost / price / discount / type change (no price-from-cost on Edit —
    // we never want to overwrite a saved product's price).
    'product.price'() { this.clampDiscounts(); },
    'product.cost'() { this.clampDiscounts(); },
    'product.default_discount'() { this.clampDiscounts(); },
    'product.cost_discount'() { this.clampDiscounts(); },
    'product.default_discount_type'() { this.clampDiscounts(); },
    'product.cost_discount_type'() { this.clampDiscounts(); },
  },

  methods: {

    // Never-negative, percent capped at 100, flat amount capped at the base (cost/price).
    clampDisc(val, type, base) {
      let v = parseFloat(val);
      if (isNaN(v) || v < 0) v = 0;
      if (type === "amount") { if (v > base) v = base; }
      else { if (v > 100) v = 100; }
      return v;
    },
    clampDiscounts() {
      const p = this.product;
      const price = parseFloat(p.price) || 0;
      const cost  = parseFloat(p.cost) || 0;
      const nd = this.clampDisc(p.default_discount, p.default_discount_type, price);
      const nc = this.clampDisc(p.cost_discount, p.cost_discount_type, cost);
      if (nd !== (parseFloat(p.default_discount) || 0)) p.default_discount = nd;
      if (nc !== (parseFloat(p.cost_discount) || 0)) p.cost_discount = nc;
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

     //------------------------------ Event Upload Image -------------------------------\\
     async onFileSelected(e) {
      const { valid } = await this.$refs.Image.validate(e);

      if (valid) {
        this.product.image = e.target.files[0];
      } else {
        this.product.image = "";
      }
    },



    //---------------------- get_products_materiels------------------------------\\
    get_products_materiels(value) {
      axios
      .get("get_products_materiels")
      .then(({ data }) => (this.products_ing = data));
    },


    handleFocus() {
      this.focused = true
    },


    handleBlur() {
      this.focused = false
    },


    // Search Products
    search(){
      if (this.timer) {
          clearTimeout(this.timer);
          this.timer = null;
      }
      if (this.search_input.length < 1) {
      return this.product_filter= [];
      }
      this.timer = setTimeout(() => {
      const product_filter = this.products_ing.filter(ingredient => ingredient.code === this.search_input);
          if(product_filter.length === 1){
              this.SearchProduct(product_filter[0])
          }else{
              this.product_filter=  this.products_ing.filter(ingredient => {
              return (
                  ingredient.name.toLowerCase().includes(this.search_input.toLowerCase()) ||
                  ingredient.code.toLowerCase().includes(this.search_input.toLowerCase())
                  );
              });
          }
      }, 800);

    },

    // get Result Value Search Products
    getResultValue(result) {
      return result.code + " " + "(" + result.name + ")";
    },


      // Submit Search Products
      SearchProduct(result) {
        this.ingredient = {};
        if (
            this.materiels.length > 0 &&
            this.materiels.some(detail => detail.code === result.code)
        ) {
            toastr.error('Product_Already_added');
            
        } else {

            var materiel_tag = {
                product_id:result.product_id,
                name:result.name,
                code:result.code,
                unit_name:result.unit_name,
                cost:result.cost,
                quantity:1,
            }
            this.materiels.push(materiel_tag);
            
        }
        this.search_input= '';
        this.$refs.product_autocomplete.value = "";
        this.product_filter = [];
      },


    //-----------------------------------Delete variant------------------------------\\
    delete_materiel(product_id) {

      for (var i = 0; i < this.materiels.length; i++) {
          if (product_id === this.materiels[i].product_id) {
          this.materiels.splice(i, 1);
          }
      }
    },


    showModal() {
      this.$bvModal.show('open_scan');
      
    },

    onScan (decodedText, decodedResult) {
      const code = decodedText;
      this.product.code = code;
      this.$bvModal.hide('open_scan');
    },


     //------ Generate code
     generateNumber() {
      this.code_exist = "";
      this.product.code = Math.floor(
        Math.pow(10, 7) +
          Math.random() *
            (Math.pow(10, 8) - Math.pow(10, 7) - 1)
      );
    },
    
    //------------- Submit Validation Update Product
    Submit_Product() {
      this.$refs.Edit_Product.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {

            if (this.product.type == 'is_variant' && this.variants.length <= 0) {
              this.makeToast("danger", "The variants array is required.", this.$t("Failed"));
            }else{
              this.Update_Product();
            }
        }
      });
    },

    //------ Validation state fields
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

    add_variant(tag) {
      if (
        this.variants.length > 0 &&
        this.variants.some(variant => variant.text === tag)
      ) {
         this.makeToast(
            "warning",
            this.$t("VariantDuplicate"),
            this.$t("Warning")
          );
      } else {
          if(this.tag != ''){
            var variant_tag = {
              var_id: this.variants.length + 1, // generate unique ID
              text: tag
            };
            this.variants.push(variant_tag);
            this.tag = "";
          }else{

            this.makeToast(
              "warning",
              "Please Enter the Variant",
              this.$t("Warning")
            );
            
          }
      }
    },
    //-----------------------------------Delete variant------------------------------\\
    delete_variant(var_id) {
      for (var i = 0; i < this.variants.length; i++) {
        if (var_id === this.variants[i].var_id) {
          this.variants.splice(i, 1);
        }
      }
    },



    // Show the current stock of the picked warehouse in the Stock field, and remember it so we only
    // write a change on save (via the sync-safe set_stock endpoint) when the user actually edits it.
    applyWhStock(whId) {
      const cur = (this.warehouseStock && this.warehouseStock[whId] != null) ? Number(this.warehouseStock[whId]) : 0;
      this.origStock = cur;
      this.$set(this.product, "opening_stock", cur);
    },

    //---------------------------------------Get Product Elements ------------------------------\\
    GetElements() {
      let id = this.$route.params.id;
      axios
        .get(`products/${id}/edit`)
        .then(response => {
          this.product = response.data.product;
          // Pull custom spec attributes OUT of the product object (the submit loop would stringify an
          // object wrong) into their own map; keep the product's saved values.
          const savedAttrs = (this.product && this.product.attributes && typeof this.product.attributes === "object") ? this.product.attributes : {};
          this.$delete(this.product, "attributes");
          this.variants = response.data.product.ProductVariant;
          this.categories = response.data.categories;
          this.brands = response.data.brands;
          this.units = response.data.units;
          this.units_sub = response.data.units_sub;
          // Warehouses + current stock → prefill the "Stock in warehouse" field (non-variant products).
          this.warehouses = response.data.warehouses || [];
          this.warehouseStock = response.data.warehouse_stock || {};
          if (this.warehouses.length) {
            const firstWh = this.warehouses[0].id;
            this.$set(this.product, "opening_warehouse_id", firstWh);
            this.applyWhStock(firstWh);
          }
          if(this.product.type == 'is_combo'){
              this.get_products_materiels();
              this.materiels = response.data.materiels;
          }
          // Keep ALL of this product's saved attribute values (named or ad-hoc).
          this.attrValues = {};
          Object.keys(savedAttrs).forEach(k => { this.$set(this.attrValues, k, String(savedAttrs[k])); });
          // Load the shop's attribute names to SUGGEST rows in the popup.
          axios.get("product-attributes").then(({ data }) => {
            this.attrDefs = (data && data.attributes) || [];
          }).catch(() => {});

          this.isLoading = false;
        })
        .catch(response => {
          setTimeout(() => {
            this.isLoading = false;
          }, 500);
        });
    },

    // ---- custom attributes popup ----
    openAttrModal() {
      const rows = [];
      Object.keys(this.attrValues || {}).forEach(k => {
        if (String(this.attrValues[k] == null ? "" : this.attrValues[k]).trim()) rows.push({ name: k, value: String(this.attrValues[k]) });
      });
      (this.attrDefs || []).forEach(a => { if (!rows.some(r => r.name === a)) rows.push({ name: a, value: "" }); });
      if (!rows.length) rows.push({ name: "", value: "" });
      this.attrRows = rows;
      this.$bvModal.show("product_attrs");
    },
    // Remove one attribute straight from its chip (no need to open the popup).
    removeAttr(name) {
      this.$delete(this.attrValues, name);
    },
    saveAttrModal() {
      const out = {};
      (this.attrRows || []).forEach(r => {
        const n = (r.name || "").trim(), v = (r.value || "").trim();
        if (n && v) out[n] = v;
      });
      this.attrValues = out;
    },

    //---------------------- Get Sub Units with Unit id ------------------------------\\
    Get_Units_SubBase(value) {
      axios
        .get("get_sub_units_by_base?id=" + value)
        .then(({ data }) => (this.units_sub = data));
    },

    //---------------------- Event Select Unit Product ------------------------------\\
    Selected_Unit(value) {
      this.units_sub = [];
      this.product.unit_sale_id = "";
      this.product.unit_purchase_id = "";
      this.Get_Units_SubBase(value);
    },

    //------------- Inline quick-add: create Category / Brand / Unit on this page -------------\\
    // type: 'category' | 'brand' | 'unit_base' (Product Unit) | 'unit_sub' (Purchase/Sale Unit).
    // field: the product.* model to auto-fill with the new record once created. The list refresh
    // uses products/create (NOT products/{id}/edit) so the in-progress product edits are not lost.
    openQuickAdd(type, field) {
      if (type === 'unit_sub' && !this.product.unit_id) {
        this.makeToast("warning", "Choose a Product Unit first, then add its purchase/sale unit.", "Unit");
        return;
      }
      this.quickAdd = { type, field: field || null, name: '', code: '', shortname: '', description: '', operator: '*', operator_value: 1, saving: false };
      // Auto-generate a unique category code so the cashier never has to type one (still editable).
      if (type === 'category') this.quickAdd.code = 'CAT-' + Date.now().toString(36).toUpperCase();
      this.$bvModal.show('product_quick_add');
    },
    quickAddReset() {
      this.quickAdd = { type: null, field: null, name: '', code: '', shortname: '', description: '', operator: '*', operator_value: 1, saving: false };
    },
    saveQuickAdd() {
      const qa = this.quickAdd;
      const name = (qa.name || '').trim();
      if (!name) { this.makeToast("warning", "Name is required.", "Required"); return; }
      let url, payload;
      if (qa.type === 'category') {
        url = 'categories';
        payload = { name: name, code: (qa.code || name).trim() };
      } else if (qa.type === 'brand') {
        url = 'brands';
        payload = { name: name, description: qa.description || '', category_id: this.product.category_id || null };
      } else if (qa.type === 'unit_base' || qa.type === 'unit_sub') {
        const short = (qa.shortname || '').trim();
        if (!short) { this.makeToast("warning", "Short Name is required.", "Required"); return; }
        url = 'units';
        payload = qa.type === 'unit_base'
          ? { name: name, ShortName: short, base_unit: '', operator: '*', operator_value: 1 }
          : { name: name, ShortName: short, base_unit: this.product.unit_id, operator: qa.operator, operator_value: qa.operator_value || 1 };
      } else { return; }

      qa.saving = true;
      axios.post(url, payload)
        .then(() => this.afterQuickAdd(qa, name))
        .catch(err => {
          qa.saving = false;
          const d = err.response && err.response.data;
          const msg = (d && (d.message || (d.errors && Object.values(d.errors).flat().join(' ')))) || "Could not save.";
          this.makeToast("danger", msg, "Error");
        });
    },
    // After the create succeeds, refetch the lists (via products/create so product edits survive),
    // auto-select the new record, and close the popup.
    afterQuickAdd(qa, name) {
      if (qa.type === 'unit_sub') {
        axios.get("get_sub_units_by_base?id=" + this.product.unit_id).then(({ data }) => {
          this.units_sub = data;
          const u = this.units_sub.find(x => x.name === name);
          if (u && qa.field) this.$set(this.product, qa.field, u.id);
          qa.saving = false;
          this.$bvModal.hide('product_quick_add');
          this.makeToast("success", "Unit added.", "Success");
        }).catch(() => { qa.saving = false; this.$bvModal.hide('product_quick_add'); });
        return;
      }
      axios.get("products/create").then(response => {
        this.categories = response.data.categories;
        this.brands = response.data.brands;
        this.units = response.data.units;
        if (qa.type === 'category') {
          const c = this.categories.find(x => x.code === (qa.code || name).trim() || x.name === name);
          if (c) this.product.category_id = c.id;
        } else if (qa.type === 'brand') {
          const b = this.brands.find(x => x.name === name);
          if (b) this.product.brand_id = b.id;
        } else if (qa.type === 'unit_base') {
          const u = this.units.find(x => x.name === name);
          if (u) { this.product.unit_id = u.id; this.Selected_Unit(u.id); }
        }
        qa.saving = false;
        this.$bvModal.hide('product_quick_add');
        this.makeToast("success", "Added.", "Success");
      }).catch(() => {
        qa.saving = false;
        this.$bvModal.hide('product_quick_add');
        this.makeToast("warning", "Saved, but the list could not refresh — reload to see it.", "Saved");
      });
    },

    //------------------------------ Update Product ------------------------------\\
    Update_Product() {
      
      NProgress.start();
      NProgress.set(0.1);
      var self = this;
      self.data = new FormData();
      self.SubmitProcessing = true;

      if (self.product.type == 'is_variant' && self.variants.length > 0) {
        self.product.is_variant = true;
      }else{
        self.product.is_variant = false;
      }

      // OFFLINE: build a PLAIN OBJECT of the scalar/text product fields only.
      // The product IMAGE (a File) CANNOT be queued offline, so it is intentionally
      // excluded here and is left UNCHANGED on the server when this syncs. The
      // variants/materiels arrays (plain objects) are included so combo/variable
      // products still queue correctly.
      if (!netState.online) {
        const payload = {
          id: self.product.id, // target record for the offline update dispatcher (PUTs to products/{id})
          type: self.product.type,
          name: self.product.name,
          code: self.product.code,
          Type_barcode: self.product.Type_barcode,
          cost: self.product.cost,
          price: self.product.price,
          wholesale_price: self.product.wholesale_price,
          wholesale_qty: self.product.wholesale_qty,
          brand_id: self.product.brand_id,
          category_id: self.product.category_id,
          TaxNet: self.product.TaxNet,
          tax_method: self.product.tax_method,
          unit_id: self.product.unit_id,
          unit_sale_id: self.product.unit_sale_id,
          unit_purchase_id: self.product.unit_purchase_id,
          stock_alert: self.product.stock_alert,
          note: self.product.note,
          salt: self.product.salt,
          default_discount: self.product.default_discount,
          default_discount_type: self.product.default_discount_type,
          cost_discount: self.product.cost_discount,
          cost_discount_type: self.product.cost_discount_type,
          attributes: self.attrValues,
          is_variant: self.product.is_variant,
          is_imei: self.product.is_imei,
          not_selling: self.product.not_selling,
          variants: self.variants,
          materiels: (self.materiels.length && self.product.type == 'is_combo') ? self.materiels : []
        };
        NProgress.done();
        self.SubmitProcessing = true;
        offlineOps.queue("product", "update", payload)
          .then(() => {
            self.SubmitProcessing = false;
            this.$router.push({ name: "index_products" });
            this.makeToast("success", this.$t("Saved offline (image unchanged) — will sync when back online."), this.$t("Saved offline"));
          })
          .catch(() => {
            self.SubmitProcessing = false;
            this.makeToast("danger", this.$t("Could not save on this device."), this.$t("Failed"));
          });
        return;
      }

      // append objet product
      Object.entries(self.product).forEach(([key, value]) => {
          self.data.append(key, value);
      });

      // append custom spec attributes (JSON — an object would stringify wrong in the loop above)
      self.data.append("attributes", JSON.stringify(self.attrValues || {}));


       // append array variants
       if (self.materiels.length && self.product.type == 'is_combo') {
        self.data.append("materiels", JSON.stringify(self.materiels));
      }
                
      //append array variants
      if (self.variants.length) {
          for (var i = 0; i < self.variants.length; i++) {
          Object.entries(self.variants[i]).forEach(([key, value]) => {
              self.data.append("variants[" + i + "][" + key + "]", value);
          });
          }
      }


      self.data.append("_method", "put");

      //send Data with axios
      axios
        .post("products/" + this.product.id, self.data)
        .then(response => {
          // If the user changed the stock for the selected warehouse, set it (non-variant/service
          // only) via the sync-safe set_stock endpoint, then finish.
          const done = () => {
            NProgress.done();
            self.SubmitProcessing = false;
            this.$router.push({ name: "index_products" });
            this.makeToast("success", this.$t("Successfully_Updated"), this.$t("Success"));
          };
          const newQty = Number(self.product.opening_stock);
          const whId = self.product.opening_warehouse_id;
          const changed = self.product.type != "is_variant" && self.product.type != "is_service"
            && whId && self.product.opening_stock !== "" && !isNaN(newQty) && newQty !== Number(self.origStock);
          if (changed) {
            axios.post("products/set_stock", { product_id: self.product.id, warehouse_id: whId, quantity: newQty })
              .then(() => done())
              .catch(() => { this.makeToast("warning", "Product saved, but the stock could not be updated.", "Stock"); done(); });
          } else {
            done();
          }
        })
        .catch(error => {
            NProgress.done();
            self.SubmitProcessing = false;
            if (error.errors.code && error.errors.code.length > 0) {
              self.code_exist = error.errors.code[0];
              this.makeToast("danger", error.errors.code[0], this.$t("Failed"));
            }else if(error.errors.variants && error.errors.variants.length > 0){
              this.makeToast("danger", error.errors.variants[0], this.$t("Failed"));
            }else{
              this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
            }
        });
    }
  }, //end Methods

  //-----------------------------Created function-------------------

  created: function() {
    this.GetElements();
  }
};
</script>

<style>
  .scan-icon {
    width: 43px;
    height: 34px;
    margin-right: 8px; /* Adjust spacing as needed */
    cursor: pointer;
  }
  /* Inline "+ Add new …" link under a dropdown */
  .qa-add-link {
    display: inline-block;
    margin-top: 5px;
    font-size: 12px;
    font-weight: 600;
    color: #7c4dff;
    cursor: pointer;
  }
  .qa-add-link:hover { color: #5b2fd6; text-decoration: underline; }
  .qa-add-link i { font-size: 11px; vertical-align: middle; }
  .pa-attr-row { display:flex; align-items:center; gap:8px; margin-bottom:6px; }
  .pa-attr-row .form-control { flex:1 1 auto; }
  .btn-xs { padding:2px 7px; font-size:11px; line-height:1.3; }
  .pa-chips { display:flex; flex-wrap:wrap; gap:6px; }
  .pa-chip { display:inline-flex; align-items:center; gap:6px; background:#f3f0ff; border:1px solid #e0d8ff; color:#4b2fd6; border-radius:14px; padding:3px 10px; font-size:12px; cursor:pointer; }
  .pa-chip:hover { background:#e9e2ff; }
  .pa-chip-x { font-size:10px; color:#9a86e0; cursor:pointer; }
  .pa-chip-x:hover { color:#d9534f; }
</style>
