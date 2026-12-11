import { createRouter, createWebHistory } from "vue-router";
import axios from "axios";
import { createAccessRefresher, routeDenied } from "../services/accessRefresh";
// Lazy: the dashboard renders three <apexchart> children, so a static import
// puts the whole chart library in the bundle every storefront visitor loads.
// ExceptionComponent and NotFoundComponent stay eager — they are small and need
// to render instantly when something has already gone wrong.
const DashboardComponent = () =>
    import("../components/admin/dashboard/DashboardComponent");
import ExceptionComponent from "../components/exception/ExceptionComponent.vue";
import NotFoundComponent from "../components/exception/NotFoundComponent.vue";
import ENV from "../config/env";
import appService from "../services/appService";
import store, { registerAdminModules } from "../store";
import pixelService from "../services/pixelService";
import orderBridge from "../services/orderBridge";
import administratorRoutes from "./modules/administratorRoutes";
import attendanceRoutes from "./modules/attendanceRoutes";
import authRoutes from "./modules/authRoutes";
import blogRoutes from "./modules/blogRoutes";
import couponRoutes from "./modules/couponRoutes";
import creditBalanceReportRoutes from "./modules/creditBalanceReportRoutes";
import customerRoutes from "./modules/customerRoutes";
import customerMessageRoutes from "./modules/customerMessageRoutes";
import customerFollowUpRoutes from "./modules/customerFollowUpRoutes";
import incompleteOrderRoutes from "./modules/incompleteOrderRoutes";
import searchLogRoutes from "./modules/searchLogRoutes";
import adviserRoutes from "./modules/adviserRoutes";
import priceSheetRoutes from "./modules/priceSheetRoutes";
import wishlistBoxRoutes from "./modules/wishlistBoxRoutes";
import damageRoutes from "./modules/damageRoutes";
import employeeRoutes from "./modules/employeeRoutes";
import frontendRoutes from "./modules/frontendRoutes";
import onlineOrderRoutes from "./modules/onlineOrderRoutes";
import posOrderRoutes from "./modules/posOrderRoutes";
import posRoutes from "./modules/posRoutes";
import ProductSectionRoutes from "./modules/ProductSectionRoutes";
import productsReportRoutes from "./modules/productsReportRoutes";
import productsRoutes from "./modules/productsRoutes";
import profileRoutes from "./modules/profileRoutes";
import PromotionRoutes from "./modules/PromotionRoutes";
import CampaignRoutes from "./modules/CampaignRoutes";
import purchaseRoutes from "./modules/purchaseRoutes";
import pushNotificationRoutes from "./modules/pushNotificationRoutes";
import returnAndRefundRoutes from "./modules/returnAndRefundRoutes";
import returnOrderRoutes from "./modules/returnOrderRoutes";
import reviewRoutes from "./modules/reviewRoutes";
import salesReportRoutes from "./modules/salesReportRoutes";
import settingRoutes from "./modules/settingRoutes";
import stockRoutes from "./modules/stockRoutes";
import cashCalculationRoutes from "./modules/cashCalculationRoutes";
import storeSalesReportRoutes from "./modules/storeSalesReportRoutes";
import subscriberRoutes from "./modules/subscriberRoutes";
import transactionRoutes from "./modules/transactionRoutes";
import mobileSectionRoutes from "./modules/mobileSectionRoutes";

// The homepage is "/" itself (frontendRoutes). It used to redirect to /home,
// which put a second homepage URL in every address bar and shared link.
const baseRoutes = [
    {
        path: "/:pathMatch(.*)*",
        name: "route.notFound",
        component: NotFoundComponent,
        meta: {
            isFrontend: true,
        },
    },
    {
        path: "/exception",
        name: "route.exception",
        component: ExceptionComponent,
    },
    {
        path: "/admin/dashboard",
        component: DashboardComponent,
        name: "admin.dashboard",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "dashboard",
            breadcrumb: "dashboard",
        },
    },
];

