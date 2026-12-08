import whenPanelNeeded from "../services/whenPanelNeeded";

// Mixin for the storefront's off-canvas panels (cart drawer, mobile menu,
// category sheet, account menu): `panelReady` turns true the first time the
// panel is opened, or in an idle moment after the page has loaded, and the
// panel renders its contents only from then on. See whenPanelNeeded for why.
// A component can define `panelPrerender()` returning false to skip the idle
// render and wait for the first open.
export default {
    data() {
        return {
            panelReady: false,
        };
    },
    mounted() {
        this.stopPanelWatch = whenPanelNeeded(this.$el, "canvas-active", () => {
            this.panelReady = true;
        }, {
            prerender: () => typeof this.panelPrerender !== "function" || this.panelPrerender(),
        });
    },
    beforeUnmount() {
        this.stopPanelWatch?.();
    },
};
