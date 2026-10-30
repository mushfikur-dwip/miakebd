const CustomerFollowUpComponent = () => import("../../components/admin/customerFollowUp/CustomerFollowUpComponent");

export default [
    {
        // Guarded by the customers permission, matching the controller: whoever
        // may see the customer list may follow it up.
        path: "/admin/customer-follow-up",
        component: CustomerFollowUpComponent,
        name: "admin.customerFollowUp",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "customers",
            breadcrumb: "customer_follow_up",
        },
    },
];
