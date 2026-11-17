// The area-wise delivery charge of an address. The server prices the order by
// the same rule (App\Support\OrderTotals::deliveryCharge), and refuses an
// order whose total disagrees with its own.
//
// An area's `city` holds the thanas it is limited to, comma-separated; empty
// means the whole district. An area that names the address's thana beats the
// district's own area, which beats the default. Among equals the last wins.

export function areaThanas(city) {
    return String(city || "").split(",").map((thana) => thana.trim()).filter((thana) => thana !== "");
}

export function areaCost(areas, address, defaultCost) {
    let district = null;
    let named = null;

    (areas || []).forEach((area) => {
        if (area.country !== address.country || area.state !== address.state) {
            return;
        }
        const thanas = areaThanas(area.city);
        if (thanas.length === 0) {
            district = parseFloat(area.shipping_cost);
        } else if (address.city && thanas.includes(address.city)) {
            named = parseFloat(area.shipping_cost);
        }
    });

    return named ?? district ?? defaultCost;
}
