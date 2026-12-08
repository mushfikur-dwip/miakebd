<template>
    <LoadingComponent :props="loading" />
    <SmSidebarModalCreateComponent :props="addButton" />

    <div
        id="sidebar"
        @click.self="reset"
        class="fixed inset-0 z-50 bg-black/50 duration-500 transition-all invisible opacity-0"
    >
        <div
            class="w-full max-w-xl h-screen overflow-x-hidden thin-scrolling bg-white ms-auto ltr:translate-x-full rtl:-translate-x-full"
        >
            <div class="drawer-header">
                <h3 class="drawer-title">{{ $t("menu.employees") }}</h3>
                <button
                    class="fa-solid fa-xmark close-btn"
                    @click="reset"
                ></button>
            </div>
            <div class="drawer-body">
                <form @submit.prevent="save">
                    <div class="form-row">
                        <div class="form-col-12 sm:form-col-6">
                            <label for="name" class="db-field-title required">{{
                                $t("label.name")
                            }}</label>
                            <input
                                v-model="props.form.name"
                                v-bind:class="errors.name ? 'invalid' : ''"
                                type="text"
                                id="name"
                                class="db-field-control"
                            />
                            <small class="db-field-alert" v-if="errors.name">{{
                                errors.name[0]
                            }}</small>
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label
                                for="email"
                                class="db-field-title required"
                                >{{ $t("label.email") }}</label
                            >
                            <input
                                v-model="props.form.email"
                                v-bind:class="errors.email ? 'invalid' : ''"
                                type="text"
                                id="email"
                                class="db-field-control"
                            />
                            <small class="db-field-alert" v-if="errors.email">{{
                                errors.email[0]
                            }}</small>
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label for="phone" class="db-field-title">{{
                                $t("label.phone")
                            }}</label>
                            <div
                                :class="errors.phone ? 'invalid' : ''"
                                class="db-field-control flex items-center"
                            >
                                <div class="w-fit flex-shrink-0 px-2">
                                    <span class="flex items-center gap-1">
                                        <span
                                            class="whitespace-nowrap flex-shrink-0 text-xs"
                                            >+880</span
                                        >
                                    </span>
                                </div>
                                <input
                                    v-model="props.form.phone"
                                    v-on:keypress="phoneNumber($event)"
                                    v-bind:class="errors.phone ? 'invalid' : ''"
                                    type="text"
                                    id="phone"
                                    class="pl-2 text-sm w-full h-full"
                                />
                            </div>

                            <small class="db-field-alert" v-if="errors.phone">
                                {{ errors.phone[0] }}
                            </small>
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label
                                class="db-field-title required"
                                for="active"
                                >{{ $t("label.status") }}</label
                            >
                            <div class="db-field-radio-group">
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input
                                            :value="enums.statusEnum.ACTIVE"
                                            v-model="props.form.status"
                                            id="active"
                                            type="radio"
                                            class="custom-radio-field"
                                        />
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label
                                        for="active"
                                        class="db-field-label"
                                        >{{ $t("label.active") }}</label
                                    >
                                </div>
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input
                                            :value="enums.statusEnum.INACTIVE"
                                            v-model="props.form.status"
                                            type="radio"
                                            id="inactive"
                                            class="custom-radio-field"
                                        />
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label
                                        for="inactive"
                                        class="db-field-label"
                                        >{{ $t("label.inactive") }}</label
                                    >
                                </div>
                            </div>
                            <small
                                class="db-field-alert"
                                v-if="errors.status"
                                >{{ errors.status[0] }}</small
                            >
                        </div>

                        <!-- No password for an employee who exists only to be
                             credited with sales and will never sign in. -->
                        <div class="form-col-12 sm:form-col-6" v-if="props.form.can_login !== false">
                            <label
                                for="password"
                                class="db-field-title required"
                                >{{ $t("label.password") }}</label
                            >
                            <input
                                v-model="props.form.password"
                                v-bind:class="errors.password ? 'invalid' : ''"
                                type="password"
                                id="password"
                                class="db-field-control"
                                autocomplete="off"
                            />
                            <small
                                class="db-field-alert"
                                v-if="errors.password"
                                >{{ errors.password[0] }}</small
                            >
                        </div>

                        <div class="form-col-12 sm:form-col-6" v-if="props.form.can_login !== false">
                            <label
                                for="password_confirmation"
                                class="db-field-title required"
                                >{{ $t("label.password_confirmation") }}</label
                            >
                            <input
                                v-model="props.form.password_confirmation"
                                v-bind:class="
                                    errors.password_confirmation
                                        ? 'invalid'
                                        : ''
                                "
                                type="password"
                                id="password_confirmation"
                                class="db-field-control"
                                autocomplete="off"
                            />
                            <small
                                class="db-field-alert"
                                v-if="errors.password_confirmation"
                                >{{ errors.password_confirmation[0] }}</small
                            >
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label
                                for="role_id"
                                class="db-field-title required"
                                >{{ $t("label.role") }}</label
                            >
                            <vue-select
                                class="db-field-control f-b-custom-select"
                                id="role_id"
                                v-bind:class="errors.role_id ? 'invalid' : ''"
                                v-model="props.form.role_id"
                                :options="roles"
                                label-by="name"
                                value-by="id"
                                :closeOnSelect="true"
                                :searchable="true"
                                :clearOnClose="true"
                                placeholder="--"
                                search-placeholder="--"
                            />
                            <small
                                class="db-field-alert"
                                v-if="errors.role_id"
                                >{{ errors.role_id[0] }}</small
                            >
                        </div>

                        <!-- Login access: a real account, or a name kept only so
                             the till can credit sales to it ("Sale By"). -->
                        <div class="form-col-12">
                            <label class="db-field-title">{{ $t("label.login_access") }}</label>
                            <div class="db-field-radio-group !flex-col !items-start gap-2">
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input
                                            :value="true"
                                            v-model="props.form.can_login"
                                            id="can_login_yes"
                                            type="radio"
                                            class="custom-radio-field"
                                        />
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label for="can_login_yes" class="db-field-label">{{ $t("label.can_login") }}</label>
                                </div>
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input
                                            :value="false"
                                            v-model="props.form.can_login"
                                            id="can_login_no"
                                            type="radio"
                                            class="custom-radio-field"
                                        />
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label for="can_login_no" class="db-field-label">{{ $t("label.sales_tracking_only") }}</label>
                                </div>
                            </div>
                            <small class="db-field-alert" v-if="errors.can_login">{{ errors.can_login[0] }}</small>
                        </div>

                        <!-- Branch access: the branches this employee may work in.
                             Nothing ticked keeps every branch open, as before. -->
                        <div class="form-col-12">
                            <label class="db-field-title">{{ $t("label.branch_access") }}</label>
                            <p class="text-xs text-gray-500 mb-2">{{ $t("label.branch_access_help") }}</p>
                            <div class="flex flex-wrap gap-2">
                                <label
                                    v-for="outlet in outlets"
                                    :key="outlet.id"
                                    class="branch-pick inline-flex items-center gap-2 px-3 py-1.5 rounded-lg border cursor-pointer text-sm select-none transition"
                                    :class="isPicked(outlet.id) ? 'border-primary bg-primary/10 text-primary' : 'border-gray-200 bg-white text-heading hover:border-primary'"
                                >
                                    <input type="checkbox" class="accent-primary" :value="outlet.id" v-model="props.form.outlet_ids" />
                                    <span>{{ outlet.name }}</span>
                                </label>
                                <span v-if="outlets.length === 0" class="text-sm text-gray-500">--</span>
                            </div>
                            <p class="text-xs mt-2" :class="isPicked() ? 'text-heading font-medium' : 'text-gray-500'">
                                {{ branchSummary }}
                            </p>
                            <small class="db-field-alert" v-if="errors.outlet_ids">{{ errors.outlet_ids[0] }}</small>
                        </div>

                        <div class="form-col-12">
                            <div class="flex flex-wrap gap-3 mt-4">
                                <button
                                    type="submit"
                                    class="db-btn py-2 text-white bg-primary"
                                >
                                    <i class="lab lab-fill-save"></i>
                                    <span>{{ $t("label.save") }}</span>
                                </button>
                                <button
                                    type="button"
                                    class="modal-btn-outline modal-close"
                                    @click="reset"
                                >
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
import statusEnum from "../../../enums/modules/statusEnum";
import alertService from "../../../services/alertService";
import appService from "../../../services/appService";
import { useCanvas } from "../../../composables/canvas";

