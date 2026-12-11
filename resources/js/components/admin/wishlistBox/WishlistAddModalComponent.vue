<template>
    <div id="wishlistAddModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50" @click.self="close">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-lg mx-4 max-h-[92vh] overflow-y-auto"
            role="dialog" aria-modal="true" aria-labelledby="wishlistAddTitle">
            <div class="p-5 border-b border-gray-200 flex items-center justify-between gap-4">
                <h3 id="wishlistAddTitle" class="text-xl font-bold">{{ $t('wishlist_box.add_title') }}</h3>
                <button type="button" @click="close" class="text-gray-400 hover:text-gray-600" :aria-label="$t('button.close')">
                    <i class="lab lab-line-cross lab-font-size-22"></i>
                </button>
            </div>

            <form @submit.prevent="submit" class="p-5 flex flex-col gap-4">
                <!-- The customer: picked from the shop's own list as the name
                     or number is typed, or simply typed - someone asking at
                     the counter needs no account. -->
                <div class="relative">
                    <label for="wishCustomerName" class="text-sm font-medium mb-2 block">
                        {{ $t('wishlist_box.customer_name') }} <span class="text-red-500">*</span>
                    </label>
                    <input id="wishCustomerName" ref="customerName" v-model="form.customer_name" type="text" autocomplete="off"
                        :placeholder="$t('wishlist_box.customer_placeholder')"
                        class="w-full h-11 px-4 rounded-lg border outline-none focus:border-primary"
                        :class="errors.customer_name || errors.user_id ? 'border-red-400' : 'border-gray-200'"
                        @input="customerTyped" />
                    <ul v-if="customerOptions.length > 0" id="wishCustomerOptions"
                        class="absolute z-10 left-0 right-0 mt-1 max-h-56 overflow-y-auto rounded-lg border border-[#EFF0F6] bg-white shadow-lg">
                        <li v-for="option in customerOptions" :key="option.id">
                            <button type="button" class="w-full text-left px-4 py-2 hover:bg-gray-50" @click="pickCustomer(option)">
                                <span class="block text-sm font-medium text-heading">{{ option.name }}</span>
                                <span class="block text-xs text-gray-500" dir="ltr">{{ option.phone }}</span>
                            </button>
                        </li>
                    </ul>
                    <small v-if="customer" class="block mt-1 text-xs text-emerald-600">
                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                        {{ $t('wishlist_box.picked_customer') }}
                    </small>
                    <small v-else class="block mt-1 text-xs text-gray-500">{{ $t('wishlist_box.typed_hint_customer') }}</small>
                    <small class="db-field-alert" v-if="errors.customer_name">{{ errors.customer_name[0] }}</small>
                    <small class="db-field-alert" v-if="errors.user_id">{{ errors.user_id[0] }}</small>
                </div>

                <div>
                    <label for="wishCustomerPhone" class="text-sm font-medium mb-2 block">{{ $t('wishlist_box.customer_phone') }}</label>
                    <input id="wishCustomerPhone" v-model="form.customer_phone" type="tel" inputmode="tel" autocomplete="off" dir="ltr"
                        :disabled="!!customer" placeholder="01XXXXXXXXX"
                        class="w-full h-11 px-4 rounded-lg border outline-none focus:border-primary disabled:bg-gray-100 disabled:text-gray-500"
                        :class="errors.customer_phone ? 'border-red-400' : 'border-gray-200'" />
                    <small class="db-field-alert" v-if="errors.customer_phone">{{ errors.customer_phone[0] }}</small>
                </div>

                <!-- The product: picked from the catalogue as it is typed or
                     scanned, or typed as a name - what a customer asks for is
                     often something the shop does not stock yet. -->
                <div class="relative">
                    <label for="wishProductName" class="text-sm font-medium mb-2 block">
                        {{ $t('wishlist_box.product_name') }} <span class="text-red-500">*</span>
                    </label>
                    <input id="wishProductName" v-model="form.product_name" type="text" autocomplete="off"
                        :placeholder="$t('wishlist_box.product_placeholder')"
                        class="w-full h-11 px-4 rounded-lg border outline-none focus:border-primary"
                        :class="errors.product_name || errors.product_id ? 'border-red-400' : 'border-gray-200'"
                        @input="productTyped" />
                    <ul v-if="productOptions.length > 0" id="wishProductOptions"
                        class="absolute z-10 left-0 right-0 mt-1 max-h-56 overflow-y-auto rounded-lg border border-[#EFF0F6] bg-white shadow-lg">
                        <li v-for="option in productOptions" :key="option.id">
                            <button type="button" class="w-full text-left px-4 py-2 hover:bg-gray-50" @click="pickProduct(option)">
                                <span class="block text-sm font-medium text-heading">{{ option.name }}</span>
                                <span class="block text-xs text-gray-500">{{ option.sku }}</span>
                            </button>
                        </li>
                    </ul>
                    <small v-if="product" class="block mt-1 text-xs text-emerald-600">
                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                        {{ $t('wishlist_box.picked_product') }}
                    </small>
                    <small v-else class="block mt-1 text-xs text-gray-500">{{ $t('wishlist_box.typed_hint_product') }}</small>
                    <small class="db-field-alert" v-if="errors.product_name">{{ errors.product_name[0] }}</small>
                    <small class="db-field-alert" v-if="errors.product_id">{{ errors.product_id[0] }}</small>
                </div>

                <div>
                    <label for="wishNote" class="text-sm font-medium mb-2 block">{{ $t('wishlist_box.note') }}</label>
                    <textarea id="wishNote" v-model="form.note" rows="2" maxlength="500"
                        :placeholder="$t('wishlist_box.note_placeholder')"
                        class="w-full px-4 py-3 rounded-lg border border-gray-200 outline-none focus:border-primary"></textarea>
                    <small class="db-field-alert" v-if="errors.note">{{ errors.note[0] }}</small>
                </div>

                <div class="flex gap-3">
                    <button type="button" @click="close"
                        class="flex-1 py-2.5 px-4 rounded-lg border border-gray-300 text-gray-700 font-semibold transition hover:bg-gray-50">
                        {{ $t('button.cancel') }}
                    </button>
                    <button type="submit" id="wishSave" :disabled="saving"
                        class="flex-1 py-2.5 px-4 rounded-lg bg-primary text-white font-semibold transition hover:bg-primary/90 disabled:opacity-50">
                        <span v-if="!saving">{{ $t('wishlist_box.save') }}</span>
                        <span v-else>{{ $t('wishlist_box.saving') }}</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<script>