const routes = baseRoutes.concat(
    frontendRoutes,
    authRoutes,
    settingRoutes,
    profileRoutes,
    productsRoutes,
    administratorRoutes,
    customerRoutes,
    customerMessageRoutes,
    customerFollowUpRoutes,
    incompleteOrderRoutes,
    searchLogRoutes,
    adviserRoutes,
    priceSheetRoutes,
    wishlistBoxRoutes,
    employeeRoutes,
    attendanceRoutes,
    transactionRoutes,
    salesReportRoutes,
    storeSalesReportRoutes,
    creditBalanceReportRoutes,
    pushNotificationRoutes,
    productsRoutes,
    couponRoutes,
    PromotionRoutes,
    CampaignRoutes,
    ProductSectionRoutes,
    purchaseRoutes,
    stockRoutes,
    cashCalculationRoutes,
    returnOrderRoutes,
    damageRoutes,
    onlineOrderRoutes,
    productsReportRoutes,
    posOrderRoutes,
    posRoutes,
    returnAndRefundRoutes,
    subscriberRoutes,
    reviewRoutes,
    mobileSectionRoutes,
    blogRoutes
);

const permission = store.getters.authPermission;
appService.recursiveRouter(routes, permission);

// The sidebar and page permissions this browser saved at sign-in can be out
// of date: a permission the owner gave a role never reached anyone already
// signed in. Fetched again once per page load, and when a page is refused.
const refreshAccess = createAccessRefresher({
    get: (url) => axios.get(url),
    commit: (data) => store.commit("authAccess", data),
    apply: (fresh) => appService.recursiveRouter(routes, fresh),
});

const API_URL = ENV.API_URL;
const router = createRouter({
    linkActiveClass: "active",
    mode: "history",
    history: createWebHistory(),
    routes,
    scrollBehavior() {
        return { left: 0, top: 0 };
    },
});

router.beforeEach(async (to, from, next) => {
    // The admin store modules are not in the storefront bundle (see
    // store/index.js). Registering them here, before the route resolves, means
    // an admin screen never runs against a module that is not there yet.
    // Anything that is not explicitly a storefront route renders the admin
    // chrome (see DefaultComponent's theme watcher), including routes that
    // declare no meta at all, such as /exception. Loading the modules for all
    // of them keeps that impossible to get wrong; the storefront, which is what
    // this split is for, is the only path that skips it.
    if (to.meta.isFrontend !== true) {
        await registerAdminModules();
    }

    if (to.meta.auth === true) {
        if (!store.getters.authStatus) {
            next({ name: "auth.login" });
        } else {
            if (to.meta.isFrontend === false) {
                // Once per page load, in the background: an allowed page does
                // not wait for it, and the sidebar updates when it lands.
                const refreshed = refreshAccess();

                // Refused by what this browser knew? Ask the server before
                // refusing - the role may have been given it since sign-in.
                let denied = routeDenied(to.matched);
                if (denied) {
                    await refreshed;
                    await refreshAccess(5000);
                    denied = routeDenied(to.matched);
                }

                if (denied) {
                    next({
                        name: "route.exception",
                    });
                } else {
                    next();
                }
            } else {
                next();
            }
        }
    } else if (
        (to.name === "auth.login" ||
            to.name === "auth.signup" ||
            to.name === "auth.forgotPassword") &&
        store.getters.authStatus
    ) {
        next({ name: "frontend.home" });
    } else {
        next();
    }
});

/**
 * The shop is a single-page app: the Pixel's base code fires PageView once,
 * for the screen the visitor landed on, and would never hear about any other.
 * Meta's "people who visited" audiences are built from these, so every screen
 * has to report itself.
 *
 * `from.name` is null only for that first navigation, which the base code has
 * already counted - counting it again would double every landing.
 */
router.afterEach((to, from, failure) => {
    if (failure) return;
    const cleanedReceipt = from.name === 'frontend.account.orderDetails' && from.path === to.path
        && from.query.status === 'success' && to.query.status === undefined;
    if (from.name && !cleanedReceipt) {
        pixelService.pageView();
    }

    // The "Confirming your order..." screen painted before the app loaded is
    // the order page's to take down, when its success card opens. Landing
    // anywhere else - sent to log in, say - must not leave it standing.
    if (to.name !== "frontend.account.orderDetails") {
        orderBridge.release();
    }
});

export default router;
