<template>
  <div class="main-content">
    <breadcumb :page="$t('AddPurchase')" :folder="$t('ListPurchases')"/>
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <validation-observer ref="create_purchase" v-if="!isLoading">
      <b-form @submit.prevent="Submit_Purchase">
        <b-row>
          <b-col lg="12" md="12" sm="12">
            <b-card>
              <b-row>

                <b-modal hide-footer id="open_scan" size="md" title="Barcode Scanner">
                  <qrcode-scanner
                    :qrbox="250" 
                    :fps="10" 
                    style="width: 100%; height: calc(100vh - 56px);"
                    @result="onScan"
                  />
                </b-modal>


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
                        v-model="purchase.date"
                      ></b-form-input>
                      <b-form-invalid-feedback
                        id="date-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>
                <!-- Supplier -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Supplier" :rules="{ required: true}">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Supplier') + ' ' + '*'">
                      <div class="qp-field">
                        <v-select
                          class="qp-select"
                          :class="{'is-invalid': !!errors.length}"
                          :state="errors[0] ? false : (valid ? true : null)"
                          v-model="purchase.supplier_id"
                          :reduce="label => label.value"
                          :placeholder="$t('Choose_Supplier')"
                          :options="suppliers.map(suppliers => ({label: suppliers.name, value: suppliers.id}))"
                        />
                        <button type="button" class="qp-new" @click="openNewSupplier" title="Add new supplier"><i class="i-Add"></i> New</button>
                      </div>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- warehouse -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="warehouse" :rules="{ required: true}">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('warehouse') + ' ' + '*'">
                      <div class="qp-field">
                        <v-select
                          class="qp-select"
                          :class="{'is-invalid': !!errors.length}"
                          :state="errors[0] ? false : (valid ? true : null)"
                          :disabled="details.length > 0"
                          @input="Selected_Warehouse"
                          v-model="purchase.warehouse_id"
                          :reduce="label => label.value"
                          :placeholder="$t('Choose_Warehouse')"
                          :options="warehouses.map(warehouses => ({label: warehouses.name, value: warehouses.id}))"
                        />
                        <button type="button" class="qp-new" @click="openNewWarehouse" :disabled="details.length > 0" title="Add new warehouse"><i class="i-Add"></i> New</button>
                      </div>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Product -->
                <b-col md="12" class="mb-5">
                  <h6>{{$t('ProductName')}}</h6>
                 
                  <div id="autocomplete" class="autocomplete">
                    <div class="input-with-icon">
                      <img src="/assets_setup/scan.png" alt="Scan" class="scan-icon" @click="showModal">
                    <input
                     :placeholder="$t('Scan_Search_Product_by_Code_Name')"
                      @input='e => search_input = e.target.value'
                      @keyup="onSearchKeyup"
                      @keydown.down.prevent="moveHl(1)"
                      @keydown.up.prevent="moveHl(-1)"
                      @keydown.enter.prevent="selectHl"
                      @keydown.esc="product_filter = []"
                      @focus="handleFocus"
                      @blur="handleBlur"
                      ref="product_autocomplete"
                      class="autocomplete-input" />
                    </div>
                    <ul class="autocomplete-result-list" v-show="focused && product_filter.length">
                      <li class="autocomplete-result" ref="resultItems" :class="{ 'ac-active': i === hlIndex }"
                        v-for="(product_fil, i) in product_filter" :key="i"
                        @mouseenter="hlIndex = i"
                        @mousedown="SearchProduct(product_fil)">{{getResultValue(product_fil)}}</li>
                    </ul>
                </div>
                <!-- AI Bill Scanner: photograph a supplier bill → review matched products → add. -->
                <button v-if="$featureOn('bill_scanner')" type="button" class="btn btn-outline-primary btn-sm mt-2" @click="openBillScanner()">
                  <i class="i-Receipt-4"></i> Scan Bill
                </button>
                <bill-scanner ref="billScanner" :products="products" mode="purchase"
                  :currency-sym="currentUser.currency" @confirm="onBillScanned" @closed="billScanOpen = false" />
                </b-col>


                <!-- Order products  -->
                <b-col md="12">
                  <h5>{{$t('order_products')}} *</h5>
                  <div class="table-responsive">
                    <table class="table table-hover">
                      <thead class="bg-gray-300">
                        <tr>
                          <th scope="col">#</th>
                          <th scope="col">{{$t('ProductName')}}</th>
                          <th scope="col">{{$t('Net_Unit_Cost')}}</th>
                          <th scope="col">{{$t('Current_stock')}}</th>
                          <th scope="col">{{$t('Qty')}}</th>
                          <th scope="col">{{$t('Discount')}}</th>
                          <th scope="col">{{$t('Tax')}}</th>
                          <th scope="col">{{$t('SubTotal')}}</th>
                          <th scope="col" class="text-center">
                            <i class="fa fa-trash"></i>
                          </th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-if="details.length <=0">
                          <td colspan="9">{{$t('NodataAvailable')}}</td>
                        </tr>
                        <tr v-for="detail in details">
                          <td>{{detail.detail_id}}</td>
                          <td>
                            <span>{{detail.code}}</span>
                            <br>
                            <span class="badge badge-success">{{detail.name}}</span>
                            
                          </td>
                          <td
                          >{{currentUser.currency}} {{formatNumber(detail.Net_cost, 3)}}</td>
                          <td>
                            <span
                              class="badge badge-outline-warning"
                            >{{detail.stock}} {{detail.unitPurchase}}</span>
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
                                  :ref="'qty_'+detail.detail_id"
                                  @keyup="Verified_Qty(detail,detail.detail_id)"
                                  @keydown.enter.prevent="focusField('disc_'+detail.detail_id)"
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
                          <!-- Inline-editable Discount: value + mode (% · Per piece · Whole line) -->
                          <td>
                            <div class="d-flex align-items-center" style="gap:4px">
                              <input type="number" min="0" step="any" class="form-control form-control-sm" style="width:80px"
                                :ref="'disc_'+detail.detail_id" @keydown.enter.prevent="focusField('tax_'+detail.detail_id)"
                                v-model.number="detail.discount_input" @input="recalcLine(detail)">
                              <select class="form-control form-control-sm" style="width:110px"
                                v-model="detail.discount_mode" @change="recalcLine(detail)">
                                <option value="percent">%/pc</option>
                                <option value="percent_line">%/line</option>
                                <option value="per_piece">{{currentUser.currency}}/pc</option>
                                <option value="whole_line">{{currentUser.currency}} line</option>
                              </select>
                            </div>
                            <small class="text-muted">= {{currentUser.currency}} {{formatNumber(detail.DiscountNet * detail.quantity, 2)}} total</small>
                          </td>
                          <!-- Inline-editable Tax (% + exclusive/inclusive toggle) -->
                          <td>
                            <div class="d-flex align-items-center" style="gap:4px">
                              <input type="number" min="0" step="any" class="form-control form-control-sm" style="width:70px"
                                :ref="'tax_'+detail.detail_id" @keydown.enter.prevent="backToSearch()"
                                v-model.number="detail.tax_percent" @input="recalcLine(detail)">
                              <span>%</span>
                              <select class="form-control form-control-sm" style="width:74px"
                                v-model="detail.tax_method" @change="recalcLine(detail)">
                                <option value="1">Excl</option>
                                <option value="2">Incl</option>
                              </select>
                            </div>
                            <small class="text-muted">= {{currentUser.currency}} {{formatNumber(detail.taxe * detail.quantity, 2)}}</small>
                          </td>
                          <td>{{currentUser.currency}} {{detail.subtotal.toFixed(2)}}</td>
                          <td>
                            <i v-if="currentUserPermissions && currentUserPermissions.includes('edit_product_purchase')"
                             @click="Modal_Updat_Detail(detail)" class="i-Edit text-25 text-success"></i>
                            <i @click="delete_Product_Detail(detail.detail_id)" class="i-Close-Window text-25 text-danger"></i>
                          </td>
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
                          <span>{{currentUser.currency}} {{purchase.TaxNet.toFixed(2)}} ({{formatNumber(purchase.tax_rate ,2)}} %)</span>
                        </td>
                      </tr>
                      <tr>
                        <td class="bold">{{$t('Discount')}}</td>
                        <td>{{currentUser.currency}} {{purchase.discount.toFixed(2)}}</td>
                      </tr>
                      <tr>
                        <td class="bold">{{$t('Shipping')}}</td>
                        <td>{{currentUser.currency}} {{purchase.shipping.toFixed(2)}}</td>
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
                <b-col lg="4" md="4" sm="12" class="mb-3" v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_purchase')">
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
                          v-model.number="purchase.tax_rate"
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
                <b-col lg="4" md="4" sm="12" class="mb-3" v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_purchase')">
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
                          v-model.number="purchase.discount"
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
                <b-col lg="4" md="4" sm="12" class="mb-3" v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_purchase')">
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
                          v-model.number="purchase.shipping"
                          @keyup="keyup_Shipping()"
                        ></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback
                        id="Shipping-feedback"
                      >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                 <!-- Status  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Status" :rules="{ required: true}">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Status') + ' ' + '*'">
                      <v-select
                        :class="{'is-invalid': !!errors.length}"
                        :state="errors[0] ? false : (valid ? true : null)"
                        v-model="purchase.statut"
                        :reduce="label => label.value"
                        :placeholder="$t('Choose_Status')"
                        :options="
                            [
                              {label: 'received', value: 'received'},
                              {label: 'pending', value: 'pending'},
                               {label: 'ordered', value: 'ordered'}
                            ]"
                      ></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>


                <!-- Payment (how you are paying the supplier) -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <b-form-group :label="'Payment Method'">
                    <v-select
                      v-model="payment.method"
                      :reduce="o => o.value"
                      :clearable="false"
                      :options="[
                        {label: 'Cash', value: 'cash'},
                        {label: 'Credit (Udhaar)', value: 'credit'},
                        {label: 'Online (Bank/JazzCash)', value: 'online'}
                      ]"
                      @input="onPaymentMethodChange"
                    ></v-select>
                  </b-form-group>
                </b-col>
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <b-form-group :label="'Amount Paid'">
                    <b-input-group :append="currentUser.currency">
                      <b-form-input
                        type="number"
                        v-model.number="payment.amount"
                        :disabled="payment.method === 'credit'"
                        min="0"
                      ></b-form-input>
                    </b-input-group>
                    <small v-if="payment.method === 'credit'" class="text-warning">
                      Full amount ({{currentUser.currency}} {{ GrandTotal.toFixed(2) }}) goes on credit — supplier payable.
                    </small>
                    <small v-else-if="paymentDue > 0.009" class="text-warning">
                      Balance {{currentUser.currency}} {{ paymentDue.toFixed(2) }} will be a supplier payable (credit).
                    </small>
                    <small v-else class="text-success">Paid in full.</small>
                  </b-form-group>
                </b-col>

                <b-col md="12">
                  <b-form-group :label="$t('Note')">
                    <textarea
                      v-model="purchase.notes"
                      rows="4"
                      class="form-control"
                      :placeholder="$t('Afewwords')"
                    ></textarea>
                  </b-form-group>
                </b-col>
                <b-col md="12">
                  <b-form-group>
                    <b-button variant="primary" @click="Submit_Purchase" :disabled="SubmitProcessing"><i class="i-Yes me-2 font-weight-bold"></i> {{$t('submit')}}</b-button>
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

    <!-- Show Modal Update Detail Product -->
    <validation-observer ref="Update_Detail_purchase">
      <b-modal hide-footer size="lg" id="form_Update_Detail" :title="detail.name">
        <b-form @submit.prevent="submit_Update_Detail">

          <!-- ================= Product Information (saved to catalog) ================= -->
          <div class="d-flex align-items-center mb-3">
            <i class="i-Box text-success text-25 me-2"></i>
            <h6 class="m-0 text-success font-weight-bold">Product Details <small class="text-muted font-weight-normal">(saved to catalog)</small></h6>
          </div>
          <b-row>
            <!-- Name -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Name" :rules="{ required: true}" v-slot="validationContext">
                <b-form-group :label="$t('ProductName') + ' ' + '*'">
                  <b-form-input
                    v-model="detail.name"
                    :state="getValidationState(validationContext)"
                    aria-describedby="name-feedback"
                  ></b-form-input>
                  <b-form-invalid-feedback id="name-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Code -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Code" :rules="{ required: true}" v-slot="validationContext">
                <b-form-group :label="$t('CodeProduct') + ' ' + '*'">
                  <b-form-input
                    v-model="detail.code"
                    :state="getValidationState(validationContext)"
                    aria-describedby="code-feedback"
                  ></b-form-input>
                  <b-form-invalid-feedback id="code-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Category -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Category" :rules="{ required: true}">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('Categorie') + ' ' + '*'">
                  <v-select
                    :class="{'is-invalid': !!errors.length}"
                    :state="errors[0] ? false : (valid ? true : null)"
                    v-model="detail.category_id"
                    :reduce="label => label.value"
                    :placeholder="$t('Choose_Category')"
                    :options="categories.map(cat => ({label: cat.name, value: cat.id}))"
                  ></v-select>
                  <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Brand -->
            <b-col lg="6" md="6" sm="12">
              <b-form-group :label="$t('Brand')">
                <v-select
                  v-model="detail.brand_id"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Brand')"
                  :options="brands.map(brand => ({label: brand.name, value: brand.id}))"
                ></v-select>
              </b-form-group>
            </b-col>

            <!-- Product Cost -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider
                name="Product Cost"
                :rules="{ required: true , regex: /^\d*\.?\d*$/}"
                v-slot="validationContext"
              >
                <b-form-group :label="$t('ProductCost') + ' ' + '*'" id="cost-input">
                  <b-form-input
                    v-model.number="detail.cost"
                    :state="getValidationState(validationContext)"
                    aria-describedby="cost-feedback"
                  ></b-form-input>
                  <b-form-invalid-feedback id="cost-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Product Price -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider
                name="Product Price"
                :rules="{ required: true , regex: /^\d*\.?\d*$/}"
                v-slot="validationContext"
              >
                <b-form-group :label="$t('ProductPrice') + ' ' + '*'">
                  <b-form-input
                    v-model.number="detail.price"
                    :state="getValidationState(validationContext)"
                    aria-describedby="price-feedback"
                  ></b-form-input>
                  <b-form-invalid-feedback id="price-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Order Tax -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider
                name="Order Tax"
                :rules="{ regex: /^\d*\.?\d*$/}"
                v-slot="validationContext"
              >
                <b-form-group :label="$t('OrderTax')">
                  <b-input-group append="%">
                    <b-form-input
                      v-model.number="detail.TaxNet"
                      :state="getValidationState(validationContext)"
                      aria-describedby="OrderTax-feedback"
                    ></b-form-input>
                  </b-input-group>
                  <b-form-invalid-feedback id="OrderTax-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Tax Method -->
             <b-col lg="6" md="6" sm="12">
              <validation-provider name="Tax Method" :rules="{ required: true}">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('TaxMethod') + ' ' + '*'">
                  <v-select
                    :class="{'is-invalid': !!errors.length}"
                    :state="errors[0] ? false : (valid ? true : null)"
                    v-model="detail.tax_method"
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

            <!-- Product Unit -->
            <b-col lg="6" md="6" sm="12" v-if="detail.type !== 'is_service'">
              <b-form-group :label="$t('UnitProduct')">
                <v-select
                  v-model="detail.unit_id"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Unit_Product')"
                  :options="product_base_units.map(u => ({label: u.name, value: u.id}))"
                ></v-select>
              </b-form-group>
            </b-col>

            <!-- Sale Unit -->
            <b-col lg="6" md="6" sm="12" v-if="detail.type !== 'is_service'">
              <b-form-group :label="$t('UnitSale')">
                <v-select
                  v-model="detail.unit_sale_id"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Unit_Sale')"
                  :options="product_sub_units.map(u => ({label: u.name, value: u.id}))"
                ></v-select>
              </b-form-group>
            </b-col>

            <!-- Purchase Unit (master) -->
            <b-col lg="6" md="6" sm="12" v-if="detail.type !== 'is_service'">
              <b-form-group :label="$t('UnitPurchase')">
                <v-select
                  v-model="detail.unit_purchase_id"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Unit_Purchase')"
                  :options="product_sub_units.map(u => ({label: u.name, value: u.id}))"
                ></v-select>
              </b-form-group>
            </b-col>

            <!-- Stock Alert -->
            <b-col lg="6" md="6" sm="12" v-if="detail.type !== 'is_service'">
              <validation-provider name="Stock Alert" :rules="{ regex: /^\d*\.?\d*$/}" v-slot="validationContext">
                <b-form-group :label="$t('StockAlert')">
                  <b-form-input
                    v-model.number="detail.stock_alert"
                    :state="getValidationState(validationContext)"
                  ></b-form-input>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Description -->
            <b-col lg="12" md="12" sm="12">
              <b-form-group :label="$t('Description')">
                <b-form-textarea
                  v-model="detail.note"
                  rows="2"
                  :placeholder="$t('Afewwords')"
                ></b-form-textarea>
              </b-form-group>
            </b-col>

            <!-- Flags -->
            <b-col lg="6" md="6" sm="12">
              <b-form-checkbox v-model="detail.is_imei" switch>
                {{$t('Product_Has_Imei_Serial_number')}}
              </b-form-checkbox>
            </b-col>
            <b-col lg="6" md="6" sm="12">
              <b-form-checkbox v-model="detail.not_selling" switch>
                {{$t('This_Product_Not_For_Selling')}}
              </b-form-checkbox>
            </b-col>
          </b-row>

          <hr class="my-3" />

          <!-- ================= This purchase line only ================= -->
          <div class="d-flex align-items-center mb-3">
            <i class="i-Receipt-4 text-primary text-25 me-2"></i>
            <h6 class="m-0 text-primary font-weight-bold">This Purchase Line <small class="text-muted font-weight-normal">(this order only)</small></h6>
          </div>
          <b-row>
            <!-- Discount Method -->
             <b-col lg="6" md="6" sm="12">
              <validation-provider name="Discount Method" :rules="{ required: true}">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('Discount_Method') + ' ' + '*'">
                  <v-select
                    v-model="detail.discount_Method"
                    :reduce="label => label.value"
                    :placeholder="$t('Choose_Method')"
                    :class="{'is-invalid': !!errors.length}"
                    :state="errors[0] ? false : (valid ? true : null)"
                    :options="
                           [
                            {label: 'Percent %', value: '1'},
                            {label: 'Fixed', value: '2'}
                           ]"
                  ></v-select>
                  <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Discount Rate -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider
                name="Discount Rate"
                :rules="{ required: true , regex: /^\d*\.?\d*$/}"
                v-slot="validationContext"
              >
                <b-form-group :label="$t('Discount') + ' ' + '*'">
                  <b-form-input
                    v-model.number="detail.discount"
                    :state="getValidationState(validationContext)"
                    aria-describedby="Discount-feedback"
                  ></b-form-input>
                  <b-form-invalid-feedback id="Discount-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Imei or serial numbers -->
              <b-col lg="12" md="12" sm="12" v-show="detail.is_imei">
                <b-form-group :label="$t('Add_product_IMEI_Serial_number')">
                  <b-form-input
                    v-model="detail.imei_number"
                    :placeholder="$t('Add_product_IMEI_Serial_number')"
                  ></b-form-input>
                </b-form-group>
            </b-col>

            <b-col md="12">
              <b-form-group>
                <b-button variant="primary" type="submit" :disabled="Submit_Processing_detail">
                  <i class="i-Yes me-2 font-weight-bold"></i>{{$t('submit')}}
                </b-button>
                <div v-once class="typo__p" v-if="Submit_Processing_detail">
                  <div class="spinner sm spinner-primary mt-3"></div>
                </div>
              </b-form-group>
            </b-col>
          </b-row>
        </b-form>
      </b-modal>

      <!-- Quick-add: New Supplier (inline, no page change) -->
      <b-modal id="qp_new_supplier" title="New Supplier" hide-footer centered size="md"
        @shown="$nextTick(() => { if ($refs.nsName) $refs.nsName.focus(); })">
        <b-form @submit.prevent="saveNewSupplier">
          <b-form-group label="Name *"><b-form-input ref="nsName" v-model="newSupplier.name" placeholder="Supplier name"></b-form-input></b-form-group>
          <b-row>
            <b-col md="6"><b-form-group label="Phone"><b-form-input v-model="newSupplier.phone"></b-form-input></b-form-group></b-col>
            <b-col md="6"><b-form-group label="Email"><b-form-input v-model="newSupplier.email"></b-form-input></b-form-group></b-col>
          </b-row>
          <b-row>
            <b-col md="6"><b-form-group label="City"><b-form-input v-model="newSupplier.city"></b-form-input></b-form-group></b-col>
            <b-col md="6"><b-form-group label="Address"><b-form-input v-model="newSupplier.adresse"></b-form-input></b-form-group></b-col>
          </b-row>
          <div class="text-right mt-2">
            <button type="button" class="btn btn-sm btn-outline-secondary mr-2" @click="$bvModal.hide('qp_new_supplier')">Cancel</button>
            <button type="submit" class="btn btn-sm btn-primary" :disabled="savingSupplier">{{ savingSupplier ? 'Saving…' : 'Save supplier' }}</button>
          </div>
        </b-form>
      </b-modal>

      <!-- Quick-add: New Warehouse (inline, no page change) -->
      <b-modal id="qp_new_warehouse" title="New Warehouse" hide-footer centered size="md"
        @shown="$nextTick(() => { if ($refs.nwName) $refs.nwName.focus(); })">
        <b-form @submit.prevent="saveNewWarehouse">
          <b-form-group label="Name *"><b-form-input ref="nwName" v-model="newWarehouse.name" placeholder="Warehouse name"></b-form-input></b-form-group>
          <b-row>
            <b-col md="6"><b-form-group label="Phone"><b-form-input v-model="newWarehouse.mobile"></b-form-input></b-form-group></b-col>
            <b-col md="6"><b-form-group label="City"><b-form-input v-model="newWarehouse.city"></b-form-input></b-form-group></b-col>
          </b-row>
          <div class="text-right mt-2">
            <button type="button" class="btn btn-sm btn-outline-secondary mr-2" @click="$bvModal.hide('qp_new_warehouse')">Cancel</button>
            <button type="submit" class="btn btn-sm btn-primary" :disabled="savingWarehouse">{{ savingWarehouse ? 'Saving…' : 'Save warehouse' }}</button>
          </div>
        </b-form>
      </b-modal>
    </validation-observer>
  </div>
