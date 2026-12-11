const IncompleteOrdersComponent = () => import("../../components/admin/incompleteOrders/IncompleteOrdersComponent");

export default [
    {
        // Guarded by its own permission (Task 4's migration), not "customers":
        // staff who may see abandoned checkouts are not necessarily the same
        // staff who manage the customer list.
        path: "/admin/incomplete-orders",
        component: IncompleteOrdersComponent,
        name: "admin.incompleteOrders",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "incomplete-orders",
            breadcrumb: "incomplete_orders",
        },
    },
];
