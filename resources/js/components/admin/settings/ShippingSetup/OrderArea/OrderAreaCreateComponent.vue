<template>
    <LoadingComponent :props="loading" />

    <SmModalCreateComponent :props="addButton" />

    <div id="modal" class="modal">
        <div class="modal-dialog">
            <div class="modal-header">
                <h3 class="modal-title">{{ $t("menu.order_area") }}</h3>
                <button class="modal-close fa-solid fa-xmark text-xl text-slate-400 hover:text-red-500"
                    @click="reset"></button>
            </div>
            <div class="modal-body">
                <form @submit.prevent="save">
                    <div class="form-row">
                        <div class="form-col-12 sm:form-col-6">
                            <label class="db-field-title required" for="state">{{
                                $t('label.district') }}</label>
                            <vue-select class="db-field-control" id="state"
                                v-bind:class="errors.state ? 'invalid' : ''" v-model="props.form.state"
                                :options="props.states" label-by="name"
                                value-by="name" :closeOnSelect="true" :searchable="true" :clearOnClose="true"
                                placeholder="--" search-placeholder="--" />
                            <small class="db-field-alert" v-if="errors.state">
                                {{ errors.state[0] }}
                            </small>
                        </div>

                        <!-- Only some thanas of the district (a city charge);
                             left empty the charge is for the whole district. -->
                        <div class="form-col-12">
                            <label class="db-field-title" for="order-area-thanas">{{ $t('label.area_thanas') }}</label>
                            <vue-select class="db-field-control f-b-custom-select !h-auto min-h-[40px]" id="order-area-thanas"
                                :key="'thanas-' + (props.form.state || '')" :class="errors.city ? 'invalid' : ''"
                                :modelValue="chosenThanas" :options="thanaOptions" label-by="label" value-by="name" multiple taggable :disabled="!props.form.state"
                                :closeOnSelect="false" :searchable="true" :clearOnClose="true"
                                :placeholder="$t('label.area_thanas_all')" search-placeholder="--"
                                @update:modelValue="setThanas($event)" />
                            <small class="block text-xs mt-1">{{ $t('label.area_thanas_help') }}</small>
                            <small class="db-field-alert" v-if="errors.city">{{ errors.city[0] }}</small>
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label class="db-field-title required" for="shipping_cost">{{
                                $t('label.shipping_cost') }}
                            </label>
                            <input v-on:keypress="floatNumber($event)" type="text" v-model="props.form.shipping_cost"
                                :class="errors.shipping_cost ? 'invalid' : ''" class="db-field-control">
                            <small class="db-field-alert" v-if="errors.shipping_cost">
                                {{ errors.shipping_cost[0] }}
                            </small>
                        </div>

                        <div class="form-col-12 sm:form-col-6">
                            <label class="db-field-title required" for="active">{{ $t('label.status') }}</label>
                            <div class="db-field-radio-group">
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input :value="enums.statusEnum.ACTIVE" v-model="props.form.status" id="active"
                                            type="radio" class="custom-radio-field">
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label for="active" class="db-field-label">{{ $t('label.active') }}</label>
                                </div>
                                <div class="db-field-radio">
                                    <div class="custom-radio">
                                        <input :value="enums.statusEnum.INACTIVE" v-model="props.form.status"
                                            type="radio" id="inactive" class="custom-radio-field">
                                        <span class="custom-radio-span"></span>
                                    </div>
                                    <label for="inactive" class="db-field-label">{{ $t('label.inactive') }}</label>
                                </div>
                            </div>
                        </div>

                        <div class="form-col-12">
                            <div class="modal-btns">
                                <button type="button" class="modal-btn-outline modal-close" @click="reset">
                                    <i class="lab lab-fill-close-circle"></i>
                                    <span>{{ $t("button.close") }}</span>
                                </button>

                                <button type="submit" class="db-btn py-2 text-white bg-primary">
                                    <i class="lab lab-fill-save"></i>
                                    <span>{{ $t("button.save") }}</span>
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
import appService from "../../../../../services/appService";
import alertService from "../../../../../services/alertService";
import LoadingComponent from "../../../components/LoadingComponent";
import statusEnum from "../../../../../enums/modules/statusEnum";
import SmModalCreateComponent from "../../../components/buttons/SmModalCreateComponent";
import bdDistricts from "../../../../../data/bdDistricts";
import { thanasOf, thanaOptions } from "../../../../../data/bdThanas";
import { areaThanas } from "../../../../../services/deliveryArea";

export default {
    name: "OrderAreaCreateComponent",
    components: { LoadingComponent, SmModalCreateComponent },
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
                    [statusEnum.INACTIVE]: this.$t("label.inactive")
                }
            },
            errors: {},

        }
    },
    computed: {
        addButton: function () {
            return { title: this.$t("button.add_order_area") }
        },
        thanas: function () {
            return thanasOf(this.props.form.state);
        },
        thanaOptions: function () {
            return thanaOptions(this.props.form.state);
        },
        // The area's thanas of this district; another district's are dropped.
        chosenThanas: function () {
            return areaThanas(this.props.form.city).filter((thana) => this.thanas.includes(thana));
        },
    },
    mounted() {
        this.props.states = bdDistricts;
    },
    methods: {
        floatNumber(e) {
            return appService.floatNumber(e);
        },
        setThanas: function (value) {
            this.props.form.city = (value || []).join(', ');
        },

        reset: function () {
            appService.modalHide();
            this.$store.dispatch("orderArea/reset").then().catch();
            this.errors = {};
            this.$props.props.form = {
                country: 'Bangladesh',
                state: null,
                city: '',
                shipping_cost: "",
                status: statusEnum.ACTIVE,
            };
            this.$props.props.flag = this.flag;
            this.$props.props.states = bdDistricts;
        },
        save: function () {
            try {
                this.props.form.country = 'Bangladesh';
                this.props.form.city = this.chosenThanas.join(', ');
                const tempId = this.$store.getters["orderArea/temp"].temp_id;
                this.loading.isActive = true;
                this.$store.dispatch("orderArea/save", this.props).then((res) => {
                    appService.modalHide();
                    this.loading.isActive = false;
                    alertService.successFlip(tempId === null ? 0 : 1, this.$t("menu.order_area"));
                    this.props.form = {
                        country: 'Bangladesh',
                        state: null,
                        city: '',
                        shipping_cost: "",
                        status: statusEnum.ACTIVE,
                    };
                    this.$props.props.states = bdDistricts;
                    this.errors = {};
                }).catch((err) => {
                    this.loading.isActive = false;
                    this.errors = err.response.data.errors;
                });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        },
    }
}
</script>