import alertService from "../../../services/alertService";

// The Wishlist Box's "add a wish by hand". The customer and the product are
// each either picked from the shop's own lists (sent as an id) or typed (sent
// as a name): a walk-in may have no account, and what they ask for may be
// something the shop does not stock.
export default {
    name: "WishlistAddModalComponent",
    emits: ["close", "saved"],
    data() {
        return {
            form: {
                customer_name: "",
                customer_phone: "",
                product_name: "",
                note: "",
            },
            // The suggestion that was picked, while the name still says so.
            customer: null,
            product: null,
            customerOptions: [],
            productOptions: [],
            errors: {},
            saving: false,
            customerTimer: null,
            productTimer: null,
        };
    },
    mounted() {
        if (this.$refs.customerName) {
            this.$refs.customerName.focus();
        }
    },
    methods: {
        close: function () {
            clearTimeout(this.customerTimer);
            clearTimeout(this.productTimer);
            this.$emit("close");
        },
        // Typing over a picked name lets go of the pick: the box now says
        // something else, and that is what must be saved.
        customerTyped: function () {
            if (this.customer && this.form.customer_name !== this.customer.name) {
                this.customer = null;
            }

            clearTimeout(this.customerTimer);
            this.customerTimer = setTimeout(() => this.findCustomers(), 300);
        },
        findCustomers: function () {
            const term = this.form.customer_name.trim();

            if (term.length < 2 || this.customer) {
                this.customerOptions = [];

                return Promise.resolve();
            }

            return this.$store
                .dispatch("wishlistBox/customers", term)
                .then((res) => {
                    // An answer for letters that have since been typed over
                    // is dropped.
                    if (this.form.customer_name.trim() === term) {
                        this.customerOptions = res.data.data || [];
                    }
                })
                .catch(() => {
                    this.customerOptions = [];
                });
        },
        pickCustomer: function (option) {
            this.customer = option;
            this.form.customer_name = option.name;
            this.form.customer_phone = option.phone || "";
            this.customerOptions = [];
        },
        productTyped: function () {
            if (this.product && this.form.product_name !== this.product.name) {
                this.product = null;
            }

            clearTimeout(this.productTimer);
            this.productTimer = setTimeout(() => this.findProducts(), 300);
        },
        findProducts: function () {
            const term = this.form.product_name.trim();

            if (term.length < 2 || this.product) {
                this.productOptions = [];

                return Promise.resolve();
            }

            return this.$store
                .dispatch("wishlistBox/products", term)
                .then((res) => {
                    if (this.form.product_name.trim() === term) {
                        this.productOptions = res.data.data || [];
                    }
                })
                .catch(() => {
                    this.productOptions = [];
                });
        },
        pickProduct: function (option) {
            this.product = option;
            this.form.product_name = option.name;
            this.productOptions = [];
        },
        // A pick goes by id and the shop fills in the name; anything typed
        // goes as the name.
        payload: function () {
            const payload = {};

            if (this.customer) {
                payload.user_id = this.customer.id;
            } else {
                payload.customer_name = this.form.customer_name.trim();

                if (this.form.customer_phone.trim() !== "") {
                    payload.customer_phone = this.form.customer_phone.trim();
                }
            }

            if (this.product) {
                payload.product_id = this.product.id;
            } else {
                payload.product_name = this.form.product_name.trim();
            }

            if (this.form.note.trim() !== "") {
                payload.note = this.form.note.trim();
            }

            return payload;
        },
        submit: function () {
            this.saving = true;
            this.errors = {};

            this.$store
                .dispatch("wishlistBox/save", this.payload())
                .then((res) => {
                    this.saving = false;
                    this.$emit("saved", res.data.data);
                })
                .catch((err) => {
                    this.saving = false;
                    // A network failure has no response and a gateway error
                    // page no data: either is said out loud instead.
                    const data = err && err.response && err.response.data;

                    if (data && data.errors) {
                        this.errors = data.errors;
                    } else {
                        alertService.downloadError(err);
                    }
                });
        },
    },
};
</script>
