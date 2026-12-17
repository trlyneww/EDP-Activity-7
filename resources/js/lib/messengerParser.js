const PHONE_REGEX = /(?:\+?63|0)\s*9\d{2}[\s.-]?\d{3}[\s.-]?\d{4}/g;

const BICOL_LOCATION_KEYWORDS = [
    'albay', 'legazpi', 'daraga', 'tabaco', 'ligao', 'guinobatan', 'camalig', 'polangui',
    'tiwi', 'bacacay', 'malinao', 'malilipot', 'manito', 'oas', 'libon', 'jovellar',
    'pio duran', 'rapu-rapu', 'santo domingo', 'sto domingo', 'sto. domingo',
    'camarines sur', 'cam sur', 'camsur', 'naga', 'iriga', 'pili', 'baao', 'nabua',
    'libmanan', 'sipocot', 'bato', 'milaor', 'bula', 'calabanga', 'buhi', 'canaman',
    'magarao', 'bombon', 'pamplona', 'pasacao', 'ocampo', 'ragay', 'lupi', 'del gallego',
    'partido', 'goa', 'tigaon', 'tinambac', 'lagonoy', 'sagnay', 'presentacion',
    'garchitorena', 'caramoan', 'siruma', 'san jose',
    'camarines norte', 'cam norte', 'camnorte', 'daet', 'labo', 'santa elena', 'sta. elena', 'sta elena',
    'basud', 'capalonga', 'jose panganiban', 'mercedes', 'paracale', 'san lorenzo ruiz', 'talisay', 'san vicente', 'vinzons',
    'sorsogon', 'bulan', 'casiguran', 'pilar', 'castilla', 'juban', 'gubat', 'irosin',
    'matnog', 'bulusan', 'donsol', 'magallanes', 'barcelona', 'prieto diaz', 'santa magdalena', 'sta. magdalena', 'sta magdalena',
    'catanduanes', 'virac', 'bagamanoc', 'baras', 'caramoran', 'gigmoto', 'pandan', 'panganiban', 'san andres', 'san miguel', 'viga',
    'masbate', 'cataingan', 'aroroy', 'baleno', 'balud', 'batuan', 'cawayan', 'claveria', 'dimasalang', 'esperanza',
    'mandaon', 'milagros', 'mobo', 'monreal', 'palanas', 'placer', 'san jacinto', 'san pascual', 'uson',
    'brgy', 'barangay', 'purok', 'zone ', 'st.', 'street', 'subd', 'subdivision', 'city',
];

const PLANT_ALIASES = [
    ['calamansi xl fruiting', 'calamansi xl'],
    ['calamansi xl fruiting', 'xl calamansi'],
    ['calamansi m', 'calamansi medium'],
    ['calamansi m', 'medium calamansi'],
    ['calamansi small', 'small calamansi'],
    ['grafted cacao', 'cacao'],
    ['grafted pili', 'pili grafted'],
    ['sampalok', 'sampaloc'],
    ['sampalok', 'sweet sampaloc'],
    ['sampalok', 'tamarind'],
    ['sampalok', 'sweet tamarind'],
    ['lanzones', 'lansones'],
    ['longgan', 'longan'],
    ['guapple', 'guava apple'],
    ['pomelo davao', 'pomelo'],
    ['bangkok santol xl', 'santol bangkok xl'],
    ['bangkok santol', 'santol bangkok'],
    ['avocado cardinal', 'avocado larged'],
    ['avocado cardinal', 'avocado'],
    ['american lemon', 'lemon'],
    ['guimaras mango xl', 'mango guimaras xl'],
    ['guimaras mango', 'mango guimaras'],
    ['kamias', 'kalamyas'],
    ['kiat-kiat', 'kiat kiat'],
    ['kiat-kiat', 'kiatkiat'],
    ['siniguelas', 'sinigwelas'],
    ['mangosteen', 'manggosteen'],
    ['golden dwarf coconut', 'golden dwarf'],
];

const normalizeText = (s) =>
    String(s ?? '')
        .toLowerCase()
        .replace(/[\u2013\u2014]/g, '-')
        .replace(/\s+/g, ' ')
        .trim();

const STANDARD_STATUS_DISPLAY = {
    waiting_delivery: 'Waiting Delivery',
    will_order: 'Will Order',
    will_pickup: 'Will Pickup',
    delivered: 'Delivered',
    cancelled: 'Cancelled',
};