</template>


<script>
import { mapActions, mapGetters } from "vuex";
import NProgress from "nprogress";
// Offline stock management: save a purchase to the device when there's no internet.
import { saveOfflinePurchase } from "../../../../offline/purchaseOffline";
import offlineDb from "../../../../offline/offlineDb";
import BillScanner from "../../../../components/BillScanner.vue";
import { smartSearch, isBarcodeTerm } from "../../../../utils/smartSearch";

export default {
  components: { BillScanner },
  metaInfo: {
    title: "Create Purchase"
  },
  data() {
    return {
      focused: false,
      timer:null,
      billScanOpen: false,   // a Bill Scanner review modal is open (manual or pushed from the phone)
      // Inline quick-add (Supplier / Warehouse) popup state.
      newSupplier: { name: "", phone: "", email: "", city: "", adresse: "" },
      newWarehouse: { name: "", mobile: "", city: "" },
      savingSupplier: false,
      savingWarehouse: false,
      search_input:'',
      product_filter:[],
      hlIndex: 0,   // highlighted product-search result (↑/↓ keyboard nav)

      isLoading: true,
      SubmitProcessing:false,
      Submit_Processing_detail:false,
      warehouses: [],
      suppliers: [],
      products: [],
      details: [],
      units: [],
      categories: [],
      brands: [],
      product_base_units: [],
      product_sub_units: [],
      detail: {
        quantity: "",
        discount: "",
        Unit_cost: "",
        discount_Method: "",
        tax_percent: "",
        tax_method: "",
        imei_number:"",
      },
      purchases: [],
      purchase: {
        id: "",
        date: new Date().toISOString().slice(0, 10),
        statut: "received",
        notes: "",
        supplier_id: "",
        warehouse_id: "",
        tax_rate: 0,
        TaxNet: 0,
        shipping: 0,
        discount: 0
      },
      // How the supplier is paid at purchase time (cash/credit/online).
      payment: {
        method: "cash",
        amount: 0,
      },
      total: 0,
      GrandTotal: 0,
      product: {
        id: "",
        code: "",
        stock: "",
        quantity: 1,
        discount: "",
        DiscountNet: "",
        discount_Method: "",
        name: "",
        unitPurchase: "",
        purchase_unit_id:"",
        fix_stock:"",
        fix_cost:"",
        Net_cost: "",
        Unit_cost: "",
        Total_cost: "",
        subtotal: "",
        product_id: "",
        detail_id: "",
        taxe: "",
        tax_percent: "",
        tax_method: "",
        product_variant_id: "",
        is_imei: "",
        imei_number:"",
      }
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions","currentUser"]),
    // Live connectivity from the offline store (Phase 2 heartbeat).
    isOnline() { return this.$store.getters["offline/isOnline"]; },
    // Per-company offline toggle (from GetUserAuth). Missing/undefined → enabled.
    offlineEnabled() {
      const u = this.$store.getters.currentUser;
      if (!u || u.offline_enabled === undefined || u.offline_enabled === null) return true;
      return !!u.offline_enabled;
    },
    // Outstanding balance after the amount paid now (becomes a supplier payable / credit).
    paymentDue() {
      if (this.payment.method === 'credit') return this.GrandTotal;
      const paid = parseFloat(this.payment.amount) || 0;
      return Math.max(0, (parseFloat(this.GrandTotal) || 0) - paid);
    },
  },

  // Persist the in-progress purchase so a page reload doesn't lose the order items.
  watch: {
    details: { handler() { this.saveDraft(); }, deep: true },
    purchase: { handler() { this.saveDraft(); }, deep: true },
  },

  methods: {

    // Credit → nothing paid now (full amount becomes due). Cash/Online → default to the full total.
    onPaymentMethodChange() {
      if (this.payment.method === 'credit') {
        this.payment.amount = 0;
      } else {
        this.payment.amount = parseFloat(this.GrandTotal) || 0;
      }
    },

    showModal() {
      this.$bvModal.show('open_scan');
      
    },

    onScan (decodedText, decodedResult) {
      const code = decodedText;
      this.search_input = code;
      this.search();
      this.$bvModal.hide('open_scan');
    },

    //--- Submit Validate Create Purchase
    Submit_Purchase() {
      this.$refs.create_purchase.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {
          this.Create_Purchase();
        }
      });
    },
    //---Submit Validation Update Detail
    submit_Update_Detail() {
      this.$refs.Update_Detail_purchase.validate().then(success => {
        if (!success) {
          return;
        } else {
          this.Save_Product_And_Update_Line();
        }
      });
    },

    //------ Save product master (catalog) then apply the new values to this purchase line
    Save_Product_And_Update_Line() {
      NProgress.start();
      NProgress.set(0.1);
      this.Submit_Processing_detail = true;

      axios
        .post("products/quick_update/" + this.detail.product_id, {
          name: this.detail.name,
          code: this.detail.code,
          Type_barcode: this.detail.Type_barcode,
          category_id: this.detail.category_id,
          brand_id: this.detail.brand_id,
          TaxNet: this.detail.TaxNet,
          tax_method: this.detail.tax_method,
          note: this.detail.note,
          price: this.detail.price,
          cost: this.detail.cost,
          unit_id: this.detail.unit_id,
          unit_sale_id: this.detail.unit_sale_id,
          unit_purchase_id: this.detail.unit_purchase_id,
          stock_alert: this.detail.stock_alert,
          is_imei: this.detail.is_imei,
          not_selling: this.detail.not_selling,
        })
        .then(() => {
          // Push the new catalog values onto the current purchase line, then recalc.
          this.detail.Unit_cost = this.detail.cost;
          this.detail.tax_percent = this.detail.TaxNet ? this.detail.TaxNet : 0;
          if (this.detail.unit_purchase_id) {
            this.detail.purchase_unit_id = this.detail.unit_purchase_id;
          }
          this.makeToast(
            "success",
            this.$t("Successfully_Updated") || "Product updated",
            this.$t("Success") || "Success"
          );
          this.Update_Detail();
        })
        .catch(error => {
          NProgress.done();
          this.Submit_Processing_detail = false;
          let msg =
            error && error.errors
              ? Object.values(error.errors)[0][0]
              : (error && (error.msg || error.message)) ||
                this.$t("InvalidData") ||
                "Failed to update product";
          this.makeToast("danger", msg, this.$t("Failed") || "Failed");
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

    // ---------- AI Bill Scanner (supplier bill) ----------
    openBillScanner() {
      if (!this.purchase.warehouse_id) {
        this.makeToast("warning", "Select a warehouse first.", "Scan bill");
        return;
      }
      if (this.$refs.billScanner) { this.billScanOpen = true; this.$refs.billScanner.open(); }
    },
    // A paired phone scanned a bill for Purchase → pull the pending items and open the review
    // (the AI read already happened on the phone). Polled while this page is open; best-effort.
    billPull() {
      if (!this.isOnline || !this.$featureOn("bill_scanner")) return;
      if (this.billScanOpen || !this.$refs.billScanner) return;
      axios.get("bill-pull", { params: { target: "purchase" } }).then(({ data }) => {
        const bill = data && data.bill;
        if (!bill || !bill.items || !bill.items.length) return;
        this.billScanOpen = true;
        this.$refs.billScanner.openWith(bill.items, "");
        this.makeToast("success", "Bill scanned on the phone — review the items.", "Scan bill");
      }).catch(() => {});
    },
    startBillPull() {
      this.stopBillPull();
      if (!this.$featureOn("bill_scanner")) return;
      this._billPullTimer = setInterval(() => this.billPull(), 4000);
    },
    stopBillPull() {
      if (this._billPullTimer) { clearInterval(this._billPullTimer); this._billPullTimer = null; }
    },
    // Auto-open when arriving from the menu "Scan → New Purchase" link (?scan=1).
    maybeAutoScan() {
      if (!this.$route.query.scan) return;
      if (!this.purchase.warehouse_id || !(this.products && this.products.length)) return;
      this.openBillScanner();
      const q = Object.assign({}, this.$route.query); delete q.scan;
      this.$router.replace({ query: q }).catch(() => {});
    },
    // Confirmed rows → add each matched product through the normal add path, then set the
    // scanned quantity AND the supplier bill's unit COST (catalog cost is meaningless for a
    // supplier bill). Added sequentially because the add path is async (no lock here, but it
    // shares this.product, so each add must finish before the next starts).
    onBillScanned(payload) {
      const rows = (payload && payload.rows) || [];
      if (!rows.length) return;
      if (!this.purchase.warehouse_id) {
        this.makeToast("warning", "Select a warehouse first.", "Scan bill");
        return;
      }
      this.addScannedSequentially(rows, 0, { added: 0 });
    },
    addScannedSequentially(rows, i, acc) {
      if (i >= rows.length) {
        this.Calcul_Total();
        this.makeToast(acc.added ? "success" : "warning",
          acc.added + " item(s) added from the bill.", "Scan bill");
        return;
      }
      const row = rows[i];
      const next = () => this.addScannedSequentially(rows, i + 1, acc);
      const p = row && row.product;
      if (!p) { next(); return; }

      // Already on the purchase → just set qty + cost (SearchProduct refuses duplicates).
      const existing = this.details.find(
        d => d.code === p.code && String(d.product_variant_id) === String(p.product_variant_id)
      );
      if (existing) { this.applyScannedLine(existing, row); acc.added++; next(); return; }

      this.SearchProduct(p);                  // normal async add path
      this.waitForScannedLine(p.code, 0, (line) => {
        if (line) { this.applyScannedLine(line, row); acc.added++; }
        next();
      });
    },
    waitForScannedLine(code, waited, cb) {
      const line = this.details.find(d => d.code === code);
      if (line) { cb(line); return; }
      if (waited > 6000) { cb(null); return; }
      setTimeout(() => this.waitForScannedLine(code, waited + 80, cb), 80);
    },
    applyScannedLine(line, row) {
      let q = Math.round((parseFloat(row.qty) > 0 ? parseFloat(row.qty) : 1) * 1000) / 1000;
      if (q <= 0) q = 1;
      line.quantity = q;
      // Supplier bill cost → the purchase line cost (your decision for purchases).
      const billCost = parseFloat(row.bill && row.bill.unit_price) || 0;
      if (billCost > 0) line.Unit_cost = billCost;
      // Only apply a sane percentage discount; recalcLine derives Net_cost / tax / DiscountNet.
      const d = parseFloat(row.discount) || 0;
      if (d > 0 && d <= 100) { line.discount_mode = "percent"; line.discount_input = d; }
      this.recalcLine(line);
      this.Calcul_Total();
    },

    //---------------------- Draft persistence (survive a page reload) ------------------------------\\
    // Key is scoped to the current company + user so a reload restores the right draft and
    // never leaks one tenant's in-progress purchase into another's session (shared browser).
    draftKey() {
      const u = this.currentUser || {};
      const cid = u.viewing_company_id || u.company_id || "x";
      const uid = u.id || "x";
      return "purchase_draft_" + cid + "_" + uid;
    },
    saveDraft() {
      try {
        const key = this.draftKey();
        if (!this.details || !this.details.length) { localStorage.removeItem(key); return; }
        const draft = {
          details: this.details,
          purchase: {
            date: this.purchase.date, statut: this.purchase.statut, notes: this.purchase.notes,
            supplier_id: this.purchase.supplier_id, warehouse_id: this.purchase.warehouse_id,
            tax_rate: this.purchase.tax_rate, TaxNet: this.purchase.TaxNet,
            shipping: this.purchase.shipping, discount: this.purchase.discount,
          },
          ts: Date.now(),
        };
        localStorage.setItem(key, JSON.stringify(draft));
      } catch (e) {}
    },
    // Returns true if a draft was restored (so the caller skips the default-warehouse select).
    loadDraft() {
      try {
        const raw = localStorage.getItem(this.draftKey());
        if (!raw) return false;
        const d = JSON.parse(raw);
        if (!d || !Array.isArray(d.details) || !d.details.length) return false;
        // Drop drafts older than 2 days so a very stale purchase doesn't surprise the user.
        if (d.ts && (Date.now() - d.ts) > 172800000) { localStorage.removeItem(this.draftKey()); return false; }
        if (d.purchase) Object.assign(this.purchase, d.purchase);
        this.details = d.details;
        if (this.purchase.warehouse_id) this.Get_Products_By_Warehouse(this.purchase.warehouse_id);
        return true;
      } catch (e) { return false; }
    },
    clearDraft() {
      try { localStorage.removeItem(this.draftKey()); } catch (e) {}
    },

    //---------------------- Inline quick-add: Supplier / Warehouse ------------------------------\\
    openNewSupplier() {
      this.newSupplier = { name: "", phone: "", email: "", city: "", adresse: "" };
      this.$bvModal.show("qp_new_supplier");
    },
    saveNewSupplier() {
      const name = (this.newSupplier.name || "").trim();
      if (!name) { this.makeToast("warning", "Supplier name is required.", "Required"); return; }
      this.savingSupplier = true;
      axios.post("providers", this.newSupplier).then(r => {
        const id = r.data && r.data.id;
        if (id) { this.suppliers.push({ id: id, name: name }); this.purchase.supplier_id = id; }
        this.$bvModal.hide("qp_new_supplier");
        this.makeToast("success", "Supplier added and selected.", "Success");
      }).catch(err => {
        const d = err.response && err.response.data;
        this.makeToast("danger", (d && (d.message || (d.errors && Object.values(d.errors).flat().join(" ")))) || "Could not save the supplier.", "Failed");
      }).finally(() => { this.savingSupplier = false; });
    },
    openNewWarehouse() {
      this.newWarehouse = { name: "", mobile: "", city: "" };
      this.$bvModal.show("qp_new_warehouse");
    },
    saveNewWarehouse() {
      const name = (this.newWarehouse.name || "").trim();
      if (!name) { this.makeToast("warning", "Warehouse name is required.", "Required"); return; }
      this.savingWarehouse = true;
      axios.post("warehouses", this.newWarehouse).then(r => {
        const id = r.data && r.data.id;
        if (id) {
          this.warehouses.push({ id: id, name: name });
          // Only auto-select when the order is still empty (don't switch warehouse mid-order).
          if (!this.details.length) { this.purchase.warehouse_id = id; this.Selected_Warehouse(id); }
        }
        this.$bvModal.hide("qp_new_warehouse");
        this.makeToast("success", "Warehouse added" + (this.details.length ? "." : " and selected."), "Success");
      }).catch(err => {
        const d = err.response && err.response.data;
        this.makeToast("danger", (d && (d.message || (d.errors && Object.values(d.errors).flat().join(" ")))) || "Could not save the warehouse.", "Failed");
      }).finally(() => { this.savingWarehouse = false; });
    },

    //---------------------- get_units ------------------------------\\
    get_units(value) {
      axios
        .get("get_units?id=" + value)
        .then(({ data }) => (this.units = data));
    },

    //------ Show Modal Update Detail Product
    Modal_Updat_Detail(detail) {
      NProgress.start();
      NProgress.set(0.1);
      // Build a fully-keyed reactive object so both the purchase-line fields AND the
      // product-master fields (filled asynchronously by Load_Product_Master) are reactive.
      this.detail = {
        // ---- purchase line fields ----
        name: detail.name,
        detail_id: detail.detail_id,
        product_id: detail.product_id,
        purchase_unit_id: detail.purchase_unit_id,
        Unit_cost: detail.Unit_cost,
        tax_method: detail.tax_method,
        tax_percent: detail.tax_percent,
        fix_cost: detail.fix_cost,
        fix_stock: detail.fix_stock,
        stock: detail.stock,
        discount_Method: detail.discount_Method,
        discount: detail.discount,
        quantity: detail.quantity,
        is_imei: detail.is_imei,
        imei_number: detail.imei_number,
        // ---- product master fields (populated by Load_Product_Master) ----
        code: "",
        Type_barcode: "",
        category_id: "",
        brand_id: "",
        price: "",
        cost: "",
        TaxNet: "",
        note: "",
        unit_id: "",
        unit_sale_id: "",
        unit_purchase_id: "",
        stock_alert: "",
        not_selling: false,
        type: "",
      };
      this.get_units(detail.product_id);
      this.Load_Product_Master(detail.product_id);

      setTimeout(() => {
        NProgress.done();
        this.$bvModal.show("form_Update_Detail");
      }, 1000);
    },

    //------ Load the product master data (values + category/brand/unit lists) into the popup
    Load_Product_Master(product_id) {
      axios
        .get("products/" + product_id + "/edit")
        .then(response => {
          const p = response.data.product;
          this.categories = response.data.categories || [];
          this.brands = response.data.brands || [];
          this.product_base_units = response.data.units || [];
          this.product_sub_units = response.data.units_sub || [];

          this.detail.name = p.name;
          this.detail.code = p.code;
          this.detail.Type_barcode = p.Type_barcode;
          this.detail.category_id = p.category_id;
          this.detail.brand_id = p.brand_id;
          this.detail.price = p.price;
          this.detail.cost = p.cost;
          this.detail.TaxNet = p.TaxNet;
          this.detail.tax_method = p.tax_method;
          this.detail.note = p.note;
          this.detail.unit_id = p.unit_id;
          this.detail.unit_sale_id = p.unit_sale_id;
          this.detail.unit_purchase_id = p.unit_purchase_id;
          this.detail.stock_alert = p.stock_alert;
          this.detail.is_imei = p.is_imei;
          this.detail.not_selling = p.not_selling;
          this.detail.type = p.type;
        })
        .catch(() => {
          this.makeToast(
            "danger",
            this.$t("InvalidData") || "Could not load product details",
            this.$t("Failed") || "Failed"
          );
        });
    },

     //------ Submit Update Detail Product

    //------ Recalculate ONE line after inline Discount/Tax edits in the table row.
    // Same math as Update_Detail (the modal), applied directly to the edited detail so the
    // Subtotal + Grand Total update live without opening the edit popup.
    recalcLine(detail) {
      const unitCost = parseFloat(detail.Unit_cost) || 0;
      const qty      = parseFloat(detail.quantity) || 1;
      const taxPct   = parseFloat(detail.tax_percent) || 0;
      const input    = parseFloat(detail.discount_input) || 0;

      // Translate the UI discount mode into the server-compatible pair the backend
      // understands (discount_Method "1" = %, "2" = fixed PER PIECE). "Whole line" is a
      // UI convenience: the total is spread across the pieces (÷ qty) and stored per-piece,
      // so save / edit / reports keep working with the existing two methods.
      if (detail.discount_mode === "percent" || detail.discount_mode === "percent_line") {
        // %/pc and %/line are identical (a % of each piece = the same % of the line).
        detail.discount_Method = "1";
        detail.discount = input;
      } else if (detail.discount_mode === "whole_line") {
        detail.discount_Method = "2";
        detail.discount = qty > 0 ? (input / qty) : input;
      } else { // "per_piece" (default)
        detail.discount_Method = "2";
        detail.discount = input;
      }

      const disc = parseFloat(detail.discount) || 0;

      // Discount: method "2" = fixed amount, else percentage of unit cost.
      detail.DiscountNet = (detail.discount_Method == "2")
        ? disc
        : parseFloat((unitCost * disc) / 100);

      if (detail.tax_method == "1") {
        // Exclusive: tax added on top of (cost − discount).
        detail.Net_cost = parseFloat(unitCost - detail.DiscountNet);
        detail.taxe     = parseFloat((taxPct * (unitCost - detail.DiscountNet)) / 100);
      } else {
        // Inclusive: tax already inside the cost.
        detail.taxe     = parseFloat((unitCost - detail.DiscountNet) * (taxPct / 100));
        detail.Net_cost = parseFloat(unitCost - detail.taxe - detail.DiscountNet);
      }

      this.Calcul_Total();     // re-derives this line's subtotal + the grand total
      this.$forceUpdate();
    },

    Update_Detail() {
      NProgress.start();
      NProgress.set(0.1);
      this.Submit_Processing_detail = true;
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === this.detail.detail_id) {

          // this.convert_unit();
           for(var k=0; k<this.units.length; k++){
              if (this.units[k].id == this.detail.purchase_unit_id) {
                if(this.units[k].operator == '/'){
                  this.details[i].stock       = this.detail.fix_stock  * this.units[k].operator_value;
                  this.details[i].unitPurchase    = this.units[k].ShortName;

                }else{
                  this.details[i].stock       = this.detail.fix_stock  / this.units[k].operator_value;
                  this.details[i].unitPurchase    = this.units[k].ShortName;
                }
              }
            }
                      
          this.details[i].Unit_cost = this.detail.Unit_cost;
          this.details[i].tax_percent = this.detail.tax_percent;
          this.details[i].tax_method = this.detail.tax_method;
          this.details[i].discount_Method = this.detail.discount_Method;
          this.details[i].discount = this.detail.discount;
          this.details[i].purchase_unit_id = this.detail.purchase_unit_id;
          this.details[i].imei_number = this.detail.imei_number;

          if (this.details[i].discount_Method == "2") {
            //Fixed
            this.details[i].DiscountNet = this.details[i].discount;
          } else {
            //Percentage %
            this.details[i].DiscountNet = parseFloat(
              (this.details[i].Unit_cost * this.details[i].discount) / 100
            );
          }

          if (this.details[i].tax_method == "1") {
            //Exclusive
            this.details[i].Net_cost = parseFloat(
              this.details[i].Unit_cost - this.details[i].DiscountNet
            );

            this.details[i].taxe = parseFloat(
              (this.details[i].tax_percent *
                (this.details[i].Unit_cost - this.details[i].DiscountNet)) /
                100
            );
          } else {
            //Inclusive
            this.details[i].taxe = parseFloat(
              (this.details[i].Unit_cost - this.details[i].DiscountNet) *
                (this.details[i].tax_percent / 100)
            );

            this.details[i].Net_cost = parseFloat(
              this.details[i].Unit_cost -
                this.details[i].taxe -
                this.details[i].DiscountNet
            );
          }

          this.$forceUpdate();
        }
      }
      this.Calcul_Total();

      setTimeout(() => {
        NProgress.done();
        this.Submit_Processing_detail = false;
        this.$bvModal.hide("form_Update_Detail");
      }, 1000);
    },



    handleFocus() {
      this.focused = true
    },

    handleBlur() {
      this.focused = false
    },

    // ---- Product-search keyboard nav: ↑/↓ highlight, Enter select ----
    onSearchKeyup(e) {
      // Don't let the nav keys trigger the (debounced) search — it would reset the highlight.
      const k = e.key;
      if (k === "ArrowDown" || k === "ArrowUp" || k === "Enter" || k === "Escape") return;
      this.search(this.search_input);
    },
    moveHl(dir) {
      if (!this.product_filter.length) return;
      const n = this.product_filter.length;
      this.hlIndex = ((this.hlIndex + dir) % n + n) % n;
      // Keep the highlighted row visible as you arrow up/down.
      this.$nextTick(() => {
        const el = this.$refs.resultItems && this.$refs.resultItems[this.hlIndex];
        if (el && el.scrollIntoView) el.scrollIntoView({ block: "nearest" });
      });
    },
    selectHl() {
      if (this.product_filter.length) {
        this.SearchProduct(this.product_filter[this.hlIndex] || this.product_filter[0]);
      }
    },
    // Focus (and select) an order-item field by its dynamic ref name.
    focusField(refName) {
      this.$nextTick(() => {
        let el = this.$refs[refName];
        if (Array.isArray(el)) el = el[0];
        if (el && el.focus) { el.focus(); if (el.select) el.select(); }
      });
    },
    // After the last field (Tax), jump back to the product search for the next item.
    backToSearch() {
      const el = this.$refs.product_autocomplete;
      if (el && el.focus) el.focus();
    },

    // Search Products
    search(){

      if (this.timer) {
            clearTimeout(this.timer);
            this.timer = null;
      }

      // Search on a SINGLE letter, snappy debounce + null-safe filters — same as Quick Sale.
      if (this.search_input.length < 1) {

        return this.product_filter= [];
      }
      if (this.purchase.warehouse_id != "" &&  this.purchase.warehouse_id != null) {
        this.timer = setTimeout(() => {
          const term = (this.search_input || "").trim();
          // Auto-add ONLY for a real barcode scan (pure digits, exact match).
          if (isBarcodeTerm(term)) {
            const exact = this.products.filter(p => p.code === term || p.barcode === term);
            if (exact.length === 1) { this.SearchProduct(exact[0]); return; }
          }
          // Smart, order-independent, typo-tolerant search.
          this.product_filter = smartSearch(this.products, this.search_input, 60);
          this.hlIndex = 0;   // reset keyboard highlight to the first result
          if (this.product_filter.length <= 0) {
            this.makeToast("warning", "Product Not Found", "Warning");
          }
        }, 250);
      } else {
        this.makeToast(
          "warning",
          this.$t("SelectWarehouse"),
          this.$t("Warning")
        );
      }


    },
   

    // get Result Value Search Products

    getResultValue(result) {
      return result.code + " " + "(" + result.name + ")";
    },

    // Submit Search Products

    SearchProduct(result) {
      this.product = {};
      if (
        this.details.length > 0 &&
        this.details.some(detail => detail.code === result.code)
      ) {
        this.makeToast("warning", this.$t("AlreadyAdd"), this.$t("Warning"));
        
      } else {
        this.product.code = result.code;
        this.product.quantity = 1;
        this.product.stock = result.qte_purchase;
        this.product.fix_stock = result.qte;
        this.product.product_variant_id = result.product_variant_id;
        this.Get_Product_Details(result.id, result.product_variant_id, result);
      }

      this.search_input= '';
      this.$refs.product_autocomplete.value = "";
      this.product_filter = [];
    },

    //---------------------- Event Select Warehouse ------------------------------\\
    Selected_Warehouse(value) {
      this.search_input= '';
      this.product_filter = [];
      this.Get_Products_By_Warehouse(value);
    },

    //------------------------------------ Get Products By Warehouse -------------------------\\

    Get_Products_By_Warehouse(id) {
      // Start the progress bar.
        NProgress.start();
        NProgress.set(0.1);
      axios
        .get("get_Products_by_warehouse/" + id + "?stock=" + 0 + "&product_service=" + 0)
         .then(response => {
            this.products = response.data;
             NProgress.done();
            offlineDb.put("refdata", { key: "purchase_products_" + id, data: response.data }); // cache for offline
            this.$nextTick(this.maybeAutoScan);
            })
          .catch(() => {
            NProgress.done();
            // Offline / server down: load this warehouse's cached product list for search.
            offlineDb.get("refdata", "purchase_products_" + id).then(r => {
              if (r && r.data) this.products = r.data;
            }).catch(() => {});
          });
    },

    //----------------------------------------- Add product -------------------------\\
    add_product() {
      if (this.details.length > 0) {
        this.Last_Detail_id();
      } else if (this.details.length === 0) {
        this.product.detail_id = 1;
      }

      this.details.push(this.product);

      if(this.product.is_imei){
        this.Modal_Updat_Detail(this.product);
      } else {
        // Move focus to the just-added row's Qty so the user can keep typing (Enter advances).
        this.focusField('qty_' + this.product.detail_id);
      }
    },

    //-----------------------------------Verified QTY ------------------------------\\
    Verified_Qty(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          if (isNaN(detail.quantity)) {
            this.details[i].quantity = 1;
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
          this.formatNumber(this.details[i].quantity++, 2);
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
            this.formatNumber(this.details[i].quantity--, 2);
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
          this.details[i].quantity * this.details[i].Net_cost + tax
        );
        this.total = parseFloat(this.total + this.details[i].subtotal);
      }

      const total_without_discount = parseFloat(
        this.total - this.purchase.discount
      );
      this.purchase.TaxNet = parseFloat(
        (total_without_discount * this.purchase.tax_rate) / 100
      );
      this.GrandTotal = parseFloat(
        total_without_discount + this.purchase.TaxNet + this.purchase.shipping
      );

      var grand_total =  this.GrandTotal.toFixed(2);
      this.GrandTotal = parseFloat(grand_total);

      // Keep "Amount Paid" tracking the total for cash/online (user can still override);
      // credit always stays 0 (whole amount is the supplier payable).
      if (this.payment.method !== 'credit') {
        this.payment.amount = this.GrandTotal;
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

    //---------- keyup OrderTax
    keyup_OrderTax() {
      if (isNaN(this.purchase.tax_rate)) {
        this.purchase.tax_rate = 0;
      } else if(this.purchase.tax_rate == ''){
         this.purchase.tax_rate = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Discount

    keyup_Discount() {
      if (isNaN(this.purchase.discount)) {
        this.purchase.discount = 0;
      } else if(this.purchase.discount == ''){
         this.purchase.discount = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Shipping

    keyup_Shipping() {
      if (isNaN(this.purchase.shipping)) {
        this.purchase.shipping = 0;
      } else if(this.purchase.shipping == ''){
         this.purchase.shipping = 0;
        this.Calcul_Total();
      }else {
        this.Calcul_Total();
      }
    },

    //-----------------------------------Verified Form Validation ------------------------------\\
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
            this.details[i].quantity == "" ||
            this.details[i].quantity === 0
          ) {
            count += 1;
          }
        }

        if (count > 0) {
          this.makeToast("warning", this.$t("AddQuantity"), this.$t("Warning"));
          return false;
        } else {
          return true;
        }
      }
    },

    //--------------------------------- Create Purchase -------------------------\\
    Create_Purchase() {
      if (this.verifiedForm()) {
        // Build the SAME payload for both paths so an offline purchase syncs identically.
        const payload = {
          date: this.purchase.date,
          supplier_id: this.purchase.supplier_id,
          warehouse_id: this.purchase.warehouse_id,
          statut: this.purchase.statut,
          notes: this.purchase.notes,
          tax_rate: this.purchase.tax_rate ? this.purchase.tax_rate : 0,
          TaxNet: this.purchase.TaxNet ? this.purchase.TaxNet : 0,
          discount: this.purchase.discount ? this.purchase.discount : 0,
          shipping: this.purchase.shipping ? this.purchase.shipping : 0,
          GrandTotal: this.GrandTotal,
          details: this.details,
        };

        // OFFLINE: save on the device (stock rises locally); uploads automatically later.
        if (!this.isOnline) {
          if (!this.offlineEnabled) {
            this.makeToast("danger", "Offline mode is disabled for your company. Reconnect to the internet to create the purchase.", "Offline disabled");
            return;
          }
          saveOfflinePurchase(payload).then((r) => {
            if (r && r.blocked) {
              this.makeToast("danger", "Offline limit reached (90 days). Reconnect and sync before buying more.", "Offline limit");
              return;
            }
            this.makeToast("success", "Saved offline — " + (r && r.ref) + ". Stock updated locally; uploads when online.", "Saved offline");
            this.clearDraft();
            this.$router.push({ name: "index_purchases" });
          }).catch(() => {
            this.makeToast("danger", "Could not save the purchase on this device.", "Failed");
          });
          return;
        }

        // ONLINE: unchanged behaviour.
        this.SubmitProcessing = true;
        // Start the progress bar.
        NProgress.start();
        NProgress.set(0.1);
        axios
          .post("purchases", payload)
          .then(response => {
            // Complete the animation of theprogress bar.
            NProgress.done();
            this.clearDraft();

            const newId = response.data && response.data.id;
            const amt = parseFloat(this.payment.amount) || 0;
            // Record an at-purchase payment (cash/online) against the new purchase,
            // reusing the proven payment endpoint (handles accounts + sync). Credit = skip.
            if (newId && this.payment.method !== 'credit' && amt > 0) {
              axios.post("payment_purchase", {
                purchase_id: newId,
                montant: amt,
                Reglement: this.payment.method === 'online' ? 'transfer' : 'cash',
                date: this.purchase.date,
                change: 0,
                account_id: null,
                notes: null,
              }).catch(() => {
                this.makeToast("warning", "Purchase saved, but the payment could not be recorded. Add it from the purchases list.", "Payment");
              }).finally(() => {
                this.SubmitProcessing = false;
                this.$router.push({ name: "index_purchases" });
              });
            } else {
              this.SubmitProcessing = false;
              this.$router.push({ name: "index_purchases" });
            }

            this.makeToast(
              "success",
              this.$t("Create.TitlePurchase"),
              this.$t("Success")
            );
          })
          .catch(error => {
            // Complete the animation of theprogress bar.
            NProgress.done();
            this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
            this.SubmitProcessing = false;
          });
      }
    },

    //-------------------------------- Get Last Detail Id -------------------------\\
    Last_Detail_id() {
      this.product.detail_id = 0;
      var len = this.details.length;
      this.product.detail_id = this.details[len - 1].detail_id + 1;
    },

    //---------------------------------Get Product Details ------------------------\\

    Get_Product_Details(product_id, variant_id, result) {
      const key = "ppd_" + product_id + "_" + variant_id;

      // OFFLINE: build the line straight from the cached search result. The warehouse product
      // list now mirrors show_product_data's cost/tax/unit fields, so ANY product in the list
      // can be added offline — no server call and no need to have opened it online first.
      if (!this.isOnline) {
        if (result) {
          this.applyProductDetail(result);
          this.add_product();
          this.Calcul_Total();
        }
        return;
      }

      axios.get("/show_product_data/" + product_id +"/"+ variant_id).then(response => {
        this.applyProductDetail(response.data);
        offlineDb.put("refdata", { key: key, data: response.data }); // cache cost/tax/unit for offline
        this.add_product();
        this.Calcul_Total();
      }).catch(() => {
        // Endpoint unreachable → prefer the cached search result (always present for a listed
        // product); fall back to a previously cached per-product detail; else warn.
        if (result) {
          this.applyProductDetail(result);
          this.add_product();
          this.Calcul_Total();
          return;
        }
        offlineDb.get("refdata", key).then(r => {
          if (r && r.data) {
            this.applyProductDetail(r.data);
            this.add_product();
            this.Calcul_Total();
          } else {
            this.makeToast(
              "warning",
              "This product's purchase details aren't cached for offline use yet. Add it once while online.",
              "Offline"
            );
          }
        }).catch(() => {});
      });
    },
    // Apply a show_product_data payload (live OR cached) onto the current purchase line.
    applyProductDetail(d) {
      this.product.discount = 0;
      this.product.DiscountNet = 0;
      this.product.discount_Method = "2";
      // Inline discount UI: default to per-piece; discount_input is what the cashier types.
      this.product.discount_mode = "per_piece";
      this.product.discount_input = 0;
      this.product.product_id = d.id;
      this.product.name = d.name;
      this.product.Net_cost = d.Net_cost;
      this.product.Unit_cost = d.Unit_cost;
      this.product.taxe = d.tax_cost;
      this.product.tax_method = d.tax_method;
      this.product.tax_percent = d.tax_percent;
      this.product.unitPurchase = d.unitPurchase;
      this.product.fix_cost = d.fix_cost;
      this.product.purchase_unit_id = d.purchase_unit_id;
      this.product.is_imei = d.is_imei;
      this.product.imei_number = '';
    },

    //---------------------------------------Get Elements Purchase ------------------------------\\
    GetElements() {
      axios
        .get("purchases/create")
        .then(response => {
          this.applyPurchaseRefData(response.data);
          offlineDb.put("refdata", { key: "purchase_refdata", data: response.data }); // cache for offline
          this.isLoading = false;
        })
        .catch(() => {
          // Offline / server down: rebuild the form from the cached suppliers + warehouses.
          offlineDb.get("refdata", "purchase_refdata").then(r => {
            if (r && r.data) this.applyPurchaseRefData(r.data);
            this.isLoading = false;
          }).catch(() => { this.isLoading = false; });
        });
    },
    applyPurchaseRefData(d) {
      this.suppliers = d.suppliers || [];
      this.warehouses = d.warehouses || [];
      // Restore an in-progress draft (survives reload). If one was restored, keep ITS warehouse;
      // otherwise pre-select the warehouse resolved by the server (Settings default, else first).
      const restored = this.loadDraft();
      if (!restored && d.defaultWarehouse) {
        this.purchase.warehouse_id = d.defaultWarehouse;
        this.Selected_Warehouse(d.defaultWarehouse);
      }
    }
  },

  //-----------------------------  Created function-------------------
  created() {
    this.GetElements();
  },
  mounted() {
    this.startBillPull();
  },
  beforeDestroy() {
    this.stopBillPull();
  }
};
</script>

<style>

  /* Highlighted product-search result (↑/↓ keyboard navigation) */
  .autocomplete-result.ac-active { background: rgba(124,77,255,.12); color: #7c4dff; }

  /* Inline quick-add (+ New) next to the Supplier / Warehouse dropdowns */
  .qp-field { display: flex; align-items: center; gap: 8px; }
  .qp-select { flex: 1 1 auto; min-width: 0; }
  .qp-new { white-space: nowrap; border: 1px dashed #b9a6ff; background: rgba(124,77,255,.08);
    color: #7c4dff; font-weight: 600; font-size: 12px; border-radius: 8px; padding: 7px 10px; cursor: pointer; }
  .qp-new:hover { background: rgba(124,77,255,.16); }
  .qp-new:disabled { opacity: .5; cursor: default; }

  .input-with-icon {
    display: flex;
    align-items: center;
  }

  .scan-icon {
    width: 50px; /* Adjust size as needed */
    height: 50px;
    margin-right: 8px; /* Adjust spacing as needed */
    cursor: pointer;
  }
</style>