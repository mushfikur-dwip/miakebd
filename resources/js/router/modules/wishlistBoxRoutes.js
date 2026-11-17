const WishlistBoxComponent = () => import("../../components/admin/wishlistBox/WishlistBoxComponent");

export default [
    {
        // Guarded by the wishlist-box permission, matching
        // WishlistBoxController. Every staff role is given it, so a wish can
        // be noted at the counter.
        path: "/admin/wishlist-box",
        component: WishlistBoxComponent,
        name: "admin.wishlistBox",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "wishlist-box",
            breadcrumb: "wishlist_box",
        },
    },
];
