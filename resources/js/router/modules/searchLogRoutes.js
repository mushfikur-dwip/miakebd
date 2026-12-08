const SearchLogComponent = () => import("../../components/admin/searchLog/SearchLogComponent");

export default [
    {
        // Guarded by the products permission, matching the controller (Task
        // 10): whoever may manage products may see what shoppers searched for.
        path: "/admin/customer-searches",
        component: SearchLogComponent,
        name: "admin.searchLog",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "products",
            breadcrumb: "customer_searches",
        },
    },
];
