<template>
  <div class="main-content">
    <breadcumb :page="$t('EditSale')" :folder="$t('ListSales')" />
    <div v-if="isLoading" class="loading_page spinner spinner-primary mr-3"></div>

    <validation-observer ref="edit_sale" v-if="!isLoading">
      <b-form @submit.prevent="Submit_Sale">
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
                        type="date" v-model="sale.date"></b-form-input>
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
                        :state="errors[0] ? false : (valid ? true : null)" v-model="sale.client_id"
                        @input="onCustomerWholesale" :reduce="label => label.value" :placeholder="$t('Choose_Customer')"
                        :options="clients.map(clients => ({ label: clients.name, value: clients.id }))" />
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                  <!-- Wholesale pricing toggle. Tick = sell every item at its wholesale rate. -->
                  <label class="cs-wholesale" :class="{ 'cs-wholesale-on': sale.wholesale }"
                         title="Tick to sell every item at its wholesale rate; untick to use the normal price">
                    <input type="checkbox" v-model="sale.wholesale" @change="repriceCart" />
                    <span class="cs-wholesale-txt">Sell at Wholesale Rate</span>
                    <span class="cs-wholesale-state">{{ sale.wholesale ? 'ON' : 'OFF' }}</span>
                  </label>
                </b-col>

                <!-- warehouse -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="warehouse" :rules="{ required: true }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('warehouse') + ' ' + '*'">
                      <v-select :class="{ 'is-invalid': !!errors.length }"
                        :state="errors[0] ? false : (valid ? true : null)" :disabled="details.length > 0"
                        @input="Selected_Warehouse" v-model="sale.warehouse_id" :reduce="label => label.value"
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
                      <b-form-input v-model="sale.customer_name" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Customer Name"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>


                <!--Address -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Address">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Enter Address')">
                      <b-form-input v-model="sale.customer_address" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Address"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Phone -->
                <b-col lg="4" md="4" sm="12" class="mb-3">
                  <validation-provider name="Phone" :rules="{regex: /^[0-9]{11}$/ }">
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Enter Phone')">
                      <b-form-input v-model="sale.customer_phone" :state="errors[0] ? false : (valid ? true : null)"
                        placeholder="Enter Phone"></b-form-input>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Note -->
                <b-col lg="12" md="12" sm="12" class="mb-3">
                  <b-form-group :label="$t('Note')">
                    <textarea v-model="sale.note" rows="3" class="form-control"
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
                        @mousedown="SearchProduct(product_fil)" @mouseenter="highlightedIndex = index">{{ getResultValue(product_fil) }}</li>
                    </ul>
                  </div>
                </b-col>

                <!-- Order products  -->
                <b-col md="12">
                  <h5>{{ $t('order_products') }} *</h5>
                  <div class="table-responsive">
                    <table class="table table-hover">
                      <thead class="bg-gray-300">
                        <tr>
                          <th scope="col">#</th>
                          <th scope="col">{{ $t('ProductName') }}</th>
                          <th scope="col">{{ $t('UnitPrice') }}</th>
                          <th scope="col">{{ $t('CurrentStock') }}</th>
                          <th scope="col">{{ $t('Qty') }}</th>
                          <th scope="col">{{ $t('Amount') }}</th>
                          <th scope="col">{{ $t('Discount') }}</th>
                          <th scope="col">{{ $t('Flat Discount') }}</th>
                          <th scope="col">{{ $t('Tax') }}</th>
                          <th scope="col">{{ $t('Line_Total') }}</th>
                          <th scope="col" class="text-center">
                            <i class="fa fa-trash"></i>
                          </th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-if="details.length <= 0">
                          <td colspan="11">{{ $t('NodataAvailable') }}</td>
                        </tr>
                        <tr v-for="(detail, index) in details"
                          :class="{ 'row_deleted': detail.del === 1 || (detail.no_unit === 0 && detail.product_type != 'is_service') }"
                          :key="detail.detail_id">
                          <td>{{ index + 1 }}</td>
                          <td>
                            <span v-if="detail.etat === 'new'" class="qs-new-dot" title="Newly added — not yet saved"></span>
                            <span>{{ detail.code }}</span>
                            <br>
                            <span class="badge badge-success">{{ detail.name }}</span>

                          </td>
                          <td>{{ currentUser.currency }} {{ formatNumber(detail.Unit_price, 3) }}</td>
                          <td>
                            <span class="badge badge-warning" v-if="detail.product_type == 'is_service'">----</span>
                            <span class="badge badge-warning" v-else>{{ detail.stock }} {{ detail.unitSale }}</span>
                          </td>
                          <td>
                            <div class="quantity">
                              <b-input-group>
                                <b-input-group-prepend>
                                  <span v-show="detail.no_unit !== 0 || detail.product_type == 'is_service'"
                                    class="btn btn-primary btn-sm" @click="decrement(detail, detail.detail_id)">-</span>
                                </b-input-group-prepend>
                                <input class="form-control" @keyup="Verified_Qty(detail, detail.detail_id)" :min="0.00"
                                  :max="detail.stock" v-model.number="detail.quantity"
                                  :data-detail-id="detail.detail_id" data-order="1"
                                  @keydown.enter.prevent="onRowFieldEnter"
                                  :disabled="detail.del === 1 || (detail.no_unit === 0 && detail.product_type != 'is_service')">
                                <b-input-group-append>
                                  <span v-show="detail.no_unit !== 0 || detail.product_type == 'is_service'"
                                    class="btn btn-primary btn-sm" @click="increment(detail, detail.detail_id)">+</span>
                                </b-input-group-append>
                              </b-input-group>
                            </div>
                          </td>
                          <!-- Amount = editable Unit Price -->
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
                          <!-- Discount % (mutually exclusive with Flat Discount) -->
                          <td>
                            <div style="display:flex; flex-direction:column; width:96px">
                              <div class="input-group input-group-sm">
                                <input type="number" min="0" step="any" class="form-control"
                                  v-model.number="detail.discount_input" @input="recalcLine(detail)"
                                  :disabled="(parseFloat(detail.discount_flat_input) || 0) > 0"
                                  :data-detail-id="detail.detail_id" data-order="3"
                                  @keydown.enter.prevent="onRowFieldEnter">
                                <div class="input-group-append"><span class="input-group-text">%</span></div>
                              </div>
                              <small class="text-muted" style="font-size:10px; margin-top:3px; text-align:center">= {{ currentUser.currency }} {{ formatNumber(detail.DiscountNet * detail.quantity, 2) }} total</small>
                            </div>
                          </td>
                          <!-- Flat Discount (mutually exclusive with Discount %) -->
                          <td>
                            <div style="display:flex; flex-direction:column; width:110px">
                              <div class="input-group input-group-sm">
                                <input type="number" min="0" step="any" class="form-control"
                                  v-model.number="detail.discount_flat_input" @input="recalcLine(detail)"
                                  :disabled="(parseFloat(detail.discount_input) || 0) > 0"
                                  :data-detail-id="detail.detail_id" data-order="4"
                                  @keydown.enter.prevent="onRowFieldEnter">
                                <div class="input-group-append"><span class="input-group-text">{{ currentUser.currency }}</span></div>
                              </div>
                              <small class="text-muted" style="font-size:10px; margin-top:3px; text-align:center">per product</small>
                            </div>
                          </td>
                          <!-- Tax (read-only: from the product) -->
                          <td>
                            <div class="d-flex align-items-center" style="gap:6px">
                              <span>{{ formatNumber(detail.tax_percent || 0, 2) }} %</span>
                              <span class="badge badge-light" style="border:1px solid #e2e4ee">{{ String(detail.tax_method) === '2' ? 'Incl' : 'Excl' }}</span>
                            </div>
                            <small class="text-muted">= {{ currentUser.currency }} {{ formatNumber(detail.taxe * detail.quantity, 2) }}</small>
                          </td>
                          <td>{{ currentUser.currency }} {{ detail.subtotal.toFixed(2) }}</td>
                          <td v-show="detail.no_unit !== 0 || detail.product_type == 'is_service'">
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
                          <span>{{ currentUser.currency }} {{ sale.TaxNet.toFixed(2) }} ({{ formatNumber(sale.tax_rate,
                            2) }}
                            %)</span>
                        </td>
                      </tr>
                      <tr>
                        <td class="bold">{{ $t('Discount') }}</td>
                        <td>
                          <span v-if="sale.discount > 0 && sale.discount_percentage > 0">
                            {{ currentUser.currency }} {{ sale.discount.toFixed(2) }} + {{ sale.discount_percentage.toFixed(2) }}%
                          </span>
                          <span v-else-if="sale.discount > 0">{{ currentUser.currency }} {{ sale.discount.toFixed(2) }}</span>
                          <span v-else-if="sale.discount_percentage > 0">{{ sale.discount_percentage.toFixed(2) }}%</span>
                          <span v-else>0.00</span>
                        </td>
                      </tr>
                      <tr>
                        <td class="bold">{{ $t('Shipping') }}</td>
                        <td>{{ currentUser.currency }} {{ sale.shipping.toFixed(2) }}</td>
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

                <!-- Note for sale/ change heading to Rupees In Words  -->
                <b-col md="12">
                  <b-form-group :label="$t('Rupees In Words')">
                    <textarea v-model="sale.notes" rows="4" class="form-control"
                      :placeholder="$t('Afewwords')"></textarea>
                  </b-form-group>
                </b-col>

                <!-- Order Tax  -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_sale')">
                  <validation-provider name="Order Tax" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('OrderTax')">
                      <b-input-group append="%">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="OrderTax-feedback" label="Order Tax" v-model.number="sale.tax_rate"
                          @keyup="keyup_OrderTax()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="OrderTax-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Discount -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_sale')">
                  <validation-provider name="Discount" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('Discount PKR')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="Discount-feedback" label="Discount" v-model.number="sale.discount"
                          @keyup="keyup_Discount()"></b-form-input>
                      </b-input-group>

                      <b-form-invalid-feedback id="Discount-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Discount Percentage -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_sale')">
                  <validation-provider name="Discount Percentage" :rules="{ regex: /^\d*\.?\d*$/ }"
                    v-slot="validationContext">
                    <b-form-group :label="$t('Discount Percentage')">
                      <b-input-group append="%">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="DiscountPercentage-feedback" label="Discount Percentage"
                          v-model.number="sale.discount_percentage" @keyup="keyup_DiscountPercentage()"></b-form-input>
                      </b-input-group>
                      <b-form-invalid-feedback id="DiscountPercentage-feedback">{{ validationContext.errors[0]
                      }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!-- Extreme Performance -->

                <!-- Shipping  -->
                <b-col lg="4" md="4" sm="12" class="mb-3"
                  v-if="currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_sale')">
                  <validation-provider name="Shipping" :rules="{ regex: /^\d*\.?\d*$/ }" v-slot="validationContext">
                    <b-form-group :label="$t('Shipping')">
                      <b-input-group :append="currentUser.currency">
                        <b-form-input :state="getValidationState(validationContext)"
                          aria-describedby="Shipping-feedback" label="Shipping" v-model.number="sale.shipping"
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
                    <!-- <b-form-group slot-scope="{ valid, errors }" :label="$t('Status') + ' ' + '*'"> -->
                    <!-- Extreme Performance -->
                    <b-form-group slot-scope="{ valid, errors }" :label="$t('Order Status') + ' ' + '*'">
                      <!-- Extreme Performance -->
                      <v-select :class="{ 'is-invalid': !!errors.length }"
                        :state="errors[0] ? false : (valid ? true : null)" v-model="sale.statut"
                        :reduce="label => label.value" :placeholder="$t('Choose_Status')" :options="[
                          { label: 'completed', value: 'completed' },
                          { label: 'Pending', value: 'pending' },
                          { label: 'ordered', value: 'ordered' }
                        ]"></v-select>
                      <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
                    </b-form-group>
                  </validation-provider>
                </b-col>

                <!--Extreme Performance-->
                <b-col lg="4" md="4" sm="12" class="mb-3" v-if="isOwnerOrAdmin">
                  <b-form-group>
                    <b-form-checkbox v-model="sale.is_public">
                      {{ $t('Auditable') }}
                    </b-form-checkbox>
                    <small class="text-muted">Check this box to make this sale visible to all users</small>
                  </b-form-group>
                </b-col>
                <!--Extreme Performance-->

                <!-- Notes -->

                <b-col md="12">
                  <b-form-group>
                    <b-button variant="primary" @click="Submit_Sale" :disabled="SubmitProcessing"><i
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
    <validation-observer ref="Update_Detail">
      <b-modal hide-footer size="lg" id="form_Update_Detail" :title="detail.name">
        <b-form @submit.prevent="submit_Update_Detail">
          <b-row>
            <!-- Unit Price -->
            <b-col lg="6" md="6" sm="12">
              <validation-provider name="Product Price" :rules="{ required: true, regex: /^\d*\.?\d*$/ }"
                v-slot="validationContext">
                <b-form-group :label="$t('ProductPrice') + ' ' + '*'" id="Price-input">
                  <b-form-input label="Product Price" v-model.number="detail.Unit_price"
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
                    <b-form-input label="Order Tax" v-model.number="detail.tax_percent"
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
                  <b-form-input label="Discount" v-model.number="detail.discount"
                    :state="getValidationState(validationContext)" aria-describedby="Discount-feedback"></b-form-input>
                  <b-form-invalid-feedback id="Discount-feedback">{{ validationContext.errors[0]
                  }}</b-form-invalid-feedback>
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

            <!-- Description OF Work-->
            <b-col lg="12" md="12" sm="12">
              <validation-provider name="Description OF Work" v-slot="validationContext">
                <b-form-group :label="$t('Description OF Work')" id="Description-input">
                  <b-form-textarea v-model="detail.description_of_work" rows="4" class="form-control"
                    :state="getValidationState(validationContext)" aria-describedby="Description-feedback"
                    :placeholder="$t('Afewwords')">
                  </b-form-textarea>
                  <b-form-invalid-feedback id="Description-feedback">
                    {{ validationContext.errors[0] }}
                  </b-form-invalid-feedback>
                </b-form-group>
              </validation-provider>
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
import { netState } from "../../../../offline/connectivity";