export default {
    name: "EmployeeCreateComponent",
    components: { SmSidebarModalCreateComponent, LoadingComponent },
    props: ["props"],
    data() {
        return {
            loading: {
                isActive: false,
            },
            enums: {
                statusEnum: statusEnum,
                statusEnumArray: {
                    [statusEnum.ACTIVE]: this.$t("label.active"),
                    [statusEnum.INACTIVE]: this.$t("label.inactive"),
                },
            },
            errors: {},
        };
    },
    computed: {
        roles: function () {
            return this.$store.getters["role/lists"];
        },
        outlets: function () {
            return this.$store.getters["outlet/lists"] || [];
        },
        addButton: function () {
            return { title: this.$t("button.add_employee") };
        },
        // What the ticks add up to, in words, under the branch list.
        branchSummary: function () {
            const picked = this.props.form.outlet_ids || [];
            if (picked.length === 0) {
                return this.$t("label.all_branches");
            }
            return this.outlets
                .filter((outlet) => picked.includes(outlet.id))
                .map((outlet) => outlet.name)
                .join(", ");
        },
    },
    mounted() {
        this.loading.isActive = true;
        this.$store.dispatch("role/lists", {
            order_column: "id",
            order_type: "asc",
            excepts: "1|2",
        });
        // The branches to tick. Someone allowed to manage employees but not
        // to read branches gets an empty list and the section stays harmless.
        this.$store.dispatch("outlet/lists", {
            paginate: 0,
            order_column: "id",
            order_type: "asc",
            status: statusEnum.ACTIVE,
        }).then().catch(() => {});

        // Set Default Bangladesh Country Code
        this.props.form.country_code = "+880";
        if (!Array.isArray(this.props.form.outlet_ids)) {
            this.props.form.outlet_ids = [];
        }
        if (typeof this.props.form.can_login === "undefined") {
            this.props.form.can_login = true;
        }

        this.loading.isActive = false;
    },
    methods: {
        phoneNumber(e) {
            return appService.phoneNumber(e);
        },
        // With an id: is that branch ticked. Without: is anything ticked.
        isPicked: function (id) {
            const picked = this.props.form.outlet_ids || [];
            return typeof id === "undefined" ? picked.length > 0 : picked.includes(id);
        },
        reset: function () {
            useCanvas().closeCanvas("sidebar");
            this.$store.dispatch("employee/reset");
            this.errors = {};
            this.$props.props.form = {
                name: "",
                email: "",
                phone: "",
                password: "",
                password_confirmation: "",
                status: statusEnum.ACTIVE,
                role_id: null,
                country_code: "+880",
                outlet_ids: [],
                can_login: true,
            };
        },
        save: function () {
            try {
                const tempId = this.$store.getters["employee/temp"].temp_id;
                this.loading.isActive = true;
                this.$store
                    .dispatch("employee/save", this.props)
                    .then((res) => {
                        useCanvas().closeCanvas("sidebar");
                        this.loading.isActive = false;
                        alertService.successFlip(
                            tempId === null ? 0 : 1,
                            this.$t("menu.employees")
                        );
                        this.props.form = {
                            name: "",
                            email: "",
                            phone: "",
                            password: "",
                            password_confirmation: "",
                            status: statusEnum.ACTIVE,
                            role_id: null,
                            country_code: "+880",
                            outlet_ids: [],
                            can_login: true,
                        };
                        this.errors = {};
                    })
                    .catch((err) => {
                        this.loading.isActive = false;
                        this.errors = err.response.data.errors;
                    });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        },
    },
};
</script>
