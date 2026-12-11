<template>
    <LoadingComponent :props="displayLoading" />
    <SmSidebarModalCreateComponent :props="addButton" />

    <div id="sidebar" @click.self="reset"
        class="fixed inset-0 z-50 bg-black/50 duration-500 transition-all invisible opacity-0">
        <div class="w-full max-w-xl h-screen overflow-x-hidden thin-scrolling bg-white ms-auto ltr:translate-x-full rtl:-translate-x-full">
        <div class="drawer-header">
            <h3 class="drawer-title">{{ $t("menu.products") }}</h3>
            <button :disabled="saving" class="fa-solid fa-xmark close-btn" @click="reset"></button>
        </div>
        <div class="drawer-body">
            <form ref="productForm" @submit.prevent="save" :aria-busy="saving">
                <div v-if="saveError" ref="errorSummary" role="alert" tabindex="-1"
                    class="mb-5 rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800">
                    <p class="font-semibold">{{ $t('product_form.not_saved') }}</p>
                    <p class="mt-1">{{ errorItems.length ? $t('product_form.check_fields') : saveError }}</p>
                    <ul v-if="errorItems.length" class="mt-2 list-disc ps-5 space-y-1">
                        <li v-for="(error, index) in errorItems" :key="`${error.field}-${index}`">
                            <button type="button" class="text-start underline" @click="focusError(error.field)">{{ error.message }}</button>
                        </li>
                    </ul>
                </div>
                <div class="form-row">
                    <div class="form-col-12 sm:form-col-6">
                        <label for="name" class="db-field-title required">{{ $t("label.name") }}</label>
                        <input v-model="props.form.name" v-bind:class="errors.name ? 'invalid' : ''" type="text"
                            id="name" class="db-field-control">
                        <small class="db-field-alert" v-if="errors.name">{{ errors.name[0] }}</small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="sku" class="db-field-title required">{{ $t("label.sku") }}</label>
                        <div class="db-group-field">
                            <input v-on:keypress="onlyNumber($event)" v-model="props.form.sku"
                                v-bind:class="errors.sku ? 'invalid' : ''" type="text" id="sku">
                            <button type="button" @click="getSku" class="lab lab-fill-shuffle"></button>
                        </div>
                        <small class="db-field-alert" v-if="errors.sku">{{ errors.sku[0] }}</small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="product_category_id" class="db-field-title required">
                            {{ $t("label.category") }}
                        </label>
                        <vue-select ref="product_category_id" class="db-field-control f-b-custom-select"
                            id="product_category_id" v-bind:class="errors.product_category_id ? 'invalid' : ''"
                            v-model="props.form.product_category_id" :options="productCategories" label-by="option"
                            value-by="id" :closeOnSelect="true" :searchable="true" :clearOnClose="true" placeholder="--"
                            search-placeholder="--" />
                        <small class="db-field-alert" v-if="errors.product_category_id">
                            {{ errors.product_category_id[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="barcode_id" class="db-field-title required">{{ $t("label.barcode") }}</label>
                        <vue-select class="db-field-control f-b-custom-select" id="barcode_id"
                            v-bind:class="errors.barcode_id ? 'invalid' : ''" v-model="props.form.barcode_id"
                            :options="barcodes" label-by="name" value-by="id" :closeOnSelect="true" :searchable="true"
                            :clearOnClose="true" placeholder="--" search-placeholder="--" />
                        <small class="db-field-alert" v-if="errors.barcode_id">
                            {{ errors.barcode_id[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="buying_price" class="db-field-title required">{{ $t("label.buying_price") }}</label>
                        <input v-on:keypress="floatNumber($event)" v-model="props.form.buying_price"
                            v-bind:class="errors.buying_price ? 'invalid' : ''" type="text" id="buying_price"
                            class="db-field-control">
                        <small class="db-field-alert" v-if="errors.buying_price">{{ errors.buying_price[0] }}</small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="selling_price" class="db-field-title required">
                            {{ $t("label.selling_price") }}
                        </label>
                        <input v-on:keypress="floatNumber($event)" v-model="props.form.selling_price"
                            v-bind:class="errors.selling_price ? 'invalid' : ''" type="text" id="selling_price"
                            class="db-field-control">
                        <small class="db-field-alert" v-if="errors.selling_price">{{ errors.selling_price[0] }}</small>
                    </div>

                    <!-- Sizes, colours and their prices, chosen while adding
                         the product. An edit changes them on the product's
                         own Variations tab, as before. -->
                    <ProductVariantBuilderComponent v-if="!editing" ref="variantBuilder"
                        :base-price="props.form.selling_price" :product-sku="props.form.sku" :errors="errors" />
                    <div v-else class="form-col-12">
                        <p class="text-sm text-gray-600">{{ $t("product_variants.edit_hint") }}</p>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="tax_id" class="db-field-title">{{ $t("label.tax") }}</label>
                        <vue-select ref="tax_id" class="db-field-control f-b-custom-select" id="tax_id"
                            v-bind:class="errors.tax_id ? 'invalid' : ''" v-model="props.form.tax_id" :options="taxes"
                            label-by="name" value-by="id" :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                            placeholder="--" search-placeholder="--" :multiple="true" />
                        <small class="db-field-alert" v-if="errors.tax_id">{{ errors.tax_id[0] }}</small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <div class="flex items-center justify-between gap-2">
                            <label for="product_brand_id" class="db-field-title required">
                                {{ $t("label.brand") }}
                            </label>
                            <button type="button" @click="toggleBrandQuickAdd"
                                class="text-xs font-semibold text-primary hover:underline whitespace-nowrap">
                                {{ brandQuickAdd.open ? $t("button.cancel") : "+ " + $t("button.add_product_brand") }}
                            </button>
                        </div>
                        <vue-select class="db-field-control f-b-custom-select" id="product_brand_id"
                            v-bind:class="errors.product_brand_id ? 'invalid' : ''"
                            v-model="props.form.product_brand_id" :options="productBrands" label-by="name" value-by="id"
                            :closeOnSelect="true" :searchable="true" :clearOnClose="true" placeholder="--"
                            search-placeholder="--" />
                        <small class="db-field-alert" v-if="errors.product_brand_id">
                            {{ errors.product_brand_id[0] }}
                        </small>

                        <!-- Saves straight into Settings > Product Brands and
                             selects the result, so adding a missing brand does
                             not cost a half-filled product form. -->
                        <div v-if="brandQuickAdd.open" class="mt-2 flex items-start gap-2">
                            <div class="w-full">
                                <input v-model="brandQuickAdd.name" type="text" class="db-field-control"
                                    :placeholder="$t('label.name')" @keyup.enter.prevent="saveBrand" />
                                <small class="db-field-alert" v-if="brandQuickAdd.error">
                                    {{ brandQuickAdd.error }}
                                </small>
                            </div>
                            <button type="button" @click="saveBrand" :disabled="brandQuickAdd.saving"
                                class="db-btn py-2 text-white bg-primary whitespace-nowrap disabled:opacity-60">
                                {{ $t("button.save") }}
                            </button>
                        </div>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required">{{ $t("label.status") }}</label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" v-model="props.form.status" id="active"
                                        :value="enums.statusEnum.ACTIVE" class="custom-radio-field">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="active" class="db-field-label">{{ $t('label.active') }}</label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" class="custom-radio-field" v-model="props.form.status"
                                        id="inactive" :value="enums.statusEnum.INACTIVE">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="inactive" class="db-field-label">{{ $t('label.inactive') }}</label>
                            </div>
                        </div>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="yes">{{ $t("label.can_purchasable") }}</label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" v-model="props.form.can_purchasable" id="yes"
                                        :value="enums.askEnum.YES" class="custom-radio-field">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="yes" class="db-field-label">{{ $t('label.yes') }}</label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" class="custom-radio-field" v-model="props.form.can_purchasable"
                                        id="no" :value="enums.askEnum.NO">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="no" class="db-field-label">{{ $t('label.no') }}</label>
                            </div>
                        </div>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title" for="posOnlyYes">{{ $t("label.pos_only") }}</label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" v-model="props.form.pos_only" id="posOnlyYes"
                                        :value="enums.askEnum.YES" class="custom-radio-field">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="posOnlyYes" class="db-field-label">{{ $t('label.yes') }}</label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" class="custom-radio-field" v-model="props.form.pos_only"
                                        id="posOnlyNo" :value="enums.askEnum.NO">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="posOnlyNo" class="db-field-label">{{ $t('label.no') }}</label>
                            </div>
                        </div>
                        <small class="db-field-hint">{{ $t("message.pos_only_hint") }}</small>
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="enable">{{ $t("label.show_stock_out") }}</label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" v-model="props.form.show_stock_out" id="enable"
                                        :value="enums.activityEnum.ENABLE" class="custom-radio-field">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="enable" class="db-field-label">{{ $t('label.enable') }}</label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" class="custom-radio-field" v-model="props.form.show_stock_out"
                                        id="disable" :value="enums.activityEnum.DISABLE">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="disable" class="db-field-label">{{ $t('label.disable') }}</label>
                            </div>
                        </div>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label class="db-field-title required" for="refundableYes">{{ $t("label.refundable") }}</label>
                        <div class="db-field-radio-group">
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" v-model="props.form.refundable" id="refundableYes"
                                        :value="enums.askEnum.YES" class="custom-radio-field">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="refundableYes" class="db-field-label">{{ $t('label.yes') }}</label>
                            </div>
                            <div class="db-field-radio">
                                <div class="custom-radio">
                                    <input type="radio" class="custom-radio-field" v-model="props.form.refundable"
                                        id="refundableNo" :value="enums.askEnum.NO">
                                    <span class="custom-radio-span"></span>
                                </div>
                                <label for="refundableNo" class="db-field-label">{{ $t('label.no') }}</label>
                            </div>
                        </div>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="maximum_purchase_quantity" class="db-field-title required">
                            {{ $t("label.maximum_purchase_quantity") }}
                        </label>
                        <input v-on:keypress="onlyNumber($event)" v-model="props.form.maximum_purchase_quantity"
                            v-bind:class="errors.maximum_purchase_quantity ? 'invalid' : ''" type="text"
                            id="maximum_purchase_quantity" class="db-field-control">
                        <small class="db-field-alert" v-if="errors.maximum_purchase_quantity">
                            {{ errors.maximum_purchase_quantity[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="low_stock_quantity_warning" class="db-field-title required">
                            {{ $t("label.low_stock_quantity_warning") }}
                        </label>
                        <input v-on:keypress="onlyNumber($event)" v-model="props.form.low_stock_quantity_warning"
                            v-bind:class="errors.low_stock_quantity_warning ? 'invalid' : ''" type="text"
                            id="low_stock_quantity_warning" class="db-field-control">
                        <small class="db-field-alert" v-if="errors.low_stock_quantity_warning">
                            {{ errors.low_stock_quantity_warning[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-12">
                        <label for="unit" class="db-field-title required">{{ $t("label.unit") }}</label>
                        <vue-select class="db-field-control f-b-custom-select" id="unit_id"
                            v-bind:class="errors.unit_id ? 'invalid' : ''" v-model="props.form.unit_id" :options="units"
                            label-by="name_code" value-by="id" :closeOnSelect="true" :searchable="true"
                            :clearOnClose="true" placeholder="--" search-placeholder="--" />
                        <small class="db-field-alert" v-if="errors.unit_id">
                            {{ errors.unit_id[0] }}
                        </small>
                    </div>

                    <div class="form-col-12 sm:form-col-6">
                        <label for="weight" class="db-field-title">
                            {{ $t("label.weight") }}
                        </label>
                        <input v-model="props.form.weight" v-bind:class="errors.weight ? 'invalid' : ''" type="text"
                            id="weight" class="db-field-control">
                        <small class="db-field-alert" v-if="errors.weight">
                            {{ errors.weight[0] }}
                        </small>
                    </div>
                    <div class="form-col-12 sm:form-col-6">
                        <label for="warranty" class="db-field-title">
                            {{ $t("label.warranty") }}
                        </label>
                        <input v-model="props.form.warranty" v-bind:class="errors.warranty ? 'invalid' : ''" type="text"
                            id="warranty" class="db-field-control">
                        <small class="db-field-alert" v-if="errors.warranty">
                            {{ errors.warranty[0] }}
                        </small>
                    </div>
                    <div class="form-col-12 sm:form-col-12">
                        <div class="relative group inline-block">
                            <label for="tags" class="db-field-title">{{ $t("label.tags") }} <i class="lab lab-fill-info lab-font-size-14"></i></label>
                            
                            <span class="min-w-[200px] w-full absolute bottom-full mb-2 hidden group-hover:block bg-gray-800 text-white text-sm rounded px-2 py-1">
                                {{ $t('message.tags_hint') }} 
                            </span>
                        </div>

                        <div>
                            <vue-tags-input id="tags" v-bind:class="errors.tags ? 'invalid-tag' : ''" placeholder=""
                                v-model="tag" :tags="props.form.convertTags"
                                @tags-changed="newTags => props.form.convertTags = newTags" />
                        </div>
                        <small class="db-field-alert" v-if="errors.tags">{{ errors.tags[0] }}</small>
                    </div>

                    <div class="form-col-12">
                        <div class="relative group inline-block">
                            <label for="search_terms" class="db-field-title">{{ $t("label.search_words") }} <i class="lab lab-fill-info lab-font-size-14"></i></label>

                            <span class="min-w-[200px] w-full absolute bottom-full mb-2 hidden group-hover:block bg-gray-800 text-white text-sm rounded px-2 py-1">
                                {{ $t('message.search_words_hint') }}
                            </span>
                        </div>

                        <textarea id="search_terms" rows="2" class="db-field-control" v-model="props.form.search_terms" :class="errors.search_terms ? 'invalid' : ''"></textarea>
                        <small class="db-field-alert" v-if="errors.search_terms">{{ errors.search_terms[0] }}</small>
                    </div>

                    <div class="form-col-12">
                        <label for="description" class="db-field-title">{{ $t("label.description") }}</label>
                        <div :class="errors.description ? 'invalid textarea-error-box-style' : ''">
                            <quill-editor id="description" v-model:value="props.form.description"
                                class="!h-40 textarea-border-radius" />
                        </div>
                        <small class="db-field-alert" v-if="errors.description">
                            {{ errors.description[0] }}
                        </small>
                    </div>

                    <div class="col-12">
                        <div class="flex flex-wrap gap-3 mt-4">
                            <button type="submit" :disabled="saving" class="db-btn py-2 text-white bg-primary disabled:opacity-50">
                                <i class="lab lab-fill-save"></i>
                                <span>{{ $t("label.save") }}</span>
                            </button>
                            <button type="button" :disabled="saving" class="modal-btn-outline modal-close" @click="reset">
                                <i class="lab lab-fill-close-circle"></i>
                                <span>{{ $t("button.close") }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
    </div>
</template>
<script>
import SmSidebarModalCreateComponent from "../components/buttons/SmSidebarModalCreateComponent";
import LoadingComponent from "../components/LoadingComponent";
import askEnum from "../../../enums/modules/askEnum";
import statusEnum from "../../../enums/modules/statusEnum";
import activityEnum from "../../../enums/modules/activityEnum";
import alertService from "../../../services/alertService";
import axios from "axios";
import appService from "../../../services/appService";
import VueTagsInput from "@sipec/vue3-tags-input";
import { quillEditor } from 'vue3-quill';
import { useCanvas } from "../../../composables/canvas";
import { productFormErrors } from "../../../services/productFormErrors.js";
import ProductVariantBuilderComponent from "./ProductVariantBuilderComponent.vue";


export default {
    name: "ProductCreateComponent",
    components: { SmSidebarModalCreateComponent, LoadingComponent, quillEditor, VueTagsInput, ProductVariantBuilderComponent },
    props: ['props'],
    data() {
        return {
            tag: "",
            loading: {
                isActive: false
            },
            enums: {
                statusEnum: statusEnum,
                askEnum: askEnum,
                activityEnum: activityEnum,
                statusEnumArray: {
                    [statusEnum.ACTIVE]: this.$t("label.active"),
                    [statusEnum.INACTIVE]: this.$t("label.inactive")
                },
                askEnumArray: {
                    [askEnum.YES]: this.$t("label.yes"),
                    [askEnum.NO]: this.$t("label.no")
                },
                activityEnumArray: {
                    [activityEnum.ENABLE]: this.$t("label.enable"),
                    [activityEnum.DISABLE]: this.$t("label.disable")
                }
            },
            errors: {},
            saveError: "",
            saving: false,
            productCategories: [],
            units: [],
            productBrands: [],
            brandQuickAdd: {
                open: false,
                name: "",
                saving: false,
                error: "",
            },
            taxes: [],
            barcodes: [],
        }
    },
    mounted() {
        this.loading.isActive = true;
        this.getSku();

        this.$store.dispatch('productCategory/depthTrees', {
        }).then((res) => {
            this.productCategories = res.data.data;
            this.loading.isActive = false;
        }).catch((error) => {
            this.loading.isActive = false;
        });

        this.loading.isActive = true;
        this.$store.dispatch('productBrand/lists', {
            order_column: 'id',
            order_type: 'asc'
        }).then((res) => {
            this.productBrands = res.data.data;
            this.loading.isActive = false;
        }).catch((error) => {
            this.loading.isActive = false;
        });

        this.loading.isActive = true;
        this.$store.dispatch('unit/lists', {
            order_column: 'id',
            order_type: 'asc'
        }).then((res) => {
            this.units = res.data.data;
            this.loading.isActive = false;
        }).catch((error) => {
            this.loading.isActive = false;
        });

        this.loading.isActive = true;
        this.$store.dispatch('tax/lists', {
            order_column: 'id',
            order_type: 'asc'
        }).then((res) => {
            this.taxes = res.data.data;
            this.loading.isActive = false;
        }).catch((error) => {
            this.loading.isActive = false;
        });

        this.loading.isActive = true;
        this.$store.dispatch('barcode/lists', {
            order_column: 'id',
            order_type: 'asc'
        }).then((res) => {
            this.barcodes = res.data.data;
            this.loading.isActive = false;
        }).catch((error) => {
            this.loading.isActive = false;
        });
    },
    computed: {
        displayLoading: function () {
            return { ...this.loading, isActive: this.saving || this.loading.isActive };
        },
        errorItems: function () {
            return Object.entries(this.errors).flatMap(([field, messages]) => messages.map(message => ({ field, message })));
        },
        addButton: function () {
            return { title: this.$t("button.add_product") }
        },
        // The same drawer adds and edits. Variants are chosen here only for
        // a new product; an existing one keeps its Variations tab.
        editing: function () {
            return this.$store?.getters?.['product/temp']?.isEditing === true;
        },
    },
    methods: {
        toggleBrandQuickAdd: function () {
            this.brandQuickAdd.open = !this.brandQuickAdd.open;
            this.brandQuickAdd.name = "";
            this.brandQuickAdd.error = "";
        },
        /**
         * Creates a brand without leaving the product form.
         *
         * Brand names are unique, so the common failure here is typing one that
         * already exists. That comes back as a 422 on `name` and is shown under
         * the input rather than as a toast, which would float away from the
         * field that caused it.
         */
        saveBrand: function () {
            const name = this.brandQuickAdd.name.trim();

            if (!name) {
                return;
            }

            this.brandQuickAdd.saving = true;
            this.brandQuickAdd.error = "";

            const fd = new FormData();
            fd.append("name", name);
            fd.append("status", statusEnum.ACTIVE);

            axios.post("/admin/setting/product-brand", fd).then((res) => {
                const brand = res.data.data;
                this.productBrands.push(brand);
                this.props.form.product_brand_id = brand.id;
                this.brandQuickAdd.open = false;
                this.brandQuickAdd.name = "";
                this.brandQuickAdd.saving = false;
                alertService.success(this.$t("menu.product_brands"));
            }).catch((err) => {
                this.brandQuickAdd.saving = false;
                const data = err.response && err.response.data ? err.response.data : {};
                this.brandQuickAdd.error = (data.errors && data.errors.name && data.errors.name[0])
                    || data.message
                    || this.$t("message.something_went_wrong");
            });
        },
        floatNumber(e) {
            return appService.floatNumber(e);
        },
        onlyNumber(e) {
            return appService.onlyNumber(e);
        },
        reset: function () {
            if (this.saving) return;
            useCanvas().closeCanvas('sidebar');
            this.$store.dispatch('product/reset').then().catch();
            this.errors = {};
            this.saveError = "";
            this.$refs.variantBuilder?.reset();
            this.$props.props.form = {
                name: "",
                sku: "",
                product_category_id: null,
                barcode_id: null,
                buying_price: "",
                selling_price: "",
                tax_id: [],
                product_brand_id: null,
                status: statusEnum.ACTIVE,
                can_purchasable: askEnum.NO,
                pos_only: askEnum.NO,
                show_stock_out: activityEnum.DISABLE,
                refundable: askEnum.NO,
                maximum_purchase_quantity: "",
                low_stock_quantity_warning: "",
                unit_id: null,
                weight: "",
                warranty: "",
                tags: "",
                convertTags: [],
                description: "",
                search_terms: "",
            };
            this.getSku();
        },
        getSku: function () {
            this.$store.dispatch("product/getSku").then((res) => {
                this.$props.props.form.sku = res.data.data.product_sku;
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
            });
        },
        focusError: function (field) {
            const id = field.split('.')[0];
            const form = this.$refs.productForm;
            const target = [...(form?.querySelectorAll('[id]') || [])].find(element => element.id === id);
            if (!target) return;
            const control = target.matches('input,textarea,select,button,[contenteditable="true"]')
                ? target : target.querySelector('input,textarea,select,button,[contenteditable="true"]');
            target.scrollIntoView({ block: 'center', behavior: 'smooth' });
            control?.focus({ preventScroll: true });
        },
        showSummary: function () {
            return this.$nextTick(() => {
                this.$refs.errorSummary?.focus({ preventScroll: true });
                this.$refs.errorSummary?.scrollIntoView({ block: 'start', behavior: 'smooth' });
            });
        },
        showSaveError: function (err) {
            const result = productFormErrors(err, this.$t('message.something_went_wrong'));
            this.errors = result.fields;
            this.saveError = result.message;
            return this.showSummary();
        },
        save: async function () {
            if (this.saving) return;
            // Present only while adding. "Has variants" with nothing ticked,
            // or a variant without a price, is stopped here with the same
            // summary a server refusal gets.
            const variants = this.$refs.variantBuilder;
            const problem = variants ? variants.check() : null;
            if (problem) {
                this.errors = { variations: [problem] };
                this.saveError = this.$t('product_form.not_saved');
                await this.showSummary();
                return;
            }
            this.saving = true;
            this.saveError = "";
            this.errors = {};
            this.loading.isActive = true;
            try {
                this.props.form.tags = JSON.stringify(this.props.form.convertTags);
                if (variants) {
                    this.props.form.variations = variants.payload();
                } else {
                    delete this.props.form.variations;
                }
                const tempId = this.$store.getters['product/temp'].temp_id;
                await this.$store.dispatch('product/save', this.props);
                variants?.reset();
                useCanvas().closeCanvas('sidebar');
                alertService.successFlip((tempId === null ? 0 : 1), this.$t('menu.products'));
                this.props.form = {
                    name: "",
                    sku: "",
                    product_category_id: null,
                    barcode_id: null,
                    buying_price: "",
                    selling_price: "",
                    tax_id: [],
                    product_brand_id: null,
                    status: statusEnum.ACTIVE,
                    can_purchasable: askEnum.NO,
                    pos_only: askEnum.NO,
                    show_stock_out: activityEnum.DISABLE,
                    refundable: askEnum.NO,
                    maximum_purchase_quantity: "",
                    low_stock_quantity_warning: "",
                    unit_id: null,
                    weight: "",
                    warranty: "",
                    tags: "",
                    convertTags: [],
                    description: "",
                    search_terms: "",
                };
                this.getSku();
                this.errors = {};
            } catch (err) {
                await this.showSaveError(err);
            } finally {
                this.saving = false;
                this.loading.isActive = false;
            }
        }
    }
}
</script>
