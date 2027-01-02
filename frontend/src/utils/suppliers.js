// `gamecore` is the Nexus Shop API of Amadeus Tech, and not The Nexus.
const NAMES = { topix: 'Topix', limblox: 'LimbLox', gamecore: 'Nexus' };

export const SUPPLIER_OPTIONS = Object.entries(NAMES);

export const getSupplierName = (code) => NAMES[code] ?? code;
