<template>
  <div class="main-content">
    <!-- <breadcumb :page="$t('AddQuote')" :folder="$t('ListQuotations')"/> -->
    <breadcumb :page="$t('Create Estimate')" :folder="$t('All Estimates')" />
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>
    <validation-observer ref="create_quote" v-if="!isLoading">
      <b-form @submit.prevent="Submit_Quotation">
        <b-row>
          <b-col lg="12" md="12" sm="12">
            <b-card>
              <b-row>

                <b-modal hide-footer id="open_scan" size="md" title="Barcode Scanner">
                  <qrcode-scanner :qrbox="250" :fps="10" style="width: 100%; height: calc(100vh - 56px);"
                    @result="onScan" />
                </b-modal>

                <!-- date  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="date" :rules="{ required: true }" v-slot="validationContext">
                    <b-form-group :label="$t('date') + ' ' + '*'">
                      <b-form-input :state="getValidationState(validationContext)" aria-describedby="date-feedback"
                        type="date" v-model="quote.date"></b-form-input>
                      <b-form-invalid-feedback id="OrderTax-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>
                <!-- Customer -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Customer" :rules="{ required: true }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Customer') + ' ' + '*'">
                      <v-select :class="{ 'is-invalid': !!errors.length }"
                        :state="errors[0] ? false : (valid ? true : null)" v-model="quote.client_id"
                        @input="onCustomerWholesale" :reduce="label => label.value" :placeholder="$t('Choose_Customer')"
                        :options="clients.map(clients => ({ label: clients.name, value: clients.id }))" />
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                  <!-- Wholesale pricing toggle. Tick = quote every item at its wholesale rate. -->
                  <label class="cs-wholesale" :class="{ 'cs-wholesale-on': quote.wholesale }"
                         title="Tick to quote every item at its wholesale rate; untick to use the normal price">
                    <input type="checkbox" v-model="quote.wholesale" @change="repriceCart" />
                    <span class="cs-wholesale-txt">Sell at Wholesale Rate</span>
                    <span class="cs-wholesale-state">{{ quote.wholesale ? 'ON' : 'OFF' }}</span>
                  </label>
                </b-col>

                <!-- warehouse -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="warehouse" :rules="{ required: true }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('warehouse') + ' ' + '*'">
                      <v-select :class="{ 'is-invalid': !!errors.length }"
                        :state="errors[0] ? false : (valid ? true : null)" :disabled="details.length > 0"
                        @input="Selected_Warehouse" v-model="quote.warehouse_id" :reduce="label => label.value"
                        :placeholder="$t('Choose_Warehouse')"
                        :options="warehouses.map(warehouses => ({ label: warehouses.name, value: warehouses.id }))" />
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Extreme Performance -->

                <!-- Customer Name -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="CustomerName">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Enter Customer Name')">
                      <b-form-input v-model="quote.customer_name" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Customer Name"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>


                <!--Address -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Address">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Enter Address')">
                      <b-form-input v-model="quote.customer_address" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Address"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Customer Phone -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Phone" :rules="{regex: /^[0-9]{11}$/ }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Enter Phone')">
                      <b-form-input v-model="quote.customer_phone" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Phone"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Note -->
                <b-col lg="12" md="12" sm="12" class="mb-3">
                  <b-form-group :label="$t('Note')">
                    <textarea v-model="quote.note" rows="3" class="form-control"
                      :placeholder="$t('Afewwords')"></textarea>
                  </b-form-group>
                </b-col>

                <!-- Extreme Performance -->

                <!-- Product -->
                <b-col md="12" class="mb-5">
                  <h6>{{ $t('ProductName') }}</h6>

                  <div id="autocomplete" class="autocomplete">
                    <div class="input-with-icon">
                      <img src="/assets_setup/scan.png" alt="Scan" class="scan-icon" @click="showModal">
                      <input :placeholder="$t('Scan_Search_Product_by_Code_Name')"
                        @input='e => search_input = e.target.value' @keyup="onSearchKeyup"
                        @keydown="onSearchKeydown" @focus="handleFocus" @blur="handleBlur"
                        ref="product_autocomplete" class="autocomplete-input" />
                    </div>
                    <ul class="autocomplete-result-list" v-show="focused">
                      <li class="autocomplete-result" v-for="(product_fil, index) in product_filter" :key="index"
                        ref="resultItems"
                        :class="{ 'autocomplete-result--active': index === highlightedIndex }"
                        @mousedown="SearchProduct(product_fil)" @mouseenter="highlightedIndex = index">{{
                          getResultValue(product_fil) }}</li>
                    </ul>
                  </div>
                  <!-- AI Bill Scanner: photograph a bill → review matched products → add to the estimate. -->
                  <button v-if="$featureOn('bill_scanner')" type="button" class="btn btn-outline-primary btn-sm mt-2" @click="openBillScanner()">
                    <i class="i-Receipt-4"></i> Scan Bill
                  </button>
                  <bill-scanner ref="billScanner" :products="products" mode="sale"
                    :currency-sym="currentUser.currency" @confirm="onBillScanned" @closed="billScanOpen = false" />
                </b-col>

                <!-- Order products  -->
                <b-col md="12">
                  <h5>{{ $t('order_products') }} *</h5>
                  <div class="table-responsive">
                    <table class="table table-hover table-sm qs-estimate-table">
                      <thead class="bg-gray-300">
                        <tr>
                          <th scope="col">#</th>
                          <th scope="col">{{ $t('ProductName') }}</th>
                          <th scope="col">{{ $t('UnitPrice') }}</th>
                          <th scope="col">{{ $t('CurrentStock') }}</th>
                          <th scope="col">{{ $t('Qty') }}</th>
                          <th scope="col">{{ $t('Amount') }}</th>
                          <th scope="col">
                            <span style="display:inline-block;width:96px">{{ $t('Discount') }}</span>
                            <span style="display:inline-block;margin-left:10px">{{ $t('Flat Discount') }}</span>
                          </th>
                          <th scope="col">{{ $t('Tax') }}</th>
                          <th scope="col">{{ $t('Line_Total') }}</th>
                          <th scope="col" class="text-center">
                            <i class="fa fa-trash"></i>
                          </th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-if="details.length <= 0">
                          <td colspan="10">{{ $t('NodataAvailable') }}</td>
                        </tr>
                        <tr v-for="(detail, index) in details" :key="detail.detail_id">
                          <td>{{ index + 1 }}</td>
                          <td>
                            <span>{{ detail.code }}</span>
                            <br>
                            <span class="badge badge-success">{{ detail.name }}</span>
                          </td>
                          <td>{{ currentUser.currency }} {{ formatNumber(detail.Unit_price, 3) }}
                            <span v-if="detail.is_wholesale" class="badge badge-info" title="Wholesale price">W</span>
                          </td>
                          <td>
                            <span class="badge badge-warning" v-if="detail.product_type == 'is_service'">----</span>
                            <span class="badge badge-warning" v-else>{{ detail.stock }} {{ detail.unitSale }}</span>
                          </td>
                          <td>
                            <div class="quantity">
                              <b-input-group>
                                <b-input-group-prepend>
                                  <span class="btn btn-primary btn-sm"
                                    @click="decrement(detail, detail.detail_id)">-</span>
                                </b-input-group-prepend>
                                <input class="form-control" @keyup="Verified_Qty(detail, detail.detail_id)" :min="0.00"
                                  :max="detail.stock" v-model.number="detail.quantity"
                                  :data-detail-id="detail.detail_id" data-order="1"
                                  @keydown.enter.prevent="onRowFieldEnter">
                                <b-input-group-append>
                                  <span class="btn btn-primary btn-sm"
                                    @click="increment(detail, detail.detail_id)">+</span>
                                </b-input-group-append>
                              </b-input-group>
                            </div>
                          </td>
                          <!-- Inline-editable Amount = unit price (× qty shown below) -->
                          <td>
                            <div class="d-flex align-items-center" style="gap:4px">
                              <span>{{ currentUser.currency }}</span>
                              <input type="number" min="0" step="any" class="form-control form-control-sm" style="width:100px"
                                v-model.number="detail.Unit_price" @input="recalcLine(detail)"
                                :data-detail-id="detail.detail_id" data-order="2"
                                @keydown.enter.prevent="onRowFieldEnter">
                            </div>
                            <small class="text-muted">× {{ detail.quantity }} = {{ currentUser.currency }} {{ formatNumber(detail.Unit_price * detail.quantity, 2) }}</small>
                          </td>
                          <!-- Inline-editable Discount: percentage field + SEPARATE Flat Discount field -->
                          <td>
                            <div class="d-flex align-items-start" style="gap:10px">
                              <div style="display:flex; flex-direction:column; width:96px">
                                <div class="input-group input-group-sm">
                                  <input type="number" min="0" step="any" class="form-control"
                                    v-model.number="detail.discount_input" @input="recalcLine(detail)"
                                    :data-detail-id="detail.detail_id" data-order="3"
                                    @keydown.enter.prevent="onRowFieldEnter">
                                  <div class="input-group-append"><span class="input-group-text">%</span></div>
                                </div>
                                <small class="text-muted" style="font-size:10px; line-height:1.1; margin-top:3px; text-align:center">= {{ currentUser.currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }} total</small>
                              </div>
                              <div style="display:flex; flex-direction:column; width:110px">
                                <div class="input-group input-group-sm">
                                  <input type="number" min="0" step="any" class="form-control"
                                    v-model.number="detail.discount_flat_input" @input="recalcLine(detail)"
                                    :data-detail-id="detail.detail_id" data-order="4"
                                    @keydown.enter.prevent="onRowFieldEnter">
                                  <div class="input-group-append"><span class="input-group-text">{{ currentUser.currency }}</span></div>
                                </div>
                                <small class="text-muted" style="font-size:10px; line-height:1.1; margin-top:3px; text-align:center">per product</small>
                              </div>
                            </div>
                          </td>
                          <!-- Inline-editable Tax (% + exclusive/inclusive toggle) -->
                          <td>
                            <div class="d-flex align-items-center" style="gap:4px">
                              <input type="number" min="0" step="any" class="form-control form-control-sm" style="width:70px"
                                v-model.number="detail.tax_percent" @input="recalcLine(detail)"
                                :data-detail-id="detail.detail_id" data-order="5"
                                @keydown.enter.prevent="onRowFieldEnter">
                              <span>%</span>
                              <select class="form-control form-control-sm" style="width:74px"
                                v-model="detail.tax_method" @change="recalcLine(detail)"
                                :data-detail-id="detail.detail_id" data-order="6"
                                @keydown.enter.prevent="onRowFieldEnter">
                                <option value="1">Excl</option>
                                <option value="2">Incl</option>
                              </select>
                            </div>
                            <small class="text-muted">= {{ currentUser.currency }} {{ formatNumber(detail.taxe * detail.quantity, 2) }}</small>
                          </td>
                          <td>{{ currentUser.currency }} {{ detail.subtotal.toFixed(2) }}</td>
                          <td>
                            <i @click="delete_Product_Detail(detail.detail_id)"
                              class="i-Close-Window text-25 text-danger cursor-pointer"></i>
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
                        <td class="bold">{{ $t('OrderTax') }}</td>
                        <td>
                          <span>{{ currentUser.currency }} {{ quote.TaxNet.toFixed(2) }} ({{
                            formatNumber(quote.tax_rate, 2) }}
                            %)</span>
                        </td>
                      </tr>
                      <tr>
                        <td class="bold">{{ $t('Discount') }}</td>
                        <td>{{ currentUser.currency }} {{ quote.discount.toFixed(2) }}</td>
                      </tr>
                      <tr>
                        <td class="bold">{{ $t('Shipping') }}</td>
                        <td>{{ currentUser.currency }} {{ quote.shipping.toFixed(2) }}</td>
                      </tr>
                      <tr>
                        <td class="bold">Carriage Fee</td>
                        <td>{{ currentUser.currency }} {{ (parseFloat(quote.carriage_fee) || 0).toFixed(2) }}</td>
                      </tr>
                      <tr>
                        <td>
                          <span class="font-weight-bold">{{ $t('Total') }}</span>
                        </td>
                        <td>
                          <span class="font-weight-bold">{{ currentUser.currency }} {{ GrandTotal.toFixed(2) }}</span>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>

                <!-- Extreme Performance-->

                <b-col md="12" class="mt-3">
                  <b-form-group :label="$t('Rupees In Words')">
                    <textarea v-model="quote.notes" rows="4" class="form-control"
                      :placeholder="$t('Afewwords')"></textarea>
                  </b-form-group>
                </b-col>

                <!-- Extreme Performance-->

                <!-- Order Tax  -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_quotation')">
                  <validation-provider name="Order Tax" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('OrderTax')">
                      <b-input-group append="%">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="OrderTax-feedback" label="Order Tax" v-model.number="quote.tax_rate"
                          @keyup="keyup_OrderTax()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="OrderTax-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Discount (%) -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_quotation')">
                  <validation-provider name="Discount" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('Discount')">
                      <b-input-group append="%">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="Discount-feedback" label="Discount" v-model.number="quote.discount_percent"
                          @keyup="keyup_Discount()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="Discount-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Flat Discount (fixed amount) -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_quotation')">
                  <validation-provider name="Flat Discount" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('Flat Discount')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="FlatDiscount-feedback" label="Flat Discount" v-model.number="quote.discount_flat"
                          @keyup="keyup_Discount()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="FlatDiscount-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                

                <!-- Shipping  -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_quotation')">
                  <validation-provider name="Shipping" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('Shipping')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="Shipping-feedback" label="Shipping" v-model.number="quote.shipping"
                          @keyup="keyup_Shipping()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="Shipping-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Status  -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Status" :rules="{ required: true }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Order Status') + ' ' + '*'">
                      <v-select :class="{ 'is-invalid': !!errors.length }"
                        :state="errors[0] ? false : (valid ? true : null)" v-model="quote.statut"
                        :reduce="label => label.value" :placeholder="$t('Choose_Status')" :options="[
                          { label: 'Sent', value: 'sent' },
                          { label: 'Pending', value: 'pending' }
                        ]"></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Carriage Fee -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_quotation')">
                  <validation-provider name="Carriage Fee" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group label="Carriage Fee">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="CarriageFee-feedback" label="Carriage Fee" v-model.number="quote.carriage_fee"
                          @keyup="keyup_Carriage()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="CarriageFee-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- <b-col md="12">
                  <b-form-group :label="$t('Note')">
                    <textarea
                      v-model="quote.notes"
                      rows="4"
                      class="form-control"
                      :placeholder="$t('Afewwords')"
                    ></textarea>
                  </b-form-group>
                </b-col> -->
                <b-col md="12">
                  <b-form-group>
                    <b-button variant="primary" @click="Submit_Quotation" :disabled="SubmitProcessing"><i
                        class="i-Yes me-2 font-weight-bold"></i> {{ $t('submit') }}</b-button>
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

    <!-- Modal Update Detail Product -->
    <validation-observer ref="Update_Detail_quote">
      <b-modal hide-footer size="lg" id="form_Update_Detail" :title="detail.name">
        <b-form @submit.prevent="submit_Update_Detail">
          <b-row>
            <!-- Unit Price -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Product Price" :rules="{ required: true, regex: /^\d*\.?\d*$/ }"
                v-slot="validationContext">
                <b-form-group :label="$t('ProductPrice') + ' ' + '*'" id="Price-input">
                  <b-form-input label="Product Price" v-model="detail.Unit_price"
                    :state="getValidationState(validationContext)" aria-describedby="Price-feedback"></b-form-input>
                  <b-form-invalid-feedback id="Price-feedback">{{ validationContext.errors[0]
                  }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Tax Method -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Tax Method" :rules="{ required: true }">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('TaxMethod') + ' ' + '*'">
                  <v-select :class="{ 'is-invalid': !!errors.length }"
                    :state="errors[0] ? false : (valid ? true : null)" v-model="detail.tax_method"
                    :reduce="label => label.value" :placeholder="$t('Choose_Method')" :options="[
                      { label: 'Exclusive', value: '1' },
                      { label: 'Inclusive', value: '2' }
                    ]"></v-select>
                  <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Tax Rate -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Order Tax" :rules="{ required: true, regex: /^\d*\.?\d*$/ }"
                v-slot="validationContext">
                <b-form-group :label="$t('OrderTax') + ' ' + '*'">
                  <b-input-group append="%">
                    <b-form-input label="Order Tax" v-model="detail.tax_percent"
                      :state="getValidationState(validationContext)"
                      aria-describedby="OrderTax-feedback"></b-form-input>
                  </b-input-group>
                  <b-form-invalid-feedback id="OrderTax-feedback">{{ validationContext.errors[0]
                  }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Discount Method -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Discount Method" :rules="{ required: true }">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('Discount_Method') + ' ' + '*'">
                  <v-select v-model="detail.discount_Method" :reduce="label => label.value"
                    :placeholder="$t('Choose_Method')" :class="{ 'is-invalid': !!errors.length }"
                    :state="errors[0] ? false : (valid ? true : null)" :options="[
                      { label: 'Percent %', value: '1' },
                      { label: 'Fixed', value: '2' }
                    ]"></v-select>
                  <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Discount Rate -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Discount Rate" :rules="{ required: true, regex: /^\d*\.?\d*$/ }"
                v-slot="validationContext">
                <b-form-group :label="$t('Discount') + ' ' + '*'">
                  <b-form-input label="Discount" v-model="detail.discount"
                    :state="getValidationState(validationContext)" aria-describedby="Discount-feedback"></b-form-input>
                  <b-form-invalid-feedback id="Discount-feedback">{{ validationContext.errors[0]
                  }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Unit Sale -->
            <b-col lg="6" md="6" sm="12" v-if="detail.product_type != 'is_service'">
              <validation-provider name="Unit Sale" :rules="{ required: true }">
                <b-form-group slot-scope="{ valid, errors }" :label="$t('UnitSale') + ' ' + '*'">
                  <v-select :class="{ 'is-invalid': !!errors.length }"
                    :state="errors[0] ? false : (valid ? true : null)" v-model="detail.sale_unit_id"
                    :placeholder="$t('Choose_Unit_Sale')" :reduce="label => label.value"
                    :options="units.map(units => ({ label: units.name, value: units.id }))" />
                  <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
            </b-col>

            <!-- Imei or serial numbers -->
            <b-col lg="12" md="12" sm="12" v-show="detail.is_imei">
              <b-form-group :label="$t('Add_product_IMEI_Serial_number')">
                <b-form-input label="Add_product_IMEI_Serial_number" v-model="detail.imei_number"
                  :placeholder="$t('Add_product_IMEI_Serial_number')"></b-form-input>
              </b-form-group>
            </b-col>

            <!-- Extreme Performance -->



            <b-col lg="12" md="12" sm="12">
              <b-form-group :label="$t('Description OF Estimate')" id="Description-input">
                <b-form-textarea v-model="detail.description_of_estimate" rows="4" class="form-control"
                  aria-describedby="Description-feedback" :placeholder="$t('Afewwords')">
                </b-form-textarea>
              </b-form-group>
            </b-col>



            <!-- Extreme Performance -->


            <b-col md="12">
              <b-form-group>
                <b-button variant="primary" type="submit" :disabled="Submit_Processing_detail"><i
                    class="i-Yes me-2 font-weight-bold"></i> {{ $t('submit') }}</b-button>
                <div v-once class="typo__p" v-if="Submit_Processing_detail">
                  <div class="spinner sm spinner-primary mt-3"></div>
                </div>
              </b-form-group>
            </b-col>
          </b-row>
        </b-form>
      </b-modal>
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
import { smartSearch, isBarcodeTerm } from "../../../../utils/smartSearch";

export default {
  components: { BillScanner },
  metaInfo: {
    title: "Create Quotation"
  },
  data() {
    return {
      focused: false,
      highlightedIndex: -1,
      timer: null,
      billScanOpen: false,   // a Bill Scanner review modal is open (manual or pushed from the phone)
      search_input: '',
      description_of_estimate: '',    // Extreme Performance
      product_filter: [],
      isLoading: true,
      SubmitProcessing: false,
      Submit_Processing_detail: false,
      warehouses: [],
      units: [],
      clients: [],
      products: [],
      details: [],
      detail: {},
      quotations: [],
      quotation_with_stock: '',
      quote: {
        id: "",
        statut: "pending",
        notes: "",
        // Extreme Performance
        customer_name: "",
        customer_address: "",
        customer_phone: "",
        note: "",
        reg_no: "",
        make_model: "",
        chasis_vin: "",
        color: "",
        kilometer: "",
        engine_no: "",
        // Extreme Performance
        date: new Date().toISOString().slice(0, 10),
        client_id: "",
        warehouse_id: "",
        tax_rate: 0,
        TaxNet: 0,
        shipping: 0,
        carriage_fee: 0,
        discount: 0,
        discount_percent: 0,
        discount_flat: 0,
        wholesale: false
      },
      total: 0,
      GrandTotal: 0,
      product: {
        id: "",
        code: "",
        product_type: "",
        stock: "",
        quantity: 1,
        discount: "",
        DiscountNet: "",
        discount_Method: "",
        sale_unit_id: "",
        fix_stock: "",
        fix_price: "",
        name: "",
        unitSale: "",
        Net_price: "",
        Total_price: "",
        Unit_price: "",
        is_wholesale: 0,
        subtotal: "",
        product_id: "",
        detail_id: "",
        taxe: "",
        tax_percent: "",
        tax_method: "",
        product_variant_id: "",
        is_imei: "",
        imei_number: "",
        description_of_estimate: "",
      },
      symbol: ""
    };
  },
  computed: {
    ...mapGetters(["currentUserPermissions", "currentUser"])
  },

  // Auto-save the in-progress estimate so a page refresh doesn't wipe the
  // added products / header fields.
  watch: {
    details: { handler() { this.saveDraft(); }, deep: true },
    quote: { handler() { this.saveDraft(); }, deep: true }
  },

  methods: {

    // ---- Draft persistence (survives page refresh) ----
    draftKey() {
      const uid = (this.currentUser && this.currentUser.id) ? this.currentUser.id : 'x';
      return 'quotation_create_draft_' + uid;
    },

    saveDraft() {
      try {
        localStorage.setItem(
          this.draftKey(),
          JSON.stringify({ details: this.details, quote: this.quote })
        );
      } catch (e) { /* storage full / disabled — ignore */ }
    },

    restoreDraft() {
      try {
        if (!this._draftRaw) return;
        const draft = JSON.parse(this._draftRaw);
        if (draft.details && draft.details.length) {
          this.details = draft.details;
        }
        if (draft.quote) {
          Object.assign(this.quote, draft.quote);
        }
        // Reload the chosen warehouse's product list so further searching still works.
        if (this.quote.warehouse_id) {
          this.Get_Products_By_Warehouse(this.quote.warehouse_id);
        }
        this.Calcul_Total();
      } catch (e) { /* corrupt draft — ignore */ }
    },

    clearDraft() {
      try { localStorage.removeItem(this.draftKey()); } catch (e) { /* ignore */ }
    },

    handleFocus() {
      this.focused = true
    },

    handleBlur() {
      this.focused = false
    },

    // Keyboard navigation of the product search dropdown (↑/↓ to move, Enter to add, Esc to close).
    // Runs the search on keyup, but IGNORES navigation keys so arrow/Enter/Esc don't re-filter and
    // reset the highlighted row (that's what broke arrow-key navigation here).
    onSearchKeyup(e) {
      if (e && (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === 'Escape')) return;
      this.search(this.search_input);
    },
    onSearchKeydown(e) {
      if (!this.product_filter.length) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        this.highlightedIndex = (this.highlightedIndex + 1) % this.product_filter.length;
        this.scrollHighlightedIntoView();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        this.highlightedIndex =
          (this.highlightedIndex - 1 + this.product_filter.length) % this.product_filter.length;
        this.scrollHighlightedIntoView();
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (this.highlightedIndex >= 0 && this.highlightedIndex < this.product_filter.length) {
          this.SearchProduct(this.product_filter[this.highlightedIndex]);
        }
      } else if (e.key === 'Escape') {
        this.product_filter = [];
        this.highlightedIndex = -1;
      }
    },

    // Enter inside a row field advances to the next field (Qty → Amount → Discount →
    // Flat Discount → Tax % → Excl/Incl). After the last field, focus jumps back to the
    // product search box so the next item can be typed without touching the mouse.
    onRowFieldEnter(e) {
      const el = e.target;
      const detailId = el.getAttribute('data-detail-id');
      const order = parseInt(el.getAttribute('data-order'), 10);
      const next = this.$el.querySelector(
        '[data-detail-id="' + detailId + '"][data-order="' + (order + 1) + '"]'
      );
      if (next) {
        next.focus();
        if (typeof next.select === 'function') next.select();
      } else {
        const search = this.$refs.product_autocomplete;
        if (search) search.focus();
      }
    },

    // After a product is added, drop the cursor into that row's Qty field so the
    // Enter-to-advance flow can start immediately.
    focusNewRowQty() {
      this.$nextTick(() => {
        // New rows are prepended, so the just-added product is at the top.
        const last = this.details[0];
        if (!last) return;
        const qty = this.$el.querySelector(
          '[data-detail-id="' + last.detail_id + '"][data-order="1"]'
        );
        if (qty) {
          qty.focus();
          if (typeof qty.select === 'function') qty.select();
        }
      });
    },

    // Keep the highlighted row visible while arrowing through a long result list.
    scrollHighlightedIntoView() {
      this.$nextTick(() => {
        const items = this.$refs.resultItems;
        if (items && items[this.highlightedIndex]) {
          items[this.highlightedIndex].scrollIntoView({ block: 'nearest' });
        }
      });
    },


    showModal() {
      this.$bvModal.show('open_scan');

    },

    onScan(decodedText, decodedResult) {
      const code = decodedText;
      this.search_input = code;
      this.search();
      this.$bvModal.hide('open_scan');
    },


    //--- Submit Validate Create Quotation
    Submit_Quotation() {
      this.$refs.create_quote.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {
          this.Create_Quotation();
        }
      });
    },
    //---Submit Validation Update Detail
    submit_Update_Detail() {
      this.$refs.Update_Detail_quote.validate().then(success => {
        if (!success) {
          return;
        } else {
          this.Update_Detail();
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

    // ---------- AI Bill Scanner (estimate) ----------
    openBillScanner() {
      if (!this.quote.warehouse_id) {
        this.makeToast("warning", "Select a warehouse first.", "Scan bill");
        return;
      }
      if (this.$refs.billScanner) { this.billScanOpen = true; this.$refs.billScanner.open(); }
    },
    // A paired phone scanned a bill for Estimate → pull the pending items and open the review
    // (the AI read already happened on the phone). Polled while this page is open; best-effort.
    billPull() {
      try { if (!this.$store.getters["offline/isOnline"]) return; } catch (e) { /* ignore */ }
      if (!this.$featureOn("bill_scanner")) return;
      if (this.billScanOpen || !this.$refs.billScanner) return;
      axios.get("bill-pull", { params: { target: "estimate" } }).then(({ data }) => {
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
    // Auto-open when arriving from the menu "Scan → New Estimate" link (?scan=1), once the
    // warehouse + product list are ready. Called after products load and from mounted.
    maybeAutoScan() {
      if (!this.$route.query.scan) return;
      if (!this.quote.warehouse_id || !(this.products && this.products.length)) return;
      this.openBillScanner();
      const q = Object.assign({}, this.$route.query); delete q.scan;
      this.$router.replace({ query: q }).catch(() => {});
    },
    onBillScanned(payload) {
      const rows = (payload && payload.rows) || [];
      if (!rows.length) return;
      if (!this.quote.warehouse_id) {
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
      const existing = this.details.find(
        d => d.code === p.code && String(d.product_variant_id) === String(p.product_variant_id)
      );
      if (existing) { this.applyScannedLine(existing, row); acc.added++; next(); return; }
      this.SearchProduct(p);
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
      // Estimate uses the shop's catalog sale price; only a sane % discount is applied.
      const d = parseFloat(row.discount) || 0;
      if (d > 0 && d <= 100) line.discount_input = d;
      this.recalcLine(line);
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
      this.detail = {};
      this.get_units(detail.product_id);
      this.detail.detail_id = detail.detail_id;
      this.detail.sale_unit_id = detail.sale_unit_id;
      this.detail.name = detail.name;
      this.detail.product_type = detail.product_type;
      this.detail.Unit_price = detail.Unit_price;
      this.detail.fix_price = detail.fix_price;
      this.detail.fix_stock = detail.fix_stock;
      this.detail.stock = detail.stock;
      this.detail.tax_method = detail.tax_method;
      this.detail.discount_Method = detail.discount_Method;
      this.detail.discount = detail.discount;
      this.detail.quantity = detail.quantity;
      this.detail.tax_percent = detail.tax_percent;
      this.detail.is_imei = detail.is_imei;
      this.detail.imei_number = detail.imei_number;
      this.detail.description_of_estimate = detail.description_of_estimate;  // Extreme Performance

      setTimeout(() => {
        NProgress.done();
        this.$bvModal.show("form_Update_Detail");
      }, 1000);

    },



    //------ Submit Update Detail Product

    //------ Recalculate ONE line after inline Amount/Discount/Tax edits in the table row.
    // Same math as Update_Detail (the modal), applied directly to the edited detail so the
    // Line Total + Grand Total update live without opening the edit popup.
    // Auto-apply wholesale prices when a Wholesale customer is picked, then re-price the cart.
    onCustomerWholesale(value) {
      const client = (this.clients || []).find(c => c.id === value);
      this.quote.wholesale = !!(client && client.customer_type === 'wholesale');
      this.repriceCart();
    },
    // Re-price every cart line to the current mode. Quantity + per-line discount preserved;
    // recalcLine re-derives tax/net.
    repriceCart() {
      if (!this.details || !this.details.length) return;
      const flag = this.quote.wholesale ? "?wholesale=1" : "";
      this.details.forEach(d => {
        if (!d.product_id) return;
        axios.get("/show_product_data/" + d.product_id + "/" + (d.product_variant_id || "null") + flag)
          .then(r => {
            d.Unit_price = r.data.Unit_price;
            d.is_wholesale = r.data.is_wholesale;
            this.recalcLine(d);
          }).catch(() => {});
      });
    },
    recalcLine(detail) {
      const unitPrice = parseFloat(detail.Unit_price) || 0;
      const qty       = parseFloat(detail.quantity) || 1;
      const taxPct    = parseFloat(detail.tax_percent) || 0;
      const pct       = parseFloat(detail.discount_input) || 0;       // % of unit price
      const flat      = parseFloat(detail.discount_flat_input) || 0;  // fixed PKR per piece (separate field)

      // Per-line discount = a % of the unit price PLUS a separate flat per-piece amount.
      // Collapse both into a single fixed PER-PIECE amount (discount_Method "2" = fixed)
      // so save / edit / reports keep working unchanged.
      detail.DiscountNet = parseFloat(((unitPrice * pct) / 100) + flat);
      detail.discount_Method = "2";
      detail.discount = detail.DiscountNet;

      if (detail.tax_method == "1") {
        // Exclusive
        detail.Net_price = parseFloat(unitPrice - detail.DiscountNet);
        detail.taxe      = parseFloat((taxPct * (unitPrice - detail.DiscountNet)) / 100);
      } else {
        // Inclusive: tax is already inside the price — EXTRACT it with the
        // (100 + pct) divisor (matches Quick Sale). pct/100 overstated the tax.
        detail.taxe      = (100 + taxPct) > 0 ? parseFloat((unitPrice - detail.DiscountNet) * taxPct / (100 + taxPct)) : 0;
        detail.Net_price = parseFloat(unitPrice - detail.taxe - detail.DiscountNet);
      }

      this.Calcul_Total();
      this.$forceUpdate();
    },

    Update_Detail() {
      NProgress.start();
      NProgress.set(0.1);
      this.Submit_Processing_detail = true;
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === this.detail.detail_id) {

          // this.convert_unit();
          for (var k = 0; k < this.units.length; k++) {
            if (this.units[k].id == this.detail.sale_unit_id) {
              if (this.units[k].operator == '/') {
                this.details[i].stock = this.detail.fix_stock * this.units[k].operator_value;
                this.details[i].unitSale = this.units[k].ShortName;

              } else {
                this.details[i].stock = this.detail.fix_stock / this.units[k].operator_value;
                this.details[i].unitSale = this.units[k].ShortName;
              }
            }
          }


          // Estimates never deduct stock, so keep the entered quantity even
          // when it exceeds the available stock.

          this.details[i].Unit_price = this.detail.Unit_price;
          this.details[i].tax_percent = this.detail.tax_percent;
          this.details[i].tax_method = this.detail.tax_method;
          this.details[i].discount_Method = this.detail.discount_Method;
          this.details[i].discount = this.detail.discount;
          this.details[i].sale_unit_id = this.detail.sale_unit_id;
          this.details[i].imei_number = this.detail.imei_number;
          // this.details[i].description_of_estimate = this.detail.description_of_estimate; 
          this.details[i].description_of_estimate = this.detail.description_of_estimate || '';
          // Extreme Performance
          this.details[i].product_type = this.detail.product_type;

          if (this.details[i].discount_Method == "2") {
            //Fixed
            this.details[i].DiscountNet = this.details[i].discount;
          } else {
            //Percentage %
            this.details[i].DiscountNet = parseFloat(
              (this.details[i].Unit_price * this.details[i].discount) / 100
            );
          }

          if (this.details[i].tax_method == "1") {
            //Exclusive
            this.details[i].Net_price = parseFloat(
              this.details[i].Unit_price - this.details[i].DiscountNet
            );

            this.details[i].taxe = parseFloat(
              (this.details[i].tax_percent *
                (this.details[i].Unit_price - this.details[i].DiscountNet)) /
              100
            );
          } else {
            //Inclusive
            this.details[i].taxe = parseFloat(
              (this.details[i].Unit_price - this.details[i].DiscountNet) *
              (this.details[i].tax_percent / 100)
            );

            this.details[i].Net_price = parseFloat(
              this.details[i].Unit_price -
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


    // Search Products
    search() {

      if (this.timer) {
        clearTimeout(this.timer);
        this.timer = null;
      }

      // Search on a SINGLE letter, with a snappy debounce + null-safe filters — same as Quick Sale.
      if (this.search_input.length < 1) {
        this.highlightedIndex = -1;
        return this.product_filter = [];
      }
      if (this.quote.warehouse_id != "" && this.quote.warehouse_id != null) {
        this.timer = setTimeout(() => {
          const term = (this.search_input || "").trim();
          // Auto-add ONLY for a real barcode scan (pure digits, exact match).
          if (isBarcodeTerm(term)) {
            const exact = this.products.filter(p => p.code === term || p.barcode === term);
            if (exact.length === 1) { this.SearchProduct(exact[0]); return; }
          }
          // Smart, order-independent, typo-tolerant search.
          this.product_filter = smartSearch(this.products, this.search_input, 60);
          // Highlight the first match so ↑/↓ + Enter works right away.
          this.highlightedIndex = this.product_filter.length ? 0 : -1;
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

    //------------- get Result Value Search Product ----------------------\\

    getResultValue(result) {
      return result.code + " " + "(" + result.name + ")";
    },

    //------------- Submit Search Product ----------------------\\

    // SearchProduct(result) {
    //   this.product = {};
    //   if (
    //     this.details.length > 0 &&
    //     this.details.some(detail => detail.code === result.code)
    //   ) {
    //     this.makeToast("warning", this.$t("AlreadyAdd"), this.$t("Warning"));
    //   } else {
    //       if( result.product_type =='is_service'){
    //         this.product.quantity = 1;
    //         this.product.code = result.code;
    //       }else{
    //         this.product.code = result.code;
    //         this.product.stock = result.qte_sale;
    //         this.product.fix_stock = result.qte;
    //         if (result.qte_sale < 1) {
    //           this.product.quantity = result.qte_sale;
    //         } else {
    //           this.product.quantity = 1;
    //         }
    //       }
    //     this.product.product_variant_id = result.product_variant_id;
    //     this.Get_Product_Details(result.id, result.product_variant_id);
    //   }

    //   this.search_input= '';
    //   this.$refs.product_autocomplete.value = "";
    //   this.product_filter = [];
    // },

    // Extreme Performance 

    // SearchProduct(result) {
    //   this.product = {};

    //   if (result.product_type == 'is_service') {
    //     this.product.quantity = 1;
    //     this.product.code = result.code;
    //   } else {
    //     this.product.code = result.code;
    //     this.product.stock = result.qte_sale; // Available stock
    //     this.product.fix_stock = result.qte;  // Total stock

    //     // Check if stock is available
    //     if (result.qte_sale <= 0) {
    //       alert("This product is out of stock!");
    //       return; // Stop execution if no stock is left
    //     }

    //     // Ensure we do not allow more quantity than available stock
    //     this.product.quantity = Math.min(1, result.qte_sale);
    //   }

    //   this.product.product_variant_id = result.product_variant_id;
    //   this.Get_Product_Details(result.id, result.product_variant_id);

    //   this.search_input = '';
    //   this.$refs.product_autocomplete.value = "";
    //   this.product_filter = [];
    // },

    SearchProduct(result) {
      console.log("Before Selection - Stock:", result.qte_sale);

      this.product = {};

      if (result.product_type == 'is_service') {
        this.product.quantity = 1;
        this.product.code = result.code;
      } else {
        this.product.code = result.code;

        this.product.stock = result.qte_sale;
        this.product.fix_stock = result.qte;

        // Estimates are not a sale, so out-of-stock products can still be
        // quoted to the customer.
        this.product.quantity = 1;
      }

      console.log("After Selection - Stock:", this.product.stock);

      this.product.product_variant_id = result.product_variant_id;
      this.Get_Product_Details(result.id, result.product_variant_id, result);

      this.search_input = '';
      this.$refs.product_autocomplete.value = "";
      this.product_filter = [];
      this.highlightedIndex = -1;
    },

    IncreaseQuantity() {
      console.log("Before Increase - Stock:", this.product.stock);

      this.product.quantity++;

      console.log("After Increase - Stock:", this.product.stock);
    },

    // Extreme Performance

    //---------------------- Event Select Warehouse ------------------------------\\
    Selected_Warehouse(value) {
      this.search_input = '';
      this.product_filter = [];
      this.Get_Products_By_Warehouse(value);
    },

    //------------------------------------ Get Products By Warehouse -------------------------\\

    Get_Products_By_Warehouse(id) {
      // Start the progress bar.
      NProgress.start();
      NProgress.set(0.1);
      const cacheKey = "quotation_products_" + id;
      axios
        .get("get_Products_by_warehouse/" + id + "?stock=" + this.quotation_with_stock + "&product_service=" + 1 + "&product_combo=" + 1)
        .then(response => {
          offlineDb.put("refdata", { key: cacheKey, data: response.data }).catch(() => {});
          this.products = response.data;
          NProgress.done();
          this.$nextTick(this.maybeAutoScan);
        })
        .catch(() => {
          // Offline: load this warehouse's cached product list.
          offlineDb.get("refdata", cacheKey).then(row => {
            if (row && row.data) this.products = row.data;
            NProgress.done();
            this.$nextTick(this.maybeAutoScan);
          }).catch(() => { NProgress.done(); });
        });
    },

    //----------------------------------------- Add Product to order list-------------------------\\
    add_product() {
      if (this.details.length > 0) {
        this.Last_Detail_id();
      } else if (this.details.length === 0) {
        this.product.detail_id = 1;
      }
      // Newest product goes to the TOP of the list.
      this.details.unshift(this.product);

      if (this.product.is_imei) {
        this.Modal_Updat_Detail(this.product);
      } else {
        // Drop the cursor into the new row's Qty for the Enter-to-advance flow.
        this.focusNewRowQty();
      }
    },

    //-----------------------------------Verified QTY ------------------------------\\
    Verified_Qty(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === id) {
          if (isNaN(detail.quantity)) {
            this.details[i].quantity = 1;
          } else {
            // Estimates are not a sale and never deduct stock, so allow any
            // quantity even when it exceeds the available stock.
            this.details[i].quantity = detail.quantity;
          }
        }
      }
      this.$forceUpdate();
      this.Calcul_Total();
    },

    //-----------------------------------increment QTY ------------------------------\\

    increment(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          // Estimates never deduct stock, so allow incrementing beyond stock.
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

    //---------- keyup OrderTax
    keyup_OrderTax() {
      if (isNaN(this.quote.tax_rate)) {
        this.quote.tax_rate = 0;
      } else if (this.quote.tax_rate == '') {
        this.quote.tax_rate = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Discount

    keyup_Discount() {
      if (isNaN(this.quote.discount_percent) || this.quote.discount_percent === '') {
        this.quote.discount_percent = 0;
      }
      if (isNaN(this.quote.discount_flat) || this.quote.discount_flat === '') {
        this.quote.discount_flat = 0;
      }
      this.Calcul_Total();
    },

    //---------- keyup Shipping

    keyup_Shipping() {
      if (isNaN(this.quote.shipping)) {
        this.quote.shipping = 0;
      } else if (this.quote.shipping == '') {
        this.quote.shipping = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Carriage Fee
    keyup_Carriage() {
      if (isNaN(this.quote.carriage_fee) || this.quote.carriage_fee === '') {
        this.quote.carriage_fee = 0;
      }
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

      // Order-level discount = a percentage of the line-items total PLUS a flat amount.
      // Both collapse into quote.discount (the single fixed amount the backend stores).
      const discPct  = parseFloat(this.quote.discount_percent) || 0;
      const discFlat = parseFloat(this.quote.discount_flat) || 0;
      this.quote.discount = parseFloat(((this.total * discPct) / 100) + discFlat);

      const total_without_discount = parseFloat(
        this.total - this.quote.discount
      );
      this.quote.TaxNet = parseFloat(
        (total_without_discount * this.quote.tax_rate) / 100
      );
      this.GrandTotal = parseFloat(
        total_without_discount + this.quote.TaxNet + this.quote.shipping + (parseFloat(this.quote.carriage_fee) || 0)
      );

      var grand_total = this.GrandTotal.toFixed(2);
      this.GrandTotal = parseFloat(grand_total);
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

    // verified Qty If Null || 0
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

    //--------------------------------- Create Quotation -------------------------\\
    Create_Quotation() {
      if (this.verifiedForm()) {
        const payload = {
          date: this.quote.date,
          client_id: this.quote.client_id,
          GrandTotal: this.GrandTotal,
          warehouse_id: this.quote.warehouse_id,
          statut: this.quote.statut,
          notes: this.quote.notes,
          // Extreme Performance
          customer_name: this.quote.customer_name,
          customer_address: this.quote.customer_address,
          customer_phone: this.quote.customer_phone,
          note: this.quote.note,
          reg_no: this.quote.reg_no,
          make_model: this.quote.make_model,
          chasis_vin: this.quote.chasis_vin,
          color: this.quote.color,
          kilometer: this.quote.kilometer,
          engine_no: this.quote.engine_no,
          // Extreme Performance
          tax_rate: this.quote.tax_rate ? this.quote.tax_rate : 0,
          TaxNet: this.quote.TaxNet ? this.quote.TaxNet : 0,
          Discount: this.quote.discount ? this.quote.discount : 0,
          shipping: this.quote.shipping ? this.quote.shipping : 0,
          carriage_fee: this.quote.carriage_fee ? this.quote.carriage_fee : 0,
          details: this.details
        };

        // OFFLINE: queue the quotation; it syncs on reconnect.
        if (!netState.online) {
          this.SubmitProcessing = true;
          offlineOps.queue("quotation", "create", payload)
            .then(() => {
              this.SubmitProcessing = false;
              this.clearDraft();
              this.makeToast("success", this.$t("Saved offline — will sync when back online."), this.$t("Saved offline"));
              this.$router.push({ name: "index_quotation" });
            })
            .catch(() => {
              this.SubmitProcessing = false;
              this.makeToast("danger", this.$t("Could not save on this device."), this.$t("Failed"));
            });
          return;
        }

        this.SubmitProcessing = true;
        // Start the progress bar.
        NProgress.start();
        NProgress.set(0.1);
        axios
          .post("quotations", payload)
          .then(response => {
            // Complete the animation of theprogress bar.
            NProgress.done();
            this.makeToast(
              "success",
              this.$t("Create.TitleQuote"),
              this.$t("Success")
            );

            this.SubmitProcessing = false;
            this.clearDraft();
            this.$router.push({ name: "index_quotation" });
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
      // Unique row id = current max + 1 (independent of insert order, since new
      // rows are prepended to the top of the list).
      this.product.detail_id =
        Math.max.apply(null, this.details.map(d => d.detail_id)) + 1;
    },

    //---------------------------------Get Product Details ------------------------\\

    Get_Product_Details(product_id, variant_id, result) {
      // Build the line from the cached search result so adding a product works OFFLINE.
      // The cached warehouse product list mirrors show_product_data's sale fields
      // (Unit_price, Net_price, sale_unit_id, tax_*), so no server round-trip is needed.
      const fromResult = () => {
        this.product.discount = 0;
        this.product.DiscountNet = 0;
        this.product.discount_Method = "2";
        this.product.discount_mode = "percent";
        this.product.discount_input = 0;
        this.product.discount_flat_input = 0;
        this.product.product_id = result.id;
        this.product.product_type = result.product_type;
        this.product.name = result.name;
        this.product.Net_price = result.Net_price;
        this.product.Unit_price = result.Unit_price;
        this.product.fix_price = result.fix_price;
        this.product.taxe = result.tax_price;
        this.product.tax_method = result.tax_method;
        this.product.tax_percent = result.tax_percent;
        this.product.unitSale = result.unitSale;
        this.product.sale_unit_id = result.sale_unit_id;
        this.product.is_imei = result.is_imei;
        this.product.imei_number = '';
        this.product.description_of_estimate = '';
        this.add_product();
        this.Calcul_Total();
      };

      if (!netState.online) {
        fromResult();
        return;
      }

      axios.get("/show_product_data/" + product_id + "/" + variant_id + (this.quote.wholesale ? "?wholesale=1" : "")).then(response => {
        this.product.discount = 0;
        this.product.DiscountNet = 0;
        this.product.discount_Method = "2";
        this.product.discount_mode = "percent";
        this.product.discount_input = 0;
        this.product.discount_flat_input = 0;
        this.product.product_id = response.data.id;
        this.product.product_type = response.data.product_type;
        this.product.name = response.data.name;
        this.product.Net_price = response.data.Net_price;
        this.product.Unit_price = response.data.Unit_price;
        this.product.is_wholesale = response.data.is_wholesale;
        this.product.fix_price = response.data.fix_price;
        this.product.taxe = response.data.tax_price;
        this.product.tax_method = response.data.tax_method;
        this.product.tax_percent = response.data.tax_percent;
        this.product.unitSale = response.data.unitSale;
        this.product.sale_unit_id = response.data.sale_unit_id;
        this.product.is_imei = response.data.is_imei;
        this.product.imei_number = '';
        this.product.description_of_estimate = '';
        this.add_product();
        this.Calcul_Total();
      }).catch(() => {
        // Endpoint unreachable (offline / server down) → fall back to the cached result.
        fromResult();
      });
    },

    //--------------------------------------- Get Elements ------------------------------\\
    GetElements() {
      axios
        .get("quotations/create")
        .then(response => {
          offlineDb.put("refdata", { key: "quotation_create", data: response.data }).catch(() => {});
          this.applyQuotationElements(response.data);
        })
        .catch(() => {
          offlineDb.get("refdata", "quotation_create").then(row => {
            if (row && row.data) {
              this.applyQuotationElements(row.data);
            } else {
              setTimeout(() => { this.isLoading = false; }, 300);
            }
          }).catch(() => { this.isLoading = false; });
        });
    },

    applyQuotationElements(data) {
      this.clients = data.clients;
      this.warehouses = data.warehouses;
      this.quotation_with_stock = data.quotation_with_stock;
      // Pre-select the warehouse resolved by the server (Settings default, else first).
      if (data.defaultWarehouse) {
        this.quote.warehouse_id = data.defaultWarehouse;
        this.Selected_Warehouse(data.defaultWarehouse);
      }
      // Bring back any draft saved before a refresh (overrides the default warehouse).
      this.restoreDraft();
      this.isLoading = false;
    }
  },

  //----------------------------- Created function-------------------
  created() {
    // Snapshot the saved draft NOW, before any auto-save watcher can overwrite it.
    this._draftRaw = null;
    try { this._draftRaw = localStorage.getItem(this.draftKey()); } catch (e) { /* ignore */ }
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
.cs-wholesale { display:flex; align-items:center; gap:8px; margin-top:8px; width:100%; padding:7px 10px; border:1px solid #d7d7e0; border-radius:8px; background:#fafafd; font-size:13px; color:#55556a; cursor:pointer; user-select:none; transition:all .15s; }
.cs-wholesale input { margin:0; cursor:pointer; width:16px; height:16px; }
.cs-wholesale-txt { font-weight:600; }
.cs-wholesale-state { margin-left:auto; font-size:11px; font-weight:700; letter-spacing:.5px; color:#9a9aad; }
.cs-wholesale-on { border-color:#17a2b8; background:#e8f8fb; color:#0f7d8c; }
.cs-wholesale-on .cs-wholesale-state { color:#17a2b8; }
.input-with-icon {
  display: flex;
  align-items: center;
}

.scan-icon {
  width: 50px;
  /* Adjust size as needed */
  height: 50px;
  margin-right: 8px;
  /* Adjust spacing as needed */
  cursor: pointer;
}

/* Compact Order-items table: tighter cells + smaller row height. */
.qs-estimate-table th,
.qs-estimate-table td {
  padding: 0.3rem 0.45rem;
  vertical-align: middle;
}
.qs-estimate-table td small { font-size: 10px; }

/* Row highlighted by ↑/↓ keyboard navigation in the product search dropdown. */
.autocomplete-result-list .autocomplete-result--active {
  background-color: #e9ecef;
  cursor: pointer;
}
</style>