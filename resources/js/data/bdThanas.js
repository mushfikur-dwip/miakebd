import data from '../../../public/data/bd-thanas.json';

// The thanas (upazilas and city police stations) of each district, A-Z, as
// [English name, Bangla name]. The English name is what is saved (in the
// address's `city` field) and what the server checks against the same file
// (App\Support\Thanas); the Bangla name is only shown beside it.

/** The district's thana names, as they are saved. */
export function thanasOf(district) {
    return ((district && data[district]) || []).map((pair) => pair[0]);
}

/** The district's thanas for a dropdown: "Kotwali (কোতোয়ালী)", like the district list. */
export function thanaOptions(district) {
    return ((district && data[district]) || []).map(([name, bnName]) => ({
        name: name,
        bn_name: bnName,
        label: name + " (" + bnName + ")",
    }));
}

export default data;
