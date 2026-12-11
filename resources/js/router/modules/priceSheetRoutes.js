const PriceSheetComponent = () => import("../../components/admin/priceSheet/PriceSheetComponent");

export default [
    {
        // Its own permission (price-sheet), matching PriceSheetController:
        // whoever opens this page can change what every customer pays, so
        // only the Admin role holds it until the owner shares it.
        path: "/admin/price-sheet",
        component: PriceSheetComponent,
        name: "admin.priceSheet",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "price-sheet",
            breadcrumb: "price_sheet",
        },
    },
];