export const buildStandardTemplate = (statusKey = 'waiting_delivery') => {
    const statusLabel = STANDARD_STATUS_DISPLAY[statusKey] ?? 'Waiting Delivery';
    const tierLabel = statusKey === 'will_pickup' ? 'Pickup / Reseller' : 'Retail';
    return [
        `Status: ${statusLabel}`,
        'Name: ',
        'FB: ',
        'Contact: ',
        'Address: ',
        'Landmark: ',
        `Tier: ${tierLabel}`,
        'Orders:',
        '- ',
    ].join('\n');
};

export const parseOrderStatusValue = (raw) => {
    const cleaned = normalizeText(String(raw ?? '').replace(/^[\[(]+|[\])]+$/g, ''));
    if (!cleaned) return null;
    if (/^(?:will\s*pick[\s-]*up|pick[\s-]*up|walk[\s-]*in)$/.test(cleaned)) return 'will_pickup';
    if (/^(?:will\s*order|to\s*order|inquir(?:e|ing|y)|follow[\s-]*up|reserved)$/.test(cleaned)) return 'will_order';
    if (/^(?:waiting(?:\s*for)?\s*delivery|for\s*delivery|delivery|pending\s*delivery|to\s*deliver|waiting)$/.test(cleaned)) return 'waiting_delivery';
    if (/^(?:delivered|done|completed|picked[\s-]*up)$/.test(cleaned)) return 'delivered';
    if (/^(?:cancelled|canceled)$/.test(cleaned)) return 'cancelled';
    return null;
};

export const parsePriceTypeValue = (raw) => {
    const cleaned = normalizeText(raw);
    if (!cleaned) return null;
    if (/^(?:pick[\s-]*up(?:\s*\/\s*reseller)?|reseller|wholesale)$/.test(cleaned)) return 'pickup';
    if (/^(?:discounted|discount|promo|sale)$/.test(cleaned)) return 'discounted';
    if (/^(?:retail|regular|standard)$/.test(cleaned)) return 'retail';
    return null;
};

export const parseOrderDateValue = (raw) => {
    const trimmed = String(raw ?? '').trim();
    if (!trimmed) return null;
    if (/^(?:n\/?a|none)$/i.test(trimmed)) return 'N/A';
    if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) return trimmed;
    const slash = trimmed.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
    if (slash) {
        const month = slash[1].padStart(2, '0');
        const day = slash[2].padStart(2, '0');
        return `${slash[3]}-${month}-${day}`;
    }
    return null;
};

const EMPTY_ORDER_VALUE_REGEX = /^(?:none|tbd|n\/?a|no\s*plants?(?:\s*yet)?|nil|\.+|\(none\)|\(tbd\))$/i;

export const normalizePhoneDigits = (raw) => {
    const digits = String(raw ?? '').replace(/\D+/g, '');
    if (digits.startsWith('63') && digits.length === 12) {
        return `0${digits.slice(2)}`;
    }
    if (digits.startsWith('9') && digits.length === 10) {
        return `0${digits}`;
    }
    return digits;
};

const stripBulletPrefix = (line) =>
    line.replace(/^[\s\-*•·]+/, '').replace(/^\d+[.)]\s+/, '').trim();

const buildPlantMatcher = (plants) => {
    const byName = new Map();
    const entries = [];

    for (const plant of plants) {
        const key = normalizeText(plant.name);
        byName.set(key, plant);
        entries.push({ needle: key, plant });

        const noParens = normalizeText(plant.name.replace(/[()]/g, ''));
        if (noParens !== key) {
            entries.push({ needle: noParens, plant });
        }
    }

    for (const [targetName, alias] of PLANT_ALIASES) {
        const plant = byName.get(targetName);
        if (plant) {
            entries.push({ needle: normalizeText(alias), plant });
        }
    }

    entries.sort((a, b) => b.needle.length - a.needle.length);
    return entries;
};

