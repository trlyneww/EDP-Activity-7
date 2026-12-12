import bicolData from '@/data/bicolLocations.json';

export const BICOL_PROVINCES = Object.keys(bicolData);

export const normalizeGeoText = (value) =>
    String(value ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/\bsta\.?\b/g, 'santa')
        .replace(/\bsto\.?\b/g, 'santo')
        .replace(/^(?:brgy\.?|barangay)\s+/i, '')
        .replace(/[.,]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

export function getCitiesByProvince(province) {
    if (!province || !bicolData[province]) return [];
    return Object.keys(bicolData[province]);
}

export function getBarangaysByCity(province, city) {
    if (!province || !city || !bicolData[province]?.[city]) return [];
    return bicolData[province][city];
}

export function composeBicolAddress({ province = '', city = '', barangay = '', street = '' } = {}) {
    return [province, city, barangay, street]
        .map((part) => String(part ?? '').trim())
        .filter((part) => part.length > 0)
        .join(', ');
}

const PROVINCE_ALIASES = new Map([
    ['albay', 'Albay'],
    ['camarines norte', 'Camarines Norte'],
    ['cam norte', 'Camarines Norte'],
    ['camnorte', 'Camarines Norte'],
    ['camarines sur', 'Camarines Sur'],
    ['camarines sur partido', 'Camarines Sur'],
    ['partido', 'Camarines Sur'],
    ['cam sur', 'Camarines Sur'],
    ['camsur', 'Camarines Sur'],
    ['catanduanes', 'Catanduanes'],
    ['masbate', 'Masbate'],
    ['sorsogon', 'Sorsogon'],
]);

const findProvinceName = (segment) => {
    const norm = normalizeGeoText(segment).replace(/[()]/g, ' ').replace(/\s+/g, ' ').trim();
    if (!norm) return '';
    if (PROVINCE_ALIASES.has(norm)) return PROVINCE_ALIASES.get(norm);
    for (const [alias, official] of PROVINCE_ALIASES.entries()) {
        if (norm === alias || norm.endsWith(` ${alias}`) || norm.startsWith(`${alias} `)) {
            return official;
        }
    }
    return '';
};

const stripCityAffix = (norm) =>
    norm
        .replace(/^city of\s+/i, '')
        .replace(/\s+city$/i, '')
        .trim();

const findCityName = (province, segment) => {
    const cities = getCitiesByProvince(province);
    if (cities.length === 0) return '';
    const norm = normalizeGeoText(segment);
    if (!norm) return '';
    const stripped = stripCityAffix(norm);

    for (const c of cities) {
        if (normalizeGeoText(c) === norm) return c;
    }
    for (const c of cities) {
        if (stripCityAffix(normalizeGeoText(c)) === stripped) return c;
    }
    return '';
};

const findBarangayAndRemainder = (province, city, segment) => {
    const barangays = getBarangaysByCity(province, city);
    if (barangays.length === 0) return { barangay: '', remainder: '' };

    const rawTrimmed = String(segment ?? '').trim();
    const withoutPrefix = rawTrimmed.replace(/^(?:brgy\.?|bgy\.?|barangay)\s+/i, '').trim();
    const norm = normalizeGeoText(withoutPrefix);
    if (!norm) return { barangay: '', remainder: '' };

    for (const b of barangays) {
        if (normalizeGeoText(b) === norm) {
            return { barangay: b, remainder: '' };
        }
    }

    // Also match numbered city barangays like "Bgy. 42 - Rawis" from "Brgy. Rawis" or "Rawis"
    for (const b of barangays) {
        const bare = normalizeGeoText(b).replace(/^(?:bgy|brgy|barangay)\s+\d+\s*[-–]?\s*/i, '').trim();
        if (bare && bare === norm) {
            return { barangay: b, remainder: '' };
        }
    }

    // Check longest-first prefix match (e.g., "Naagtan Purok 2" -> barangay "Naagtan", remainder "Purok 2")
    const sorted = [...barangays].sort((a, b) => b.length - a.length);
    for (const b of sorted) {
        const bNorm = normalizeGeoText(b);
        if (bNorm.length >= 3 && norm.startsWith(`${bNorm} `)) {
            const escaped = b.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const stripped = withoutPrefix.replace(new RegExp(`^${escaped}[\\s,;.-]*`, 'i'), '').trim();
            return { barangay: b, remainder: stripped };
        }
    }

    return { barangay: '', remainder: '' };
};

export function parseBicolAddress(rawAddress) {
    const raw = String(rawAddress ?? '').trim();
    if (!raw || raw.toUpperCase() === 'N/A') {
        return { province: '', city: '', barangay: '', street: '', isCustom: false };
    }

    const parts = raw
        .split(',')
        .map((p) => p.trim())
        .filter(Boolean);

    let province = '';
    let provinceIdx = -1;
    for (let i = 0; i < parts.length; i++) {
        const found = findProvinceName(parts[i]);
        if (found) {
            // Avoid mistaking "Sorsogon" in "Sorsogon, Sorsogon City" unless another province or single match
            province = found;
            provinceIdx = i;
            break;
        }
    }

    // Fallback: locate a province when embedded inside an uncomma'd string (e.g. "Daraga Albay")
    if (!province) {
        const fullNorm = normalizeGeoText(raw);
        for (const [alias, official] of PROVINCE_ALIASES.entries()) {
            if (new RegExp(`\\b${alias}\\b`).test(fullNorm)) {
                province = official;
                break;
            }
        }
        if (!province) {
            return { province: '', city: '', barangay: '', street: raw, isCustom: true };
        }
        return { province, city: '', barangay: '', street: raw, isCustom: false };
    }

    const remaining = parts.filter((_, idx) => idx !== provinceIdx);
    let city = '';
    let cityIdx = -1;
    for (let i = 0; i < remaining.length; i++) {
        const foundCity = findCityName(province, remaining[i]);
        if (foundCity) {
            city = foundCity;
            cityIdx = i;
            break;
        }
    }

    // Handle "Sorsogon, Sorsogon City" or "Sorsogon, Sorsogon, ..." where first "Sorsogon" was provinceIdx
    const afterCity = remaining.filter((_, idx) => idx !== cityIdx);
    let barangay = '';
    const streetParts = [];

    for (let i = 0; i < afterCity.length; i++) {
        if (city && !barangay) {
            const { barangay: foundBrgy, remainder } = findBarangayAndRemainder(province, city, afterCity[i]);
            if (foundBrgy) {
                barangay = foundBrgy;
                if (remainder) streetParts.push(remainder);
                continue;
            }
        }
        streetParts.push(afterCity[i]);
    }

    return {
        province,
        city,
        barangay,
        street: streetParts.join(', '),
        isCustom: false,
    };
}