export default {
  metaInfo: {
    title: "Edit Sale"
  },
  data() {
    return {
      focused: false,
      highlightedIndex: -1,
      timer: null,
      search_input: '',
      description_of_work: '',   // Extreme Performance
      product_filter: [],
      isLoading: true,
      SubmitProcessing: false,
      Submit_Processing_detail: false,
      warehouses: [],
      clients: [],
      products: [],
      details: [],
      detail: {},
      sales: [],
      sale: {
        id: "",
        date: "",
        // statut: "",
        statut: "completed",  // Extreme Performance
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
        client_id: "",
        warehouse_id: "",
        tax_rate: 0,
        TaxNet: 0,
        shipping: 0,
        discount: 0,
        discount_percentage: 0,
        is_public: false,
        wholesale: false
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
        sale_unit_id: "",
        no_unit: "",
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
        del: "",
        etat: "",
        is_imei: "",
        imei_number: "",
        description_of_work: "",
      }
    };
  },

  computed: {
    ...mapGetters(["currentUserPermissions", "currentUser"]),
    
    isOwnerOrAdmin() {
      // Check if current user has 'owner' or 'admin' role
      return this.currentUser && this.currentUser.role_name &&
             (this.currentUser.role_name.toLowerCase() === 'owner' ||
              this.currentUser.role_name.toLowerCase() === 'admin');
    }
  },

  // Auto-save the in-progress edit (added products + field edits) so a refresh doesn't wipe them.
  watch: {
    details: { handler() { this.saveDraft(); }, deep: true },
    sale: { handler() { this.saveDraft(); }, deep: true }
  },

  methods: {

    // ---- Draft persistence (survives refresh; keyed per sale + user) ----
    draftKey() {
      const uid = (this.currentUser && this.currentUser.id) ? this.currentUser.id : 'x';
      const sid = this.$route.params.id || '0';
      return 'edit_sale_draft_' + sid + '_' + uid;
    },
    saveDraft() {
      if (this.isLoading) return;   // don't persist the pre-load / mid-load state
      try {
        localStorage.setItem(this.draftKey(), JSON.stringify({ details: this.details, sale: this.sale }));
      } catch (e) { /* storage full / disabled — ignore */ }
    },
    restoreDraft() {
      try {
        if (!this._draftRaw) return;
        const draft = JSON.parse(this._draftRaw);
        if (draft.details && draft.details.length) this.details = draft.details;
        if (draft.sale) Object.assign(this.sale, draft.sale);
        this.Calcul_Total();
      } catch (e) { /* corrupt draft — ignore */ }
    },
    clearDraft() { try { localStorage.removeItem(this.draftKey()); } catch (e) { /* ignore */ } },

    showModal() {
      this.$bvModal.show('open_scan');

    },

    onScan(decodedText, decodedResult) {
      const code = decodedText;
      this.search_input = code;
      this.search();
      this.$bvModal.hide('open_scan');
    },

    handleFocus() {
      this.focused = true
    },

    handleBlur() {
      this.focused = false
    },


    //--- Submit Validate Update Sale
    Submit_Sale() {
      this.$refs.edit_sale.validate().then(success => {
        if (!success) {
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else {
          this.Update_Sale();
        }
      });
    },
    //---Submit Validation Update Detail
    submit_Update_Detail() {
      this.$refs.Update_Detail.validate().then(success => {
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

    //---------------------------- Show Modal Update Detail Product
    Modal_Updat_Detail(detail) {
      NProgress.start();
      NProgress.set(0.1);
      this.detail = {};
      this.detail.name = detail.name;
      this.detail.detail_id = detail.detail_id;
      this.detail.Unit_price = detail.Unit_price;
      this.detail.tax_method = detail.tax_method;
      this.detail.discount_Method = detail.discount_Method;
      this.detail.discount = detail.discount;
      this.detail.quantity = detail.quantity;
      this.detail.tax_percent = detail.tax_percent;
      this.detail.is_imei = detail.is_imei;
      this.detail.imei_number = detail.imei_number;
      this.detail.description_of_work = detail.description_of_work;  // Extreme Performance

      setTimeout(() => {
        NProgress.done();
        this.$bvModal.show("form_Update_Detail");
      }, 1000);

    },

    //---------------------------- Submit Update Detail Product

    Update_Detail() {
      NProgress.start();
      NProgress.set(0.1);
      this.Submit_Processing_detail = true;
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === this.detail.detail_id) {
          this.details[i].tax_percent = this.detail.tax_percent;
          this.details[i].Unit_price = this.detail.Unit_price;
          this.details[i].quantity = this.detail.quantity;
          this.details[i].tax_method = this.detail.tax_method;
          this.details[i].discount_Method = this.detail.discount_Method;
          this.details[i].discount = this.detail.discount;
          this.details[i].imei_number = this.detail.imei_number;
          this.details[i].description_of_work = this.detail.description_of_work;  // Extreme Performance

          if (this.details[i].discount_Method == "2") {
            //Fixed
            this.details[i].DiscountNet = this.detail.discount;
          } else {
            //Percentage %
            this.details[i].DiscountNet = parseFloat(
              (this.detail.Unit_price * this.details[i].discount) / 100
            );
          }

          if (this.details[i].tax_method == "1") {
            //Exclusive
            this.details[i].Net_price = parseFloat(
              this.detail.Unit_price - this.details[i].DiscountNet
            );

            this.details[i].taxe = parseFloat(
              (this.detail.tax_percent *
                (this.detail.Unit_price - this.details[i].DiscountNet)) /
              100
            );
          } else {
            //Inclusive
            this.details[i].taxe = parseFloat(
              (this.detail.Unit_price - this.details[i].DiscountNet) *
              (this.detail.tax_percent / 100)
            );

            this.details[i].Net_price = parseFloat(
              this.detail.Unit_price -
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

      if (this.search_input.length < 1) {
        this.highlightedIndex = -1;
        return this.product_filter = [];
      }
      if (this.sale.warehouse_id != "" && this.sale.warehouse_id != null) {
        this.timer = setTimeout(() => {
          const product_filter = this.products.filter(product => product.code === this.search_input || (product.barcode && product.barcode.includes(this.search_input)));
          if (product_filter.length === 1) {
            this.SearchProduct(product_filter[0])
          } else {
            this.product_filter = this.products.filter(product => {
              return (
                (product.name && product.name.toLowerCase().includes(this.search_input.toLowerCase())) ||
                (product.code && product.code.toLowerCase().includes(this.search_input.toLowerCase())) ||
                (product.barcode && product.barcode.toLowerCase().includes(this.search_input.toLowerCase()))
              );
            });

            // Highlight the first match so ↑/↓ + Enter works right away.
            this.highlightedIndex = this.product_filter.length ? 0 : -1;

            // Check if product_filter is empty and show alert
            if (this.product_filter.length <= 0) {
              this.makeToast(
                "warning",
                "Product Not Found",
                "Warning"
              );
            }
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


    //-------------- get Result Value Search Product

    getResultValue(result) {
      return result.code + " " + "(" + result.name + ")";
    },

    //-------------- Submit Search Product

    SearchProduct(result) {
      this.product = {};
      if (
        this.details.length > 0 &&
        this.details.some(detail => detail.code === result.code)
      ) {
        this.makeToast("warning", this.$t("AlreadyAdd"), this.$t("Warning"));
      } else {

        if (result.product_type == 'is_service') {
          this.product.quantity = 1;
          this.product.code = result.code;
        } else {

          this.product.code = result.code;
          this.product.no_unit = 1;
          this.product.stock = result.qte_sale;
          if (result.qte_sale < 1) {
            this.product.quantity = result.qte_sale;
          } else {
            this.product.quantity = 1;
          }
        }
        this.product.product_variant_id = result.product_variant_id;
        this.Get_Product_Details(result.id, result.product_variant_id);
      }

      this.search_input = '';
      this.$refs.product_autocomplete.value = "";
      this.product_filter = [];
      this.highlightedIndex = -1;
    },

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
      axios
        .get("get_Products_by_warehouse/" + id + "?stock=" + 1 + "&is_sale=" + 1 + "&product_service=" + 1 + "&product_combo=" + 1)
        .then(response => {
          this.products = response.data;
          NProgress.done();

        })
        .catch(error => {
        });
    },

    //----------------------------------------- Add Product to order list -------------------------\\
    add_product() {
      // Unique id = current max + 1 (order-independent, since new rows go to the TOP).
      const ids = this.details.map(d => d.detail_id);
      this.product.detail_id = ids.length ? Math.max.apply(null, ids) + 1 : 1;
      this.details.unshift(this.product);   // newest product on top

      if (this.product.is_imei) {
        this.Modal_Updat_Detail(this.product);
      } else {
        // Drop the cursor into the new row's Qty for the Enter-to-advance flow.
        this.focusNewRowQty();
      }
    },
    // ---- Search dropdown keyboard nav + new-row focus (mirrors the Estimate screen) ----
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
        this.highlightedIndex = (this.highlightedIndex - 1 + this.product_filter.length) % this.product_filter.length;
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
    scrollHighlightedIntoView() {
      this.$nextTick(() => {
        const items = this.$refs.resultItems;
        if (items && items[this.highlightedIndex]) items[this.highlightedIndex].scrollIntoView({ block: 'nearest' });
      });
    },
    focusNewRowQty() {
      this.$nextTick(() => {
        const top = this.details[0];   // new rows are prepended
        if (!top) return;
        const qty = this.$el.querySelector('[data-detail-id="' + top.detail_id + '"][data-order="1"]');
        if (qty) { qty.focus(); if (typeof qty.select === 'function') qty.select(); }
      });
    },

    //-----------------------------------Verified QTY ------------------------------\\
    Verified_Qty(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === id) {
          if (isNaN(detail.quantity)) {
            this.details[i].quantity = detail.qte_copy;
          }

          if (detail.etat == "new" && detail.quantity > detail.stock) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
            this.details[i].quantity = detail.stock;
          } else if (
            detail.etat == "current" &&
            detail.quantity > detail.stock + detail.qte_copy
          ) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
            this.details[i].quantity = detail.qte_copy;
          } else {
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
          if (detail.etat == "new" && detail.quantity + 1 > detail.stock) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
          } else if (
            detail.etat == "current" &&
            detail.quantity + 1 > detail.stock + detail.qte_copy
          ) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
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
            if (detail.etat == "new" && detail.quantity - 1 > detail.stock) {
              this.makeToast(
                "warning",
                this.$t("LowStock"),
                this.$t("Warning")
              );
            } else if (
              detail.etat == "current" &&
              detail.quantity - 1 > detail.stock + detail.qte_copy
            ) {
              this.makeToast(
                "warning",
                this.$t("LowStock"),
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

    //---------- keyup OrderTax
    keyup_OrderTax() {
      if (isNaN(this.sale.tax_rate)) {
        this.sale.tax_rate = 0;
      } else if (this.sale.tax_rate == '') {
        this.sale.tax_rate = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Discount
    keyup_Discount() {
      if (isNaN(this.sale.discount)) {
        this.sale.discount = 0;
      } else if (this.sale.discount == '') {
        this.sale.discount = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Discount Percentage
    keyup_DiscountPercentage() {
      if (isNaN(this.sale.discount_percentage)) {
        this.sale.discount_percentage = 0;
      } else if (this.sale.discount_percentage == '') {
        this.sale.discount_percentage = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
    },

    //---------- keyup Shipping
    keyup_Shipping() {
      if (isNaN(this.sale.shipping)) {
        this.sale.shipping = 0;
      } else if (this.sale.shipping == '') {
        this.sale.shipping = 0;
        this.Calcul_Total();
      } else {
        this.Calcul_Total();
      }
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
    // Inline per-line recalc (editable Amount + Discount % + Flat Discount; Tax read-only from
    // the product). Expresses the combined discount as a fixed per-piece amount so the save
    // payload (discount + discount_Method "2") and Calcul_Total both stay correct.
    // Auto-apply wholesale prices when a Wholesale customer is picked, then re-price the cart.
    onCustomerWholesale(value) {
      const client = (this.clients || []).find(c => c.id === value);
      this.sale.wholesale = !!(client && client.customer_type === 'wholesale');
      this.repriceCart();
    },
    // Re-price every cart line to the current mode. Quantity + per-line discount preserved;
    // recalcLine re-derives tax/net. Only existing products with a product_id are re-fetched.
    repriceCart() {
      if (!this.details || !this.details.length) return;
      const flag = this.sale.wholesale ? "?wholesale=1" : "";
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
      const taxPct = parseFloat(detail.tax_percent) || 0;
      const pct = parseFloat(detail.discount_input) || 0;
      const flat = parseFloat(detail.discount_flat_input) || 0;
      let discNet = ((unitPrice * pct) / 100) + flat;
      if (discNet < 0) discNet = 0;
      if (discNet > unitPrice) discNet = unitPrice;
      detail.DiscountNet = discNet;
      detail.discount_Method = "2";
      detail.discount = discNet;
      if (String(detail.tax_method) === "1") {
        // Exclusive
        detail.Net_price = unitPrice - discNet;
        detail.taxe = (taxPct * (unitPrice - discNet)) / 100;
      } else {
        // Inclusive: tax is already inside the price — EXTRACT it with the
        // (100 + pct) divisor (matches Quick Sale). pct/100 overstated the tax.
        detail.taxe = (100 + taxPct) > 0 ? ((unitPrice - discNet) * taxPct / (100 + taxPct)) : 0;
        detail.Net_price = unitPrice - detail.taxe - discNet;
      }
      this.Calcul_Total();
      this.$forceUpdate();
    },
    // Enter moves to the next editable field in the row (Qty → Amount → Discount → Flat),
    // skipping any disabled field (the mutually-exclusive discount pair); after the last one,
    // focus returns to the product search box.
    onRowFieldEnter(e) {
      const el = e.target;
      const detailId = el.getAttribute("data-detail-id");
      const order = parseInt(el.getAttribute("data-order"), 10);
      for (let n = order + 1; n <= 4; n++) {
        const cand = this.$el.querySelector('[data-detail-id="' + detailId + '"][data-order="' + n + '"]');
        if (cand && !cand.disabled) { cand.focus(); if (typeof cand.select === "function") cand.select(); return; }
      }
      const search = this.$refs.product_autocomplete;
      if (search) search.focus();
    },
    Calcul_Total() {
      this.total = 0;
      for (var i = 0; i < this.details.length; i++) {
        var tax = this.details[i].taxe * this.details[i].quantity;
        this.details[i].subtotal = parseFloat(
          this.details[i].quantity * this.details[i].Net_price + tax
        );
        this.total = parseFloat(this.total + this.details[i].subtotal);
      }

      // Calculate fixed amount discount
      const fixed_discount = this.sale.discount || 0;

      // Calculate percentage discount
      const percentage_discount = (this.total * (this.sale.discount_percentage || 0)) / 100;

      // Total discount is sum of both fixed and percentage discounts
      const total_discount = fixed_discount + percentage_discount;

      const total_without_discount = parseFloat(
        this.total - total_discount
      );

      this.sale.TaxNet = parseFloat(
        (total_without_discount * this.sale.tax_rate) / 100
      );
      this.GrandTotal = parseFloat(
        total_without_discount + this.sale.TaxNet + this.sale.shipping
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

    //-----------------------------------verified Order List ------------------------------\\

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

    //--------------------------------- Update Sale -------------------------\\
    Update_Sale() {
      if (this.verifiedForm()) {
        this.SubmitProcessing = true;
        // Start the progress bar.
        NProgress.start();
        NProgress.set(0.1);
        let id = this.$route.params.id;
        const payload = {
          id: id,
          date: this.sale.date,
          client_id: this.sale.client_id,
          GrandTotal: this.GrandTotal,
          warehouse_id: this.sale.warehouse_id,
          statut: this.sale.statut,
          notes: this.sale.notes,
          // Extreme Performance
          discount_percentage: this.sale.discount_percentage,
          customer_name: this.sale.customer_name,
          customer_address: this.sale.customer_address,
          customer_phone: this.sale.customer_phone,
          note: this.sale.note,
          reg_no: this.sale.reg_no,
          make_model: this.sale.make_model,
          chasis_vin: this.sale.chasis_vin,
          color: this.sale.color,
          kilometer: this.sale.kilometer,
          engine_no: this.sale.engine_no,
          // Extreme Performance
          tax_rate: this.sale.tax_rate ? this.sale.tax_rate : 0,
          TaxNet: this.sale.TaxNet ? this.sale.TaxNet : 0,
          discount: this.sale.discount ? this.sale.discount : 0,
          shipping: this.sale.shipping ? this.sale.shipping : 0,
          details: this.details,
          is_public: this.sale.is_public ? 1 : 0   // Extreme Performance
        };

        // OFFLINE: queue the edit; it syncs (last-write-wins) on reconnect.
        if (!netState.online) {
          this.SubmitProcessing = true;
          offlineOps.queue("sale", "update", payload)
            .then(() => {
              this.SubmitProcessing = false;
              this.clearDraft();
              this.$router.push({ name: "index_sales" });
              this.makeToast("success", this.$t("Saved offline — will sync when back online."), this.$t("Saved offline"));
            })
            .catch(() => {
              this.SubmitProcessing = false;
              this.makeToast("danger", this.$t("Could not save on this device."), this.$t("Failed"));
            });
          return;
        }

        axios
          .put(`sales/${id}`, payload)
          .then(response => {
            this.makeToast(
              "success",
              this.$t("Update.TitleSale"),
              this.$t("Success")
            );
            NProgress.done();
            this.SubmitProcessing = false;
            this.clearDraft();
            this.$router.push({ name: "index_sales" });
          })
          .catch(error => {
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

    Get_Product_Details(product_id, variant_id) {
      axios.get("/show_product_data/" + product_id + "/" + variant_id + (this.sale.wholesale ? "?wholesale=1" : "")).then(response => {
        this.product.del = 0;
        this.product.id = 0;
        this.product.etat = "new";
        this.product.discount = 0;
        this.product.DiscountNet = 0;
        this.product.discount_Method = "2";
        this.product.discount_input = 0;
        this.product.discount_flat_input = 0;
        this.product.product_id = response.data.id;
        this.product.name = response.data.name;
        this.product.product_type = response.data.product_type;
        this.product.Net_price = response.data.Net_price;
        this.product.Unit_price = response.data.Unit_price;
        this.product.is_wholesale = response.data.is_wholesale;
        this.product.taxe = response.data.tax_price;
        this.product.tax_method = response.data.tax_method;
        this.product.tax_percent = response.data.tax_percent;
        this.product.unitSale = response.data.unitSale;
        this.product.sale_unit_id = response.data.sale_unit_id;
        this.product.is_imei = response.data.is_imei;
        this.product.imei_number = '';
        this.product.description_of_work = '';
        this.add_product();
        this.Calcul_Total();
      });
    },

    //--------------------------------------- Get Elements ------------------------------\\
    GetElements() {
      let id = this.$route.params.id;
      axios
        .get(`sales/${id}/edit`)
        .then(response => {
          this.sale = response.data.sale;
          // Extreme Performance
          this.sale.is_public = !!Number(this.sale.is_public);
          // Fix: Ensure discount_percentage is always a number
          if (typeof this.sale.discount_percentage !== 'number') {
            this.sale.discount_percentage = parseFloat(this.sale.discount_percentage) || 0;
          }
          // Extreme Performance
          // Split each saved line's discount into the % / Flat fields the inline editor uses:
          // method "1" = a percentage, method "2" = a fixed per-unit amount.
          this.details = (response.data.details || []).map(d => {
            const dm = String(d.discount_Method);
            d.discount_input = dm === "1" ? (parseFloat(d.discount) || 0) : 0;
            d.discount_flat_input = dm === "2" ? (parseFloat(d.discount) || 0) : 0;
            return d;
          });
          this.clients = response.data.clients;
          this.warehouses = response.data.warehouses;
          this.Get_Products_By_Warehouse(this.sale.warehouse_id);
          this.Calcul_Total();
          // Bring back any in-progress edit saved before a refresh (added products + edits).
          this.restoreDraft();
          this.isLoading = false;
        })
        .catch(response => {
          setTimeout(() => {
            this.isLoading = false;
          }, 500);
        });
    }
  },


  


  //----------------------------- Created function-------------------
  created() {
    // Snapshot any saved draft NOW, before the load / auto-save watcher can overwrite it.
    this._draftRaw = null;
    try { this._draftRaw = localStorage.getItem(this.draftKey()); } catch (e) { /* ignore */ }
    this.GetElements();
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

/* Row highlighted by ↑/↓ keyboard navigation in the product search dropdown. */
.autocomplete-result-list .autocomplete-result--active {
  background-color: #e9ecef;
  cursor: pointer;
}

/* Green dot marking a product added in THIS edit session (not yet saved). Gone after Submit. */
.qs-new-dot {
  display: inline-block;
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: #17b06b;
  box-shadow: 0 0 0 2px rgba(23,176,107,.25);
  margin-right: 6px;
  vertical-align: middle;
}
</style>