const extractQuantityAndRemainder = (segment) => {
    let text = segment.trim();
    let qty = null;

    // Leading quantities: "2x Mango", "2 pcs Mango", "2 Mango"
    const leadMatch = text.match(/^(\d{1,4})\s*(?:x|×|pcs?|pieces?|pots?|bags?)?\b\s*[-:]?\s*(.+)$/i);
    if (leadMatch) {
        qty = Math.max(1, Number.parseInt(leadMatch[1], 10) || 1);
        text = leadMatch[2].trim();
    } else {
        // Trailing quantities: "Mango x2", "Mango (2)", "Mango - 2", "Mango 2 pcs"
        const trailMatch = text.match(/^(.+?)\s*(?:[-:]\s*(\d{1,4})|\(\s*(\d{1,4})\s*\)|(?:x|×)\s*(\d{1,4})|(\d{1,4})\s*(?:pcs?|pieces?|pots?|bags?))$/i);
        if (trailMatch) {
            const num = trailMatch[2] || trailMatch[3] || trailMatch[4] || trailMatch[5];
            qty = Math.max(1, Number.parseInt(num, 10) || 1);
            text = trailMatch[1].trim();
        }
    }

    return { qty: qty ?? 1, remainder: text };
};

const matchPlantSegment = (rawSegment, matcherEntries) => {
    const { qty, remainder } = extractQuantityAndRemainder(rawSegment);
    const cleaned = normalizeText(
        remainder
            .replace(/\b(?:pcs?|pieces?|pots?|bags?|grafted|seedlings?)\b/gi, ' ')
            .replace(/[()]/g, ' '),
    );
    const rawNormalized = normalizeText(remainder.replace(/[()]/g, ' '));

    for (const candidate of [rawNormalized, cleaned]) {
        if (!candidate || candidate.length < 3) continue;
        for (const entry of matcherEntries) {
            if (candidate === entry.needle) {
                return { plant: entry.plant, quantity: qty };
            }
        }
        for (const entry of matcherEntries) {
            if (entry.needle.length >= 4 && candidate.includes(entry.needle)) {
                return { plant: entry.plant, quantity: qty };
            }
        }
        for (const entry of matcherEntries) {
            if (candidate.length >= 4 && entry.needle.includes(candidate)) {
                return { plant: entry.plant, quantity: qty };
            }
        }
    }

    return null;
};

const splitOrderSegments = (line) =>
    line
        .split(/[,;\n/&]+|\s+\band\b\s+|\s+\bat\b\s+/i)
        .map((s) => s.trim())
        .filter(Boolean);

const LANDMARK_CUE_SOURCE =
    '(?:near|malapit\\s+sa|tapat\\s+ng|katabi\\s+ng|likod\\s+ng|harap\\s+ng|beside|across(?:\\s+from)?|in\\s+front\\s+of|kanto\\s+ng|landmark\\s*[:=-]?|palatandaan\\s*[:=-]?)';

const MESSENGER_TIMESTAMP_REGEX =
    /^(?:\d{1,2}:\d{2}\s*(?:AM|PM)?|(?:Today|Yesterday|Mon(?:day)?|Tue(?:sday)?|Wed(?:nesday)?|Thu(?:rsday)?|Fri(?:day)?|Sat(?:urday)?|Sun(?:day)?)(?:\s+at)?\s+\d{1,2}:\d{2}\s*(?:AM|PM)?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,\s*\d{4})?(?:,|\s+at)?\s+\d{1,2}:\d{2}\s*(?:AM|PM)?|\d{1,2}\/\d{1,2}\/\d{2,4}(?:,|\s+)\s*\d{1,2}:\d{2}\s*(?:AM|PM)?)$/i;

const MESSENGER_NOISE_REGEX =
    /^(?:you|you\s+sent|sent|delivered|seen|active\s+now|reply|replied\s+to\b.*)$/i;

const looksLikeLandmark = (line) =>
    new RegExp(`^${LANDMARK_CUE_SOURCE}\\b`, 'i').test(line.trim());

