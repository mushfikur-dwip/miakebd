/**
 * The quiz's chips and what they send (2026-12-05): the browser's half of
 * App\Support\Adviser\AdviserQuiz. The server ignores a slug it does not
 * know, so a test pins these lists against the PHP files.
 *
 * Keys are language keys ("adviser.skin_oily", "adviser.concern_dark_spots",
 * "adviser.type_face-wash" ...); values are what goes on the wire.
 */
export const SKIN_TYPES = ["oily", "dry", "combination", "sensitive", "unsure"];

// Label -> the concern slug in App\Support\ProductTypes.
export const SKIN_CONCERNS = {
    acne: "acne",
    dark_spots: "brightening",
    dryness: "hydration",
    oil_pores: "oil-control",
    redness: "soothing",
    fine_lines: "anti-aging",
};

// "General" is a real answer: it sends no concern.
export const HAIR_CONCERNS = {
    hair_fall: "hair-fall",
    dandruff: "dandruff",
    general: null,
};

// Taka, for the whole routine. 0 is "no limit" and is never sent.
export const BUDGETS = [1000, 2500, 5000, 0];

export const MAX_CONCERNS = 2;

// "Find a product": the larger types, makeup included. `concerns` says which
// concern chips the type is asked about, if any.
export const FIND_TYPES = [
    { type: "face-wash", concerns: "skin" },
    { type: "serum", concerns: "skin" },
    { type: "moisturizer", concerns: "skin" },
    { type: "sunscreen", concerns: "skin" },
    { type: "toner", concerns: "skin" },
    { type: "shampoo", concerns: "hair" },
    { type: "hair-oil", concerns: "hair" },
    { type: "body-lotion", concerns: null },
    { type: "lipstick", concerns: null },
    { type: "foundation", concerns: null },
    { type: "perfume", concerns: null },
];

// "acne.brightening": the first choice weighs more on the server, so the
// order the chips were tapped in is kept.
function concernParam(concerns) {
    const chosen = [];

    for (const slug of Array.isArray(concerns) ? concerns : []) {
        if (typeof slug === "string" && slug !== "" && !chosen.includes(slug)) {
            chosen.push(slug);
        }
    }

    return chosen.slice(0, MAX_CONCERNS).join(".");
}

function withChoices(query, answers) {
    const concern = concernParam(answers.concerns);
    const budget = Number(answers.budget) || 0;

    if (concern !== "") {
        query.concern = concern;
    }
    if (budget > 0) {
        query.budget = budget;
    }

    return query;
}

/** The parameters of GET frontend/adviser/routine. */
export function routineQuery(answers = {}) {
    const kind = answers.kind === "hair" ? "hair" : "skin";
    const query = { kind: kind };

    if (kind === "skin" && typeof answers.skin === "string" && answers.skin !== "") {
        query.skin = answers.skin;
    }

    return withChoices(query, answers);
}

/** The parameters of GET frontend/adviser/find. */
export function findQuery(answers = {}) {
    return withChoices({ type: answers.type }, answers);
}

/**
 * What "Add all to cart" does with a routine: the first pick of every step
 * goes in the cart, except one that needs a size or shade chosen (its page
 * is offered instead) and one that has run out (skipped; the cart would
 * refuse it). Stock null is a product the shop does not count.
 */
export function addAllPlan(steps) {
    const plan = { add: [], open: [] };
    const seen = [];

    for (const step of Array.isArray(steps) ? steps : []) {
        const pick = Array.isArray(step?.products) ? step.products[0] : null;

        if (!pick || seen.includes(pick.id)) {
            continue;
        }
        seen.push(pick.id);

        if (pick.has_variations) {
            plan.open.push(pick);
        } else if (pick.stock === null || pick.stock === undefined || Number(pick.stock) > 0) {
            plan.add.push(pick);
        }
    }

    return plan;
}
