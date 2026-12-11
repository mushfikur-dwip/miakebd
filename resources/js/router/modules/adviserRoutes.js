const AdviserComponent = () => import("../../components/admin/adviser/AdviserComponent");

export default [
    {
        // Admin -> AI Helper: the storefront mascot's switch, name, greeting
        // and counters. Guarded by the settings permission, matching
        // Admin\AdviserController.
        path: "/admin/ai-helper",
        component: AdviserComponent,
        name: "admin.aiHelper",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "settings",
            breadcrumb: "ai_helper",
        },
    },
];
