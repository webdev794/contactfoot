/**
 * Age range of an offer or virtual trial (Q16): which text applies. `between` = both bounds, `from` =
 * only a minimum, `to` = only a maximum, null = no range. Keys end in _between / _from / _to.
 */
export function ageRangeVariant(min: number | null, max: number | null): 'between' | 'from' | 'to' | null {
    if (min !== null && max !== null) return 'between';
    if (min !== null) return 'from';
    if (max !== null) return 'to';
    return null;
}
