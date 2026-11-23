// A till bill is always a whole taka, rounded UP: 55.50 becomes 56 with an
// adjustment of 0.50; 55.00 stays 55. The server applies the same rule
// (app/Support/PosRounding.php) and stores what it added - keep them in step.
export function posRounding(total) {
    // To the paisa first, so 55.000000001 from float arithmetic is 55, not 56.
    const exact = Math.round((Number(total) || 0) * 100) / 100;
    const rounded = Math.ceil(exact);
    return { total: rounded, rounding: Math.round((rounded - exact) * 100) / 100 };
}