const extractEmbeddedLandmark = (text) => {
    const raw = text.trim();
    const match = raw.match(
        new RegExp(
            `^(.*?)\\s*(?:[,;\\-–(]+\\s*|\\s+)(${LANDMARK_CUE_SOURCE}\\s+[^)]+)\\)?\\s*$`,
            'i',
        ),
    );
    if (!match) {
        return { cleanAddress: raw, embeddedLandmark: '' };
    }
    const cleanAddress = match[1].replace(/[,;\-–(\s]+$/, '').trim();
    const embeddedLandmark = match[2].replace(/^[(\s]+|[)\s]+$/g, '').trim();
    if (!cleanAddress) {
        return { cleanAddress: raw, embeddedLandmark: '' };
    }
    return { cleanAddress, embeddedLandmark };
};

const looksLikeAddress = (line) => {
    const lower = normalizeText(line);
    if (lower.includes(',')) return true;
    return BICOL_LOCATION_KEYWORDS.some((kw) => lower.includes(kw));
};

const looksLikePersonName = (line) => {
    const trimmed = line.trim();
    if (trimmed.length < 3 || trimmed.length > 60) return false;
    if (/\d/.test(trimmed)) return false;
    if (/[₱$]/.test(trimmed)) return false;
    const words = trimmed.split(/\s+/);
    if (words.length < 1 || words.length > 5) return false;
    return /^[A-Za-z.\s'-]+$/.test(trimmed);
};

const looksLikeFbSender = (line) => {
    const trimmed = line.trim();
    if (trimmed.length < 2 || trimmed.length > 80) return false;
    if (MESSENGER_TIMESTAMP_REGEX.test(trimmed) || MESSENGER_NOISE_REGEX.test(trimmed)) return false;
    if (PHONE_REGEX.test(trimmed)) {
        PHONE_REGEX.lastIndex = 0;
        return false;
    }
    PHONE_REGEX.lastIndex = 0;
    if (/:/.test(trimmed) || /[₱$]/.test(trimmed)) return false;
    if (looksLikeLandmark(trimmed) || looksLikeAddress(trimmed)) return false;
    if (/^\d+$/.test(trimmed)) return false;
    return trimmed.split(/\s+/).length <= 6;
};

export function parseMessengerText(rawText, { plants = [], customers = [] } = {}) {
    const lines = String(rawText ?? '')
        .split(/\r?\n/)
        .map((l) => stripBulletPrefix(l))
        .filter((l) => l.length > 0);

    const matcherEntries = buildPlantMatcher(plants);

    let fullName = '';
    let fbName = '';
    let contactNo = '';
    let address = '';
    let landmark = '';
    let orderStatus = null;
    let priceType = null;
    let orderDiscount = null;
    let shippingFee = null;
    let orderedAt = null;
    let inOrdersSection = false;
    const itemMap = new Map();
    const unmatchedLines = [];

    const addMatchedItem = (plant, quantity) => {
        const existing = itemMap.get(plant.id);
        if (existing) {
            existing.quantity += quantity;
        } else {
            itemMap.set(plant.id, { plant_id: plant.id, quantity });
        }
    };

    const parseOrderPayload = (text, originalLine) => {
        const segments = splitOrderSegments(text);
        let anyMatched = false;
        const missed = [];
        for (const seg of segments) {
            const match = matchPlantSegment(seg, matcherEntries);
            if (match) {
                addMatchedItem(match.plant, match.quantity);
                anyMatched = true;
            } else {
                missed.push(seg);
            }
        }
        if (!anyMatched) {
            unmatchedLines.push(originalLine);
        } else if (missed.length > 0) {
            unmatchedLines.push(missed.join(', '));
        }
        return anyMatched;
    };

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const nextLine = lines[i + 1] ?? '';

        // Skip standalone Messenger timestamp / UI noise lines
        if (MESSENGER_TIMESTAMP_REGEX.test(line) || MESSENGER_NOISE_REGEX.test(line)) {
            continue;
        }

        // Detect Messenger chat header: "Sender Name" immediately followed by a timestamp line
        if (
            nextLine &&
            MESSENGER_TIMESTAMP_REGEX.test(nextLine) &&
            looksLikeFbSender(line) &&
            !matchPlantSegment(line, matcherEntries)
        ) {
            if (!fbName) {
                fbName = line.trim();
            }
            i += 1; // skip the timestamp line right below
            continue;
        }

        let working = line;

        // Pull PH mobile phone anywhere in the line
        const phoneMatches = working.match(PHONE_REGEX);
        if (phoneMatches && phoneMatches.length > 0) {
            if (!contactNo) {
                contactNo = normalizePhoneDigits(phoneMatches[0]);
            }
            for (const m of phoneMatches) {
                working = working.replace(m, ' ');
            }
            working = working.replace(/^[,;\s/-]+|[,;\s/-]+$/g, '').trim();
            if (!working) {
                continue;
            }
        }

        // Check labeled fields: "Label: Value"
        const labelMatch = working.match(
            /^(status|order\s*status|type|fulfillment|tier|price\s*tier|price\s*type|pricing|discount|order\s*discount|less|shipping(?:\s*fee)?|delivery\s*fee|sf|date|order\s*date|name|pangalan|customer|fb(?:\s*name|\s*account)?|facebook(?:\s*name)?|messenger(?:\s*name)?|sender(?:\s*name)?|contact(?:\s*no\.?|\s*number)?|cp(?:\s*#|\s*no\.?)?|cell(?:phone)?|phone|mobile|number|address|location|loc|brgy|landmark|palatandaan|near|malapit\s*sa|tapat\s*ng|katabi\s*ng|beside|across(?:\s*from)?|in\s*front\s*of|harap\s*ng|kanto\s*ng|order(?:s)?(?:\s*list)?|plants?|items?)\s*[:=-]\s*(.*)$/i,
        );

        if (labelMatch) {
            const rawLabel = labelMatch[1].trim();
            const key = normalizeText(rawLabel);
            const val = labelMatch[2].trim();

            if (key === 'status' || key === 'order status' || key === 'type' || key === 'fulfillment') {
                inOrdersSection = false;
                const parsedStatus = parseOrderStatusValue(val);
                if (parsedStatus) orderStatus = parsedStatus;
                else if (val) unmatchedLines.push(line);
                continue;
            }

            if (key === 'tier' || key === 'price tier' || key === 'price type' || key === 'pricing') {
                inOrdersSection = false;
                const parsedTier = parsePriceTypeValue(val);
                if (parsedTier) priceType = parsedTier;
                else if (val) unmatchedLines.push(line);
                continue;
            }

            if (key === 'discount' || key === 'order discount' || key === 'less') {
                inOrdersSection = false;
                if (!val) continue;
                const numMatch = val.replace(/,/g, '').match(/(\d+(?:\.\d+)?)/);
                if (numMatch) {
                    orderDiscount = Math.max(0, Number.parseFloat(numMatch[1]) || 0);
                } else {
                    unmatchedLines.push(line);
                }
                continue;
            }

            if (key === 'shipping' || key === 'shipping fee' || key === 'delivery fee' || key === 'sf') {
                inOrdersSection = false;
                if (!val) continue;
                const numMatch = val.replace(/,/g, '').match(/(\d+(?:\.\d+)?)/);
                if (numMatch) {
                    shippingFee = Math.max(0, Number.parseFloat(numMatch[1]) || 0);
                } else {
                    unmatchedLines.push(line);
                }
                continue;
            }

            if (key === 'date' || key === 'order date') {
                inOrdersSection = false;
                if (!val) continue;
                const parsedDate = parseOrderDateValue(val);
                if (parsedDate) orderedAt = parsedDate;
                else unmatchedLines.push(line);
                continue;
            }

            const isOrdersLabel = /^(?:orders?(?:\s*list)?|plants?|items?)$/.test(key);
            if (isOrdersLabel) {
                inOrdersSection = true;
                if (val && !EMPTY_ORDER_VALUE_REGEX.test(val)) {
                    parseOrderPayload(val, line);
                }
                continue;
            }

            inOrdersSection = false;
            if (!val) continue;

            if (
                key.startsWith('fb') ||
                key.startsWith('facebook') ||
                key.startsWith('messenger') ||
                key.startsWith('sender')
            ) {
                if (!fbName) fbName = val;
            } else if (key.startsWith('name') || key.startsWith('pangalan') || key.startsWith('customer')) {
                if (!fullName) fullName = val;
            } else if (
                key.startsWith('contact') ||
                key.startsWith('cp') ||
                key.startsWith('cell') ||
                key.startsWith('phone') ||
                key.startsWith('mobile') ||
                key.startsWith('number')
            ) {
                const digits = normalizePhoneDigits(val);
                if (digits.length >= 10) contactNo = digits;
            } else if (key.startsWith('address') || key.startsWith('loc') || key.startsWith('brgy')) {
                const { cleanAddress, embeddedLandmark } = extractEmbeddedLandmark(val);
                address = address ? `${address}, ${cleanAddress}` : cleanAddress;
                if (embeddedLandmark && !landmark) {
                    landmark = embeddedLandmark;
                }
            } else if (key.startsWith('landmark') || key.startsWith('palatandaan')) {
                landmark = landmark ? `${landmark}, ${val}` : val;
            } else if (
                /^(?:near|malapit\s*sa|tapat\s*ng|katabi\s*ng|beside|across|in\s*front\s*of|harap\s*ng|kanto\s*ng)/.test(
                    key,
                )
            ) {
                const formatted = `${rawLabel} ${val}`.replace(/\s+/g, ' ').trim();
                landmark = landmark ? `${landmark}, ${formatted}` : formatted;
            }
            continue;
        }

        // Skip leftover label-only lines (e.g. "Contact:")
        if (
            /^(status|order\s*status|type|fulfillment|tier|price\s*tier|price\s*type|pricing|discount|order\s*discount|less|date|order\s*date|name|pangalan|fb(?:\s*name)?|facebook|messenger|sender|contact|cp|cell|phone|address|location|landmark|palatandaan|orders?(?:\s*list)?|plants?|items?)\s*[:=-]?$/i.test(
                working,
            )
        ) {
            if (/^(?:orders?(?:\s*list)?|plants?|items?)/i.test(working)) {
                inOrdersSection = true;
            } else {
                inOrdersSection = false;
            }
            continue;
        }

        // Parse lines cleanly as order items whenever inside an "Orders:" list block
        if (inOrdersSection) {
            if (!EMPTY_ORDER_VALUE_REGEX.test(working)) {
                parseOrderPayload(working, line);
            }
            continue;
        }

        // Recognize standalone status headers (e.g., "Will Order", "Pick-up", "Waiting Delivery")
        if (!orderStatus) {
            const standaloneStatus = parseOrderStatusValue(working);
            if (standaloneStatus) {
                orderStatus = standaloneStatus;
                continue;
            }
        }

        // Try matching plants cleanly before guessing landmark/address/name
        const segments = splitOrderSegments(working);
        const segMatches = segments.map((seg) => ({ seg, match: matchPlantSegment(seg, matcherEntries) }));
        const matchedCount = segMatches.filter((x) => x.match !== null).length;

        if (matchedCount > 0) {
            for (const { seg, match } of segMatches) {
                if (match) {
                    addMatchedItem(match.plant, match.quantity);
                } else if (!landmark && looksLikeLandmark(seg)) {
                    landmark = seg;
                } else if (!address && looksLikeAddress(seg)) {
                    const { cleanAddress, embeddedLandmark } = extractEmbeddedLandmark(seg);
                    address = cleanAddress;
                    if (embeddedLandmark && !landmark) {
                        landmark = embeddedLandmark;
                    }
                } else if (!fullName && looksLikePersonName(seg)) {
                    fullName = seg;
                } else if (!looksLikeAddress(seg) && !looksLikePersonName(seg) && !looksLikeLandmark(seg)) {
                    unmatchedLines.push(seg);
                }
            }
            continue;
        }

        if (!landmark && looksLikeLandmark(working)) {
            landmark = working;
            continue;
        }

        if (!address && looksLikeAddress(working)) {
            const { cleanAddress, embeddedLandmark } = extractEmbeddedLandmark(working);
            address = cleanAddress;
            if (embeddedLandmark && !landmark) {
                landmark = embeddedLandmark;
            }
            continue;
        }

        if (!fullName && looksLikePersonName(working)) {
            fullName = working;
            continue;
        }

        unmatchedLines.push(working);
    }

    // Default fullName to fbName when Messenger sender/FB name was detected without a separate Name line
    if (!fullName && fbName) {
        fullName = fbName;
    }

    // Check existing customers for returning match (phone first, then FB name, then full name)
    let matchedCustomer = null;
    if (contactNo) {
        const needleDigits = normalizePhoneDigits(contactNo);
        const last10 = needleDigits.slice(-10);
        if (last10.length === 10) {
            matchedCustomer =
                customers.find((c) => {
                    const cDigits = normalizePhoneDigits(c.contact_no);
                    return cDigits.length >= 10 && cDigits.slice(-10) === last10;
                }) ?? null;
        }
    }

    if (!matchedCustomer && fbName) {
        const targetFb = normalizeText(fbName);
        if (targetFb && targetFb !== 'n/a') {
            matchedCustomer =
                customers.find((c) => {
                    const cFb = normalizeText(c.fb_name);
                    return (cFb && cFb !== 'n/a' && cFb === targetFb) || normalizeText(c.full_name) === targetFb;
                }) ?? null;
        }
    }

    if (!matchedCustomer && fullName) {
        const targetName = normalizeText(fullName);
        matchedCustomer =
            customers.find(
                (c) =>
                    normalizeText(c.full_name) === targetName ||
                    (c.fb_name && normalizeText(c.fb_name) === targetName),
            ) ?? null;
    }

    return {
        fullName,
        fbName,
        contactNo,
        address,
        landmark,
        orderStatus,
        priceType,
        orderDiscount,
        shippingFee,
        orderedAt,
        items: Array.from(itemMap.values()),
        matchedCustomer,
        unmatchedLines,
    };
}
