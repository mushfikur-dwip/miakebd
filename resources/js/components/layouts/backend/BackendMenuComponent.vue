<template>
    <aside class="db-sidebar">
        <div class="db-sidebar-header">
            <router-link class="w-24" :to="{ name: 'frontend.home' }">
                <img :src="setting.theme_logo" alt="logo" />
            </router-link>
            <button
                @click="closeSidebar"
                class="fa-solid fa-xmark xmark-btn close-db-menu"
            ></button>
        </div>
        <nav class="db-sidebar-nav">
            <ul
                class="db-sidebar-nav-list"
                v-if="menus.length > 0"
                v-for="menu in menus"
                :key="menu"
            >
                <li
                    class="db-sidebar-nav-item"
                    v-if="menu.url === '#'"
                    @click.prevent="sidebarActive($event)"
                >
                    <a href="javascript:void(0);" class="db-sidebar-nav-title">
                        {{ $t("menu." + menu.language) }}
                    </a>
                </li>

                <li
                    class="db-sidebar-nav-item"
                    v-else
                    @click.prevent="sidebarActive($event)"
                >
                    <router-link
                        :to="'/admin/' + menu.url"
                        class="db-sidebar-nav-menu"
                    >
                        <i class="text-sm" :class="menu.icon"></i>
                        <span class="text-base flex-auto">{{
                            $t("menu." + menu.language)
                        }}</span>
                    </router-link>
                </li>

                <li
                    class="db-sidebar-nav-item"
                    v-if="menu.children"
                    v-for="children in menu.children"
                    @click.prevent="sidebarActive($event)"
                >
                    <router-link
                        :to="'/admin/' + children.url"
                        class="db-sidebar-nav-menu"
                    >
                        <i class="text-sm" :class="children.icon"></i>
                        <span class="text-base flex-auto">{{
                            $t("menu." + children.language)
                        }}</span>
                    </router-link>
                </li>
            </ul>
        </nav>
    </aside>
</template>

<script>
// Font Awesome + Public Sans. Loaded here rather than in app.js so the shop
// does not download the admin panel's stylesheets.
import "../../../adminAssets";
// Puts `menu.attendance` into i18n. The label cannot live in languages/*.json:
// en.json is in the chunk every shopper downloads, and attendance is staff
// only. See components/admin/attendance/attendanceMenuLabel.js.
import "../../admin/attendance/attendanceMenu";
import appService from "../../../services/appService";
export default {
    name: "BackendMenuComponent",
    data: function () {
        return {
            activeParentId: 1,
            activeChildId: 0,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"];
        },
        menus: function () {
            return this.$store.getters.authMenu;
        },
    },

    mounted() {
        this.defaultSidebarActive();
    },
    methods: {
        sidebarActive: function (e) {
            const activeMenu = document.querySelector(
                ".db-sidebar-nav-item.active"
            );
            if (activeMenu) {
                activeMenu.classList.remove("active");
            }
            e?.currentTarget?.classList?.add("active");
        },
        defaultSidebarActive: function () {
            if (
                document
                    ?.querySelector(".db-sidebar-nav-menu")
                    ?.classList?.contains("active")
            ) {
                document
                    ?.querySelector(".db-sidebar-nav-menu")
                    ?.parentElement?.classList?.add("active");
            } else {
                document
                    ?.querySelector(".router-link-exact-active")
                    ?.parentElement?.classList?.add("active");
            }
        },
        closeSidebar: function () {
            return appService.closeSidebar();
        },
    },
};
</script>
